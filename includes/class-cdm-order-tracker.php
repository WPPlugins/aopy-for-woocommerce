<?php
/**
 * class-cdm-order-tracker.php
 *
 * Turns a WooCommerce checkout into exactly two Aopy signals, at the two
 * moments that actually mean something:
 *
 *   1. CHECKOUT STARTED -- an order row exists, the customer's email is known,
 *      payment has NOT happened. Identity + an abandoned-checkout signal.
 *   2. PAYMENT CONFIRMED -- money has actually moved. The conversion, sent
 *      exactly once, fanned out to Meta / TikTok / Google Ads / GA4.
 *
 * ============================================================================
 * THE BUG THIS FILE WAS REWRITTEN TO FIX (2026-08-12)
 * ============================================================================
 * Both hooks this class used to fire its CONVERSION from --
 * woocommerce_checkout_order_processed and its Store API twin
 * woocommerce_store_api_checkout_order_processed -- run AFTER the order row is
 * created but BEFORE the payment gateway is called. That is not a subtlety of
 * our reading; it is a known defect in WooCommerce core with its own open
 * issue (woocommerce/woocommerce#28113, "fires before order is actually
 * processed"), reproducible by checking out with a card that declines: the
 * hook fires anyway.
 *
 * So every shopper who reached the payment step and then bounced -- closed the
 * tab at the card form, failed 3-D Secure, had the card declined, abandoned a
 * redirect gateway -- was reported to Meta, TikTok, Google Ads and GA4 as a
 * PURCHASE. Consequences, in descending order of damage:
 *   - the ad platforms' bidding models were trained on conversions that never
 *     happened, so budget chased traffic that does not buy;
 *   - reported ROAS was inflated by exactly the checkout-abandonment rate,
 *     which for a typical store is a large fraction of all checkouts;
 *   - post_purchase automations emailed people who had not purchased, and
 *     attributed revenue that did not exist.
 * Nothing about this is visible from inside WooCommerce: the orders are real
 * rows, merely unpaid ones.
 *
 * The conversion now fires on payment. The pre-payment hook is kept -- it is
 * genuinely useful, just not as a conversion -- and repurposed for what it
 * honestly marks: checkout started.
 *
 * ============================================================================
 * WHY THREE HOOKS FOR ONE CONVERSION
 * ============================================================================
 * woocommerce_payment_complete alone is not enough. It fires when a GATEWAY
 * confirms payment, so it covers cards/PayPal/Stripe but never fires for the
 * payment methods that dominate Romanian e-commerce: cash on delivery, and
 * bank transfer confirmed by hand. Those orders reach `processing` (or
 * `completed`) without any gateway involved.
 *
 * Registering all three and letting the once-only guard collapse them is the
 * correct shape: every real "the merchant has the money" transition is
 * covered, and the guard means an order moving processing -> completed sends
 * one conversion, not two. `on-hold` and `pending` are deliberately NOT
 * registered -- an awaiting-bank-transfer order is not a conversion yet.
 *
 * WHY CRUD API ONLY, NEVER RAW wpdb: HPOS (High-Performance Order Storage)
 * has been the default since WooCommerce 8.2. A direct wpdb query against
 * wp_postmeta for order data silently returns NOTHING on an HPOS store.
 * Every field this class reads comes from WC_Order's own accessor methods.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Order_Tracker {

	/** Order meta marking "conversion already sent to Aopy".
	 *
	 *  Unlike the previous version of this class, this flag now does real
	 *  work: three separate hooks can fire for one order (payment_complete,
	 *  then status_processing, then status_completed), and this is what makes
	 *  them collapse into a single send. It remains a courtesy guard rather
	 *  than the correctness mechanism -- Aopy's deriveEventUid() collapses
	 *  order_complete onto one row per order_id server-side regardless -- but
	 *  it is what keeps a normal order lifecycle from making three
	 *  round-trips instead of one. */
	const TRACKED_META_KEY = '_aopy_tracking_sent';

	/** Aopy PERMANENTLY rejected the conversion (4xx, not 429). Distinct from
	 *  TRACKED_META_KEY on purpose (1.3.1, audit F23): a rejected order is
	 *  neither sent nor retrying -- it waits for the merchant to fix the cause
	 *  (usually the REST key) and press "Resend rejected orders". */
	const REJECTED_META_KEY       = '_aopy_tracking_rejected';
	const REJECTED_ERROR_META_KEY = '_aopy_tracking_rejected_error';
	/** 1.11.0: Unix time of the rejection, so G7 does not have to guess it from the order's dates. */
	const REJECTED_AT_META_KEY = '_aopy_tracking_rejected_at';

	/** Marks that the checkout-started signal has been handled, so the classic
	 *  and Store API hooks cannot both run for one order.
	 *
	 *  CLAIMED BEFORE THE WORK, NOT AFTER IT (fixed 1.3.0, D-18). Until now
	 *  this was written on the very last line, so the four early returns above
	 *  it -- no email, no session id, and both consent branches -- left the flag
	 *  unset and the second hook re-ran the entire body for the same order. It
	 *  happened to be harmless because both hooks returned at the same place,
	 *  which is a property of today's code, not of the guard: the comment
	 *  claimed an exclusion the code did not implement. */
	const CHECKOUT_META_KEY = '_aopy_checkout_started_sent';

	public static function init() {
		// ---- Checkout started (PRE-payment, customer's browser present) ----
		// Classic checkout (shortcode-based /checkout/ page).
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'handle_classic_checkout_started' ), 20, 1 );
		// Checkout Block (Store API) -- separate hook, per WooCommerce's own
		// FAQ: "woocommerce_checkout_order_processed will not fire on Store
		// API requests from the blocks." The block has been the default for
		// NEW stores since WooCommerce 8.3, so omitting it silently drops a
		// growing share of real checkouts.
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'handle_block_checkout_started' ), 20, 1 );

		// ---- Conversion (POST-payment) ----
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'handle_payment_complete' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'handle_status_transition' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'handle_status_transition' ), 20, 1 );
	}

	// =====================================================================
	// Checkout started
	// =====================================================================

	/** @param int $order_id */
	public static function handle_classic_checkout_started( $order_id ) {
		self::handle_checkout_started( wc_get_order( $order_id ) );
	}

	/** @param WC_Order $order */
	public static function handle_block_checkout_started( $order ) {
		self::handle_checkout_started( $order );
	}

	/**
	 * Runs inside the customer's own checkout request -- the last point at
	 * which their consent state, their ad click ids and their WooCommerce
	 * session id are all readable. Freezes all three onto the order (see
	 * class-cdm-attribution.php's header for why that is mandatory rather
	 * than merely convenient), then links the anonymous session to the real
	 * email and records the checkout-started event.
	 *
	 * @param WC_Order|false|null $order
	 */
	private static function handle_checkout_started( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( ! get_option( 'aopy_tracking_enabled', true ) || ! Aopy_Api_Client::is_configured() ) {
			return;
		}
		if ( 'yes' === $order->get_meta( self::CHECKOUT_META_KEY, true ) ) {
			return;
		}

		// Claim the order before anything below can return -- see the constant.
		$order->update_meta_data( self::CHECKOUT_META_KEY, 'yes' );

		// Freeze consent + attribution onto the order, unconditionally. An
		// "unknown" is as important to record as a "yes": it is what stops the
		// payment-time send from having to guess, and it is the per-order audit
		// trail of what the customer had agreed to when they bought.
		// snapshot_to_order() also delivers a withdrawal that happened during
		// this visit -- checkout is the last request in which it is visible.
		$consent = Aopy_Attribution::snapshot_to_order( $order );

		// The marketing checkbox, frozen in the same request for the same
		// reason: the payment-time hook usually runs without the shopper.
		Aopy_Optin::snapshot_to_order( $order );

		// One save for all three writes.
		$order->save();

		$email = $order->get_billing_email();
		if ( ! is_email( $email ) ) {
			return;
		}

		$aid = Aopy_Attribution::session_aid();
		if ( ! $aid ) {
			// Without a session id there is no anonymous profile to attach
			// this identity to, and checkout_start would land contactless --
			// which is exactly the state that made cart events unenrollable.
			// Nothing useful to send; the payment-time conversion path does
			// not depend on this and still runs.
			return;
		}

		// R1-868: identify and startedCheckout go only where Aopy would keep
		// them (Aopy_Send_Gate). The consent snapshot above and the paid order
		// (track_order) are never gated.
		if ( ! Aopy_Send_Gate::may_send( $consent ) ) {
			return;
		}

		// THIS is what makes abandoned-cart/checkout automations work at all.
		// Aopy's abandoned-cart detector requires contact_id IS NOT NULL; the
		// cart tracker deliberately sends anonymously (no email exists yet
		// mid-session), so without this call every cart event from this
		// plugin stayed permanently contactless and enrolled nobody, ever.
		// Identifying here back-fills the whole session's anonymous events
		// onto the real contact.
		//
		// Both sends are QUEUED (R3-9, 1.6.1): this is the shopper's checkout
		// request. Bodies are built now, consent included. Queued IN ORDER --
		// anything this request buffered, identify, then startedCheckout --
		// and flushed at once rather than at shutdown: a cash-on-delivery or
		// on-site card payment queues the ORDER later in this same request,
		// and a checkout arriving after its own purchase reads as abandoned.
		// Both name this order in their evidence (1.15.2, R1-875 N1).
		$order_id = (string) $order->get_id();
		Aopy_Send_Queue::flush();
		Aopy_Send_Queue::identify(
			$aid,
			$email,
			array_filter(
				array(
					'firstName' => $order->get_billing_first_name(),
					'lastName'  => $order->get_billing_last_name(),
					'phone'     => $order->get_billing_phone(),
				),
				static function ( $v ) {
					return is_string( $v ) && '' !== $v;
				}
			),
			$consent,
			$order_id
		);

		Aopy_Send_Queue::track(
			$aid,
			array(
				array(
					'event'      => 'startedCheckout',
					// One checkout per order, so its event id is derived from
					// the order: a re-run of this hook cannot mint a second one.
					'eid'        => 'wc_co_' . substr( md5( home_url() . '|' . $order->get_id() ), 0, 24 ),
					'properties' => array(
						'orderId'  => (string) $order->get_id(),
						'value'    => (float) $order->get_total(),
						'currency' => $order->get_currency(),
						'items'    => Aopy_Order_Body::build_line_items( $order ),
					),
				),
			),
			$consent,
			$order_id
		);
		Aopy_Send_Queue::flush();
	}

	// =====================================================================
	// Conversion
	// =====================================================================

	/** @param int $order_id */
	public static function handle_payment_complete( $order_id ) {
		self::queue_conversion( wc_get_order( $order_id ) );
	}

	/** @param int $order_id */
	public static function handle_status_transition( $order_id ) {
		self::queue_conversion( wc_get_order( $order_id ) );
	}

	/**
	 * The payment hooks QUEUE the conversion rather than send it (R3-9,
	 * 1.6.1). woocommerce_payment_complete runs inside the shopper's checkout
	 * request for on-site card gateways, and the `processing` transition runs
	 * there for cash on delivery -- an inline send held the thank-you page for
	 * up to 8 s. Nothing here is read from the shopper: send_conversion() reads
	 * only what snapshot_to_order() froze onto the order, so it gives the same
	 * body from Action Scheduler.
	 *
	 * @param WC_Order|false|null $order
	 */
	private static function queue_conversion( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( ! get_option( 'aopy_tracking_enabled', true ) || ! Aopy_Api_Client::is_configured() ) {
			return;
		}
		if ( 'yes' === $order->get_meta( self::TRACKED_META_KEY, true ) ) {
			return;
		}
		Aopy_Retry::enqueue_order_send( $order );
	}

	/**
	 * Sends the order to Aopy's money-adjacent endpoint, which is what
	 * actually reaches Meta / TikTok / Google Ads / GA4. Runs from Action
	 * Scheduler (queue_conversion() and the retry chain), or inline only when
	 * Action Scheduler is missing -- see Aopy_Retry::enqueue_order_send().
	 *
	 * CONSENT IS READ FROM THE ORDER, NEVER RE-EVALUATED. By the time this
	 * runs the requester is usually a payment gateway's IPN callback or a
	 * logged-in admin, so wp_has_consent() would be answering about the wrong
	 * person -- or, in the IPN case, about nobody at all, silently dropping
	 * every card conversion. See class-cdm-attribution.php's header.
	 *
	 * CONSENT IS STATED, NOT USED AS A GATE (changed 1.3.0). Until now a
	 * non-granted order returned here and the sale was never reported. That was
	 * the wrong instrument twice over: it asked a cookie-consent question about
	 * a transaction the merchant performs under contract -- the same basis on
	 * which they already store the order, charge the card and ship it -- and on
	 * a store with no consent-management plugin installed it silently discarded
	 * EVERY order the plugin ever saw, which is the shape of D-02. The order is
	 * now always reported, carrying the frozen state, and Aopy's own consent
	 * ledger and per-organization consent mode decide what may be done with it
	 * -- notably whether the buyer's hashed email may be shipped to Meta.
	 *
	 * @param WC_Order|false|null $order
	 * @param int                 $attempt Retry attempt number (0 = first try).
	 * @param bool                $force   G6: send an order already marked tracked, because Aopy answered its refund with order_not_found.
	 */
	public static function send_conversion( $order, $attempt = 0, $force = false ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( ! get_option( 'aopy_tracking_enabled', true ) || ! Aopy_Api_Client::is_configured() ) {
			return;
		}

		// Once-only guard -- three hooks converge here for one order.
		$tracked = 'yes' === $order->get_meta( self::TRACKED_META_KEY, true );
		if ( $tracked && ! $force ) {
			return;
		}

		$email = $order->get_billing_email();
		if ( ! is_email( $email ) ) {
			// Aopy's /api/track/order-confirm requires customerEmail, and an
			// order with no resolvable contact is not actionable on any
			// segment or automation condition.
			return;
		}

		$result = Aopy_Api_Client::track_order( Aopy_Order_Body::build_order_confirm_body( $order ) );

		if ( Aopy_Api_Client::send_rejected( $result ) ) {
			// PERMANENT REJECTION (1.3.1, audit F23): only a 4xx Aopy marked
			// `final` (1.11.0). Not retried, and NOT marked tracked either: a
			// wrong-key rejection must not look like a delivered sale. Recorded
			// as its own state; the settings screen offers a resend after repair.
			// A G6 re-send of a delivered order is never flagged: the sale did
			// arrive once, and its refund keeps its own chain.
			if ( ! $tracked ) {
				self::mark_rejected( $order, Aopy_Send_Result::rejection_detail( $result ) );
			}
			return;
		}

		if ( Aopy_Api_Client::send_failed( $result ) ) {
			// Do NOT mark the order tracked. An earlier version set the flag
			// even on failure, reasoning that Aopy-side order_id dedup would
			// absorb a later retry -- but that only holds if the event ever
			// ARRIVED. On a failed send there is nothing to dedup against, so
			// the flag simply blocked every future attempt and the
			// conversion was lost permanently.
			//
			// Leaving it unset is necessary but not sufficient: the
			// post-payment hooks fire once per order, so without an explicit
			// retry a transient network blip still loses the sale. Hand it to
			// the retry queue, which is safe precisely BECAUSE the server
			// dedups on order_id -- a retry can never double-count.
			Aopy_Retry::schedule_order_retry( $order->get_id(), $attempt, $result, $force );
			return;
		}

		$order->update_meta_data( self::TRACKED_META_KEY, 'yes' );
		// A successful resend clears an earlier rejection.
		$order->delete_meta_data( self::REJECTED_META_KEY );
		$order->delete_meta_data( self::REJECTED_ERROR_META_KEY );
		$order->delete_meta_data( self::REJECTED_AT_META_KEY );
		$order->save();

		// R1-612: a cancel between the queued confirm and this send fired its
		// status hook while the order was not yet tracked, so the status
		// tracker skipped it and Aopy just stored a paid order that is not.
		// Read again: a cancel can also land while the confirm request is in flight.
		$fresh  = wc_get_order( $order->get_id() );
		$status = (string) ( $fresh instanceof WC_Order ? $fresh : $order )->get_status();
		if ( '' !== $status && ! in_array( $status, Aopy_Status_Tracker::CONFIRM_STATUSES, true ) ) {
			Aopy_Status_Tracker::queue( $order, $status, Aopy_Status_Tracker::now_ms() );
		}

		// The marketing opt-in, if the shopper ticked it. Sent only after the
		// order is PAID and only after the conversion landed: a checkbox on an
		// abandoned or declined checkout is not a subscriber, and a marketing
		// grant filed for an order Aopy never received has nothing to attach to.
		Aopy_Optin::deliver_for_order( $order );

		// Piggy-back the installation heartbeat on a send that already proved
		// the transport works, so a healthy store reports itself without a
		// dedicated request and a broken one is not asked to make two failing
		// calls instead of one. Throttled inside; see Aopy_Heartbeat.
		Aopy_Heartbeat::maybe_send_after_order();
	}

	/**
	 * Flags an order rejected: by Aopy (`HTTP <code>: <body>`), or by the retry
	 * ladder running out (`retry_exhausted ...`). Both reach the Resend panel.
	 *
	 * @param WC_Order $order
	 * @param string   $detail
	 */
	public static function mark_rejected( $order, $detail ) {
		$order->update_meta_data( self::REJECTED_META_KEY, 'yes' );
		$order->update_meta_data( self::REJECTED_ERROR_META_KEY, (string) $detail );
		$order->update_meta_data( self::REJECTED_AT_META_KEY, time() );
		$order->save();
	}

	/**
	 * When the order was rejected: the 1.11.0 stamp, else (an order an older
	 * version rejected) its last change, which the rejection's own save set or a
	 * later edit moved forward, else its creation.
	 *
	 * @param WC_Order $order
	 * @return int|null Unix time.
	 */
	public static function rejected_at( $order ) {
		$at = $order->get_meta( self::REJECTED_AT_META_KEY, true );
		if ( is_numeric( $at ) && (int) $at > 0 ) {
			return (int) $at;
		}
		foreach ( array( $order->get_date_modified(), $order->get_date_created() ) as $date ) {
			if ( $date ) {
				return (int) $date->getTimestamp();
			}
		}
		return null;
	}

	/**
	 * Orders Aopy permanently rejected, newest first. Bounded: this feeds a
	 * status row and a resend button, not a report.
	 *
	 * @param int $limit
	 * @return WC_Order[]
	 */
	public static function rejected_orders( $limit = 200 ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$orders = wc_get_orders(
			array(
				'limit'      => (int) $limit,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_key'   => self::REJECTED_META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => 'yes', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return is_array( $orders ) ? $orders : array();
	}

	/**
	 * Clears the rejection on every rejected order and hands each one to the
	 * retry chain (attempt 0). The chain re-runs send_conversion(), which
	 * either lands the conversion (and clears the rejection for good) or
	 * records a fresh rejection with the new reason. Safe to press twice:
	 * the server dedups on order id, and the once-only tracked guard holds.
	 *
	 * @param int $limit
	 * @return int Orders re-queued.
	 */
	public static function resend_rejected( $limit = 200 ) {
		$count = 0;
		foreach ( self::rejected_orders( $limit ) as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$order->delete_meta_data( self::REJECTED_META_KEY );
			$order->save();
			Aopy_Retry::schedule_order_retry( $order->get_id(), 0 );
			$count++;
		}
		return $count;
	}
}
