<?php
/**
 * class-cdm-reviews-push.php (1.10.2)
 *
 * Sends the store's product reviews to Aopy for a store whose firewall blocks
 * Aopy's calls into WooCommerce (row R3-4, DESIGN-R3-4). Wire: POST
 * /api/track/plugin-reviews, signed (Aopy_Api_Client::deliver), contract v1
 * (src/features/audience/reviews/lib/sources/woo-plugin-reviews-contract.ts).
 *
 * WHEN: Action Scheduler exists (else no `review_push_v1` capability goes in
 * the heartbeat); Aopy reads this store through the plugin (data_path =
 * plugin); Aopy's last heartbeat answer had `review_push` >= 1.
 * - Full pass of the approved reviews: when the push turns on (every off to
 *   on), once per plugin version, and when the live queue overflows.
 *   No pass on a clock: an idle store runs nothing.
 * - Changes: every review hook records the id (Aopy_Reviews_Queue) and wakes one
 *   action 60 s out. While the push is off they are still kept on a plugin-path
 *   store, and sent when it is back on.
 *
 * One action hook, one runner (lock), 20 s per action; the next resumes at the
 * cursor. At most one pending action, at the earliest time work is due.
 * Tracking off (Settings > Aopy) stops every send and the count; changes are
 * still recorded (nothing leaves) and go when it is back on.
 *
 * LAYOUT: this file (gating, server answer, schedule); -pass.php (one slice, full
 * pass, answers); -changes.php (hide and live streams); -payload.php (reads,
 * contract item); -dirty.php (hooks); -queue.php (rows, full-pass flag, lock).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Reviews_Push {

	const CAPABILITY       = 'review_push_v1';
	const CONTRACT_VERSION = 1;
	const GROUP            = 'aopy';
	const HOOK             = 'aopy_reviews_push';
	const PATH             = '/api/track/plugin-reviews';

	const ITEMS_MAX           = 100;
	const SEQ_MAX             = 1000000;
	const BUDGET_SECONDS      = 20;
	const LOCK_TTL_SECONDS    = 120;
	const DEBOUNCE_SECONDS    = 60;
	const RETRY_SECONDS       = array( 60, 300, 900, 3600 );
	const RETRY_JITTER        = 0.2;
	const MAX_ATTEMPTS        = 5;
	const RETRY_AFTER_DEFAULT = 60;
	const RETRY_AFTER_MAX     = 86400;
	/** A batch Aopy's contract refuses: only a later plugin or server changes the answer. */
	const REFUSED_WAIT_SECONDS = 86400;

	/** Contract version Aopy accepts, from the heartbeat answer; absent = off. */
	const OPTION_PUSH = 'aopy_rev_push';
	/** The full pass in flight: { run_id, seq, after_id, sent, attempts, limit, wait_until }. */
	const OPTION_RUN = 'aopy_rev_run';
	/** The changes stream: { run_id, seq, attempts, limit, wait_until }; gone while the set is empty. */
	const OPTION_CHANGES = 'aopy_rev_chg';
	/** '1' while a full pass must start. */
	const OPTION_FULL_DUE = 'aopy_rev_full_due';
	/** { at, reviews, run_id } of the last complete pass; reviews 0 = a store with none, done. */
	const OPTION_LAST_FULL = 'aopy_rev_last_full';
	/** The plugin version whose full pass was asked for. */
	const OPTION_VERSION = 'aopy_rev_version';
	/** Unix time of the pending action this class queued. */
	const OPTION_NEXT_AT = 'aopy_rev_next_at';
	/** Held only while a slice runs. */
	const OPTION_LOCK = 'aopy_rev_lock';

	/** Test seam: a callable returning seconds as a float. Null = microtime(true). */
	public static $clock = null;

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'admin_init', array( __CLASS__, 'ensure_scheduled' ) );
		Aopy_Reviews_Dirty::init();
	}

	/** @return bool Whether this install can push its reviews at all. */
	public static function is_supported() {
		return function_exists( 'as_schedule_single_action' )
			&& function_exists( 'as_enqueue_async_action' )
			&& function_exists( 'as_has_scheduled_action' );
	}

	/** @return array Capabilities reported in the heartbeat's `store` block. */
	public static function capabilities() {
		return self::is_supported() ? array( self::CAPABILITY ) : array();
	}

	/** @return int The contract version both sides speak; 0 = do not send. */
	public static function version() {
		return min( self::CONTRACT_VERSION, max( 0, (int) get_option( self::OPTION_PUSH, 0 ) ) );
	}

	/** @return bool Whether review changes are recorded: a plugin-path store that can push. */
	public static function collecting() {
		return 'plugin' === Aopy_Heartbeat::data_path()
			&& Aopy_Api_Client::is_configured()
			&& self::is_supported();
	}

	/** @return bool Whether the merchant lets this plugin send (as every other sender here). */
	private static function tracking_on() {
		return (bool) get_option( 'aopy_tracking_enabled', true );
	}

	/** @return bool Whether batches may be sent now. */
	public static function enabled() {
		return self::version() >= 1 && self::tracking_on() && self::collecting();
	}

	/** @return int|null The heartbeat's `review_count` on a plugin-path store; null otherwise or when unreadable. */
	public static function review_count() {
		if ( 'plugin' !== Aopy_Heartbeat::data_path() || ! self::tracking_on() ) {
			return null;
		}
		try {
			return Aopy_Reviews_Payload::count_approved();
		} catch ( Throwable $e ) {
			return null;
		}
	}

	/**
	 * Reads `review_push` from a heartbeat answer (Aopy_Heartbeat::apply_response,
	 * after data_path is stored). Absent, or not an integer 0..9, means off.
	 * Off keeps the changed-review set; every off to on asks for a full pass.
	 *
	 * @param array $parsed
	 */
	public static function apply_server_answer( $parsed ) {
		$push = ( isset( $parsed['review_push'] ) && is_int( $parsed['review_push'] ) && $parsed['review_push'] >= 0 && $parsed['review_push'] <= 9 )
			? $parsed['review_push']
			: 0;
		$old  = (int) get_option( self::OPTION_PUSH, 0 );
		if ( $push !== $old ) {
			if ( $push > 0 ) {
				update_option( self::OPTION_PUSH, $push, false );
			} else {
				delete_option( self::OPTION_PUSH );
			}
		}
		if ( $push < 1 ) {
			if ( $old >= 1 ) {
				self::stop_chain();
				delete_option( self::OPTION_RUN );
			}
			return;
		}
		if ( ! self::is_supported() ) {
			Aopy_Api_Client::log_failure( self::PATH, 'review push asked for, but Action Scheduler is missing' );
			return;
		}
		if ( $old < 1 ) {
			Aopy_Reviews_Queue::set_full_due();
		}
		if ( AOPY_WOOCOMMERCE_VERSION !== (string) get_option( self::OPTION_VERSION, '' ) ) {
			update_option( self::OPTION_VERSION, AOPY_WOOCOMMERCE_VERSION, false );
			Aopy_Reviews_Queue::set_full_due();
		}
		self::ensure_scheduled();
	}

	/** A review changed ($hide: it is a hide): run within a minute, unless its stream waits for Aopy. */
	public static function wake( $hide = false ) {
		if ( ! self::enabled() ) {
			return;
		}
		self::schedule_at( max( time() + self::DEBOUNCE_SECONDS, self::wait_until( self::OPTION_CHANGES, $hide ? 'wait_until' : 'live_wait_until' ) ) );
	}

	/** Keeps one pending action while there is work; a no-op when one is queued. */
	public static function ensure_scheduled() {
		if ( ! self::enabled() || self::has_pending() ) {
			return;
		}
		$due = array();
		if ( is_array( get_option( self::OPTION_RUN, false ) ) ) {
			$due[] = max( time(), self::wait_until( self::OPTION_RUN ) );
		} elseif ( Aopy_Reviews_Queue::full_due() ) {
			$due[] = time();
		}
		if ( Aopy_Reviews_Queue::pending() ) {
			$due[] = max( time(), min( self::wait_until( self::OPTION_CHANGES ), self::wait_until( self::OPTION_CHANGES, 'live_wait_until' ) ) );
		}
		if ( array() !== $due ) {
			self::schedule_at( min( $due ) );
		}
	}

	/** The Action Scheduler action: one slice (changes first, then the full pass). */
	public static function run() {
		if ( ! self::has_pending() ) {
			delete_option( self::OPTION_NEXT_AT ); // The action that was pending is this one.
		}
		if ( ! self::enabled() ) {
			return;
		}
		$next = null;
		$held = false;
		try {
			$held = Aopy_Reviews_Queue::acquire_lock();
			if ( ! $held ) {
				return; // Another runner holds the lock and chains its own successor.
			}
			$next = Aopy_Reviews_Pass::slice( self::clock() + self::BUDGET_SECONDS );
		} catch ( Throwable $e ) {
			Aopy_Api_Client::log_failure( self::PATH, 'review push slice failed: ' . $e->getMessage() );
			$next = time() + self::RETRY_SECONDS[0];
		} finally {
			if ( $held ) {
				Aopy_Reviews_Queue::release_lock();
			}
		}
		if ( null !== $next && self::enabled() ) {
			self::schedule_at( $next );
		}
	}

	/**
	 * Queues the action for $timestamp, keeping one chain: a pending action that
	 * is due as early stays; a later one is replaced.
	 *
	 * @param int $timestamp Unix time; now or earlier runs as soon as possible.
	 */
	public static function schedule_at( $timestamp ) {
		$timestamp = max( time(), (int) $timestamp );
		if ( self::has_pending() ) {
			$at = (int) get_option( self::OPTION_NEXT_AT, 0 );
			if ( $at <= $timestamp + 5 || ! function_exists( 'as_unschedule_all_actions' ) ) {
				return;
			}
			as_unschedule_all_actions( self::HOOK );
		}
		if ( $timestamp <= time() ) {
			as_enqueue_async_action( self::HOOK, array(), self::GROUP );
		} else {
			as_schedule_single_action( $timestamp, self::HOOK, array(), self::GROUP );
		}
		update_option( self::OPTION_NEXT_AT, $timestamp, false );
	}

	/** Cancels the queued action (hook only: every copy, whatever its args). */
	public static function stop_chain() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
		}
		delete_option( self::OPTION_NEXT_AT );
	}

	/**
	 * Deactivation, or a new key (maybe a new workspace): drop the queued action and
	 * the push state; the next push starts with a full pass, so live rows go too.
	 * Hides stay, the one thing a full pass cannot redo: on the same workspace they
	 * still unpublish. On a new one they are harmless: an id and a status, about a
	 * review it does not hold, cost it one read and no write.
	 */
	public static function unschedule_all() {
		self::stop_chain();
		foreach ( array( self::OPTION_PUSH, self::OPTION_RUN, self::OPTION_CHANGES, self::OPTION_VERSION, self::OPTION_LOCK ) as $option ) {
			delete_option( $option );
		}
		Aopy_Reviews_Queue::clear_full_due();
		Aopy_Reviews_Queue::clear_live();
	}

	/** @return int A stream's wait in a state option, 0 when none. */
	public static function wait_until( $option, $field = 'wait_until' ) {
		$state = get_option( $option, false );
		return ( is_array( $state ) && isset( $state[ $field ] ) ) ? (int) $state[ $field ] : 0;
	}

	/** @return float Seconds, for the slice budget. */
	public static function clock() {
		return null !== self::$clock ? (float) call_user_func( self::$clock ) : microtime( true );
	}

	/** PENDING actions only: a slice queues its successor from inside itself. */
	private static function has_pending() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, array(), self::GROUP );
		}
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'args'     => array(),
				'group'    => self::GROUP,
				'status'   => 'pending',
				'per_page' => 1,
			),
			'ids'
		);
		return ! empty( $ids );
	}
}
