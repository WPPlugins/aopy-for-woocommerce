<?php
/**
 * class-cdm-catalogue.php (1.10.0)
 *
 * Sends the product catalogue to Aopy for a store whose firewall blocks Aopy's
 * calls into WooCommerce (Cloudflare Bot Fight Mode is the common one).
 *
 * WHEN (enabled()): Action Scheduler and WooCommerce's REST product classes
 * exist, else no `catalogue_push_v1` capability goes in the heartbeat, so Aopy
 * sees why nothing arrives; Aopy reads this store through the plugin
 * (data_path = plugin); Aopy's last heartbeat answer had `catalogue_push` >= 1.
 * Then a full pass runs at once (the backfill), after every plugin update, and
 * a day after the last pass ended. 1.10.0 sends full passes only.
 *
 * Never in a shopper's request; 20 s per action, then the pass resumes from a
 * saved cursor; one runner at a time; a failed batch is retried with the same
 * `seq`. Wire: POST /api/track/plugin-catalogue, signed (Aopy_Api_Client::deliver),
 * body in Aopy_Catalogue_Pass::body().
 *
 * LAYOUT: this file (hooks, options, gating, schedule); class-cdm-catalogue-pass.php
 * (one slice: keyset, budget, answers); class-cdm-catalogue-payload.php (REST v3
 * product JSON and batching).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Catalogue {

	const CAPABILITY       = 'catalogue_push_v1';
	const CONTRACT_VERSION = 1;
	const GROUP            = 'aopy';
	const FULL_HOOK        = 'aopy_catalogue_pass';
	const PATH             = '/api/track/plugin-catalogue';

	const ITEMS_MAX             = 50;
	const BATCH_MAX_BYTES       = 500000;
	const PRODUCT_MAX_BYTES     = 780000;
	const KEPT_MAX              = 1000;
	const BUDGET_SECONDS        = 20;
	const LOCK_TTL_SECONDS      = 120;
	const FULL_INTERVAL_SECONDS = 86400;
	const RETRY_SECONDS         = array( 60, 300, 900, 3600 );
	const RETRY_JITTER          = 0.2;
	const MAX_ATTEMPTS          = 5;
	const RETRY_AFTER_DEFAULT   = 60;

	/** Contract version Aopy accepts, from the heartbeat answer; absent = off. */
	const OPTION_PUSH = 'aopy_cat_push';
	/** The pass in flight: { run_id, started_at, after_id, seq, attempts, items, kept_ids[], limit }. */
	const OPTION_RUN = 'aopy_cat_run';
	/** Held only while a slice runs. */
	const OPTION_LOCK = 'aopy_cat_lock';
	/** ISO time of the last complete pass (diagnostics). */
	const OPTION_LAST_FULL = 'aopy_cat_last_full';
	/** Unix time before which no new pass starts (the next daily pass, or after a dropped one). */
	const OPTION_NEXT_AT = 'aopy_cat_next_at';

	/** Test seam: a callable returning seconds as a float. Null = microtime(true). */
	public static $clock = null;

	public static function init() {
		add_action( self::FULL_HOOK, array( __CLASS__, 'run' ) );
		// Self-healing: an admin visit restarts a chain a lost action broke.
		add_action( 'admin_init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/** @return bool Whether this install can push its catalogue at all. */
	public static function is_supported() {
		return function_exists( 'as_schedule_single_action' )
			&& function_exists( 'as_has_scheduled_action' )
			&& function_exists( 'as_enqueue_async_action' )
			&& function_exists( 'wc_get_product' )
			&& class_exists( 'WP_REST_Request' )
			&& class_exists( 'WC_REST_Products_Controller' )
			&& class_exists( 'WC_REST_Product_Variations_Controller' );
	}

	/** @return array Capabilities reported in the heartbeat's `store` block. */
	public static function capabilities() {
		return self::is_supported() ? array( self::CAPABILITY ) : array();
	}

	/** @return int The contract version both sides speak, min(own, Aopy's); 0 = do not send. */
	public static function version() {
		return min( self::CONTRACT_VERSION, max( 0, (int) get_option( self::OPTION_PUSH, 0 ) ) );
	}

	/** @return bool Whether a pass may run now. Cheapest first: push off never autoloads the REST classes. */
	public static function enabled() {
		return self::version() >= 1
			&& 'plugin' === Aopy_Heartbeat::data_path()
			&& Aopy_Api_Client::is_configured()
			&& self::is_supported();
	}

	/**
	 * Reads `catalogue_push` from a heartbeat answer (called by
	 * Aopy_Heartbeat::apply_response, after data_path is stored). Absent, or not
	 * an integer 0..9, means off.
	 *
	 * @param array $parsed
	 */
	public static function apply_server_answer( $parsed ) {
		$push = ( isset( $parsed['catalogue_push'] ) && is_int( $parsed['catalogue_push'] ) && $parsed['catalogue_push'] >= 0 && $parsed['catalogue_push'] <= 9 )
			? $parsed['catalogue_push']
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
				self::stop();
			}
			return;
		}
		if ( ! self::is_supported() ) {
			// Visible: no capability in the heartbeat, and one log line per heartbeat.
			Aopy_Api_Client::log_failure( self::PATH, 'catalogue push asked for, but Action Scheduler or the WooCommerce REST product classes are missing' );
			return;
		}
		if ( $old < 1 ) {
			// The backfill: Aopy just turned the push on (first heartbeat after
			// the update, after activation, or after the flag was set).
			delete_option( self::OPTION_NEXT_AT );
		}
		self::ensure_scheduled();
	}

	/** After a plugin update: the next ensure_scheduled() starts a pass now. */
	public static function on_version_change() {
		delete_option( self::OPTION_NEXT_AT );
	}

	/**
	 * Keeps exactly one pending pass action while enabled: now for a pass in
	 * flight or a due one, else at the due time. Cheap no-op otherwise.
	 */
	public static function ensure_scheduled() {
		if ( ! self::enabled() || self::has_pending() ) {
			return;
		}
		$run     = get_option( self::OPTION_RUN, false );
		$next_at = (int) get_option( self::OPTION_NEXT_AT, 0 );
		self::schedule_at( is_array( $run ) ? time() : max( time(), $next_at ) );
	}

	/** The Action Scheduler action: one slice of the pass in flight, or a new pass when one is due. */
	public static function run() {
		if ( ! self::enabled() ) {
			return;
		}
		if ( ! self::acquire_lock() ) {
			return; // Another runner holds the pass; it chains its own successor.
		}
		try {
			$run = get_option( self::OPTION_RUN, false );
			if ( ! is_array( $run ) ) {
				$next_at = (int) get_option( self::OPTION_NEXT_AT, 0 );
				if ( $next_at > time() ) {
					self::schedule_at( $next_at ); // A stray action never starts an extra pass.
					return;
				}
				$run = Aopy_Catalogue_Pass::new_run();
			}
			Aopy_Catalogue_Pass::step( $run );
		} finally {
			delete_option( self::OPTION_LOCK );
		}
	}

	/**
	 * Deactivation, or a new key (maybe a new workspace): drop the queued pass
	 * and the push state, so the next push starts with a full backfill.
	 */
	public static function unschedule_all() {
		self::stop();
		delete_option( self::OPTION_PUSH );
		delete_option( self::OPTION_LOCK );
		delete_option( self::OPTION_NEXT_AT );
	}

	/** Aopy turned the push off: drop the pass in flight and its queued action. */
	public static function stop() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			// Hook only: cancels every queued copy whatever its args.
			as_unschedule_all_actions( self::FULL_HOOK );
		}
		delete_option( self::OPTION_RUN );
	}

	/** @param int $timestamp Unix time; now or earlier runs as soon as possible. */
	public static function schedule_at( $timestamp ) {
		if ( self::has_pending() ) {
			return; // One chain, never two.
		}
		if ( $timestamp <= time() ) {
			as_enqueue_async_action( self::FULL_HOOK, array(), self::GROUP );
			return;
		}
		as_schedule_single_action( (int) $timestamp, self::FULL_HOOK, array(), self::GROUP );
	}

	/**
	 * PENDING actions only: as_has_scheduled_action() also counts the running
	 * action, and a slice schedules its successor from inside itself.
	 *
	 * @return bool
	 */
	private static function has_pending() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return as_has_scheduled_action( self::FULL_HOOK, array(), self::GROUP );
		}
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => self::FULL_HOOK,
				'args'     => array(),
				'group'    => self::GROUP,
				'status'   => 'pending',
				'per_page' => 1,
			),
			'ids'
		);
		return ! empty( $ids );
	}

	/** @return bool Whether this runner now holds the pass lock. */
	private static function acquire_lock() {
		if ( add_option( self::OPTION_LOCK, time(), '', 'no' ) ) {
			return true;
		}
		$held_since = (int) get_option( self::OPTION_LOCK, 0 );
		if ( time() - $held_since > self::LOCK_TTL_SECONDS ) {
			update_option( self::OPTION_LOCK, time(), false ); // A runner that died holding it.
			return true;
		}
		return false;
	}

	/** @return float Seconds, for the slice budget. */
	public static function clock() {
		return null !== self::$clock ? (float) call_user_func( self::$clock ) : microtime( true );
	}
}
