<?php
/**
 * class-cdm-retry.php
 *
 * Retries a failed conversion send with exponential backoff, using Action
 * Scheduler.
 *
 * ============================================================================
 * WHY A RETRY QUEUE IS NOT OPTIONAL HERE
 * ============================================================================
 * The conversion send fires from post-payment hooks, and each of those fires
 * exactly ONCE per order. There is no natural second chance: if the outbound
 * HTTP call fails -- Aopy briefly unreachable, a DNS blip, the merchant's host
 * rate-limiting outbound requests, a 502 from a CDN -- that order's conversion
 * is gone permanently, and nothing anywhere reports that it happened. The
 * order still completes, the merchant still ships it, and the ad platform
 * simply never learns the sale occurred.
 *
 * That failure is silent, and silent revenue loss is the worst kind: it looks
 * exactly like "our ads underperformed".
 *
 * ============================================================================
 * WHY ACTION SCHEDULER, AND WHY RETRIES ARE SAFE
 * ============================================================================
 * Action Scheduler ships INSIDE WooCommerce (it is what WooCommerce itself
 * uses for scheduled sales, subscription renewals and webhook delivery), so
 * depending on it adds no new dependency for any store that can run this
 * plugin at all. It survives PHP process death, which a naive in-request
 * sleep-and-retry does not.
 *
 * Retrying cannot double-count. Aopy derives an event id from the order id
 * (deriveEventUid), backed by a UNIQUE constraint, and the per-platform
 * conversion ledger has its own UNIQUE key -- so N deliveries of the same
 * order collapse to exactly one conversion per platform. That server-side
 * guarantee is what makes an aggressive retry policy correct rather than
 * dangerous: the risk of retrying is zero, the cost of not retrying is a lost
 * sale.
 *
 * Only retryable failures get here: anything that is not a 2xx and not a 4xx
 * Aopy marked `final` -- see Aopy_Api_Client::send_failed(). When the ladder runs
 * out, the order, refund or opt-in is flagged rejected with `retry_exhausted`, so
 * it reaches the Resend panel instead of ending in a log line (R1-531).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Retry {

	const RETRY_HOOK        = 'aopy_retry_order_send';
	const REFUND_RETRY_HOOK = 'aopy_retry_refund_send';
	/** 1.11.0: the checkout opt-in's own chain, args ( order_id, attempt ). */
	const OPTIN_RETRY_HOOK = 'aopy_retry_optin_send';
	/** 1.11.0 (G7): one pass after a plugin update, args (). */
	const REQUEUE_HOOK = 'aopy_requeue_outage_rejects';
	const GROUP        = 'aopy';

	/** Prefix of the stored reason when the ladder ran out; G7 never re-queues these. */
	const EXHAUSTED = 'retry_exhausted';

	/** Order meta: G7 already re-queued this order once, so no later update does it again. */
	const REQUEUED_META_KEY = '_aopy_outage_requeued';

	/**
	 * G7 windows. The plugin never causes a 402 (it is our host refusing every
	 * route), so a 402 rejection gets the longer one; a 408 or 5xx could have
	 * been a real, short incident, so only the last 72 h.
	 */
	const REQUEUE_402_SECONDS   = 604800; // 7 days.
	const REQUEUE_OTHER_SECONDS = 259200; // 72 hours.

	/**
	 * Backoff schedule in seconds, one entry per remaining attempt. Spans just
	 * over a day in total, which comfortably outlasts a routine deploy,
	 * incident or DNS propagation window, while giving up before a conversion
	 * becomes too stale for the ad platforms' own attribution windows to
	 * accept it usefully.
	 */
	const BACKOFF_SECONDS = array( 300, 900, 3600, 21600, 86400 );

	public static function init() {
		add_action( self::RETRY_HOOK, array( __CLASS__, 'run_retry' ), 10, 3 );
		add_action( self::REFUND_RETRY_HOOK, array( __CLASS__, 'run_refund_retry' ), 10, 3 );
		add_action( self::OPTIN_RETRY_HOOK, array( __CLASS__, 'run_optin_retry' ), 10, 2 );
		add_action( self::REQUEUE_HOOK, array( __CLASS__, 'requeue_outage_rejects' ), 10, 0 );
	}

	/**
	 * Queues the FIRST attempt of an order's conversion (R3-9, 1.6.1) on the
	 * same hook the retry chain uses, as attempt 0, so a failure advances the
	 * existing ladder. The three payment hooks for one order collapse onto one
	 * pending action.
	 *
	 * Without Action Scheduler the send runs inline, as it did before 1.6.1:
	 * with no scheduler there is no retry either, and a paid order that is
	 * never reported is a lost conversion, which is worse than a slow payment
	 * callback.
	 *
	 * @param WC_Order $order
	 */
	public static function enqueue_order_send( $order ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			Aopy_Order_Tracker::send_conversion( $order );
			return;
		}
		$args = array( (int) $order->get_id(), 0 );
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::RETRY_HOOK, $args, self::GROUP ) ) {
			return;
		}
		as_enqueue_async_action( self::RETRY_HOOK, $args, self::GROUP );
	}

	/**
	 * Queues the next attempt for an order whose send just failed.
	 *
	 * @param int                 $order_id
	 * @param int                 $attempt Attempt that just failed (0 = the original send).
	 * @param array|WP_Error|null $result  That attempt's answer: its Retry-After floors the wait, and it is the reason stored if the ladder ran out.
	 * @param bool                $force   Send even though the order is already tracked (G6).
	 */
	public static function schedule_order_retry( $order_id, $attempt, $result = null, $force = false ) {
		$args = array( (int) $order_id, (int) $attempt + 1 );
		if ( $force ) {
			$args[] = 1;
		}
		$status = self::enqueue(
			self::RETRY_HOOK,
			// POSITIONAL, NOT ASSOCIATIVE (I12, 2026-09-07). Action Scheduler
			// dispatches these through call_user_func_array() against
			// run_retry( $order_id, $attempt ), and array_slice() preserves
			// string keys -- on PHP 8 a string-keyed array is interpreted as
			// NAMED ARGUMENTS matching the callback's parameter names. This
			// worked today only because 'order_id' and 'attempt' happened to
			// match exactly; renaming either parameter would throw an "Unknown
			// named parameter" Error inside a scheduled action, where nothing
			// static would catch it. A plain sequential array is positional on
			// every supported PHP version, matching run_retry()'s own order.
			$args,
			(int) $attempt,
			'/api/track/order-confirm',
			sprintf( 'order %d', (int) $order_id ),
			$result
		);
		if ( 'exhausted' !== $status ) {
			return;
		}
		$order = wc_get_order( (int) $order_id );
		// A forced re-send of an order Aopy already has (G6) is never flagged:
		// the order itself was delivered, only the refund chain needed it.
		if ( ! $order instanceof WC_Order || 'yes' === $order->get_meta( Aopy_Order_Tracker::TRACKED_META_KEY, true ) ) {
			return;
		}
		Aopy_Order_Tracker::mark_rejected( $order, self::exhausted_detail( $attempt, $result ) );
	}

	/**
	 * G6: Aopy answered a refund with 404 order_not_found, so the order it
	 * reverses is sent again first, now, even though it is marked tracked (the
	 * server dedups on the order id). The refund keeps its own chain.
	 *
	 * @param WC_Order $order
	 */
	public static function resend_order_for_refund( $order ) {
		if ( ! $order instanceof WC_Order || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		$args = array( (int) $order->get_id(), 0, 1 );
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::RETRY_HOOK, $args, self::GROUP ) ) {
			return;
		}
		as_enqueue_async_action( self::RETRY_HOOK, $args, self::GROUP );
	}

	/**
	 * Queues the next attempt for a checkout opt-in whose identify call failed
	 * (1.11.0). Until then a failed opt-in was left "for a later hook on the same
	 * order", and no such hook ever ran: every later hook returns once the order
	 * is tracked, and the opt-in is only sent after it is.
	 *
	 * @param int                 $order_id
	 * @param int                 $attempt Attempt that just failed.
	 * @param array|WP_Error|null $result
	 */
	public static function schedule_optin_retry( $order_id, $attempt, $result = null ) {
		$status = self::enqueue(
			self::OPTIN_RETRY_HOOK,
			array( (int) $order_id, (int) $attempt + 1 ),
			(int) $attempt,
			'/api/track/identify',
			sprintf( 'opt-in of order %d', (int) $order_id ),
			$result
		);
		$order = 'exhausted' === $status ? wc_get_order( (int) $order_id ) : null;
		if ( $order instanceof WC_Order ) {
			$order->update_meta_data( Aopy_Optin::ORDER_META_REJECTED, self::exhausted_detail( $attempt, $result ) );
			$order->save();
		}
	}

	/**
	 * Queues the next attempt for a REFUND whose send just failed.
	 *
	 * woocommerce_order_refunded fires exactly once per refund, so without this
	 * a transient 5xx left a conversion standing at Google Ads and GA4 that the
	 * merchant had already paid back (D-14). Safe for the same reason the order
	 * chain is safe: Aopy dedups the retraction on refundId, so N deliveries
	 * collapse to one reversal.
	 *
	 * @param int                 $order_id
	 * @param int                 $refund_id
	 * @param int                 $attempt Attempt that just failed (0 = the original send).
	 * @param array|WP_Error|null $result  That attempt's answer.
	 */
	public static function schedule_refund_retry( $order_id, $refund_id, $attempt, $result = null ) {
		$status = self::enqueue(
			self::REFUND_RETRY_HOOK,
			// POSITIONAL, matching run_refund_retry()'s own parameter order --
			// see the comment in schedule_order_retry() above (I12, 2026-09-07).
			array( (int) $order_id, (int) $refund_id, (int) $attempt + 1 ),
			(int) $attempt,
			'/api/track/order-refund',
			sprintf( 'order %d refund %d', (int) $order_id, (int) $refund_id ),
			$result
		);
		$order = 'exhausted' === $status ? wc_get_order( (int) $order_id ) : null;
		if ( $order instanceof WC_Order ) {
			Aopy_Refund_Tracker::mark_rejected( $order, (int) $refund_id, self::exhausted_detail( $attempt, $result ) );
		}
	}

	/**
	 * Queues the next attempt for a status post (1.12.0, R1-612), on the
	 * tracker's own hook, carrying the transition time frozen at the hook so
	 * every attempt sends the same one.
	 *
	 * @param int                 $order_id
	 * @param string              $status
	 * @param int                 $ms      Transition time, in ms.
	 * @param int                 $attempt Attempt that just failed (0 = the original send).
	 * @param array|WP_Error|null $result
	 */
	public static function schedule_status_retry( $order_id, $status, $ms, $attempt, $result = null ) {
		$state = self::enqueue(
			Aopy_Status_Tracker::SEND_HOOK,
			array( (int) $order_id, (string) $status, (int) $ms, (int) $attempt + 1 ),
			(int) $attempt,
			Aopy_Status_Tracker::PATH,
			sprintf( 'order %d status %s', (int) $order_id, (string) $status ),
			$result
		);
		$order = 'exhausted' === $state ? wc_get_order( (int) $order_id ) : null;
		if ( $order instanceof WC_Order ) {
			Aopy_Status_Tracker::mark_rejected( $order, (string) $status, (int) $ms, self::exhausted_detail( $attempt, $result ) );
		}
	}

	/**
	 * The stored reason when the ladder ran out. Keeps the last answer's own
	 * `HTTP <code>:` text, which the settings screen shows as the reason.
	 *
	 * @param int                 $attempt The last attempt (0-based).
	 * @param array|WP_Error|null $result  Its answer.
	 * @return string
	 */
	private static function exhausted_detail( $attempt, $result ) {
		$last = null === $result ? 'none recorded' : Aopy_Send_Result::rejection_detail( $result );
		return substr( sprintf( '%s after %d attempts; last answer: %s', self::EXHAUSTED, (int) $attempt + 1, $last ), 0, 500 );
	}

	/**
	 * The one scheduling path every chain uses: exhaustion check, Action
	 * Scheduler availability check, duplicate-chain guard, backoff lookup.
	 *
	 * @param string              $hook    Action Scheduler hook name.
	 * @param array               $args    Hook arguments, including the NEXT attempt number.
	 * @param int                 $attempt Attempt that just failed.
	 * @param string              $path    Endpoint, for the failure log.
	 * @param string              $label   Human-readable subject, for the failure log.
	 * @param array|WP_Error|null $result  The failed answer; its Retry-After is a floor for the wait.
	 * @return string 'scheduled', 'exhausted' (the caller flags the item), 'unavailable' or 'duplicate'.
	 */
	private static function enqueue( $hook, $args, $attempt, $path, $label, $result = null ) {
		$next = $attempt + 1;

		if ( $next > count( self::BACKOFF_SECONDS ) ) {
			// Exhausted. Logged, and the caller flags the item rejected so the
			// merchant sees it on the settings screen and can resend it.
			Aopy_Api_Client::log_failure(
				$path,
				sprintf( '%s: giving up after %d attempts', $label, $next )
			);
			return 'exhausted';
		}

		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			// Action Scheduler missing (a WooCommerce install broken enough
			// that its own scheduled tasks are dead too). Nothing to fall back
			// on that would not risk blocking a checkout request, so this is
			// recorded and left.
			Aopy_Api_Client::log_failure(
				$path,
				sprintf( '%s: send failed and Action Scheduler is unavailable, cannot retry', $label )
			);
			return 'unavailable';
		}

		// Never stack duplicates: three post-payment hooks can each fail for
		// the same order in quick succession, and without this check that
		// would queue three identical retry chains.
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( $hook, $args, self::GROUP ) ) {
			return 'duplicate';
		}

		$delay = self::BACKOFF_SECONDS[ $next - 1 ];
		$asked = null === $result ? null : Aopy_Send_Result::retry_after( $result );
		if ( null !== $asked ) {
			$delay = max( $delay, $asked );
		}

		as_schedule_single_action( time() + $delay, $hook, $args, self::GROUP );
		return 'scheduled';
	}

	/**
	 * Action Scheduler callback. Re-runs the send; Aopy_Order_Tracker queues the
	 * following attempt if this one fails too, so the chain advances one step
	 * per failure and stops on the first success.
	 *
	 * @param int $order_id
	 * @param int $attempt
	 * @param int $force   1 on a G6 re-send of an order already marked tracked.
	 */
	public static function run_retry( $order_id = 0, $attempt = 0, $force = 0 ) {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order ) {
			// Order deleted between scheduling and running -- nothing to send,
			// and not an error worth logging.
			return;
		}
		Aopy_Order_Tracker::send_conversion( $order, (int) $attempt, (bool) $force );
	}

	/**
	 * Action Scheduler callback for the opt-in chain.
	 *
	 * @param int $order_id
	 * @param int $attempt
	 */
	public static function run_optin_retry( $order_id = 0, $attempt = 0 ) {
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof WC_Order ) {
			Aopy_Optin::deliver_for_order( $order, (int) $attempt );
		}
	}

	/**
	 * "Resend rejected orders": every rejected order, and every rejected refund
	 * -- including refunds on an order that was itself delivered, which the
	 * order list alone never reached -- and every opt-in Aopy did not record
	 * goes back on its retry chain.
	 *
	 * @param int $limit Orders read per list.
	 * @return array { orders: int, refunds: int, optins: int, statuses: int } re-queued.
	 */
	public static function resend_all_rejected( $limit = 200 ) {
		$walk = array();
		foreach ( array_merge( Aopy_Order_Tracker::rejected_orders( $limit ), Aopy_Refund_Tracker::rejected_refund_orders( $limit ) ) as $order ) {
			if ( $order instanceof WC_Order ) {
				$walk[ (int) $order->get_id() ] = $order;
			}
		}
		$refunds = 0;
		foreach ( $walk as $order ) {
			$refunds += Aopy_Refund_Tracker::resend_rejected_for_order( $order );
		}
		$statuses = 0;
		foreach ( Aopy_Status_Tracker::rejected_status_orders( $limit ) as $order ) {
			$statuses += Aopy_Status_Tracker::resend_rejected_for_order( $order );
		}
		return array(
			'orders'   => Aopy_Order_Tracker::resend_rejected( $limit ),
			'refunds'  => $refunds,
			'optins'   => Aopy_Optin::resend_rejected( $limit ),
			'statuses' => $statuses,
		);
	}

	/**
	 * G7, called by Aopy_Heartbeat on the first request of a new plugin version.
	 * Only queues one background pass: that request may be a shopper's, and the
	 * pass reads up to 200 orders. Without Action Scheduler nothing can resend
	 * an order, so nothing is queued.
	 */
	public static function on_version_change() {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		// R1-612: statuses that changed before 1.12.0 are reported once.
		Aopy_Status_Tracker::schedule_heal();
		if ( as_has_scheduled_action( self::REQUEUE_HOOK, array(), self::GROUP ) ) {
			return;
		}
		as_enqueue_async_action( self::REQUEUE_HOOK, array(), self::GROUP );
	}

	/**
	 * G7: orders an older version flagged rejected while Aopy was unreachable --
	 * on 2026-11-03 every route answered a 402 page for 5 h 24 min -- are sent
	 * again once, with no merchant step. The stable order id keeps Aopy's side
	 * free of duplicates. Each order is marked, so a later update never sends it
	 * again; one that fails again lands back on the Resend panel as usual.
	 */
	public static function requeue_outage_rejects() {
		$now   = time();
		$count = 0;
		foreach ( Aopy_Order_Tracker::rejected_orders( 200 ) as $order ) {
			if ( ! $order instanceof WC_Order || ! self::is_outage_reject( $order, $now ) ) {
				continue;
			}
			$order->delete_meta_data( Aopy_Order_Tracker::REJECTED_META_KEY );
			$order->update_meta_data( self::REQUEUED_META_KEY, 'yes' );
			$order->save();
			self::enqueue_order_send( $order );
			$count++;
		}
		if ( $count > 0 ) {
			Aopy_Api_Client::log_failure( '/api/track/order-confirm', sprintf( 'sent again %d orders rejected while Aopy was unreachable', $count ) );
		}
	}

	/**
	 * @param WC_Order $order A rejected order.
	 * @param int      $now
	 * @return bool Rejected with HTTP 402 in the last 7 days, or 408/5xx in the last 72 h, and never re-queued before.
	 */
	private static function is_outage_reject( $order, $now ) {
		if ( 'yes' === $order->get_meta( self::REQUEUED_META_KEY, true ) ) {
			return false;
		}
		if ( 1 !== preg_match( '/^HTTP (\d{3}):/', (string) $order->get_meta( Aopy_Order_Tracker::REJECTED_ERROR_META_KEY, true ), $m ) ) {
			return false;
		}
		$code = (int) $m[1];
		if ( 402 === $code ) {
			$window = self::REQUEUE_402_SECONDS;
		} elseif ( 408 === $code || ( $code >= 500 && $code < 600 ) ) {
			$window = self::REQUEUE_OTHER_SECONDS;
		} else {
			return false;
		}
		$at = Aopy_Order_Tracker::rejected_at( $order );
		return null !== $at && $now - $at <= $window;
	}

	/**
	 * Action Scheduler callback for the refund chain. Aopy_Refund_Tracker queues
	 * the following attempt if this one fails too, so the chain advances one
	 * step per failure and stops on the first success. Its own per-refund
	 * `_cdm_refund_sent_<id>` guard stops a retry that races a later manual
	 * refund from double-sending.
	 *
	 * @param int $order_id
	 * @param int $refund_id
	 * @param int $attempt
	 */
	public static function run_refund_retry( $order_id = 0, $refund_id = 0, $attempt = 0 ) {
		if ( ! wc_get_order( (int) $refund_id ) ) {
			// Refund deleted between scheduling and running.
			return;
		}
		Aopy_Refund_Tracker::handle_refund( (int) $order_id, (int) $refund_id, (int) $attempt );
	}
}
