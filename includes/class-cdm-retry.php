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
 * Only retryable failures get here: transport errors, 429 and 5xx. A 4xx is a
 * deterministic rejection (bad key, malformed body) that would fail the same
 * way forever -- see Aopy_Order_Tracker::send_failed().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Retry {

	const RETRY_HOOK        = 'aopy_retry_order_send';
	const REFUND_RETRY_HOOK = 'aopy_retry_refund_send';
	const GROUP             = 'aopy';

	/**
	 * Backoff schedule in seconds, one entry per remaining attempt. Spans just
	 * over a day in total, which comfortably outlasts a routine deploy,
	 * incident or DNS propagation window, while giving up before a conversion
	 * becomes too stale for the ad platforms' own attribution windows to
	 * accept it usefully.
	 */
	const BACKOFF_SECONDS = array( 300, 900, 3600, 21600, 86400 );

	public static function init() {
		add_action( self::RETRY_HOOK, array( __CLASS__, 'run_retry' ), 10, 2 );
		add_action( self::REFUND_RETRY_HOOK, array( __CLASS__, 'run_refund_retry' ), 10, 3 );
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
	 * @param int $order_id
	 * @param int $attempt Attempt that just failed (0 = the original send).
	 */
	public static function schedule_order_retry( $order_id, $attempt ) {
		self::enqueue(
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
			array( (int) $order_id, (int) $attempt + 1 ),
			(int) $attempt,
			'/api/track/order-confirm',
			sprintf( 'order %d', (int) $order_id )
		);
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
	 * @param int $order_id
	 * @param int $refund_id
	 * @param int $attempt Attempt that just failed (0 = the original send).
	 */
	public static function schedule_refund_retry( $order_id, $refund_id, $attempt ) {
		self::enqueue(
			self::REFUND_RETRY_HOOK,
			// POSITIONAL, matching run_refund_retry()'s own parameter order --
			// see the comment in schedule_order_retry() above (I12, 2026-09-07).
			array( (int) $order_id, (int) $refund_id, (int) $attempt + 1 ),
			(int) $attempt,
			'/api/track/order-refund',
			sprintf( 'order %d refund %d', (int) $order_id, (int) $refund_id )
		);
	}

	/**
	 * The one scheduling path both chains use: exhaustion check, Action
	 * Scheduler availability check, duplicate-chain guard, backoff lookup.
	 *
	 * @param string $hook    Action Scheduler hook name.
	 * @param array  $args    Hook arguments, including the NEXT attempt number.
	 * @param int    $attempt Attempt that just failed.
	 * @param string $path    Endpoint, for the failure log.
	 * @param string $label   Human-readable subject, for the failure log.
	 */
	private static function enqueue( $hook, $args, $attempt, $path, $label ) {
		$next = $attempt + 1;

		if ( $next > count( self::BACKOFF_SECONDS ) ) {
			// Exhausted. Logged rather than silently dropped so the merchant
			// has something to find in debug.log, and so support can tell the
			// difference between "never tried" and "tried and gave up".
			Aopy_Api_Client::log_failure(
				$path,
				sprintf( '%s: giving up after %d attempts', $label, $attempt )
			);
			return;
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
			return;
		}

		// Never stack duplicates: three post-payment hooks can each fail for
		// the same order in quick succession, and without this check that
		// would queue three identical retry chains.
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( $hook, $args, self::GROUP ) ) {
			return;
		}

		$delay = self::BACKOFF_SECONDS[ $next - 1 ];

		as_schedule_single_action( time() + $delay, $hook, $args, self::GROUP );
	}

	/**
	 * Action Scheduler callback. Re-runs the send; Aopy_Order_Tracker queues the
	 * following attempt if this one fails too, so the chain advances one step
	 * per failure and stops on the first success.
	 *
	 * @param int $order_id
	 * @param int $attempt
	 */
	public static function run_retry( $order_id = 0, $attempt = 0 ) {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order ) {
			// Order deleted between scheduling and running -- nothing to send,
			// and not an error worth logging.
			return;
		}
		Aopy_Order_Tracker::send_conversion( $order, (int) $attempt );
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
