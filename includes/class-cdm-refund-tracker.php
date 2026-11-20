<?php
/**
 * class-cdm-refund-tracker.php
 *
 * Reports a refund to Aopy so the conversion it reverses can be retracted or
 * restated at the ad platforms.
 *
 * WHY THIS EXISTS: without it a refunded order stayed a completed conversion
 * forever. Google Ads kept bidding on the assumption that the sale stood, GA4
 * kept reporting the revenue, and the merchant's ROAS overstated by exactly
 * their refund rate -- a number that is large for apparel and electronics, the
 * two categories WooCommerce is most used for in this market.
 *
 * WHY woocommerce_order_refunded RATHER THAN A STATUS TRANSITION: a PARTIAL
 * refund does not change the order's status at all -- a partially refunded
 * order stays `processing` or `completed`. Watching for the `refunded` status
 * would therefore catch only whole-order refunds and silently miss every
 * partial one. This hook fires for both, and hands over the refund's own id.
 *
 * CONSENT: read from the order, exactly as the conversion send does, and
 * STATED rather than used as a gate (1.3.0, same change as the order rail).
 * This hook usually runs inside wp-admin (a human clicking Refund), so
 * evaluating live consent here would read the STAFF member's cookies to decide
 * about a CUSTOMER -- see class-cdm-attribution.php's header. Refusing to
 * report a refund for want of a cookie grant was also the wrong direction on
 * its own terms: a refund REMOVES data-derived value from the ad platforms, so
 * withholding it can only ever overstate what the shopper's data was used for.
 *
 * ⚠️ A refund is only sent for an order whose CONVERSION was sent. Reversing a
 * conversion that never existed is at best a no-op and at worst retracts
 * something else; the _cdm_tracking_sent flag is what proves we reported it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Refund_Tracker {

	/** Per-refund marker, so re-firing the hook cannot re-send one refund. */
	const REFUND_SENT_META_PREFIX = '_aopy_refund_sent_';

	/** Per-refund permanent rejection (1.3.1, audit F23): `<prefix><refund_id>` => detail. */
	const REFUND_REJECTED_META_PREFIX = '_aopy_refund_rejected_';

	/**
	 * 1.11.0: 'yes' on the ORDER while any of its refunds is rejected. The
	 * per-refund keys cannot be queried by prefix, and the order itself is
	 * usually delivered, so without this the Resend button never reached a
	 * rejected refund.
	 */
	const REFUND_REJECTED_MARKER = '_aopy_refund_rejected';

	/** Refund answers that depend on Aopy's state, not on the request: the order has not landed there (yet). */
	const ORDER_MISSING_ERRORS = array( 'order_not_found', 'contact_not_found' );

	public static function init() {
		// Signature per WooCommerce core: ( $order_id, $refund_id ).
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'handle_refund' ), 20, 2 );
	}

	/**
	 * @param int $order_id
	 * @param int $refund_id
	 * @param int $attempt   Retry attempt number (0 = the original send). Set by
	 *                       Aopy_Retry when replaying a failed refund.
	 */
	public static function handle_refund( $order_id, $refund_id, $attempt = 0 ) {
		if ( ! get_option( 'aopy_tracking_enabled', true ) || ! Aopy_Api_Client::is_configured() ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		// Never reverse a conversion we never sent -- see this file's header.
		if ( 'yes' !== $order->get_meta( Aopy_Order_Tracker::TRACKED_META_KEY, true ) ) {
			return;
		}

		$email = $order->get_billing_email();
		if ( ! is_email( $email ) ) {
			return;
		}

		$sent_key = self::REFUND_SENT_META_PREFIX . (int) $refund_id;
		if ( 'yes' === $order->get_meta( $sent_key, true ) ) {
			return;
		}

		$refund = wc_get_order( $refund_id );
		if ( ! $refund ) {
			return;
		}

		// WooCommerce stores refund totals as NEGATIVE numbers; the endpoint's
		// schema requires a positive amount and rejects a negative one rather
		// than silently absolute-valuing it, so the sign is resolved here.
		$refunded_amount = abs( (float) $refund->get_amount() );
		if ( $refunded_amount <= 0 ) {
			return;
		}

		// get_total_refunded() is the CUMULATIVE figure across every refund on
		// this order, including the one that just happened -- which is exactly
		// what the remaining value needs, so two partial refunds restate from
		// the correct base instead of each restating from the original total.
		$remaining = (float) $order->get_total() - (float) $order->get_total_refunded();

		$body = array(
			'orderId'        => (string) $order->get_id(),
			'refundId'       => (string) $refund_id,
			'currency'       => $order->get_currency(),
			'refundedAmount' => round( $refunded_amount, 2 ),
			'remainingValue' => round( max( 0, $remaining ), 2 ),
			'customerEmail'  => $email,
			// Same store identification as the order rail -- the refund's own
			// dedup key and the attribution reversal both resolve through it.
			'storeUrl'       => home_url(),
			// WHEN the money actually went back. Documented as sent since 1.2.0
			// and never actually set (D-16), so `occurred_at` fell back to
			// ingestion time server-side and every refund landed in the
			// merchant's reports on the day Aopy received it rather than the day
			// it happened -- which for a retried or backfilled send is a
			// different day, and for month-end reporting a different month.
			'refundedAt'     => $refund->get_date_created()
				? $refund->get_date_created()->format( 'c' )
				: gmdate( 'c' ),
		);

		// Same rule as the order rail: state the frozen decision, say nothing
		// when there is nothing true to say. See Aopy_Order_Body::build_order_confirm_body().
		$consent_state = Aopy_Attribution::order_consent_state( $order );
		if ( Aopy_Consent::STATE_UNKNOWN !== $consent_state ) {
			$body['consent'] = $consent_state;
		}
		$consent_purposes = Aopy_Attribution::order_consent_purposes( $order );
		if ( null !== $consent_purposes ) {
			$body['consentPurposes'] = $consent_purposes;
		}
		// 1.15.2 (R1-878): the same frozen evidence as the order rail.
		$consent_evidence = Aopy_Consent_Evidence::order_field( $order );
		if ( null !== $consent_evidence ) {
			$body['consentEvidence'] = $consent_evidence;
		}

		// The visitor this buyer browsed as, frozen at checkout. A refund is
		// often the first server-side call that arrives AFTER a browser-asserted
		// identify, so this is also what settles that pending claim.
		$order_aid = Aopy_Attribution::order_aid( $order );
		if ( $order_aid ) {
			$body['aid'] = $order_aid;
		}

		$result = Aopy_Api_Client::track_refund( $body );

		if ( Aopy_Api_Client::send_rejected( $result ) ) {
			// PERMANENT rejection (1.3.1, audit F23): only a 4xx Aopy marked
			// `final` (1.11.0). Not sent, not retried, recorded per refund so it
			// can be resent after the cause is fixed.
			self::mark_rejected( $order, (int) $refund_id, Aopy_Send_Result::rejection_detail( $result ) );
			return;
		}

		if ( Aopy_Api_Client::send_failed( $result ) ) {
			// G6 (1.11.0): Aopy does not have the order this refund reverses --
			// it was lost on its way, or is still being stored. Send the order
			// again first; the refund's own retry follows on the ladder.
			$code = is_wp_error( $result ) ? 0 : (int) wp_remote_retrieve_response_code( $result );
			if ( 404 === $code && in_array( Aopy_Send_Result::error_code( $result ), self::ORDER_MISSING_ERRORS, true ) ) {
				Aopy_Retry::resend_order_for_refund( $order );
			}
			// NOT marked sent, and handed to the retry chain (D-14).
			//
			// This branch used to test is_wp_error() alone, so a 500 or a 429
			// from Aopy marked the refund delivered and it was never sent again
			// -- the retracted conversion stayed standing at Google Ads and GA4
			// forever, which is the whole failure this class exists to prevent.
			// There is no natural second chance either: woocommerce_order_refunded
			// fires once per refund. Retrying cannot double-retract, because the
			// server dedups on refundId.
			Aopy_Retry::schedule_refund_retry( $order->get_id(), (int) $refund_id, (int) $attempt, $result );
			return;
		}

		$order->update_meta_data( $sent_key, 'yes' );
		$order->delete_meta_data( self::REFUND_REJECTED_META_PREFIX . (int) $refund_id );
		if ( ! self::has_rejected_refund( $order ) ) {
			$order->delete_meta_data( self::REFUND_REJECTED_MARKER );
		}
		$order->save();
	}

	/**
	 * Records one rejected refund (Aopy's final answer, or the ladder running
	 * out) and marks the order so the Resend button finds it.
	 *
	 * @param WC_Order $order
	 * @param int      $refund_id
	 * @param string   $detail
	 */
	public static function mark_rejected( $order, $refund_id, $detail ) {
		$order->update_meta_data( self::REFUND_REJECTED_META_PREFIX . (int) $refund_id, (string) $detail );
		$order->update_meta_data( self::REFUND_REJECTED_MARKER, 'yes' );
		$order->save();
	}

	/**
	 * Orders holding a rejected refund, newest first. Bounded like the
	 * rejected-orders list. A refund rejected before 1.11.0 carries no marker
	 * and is reached only when its order is itself rejected.
	 *
	 * @param int $limit
	 * @return WC_Order[]
	 */
	public static function rejected_refund_orders( $limit = 200 ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$orders = wc_get_orders(
			array(
				'limit'      => (int) $limit,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_key'   => self::REFUND_REJECTED_MARKER, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => 'yes', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return is_array( $orders ) ? $orders : array();
	}

	/**
	 * @param WC_Order $order
	 * @return bool Whether any per-refund rejection key is left on the order.
	 */
	private static function has_rejected_refund( $order ) {
		foreach ( $order->get_meta_data() as $meta ) {
			if ( 0 === strpos( (string) $meta->key, self::REFUND_REJECTED_META_PREFIX ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Re-queues every permanently rejected refund on the given order.
	 *
	 * @param WC_Order $order
	 * @return int Refunds re-queued.
	 */
	public static function resend_rejected_for_order( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return 0;
		}
		$count = 0;
		foreach ( $order->get_meta_data() as $meta ) {
			$key = (string) $meta->key;
			if ( 0 !== strpos( $key, self::REFUND_REJECTED_META_PREFIX ) ) {
				continue;
			}
			$refund_id = (int) substr( $key, strlen( self::REFUND_REJECTED_META_PREFIX ) );
			if ( $refund_id <= 0 ) {
				continue;
			}
			$order->delete_meta_data( $key );
			$order->save();
			Aopy_Retry::schedule_refund_retry( $order->get_id(), $refund_id, 0 );
			$count++;
		}
		if ( 'yes' === $order->get_meta( self::REFUND_REJECTED_MARKER, true ) ) {
			$order->delete_meta_data( self::REFUND_REJECTED_MARKER );
			$order->save();
		}
		return $count;
	}
}
