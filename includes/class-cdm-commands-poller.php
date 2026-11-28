<?php
/**
 * class-cdm-commands-poller.php
 *
 * The asking side of the coupon commands: when the store polls Aopy, how the
 * next poll is paced, and what a failed poll does to that pace. Split out of
 * class-cdm-commands.php (the facade, Aopy_Commands) with no behaviour change.
 *
 * The poll is an Action Scheduler action, the only thing that runs it, so it
 * never runs in a shopper's request. Each answer sets the pace (`next_poll_s`):
 * every 15 minutes while idle, every 30 seconds while a command waits. An old
 * Aopy that does not serve these routes (a 4xx) backs the poll off from 1 hour
 * to 1 day, and the settings screen's last-send diagnostics are never touched.
 *
 * @internal Reached through Aopy_Commands only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Commands_Poller {

	/**
	 * Polls only for a store Aopy reports linked, and not for one Aopy says it
	 * reads through WooCommerce's own API (it never sends that store commands).
	 *
	 * @return bool
	 */
	private static function should_poll() {
		return Aopy_Api_Client::is_configured()
			&& Aopy_Heartbeat::is_linked()
			&& 'rest' !== Aopy_Heartbeat::data_path();
	}

	/**
	 * Starts the poll chain when none is queued. Cheap no-op otherwise.
	 *
	 * @param int $delay Seconds until the first poll.
	 */
	public static function ensure_scheduled( $delay ) {
		if ( ! Aopy_Commands::is_supported() || ! self::should_poll() ) {
			return;
		}
		self::schedule_poll( (int) $delay );
	}

	/**
	 * @param int $delay
	 */
	private static function schedule_poll( $delay ) {
		if ( self::has_pending_poll() ) {
			return; // One chain, never two.
		}
		as_schedule_single_action( time() + max( 1, $delay ), Aopy_Commands::POLL_HOOK, array(), Aopy_Commands::GROUP );
	}

	/**
	 * PENDING polls only. as_has_scheduled_action() also counts an in-progress
	 * action, and a poll schedules its successor from inside its own action, so
	 * asking it would always answer "queued" and end the chain after one run.
	 *
	 * @return bool
	 */
	private static function has_pending_poll() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return as_has_scheduled_action( Aopy_Commands::POLL_HOOK, array(), Aopy_Commands::GROUP );
		}
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => Aopy_Commands::POLL_HOOK,
				'args'     => array(),
				'group'    => Aopy_Commands::GROUP,
				'status'   => 'pending',
				'per_page' => 1,
			),
			'ids'
		);
		return ! empty( $ids );
	}

	/**
	 * The Action Scheduler action: one poll, at most one command, then the next
	 * poll is queued at the pace the answer set. An unlinked store stops here
	 * and its chain ends (the heartbeat restarts it once Aopy links the store).
	 */
	public static function poll() {
		if ( ! Aopy_Commands::is_supported() || ! self::should_poll() ) {
			return;
		}
		self::$refresh_wanted = false;
		$delay                = self::handle_poll_response( Aopy_Api_Client::poll_commands() );
		self::schedule_poll( $delay );
		// After the next poll is queued: the heartbeat's own ensure_scheduled() would
		// otherwise queue it first, at its own pace.
		if ( self::$refresh_wanted ) {
			self::$refresh_wanted = false;
			self::refresh_heartbeat();
		}
	}

	/**
	 * Set by a good answer that says `refresh: true` (a switch changed in Aopy).
	 *
	 * @var bool
	 */
	private static $refresh_wanted = false;

	/** Seconds between two heartbeats a poll answer asked for. */
	const REFRESH_MIN_GAP = 300;

	/** Option holding the unix time of the last one. */
	const OPTION_REFRESH_AT = 'aopy_poll_refresh_at';

	/**
	 * Sends the heartbeat a poll answer asked for, at most once per 5 minutes.
	 * The heartbeat answer is how the store learns Aopy's storefront switches.
	 * Never throws: a lost refresh is only today's wait for the daily heartbeat.
	 */
	private static function refresh_heartbeat() {
		try {
			$last = (int) get_option( self::OPTION_REFRESH_AT, 0 );
			if ( $last > 0 && time() - $last < self::REFRESH_MIN_GAP ) {
				return;
			}
			// Stamped before the call, so a failing heartbeat is not retried every poll.
			update_option( self::OPTION_REFRESH_AT, time(), false );
			Aopy_Heartbeat::send();
		} catch ( Throwable $e ) {
			return;
		}
	}

	/**
	 * @param array|WP_Error $result
	 * @return int Seconds until the next poll.
	 */
	private static function handle_poll_response( $result ) {
		$code = is_wp_error( $result ) ? 0 : (int) wp_remote_retrieve_response_code( $result );

		if ( 429 === $code ) {
			return max( 60, self::retry_after( $result ) );
		}
		if ( Aopy_Send_Result::server_unavailable( $result ) ) {
			// Transport error, 5xx or an unrecoverable clock skew: Aopy or the
			// network is down. Back off from the idle pace, never faster than it.
			$failures = self::note_failure( 'down' );
			return (int) min( Aopy_Commands::IDLE_SECONDS * pow( 2, $failures - 1 ), Aopy_Commands::DOWN_MAX_SECONDS );
		}
		if ( $code >= 400 || $code < 200 ) {
			// 404/405/400/401/403: this Aopy does not serve commands (yet), or the
			// key was revoked. Nothing here can fix it; ask rarely.
			$failures = self::note_failure( 'not_live' );
			return (int) min( Aopy_Commands::NOT_LIVE_SECONDS * pow( 2, $failures - 1 ), Aopy_Commands::NOT_LIVE_MAX_SECONDS );
		}

		if ( false !== get_option( Aopy_Commands::OPTION_BACKOFF, false ) ) {
			delete_option( Aopy_Commands::OPTION_BACKOFF );
		}

		$parsed = json_decode( (string) wp_remote_retrieve_body( $result ), true );
		if ( ! is_array( $parsed ) ) {
			return self::jitter( Aopy_Commands::IDLE_SECONDS, Aopy_Commands::POLL_JITTER );
		}
		if ( isset( $parsed['command'] ) && is_array( $parsed['command'] ) ) {
			Aopy_Commands_Runner::execute( $parsed['command'], self::server_now( $parsed ) );
		}
		// Additive field (Aopy 2026-11-25): only the boolean true asks for a heartbeat.
		self::$refresh_wanted = isset( $parsed['refresh'] ) && true === $parsed['refresh'];
		$next                 = ( isset( $parsed['next_poll_s'] ) && is_int( $parsed['next_poll_s'] ) ) ? $parsed['next_poll_s'] : Aopy_Commands::IDLE_SECONDS;
		$next = max( Aopy_Commands::MIN_POLL_SECONDS, min( Aopy_Commands::MAX_POLL_SECONDS, $next ) );
		// Idle polls are spread a little so stores updated together do not all
		// ask in the same second; a waiting command keeps its exact pace.
		return $next >= Aopy_Commands::IDLE_SECONDS ? self::jitter( $next, Aopy_Commands::POLL_JITTER ) : $next;
	}

	/**
	 * @param string $mode
	 * @return int Consecutive failures, this one included.
	 */
	private static function note_failure( $mode ) {
		$state    = get_option( Aopy_Commands::OPTION_BACKOFF, array() );
		$previous = ( is_array( $state ) && isset( $state['failures'], $state['mode'] ) && $mode === $state['mode'] ) ? (int) $state['failures'] : 0;
		$failures = min( 10, $previous + 1 );
		update_option(
			Aopy_Commands::OPTION_BACKOFF,
			array(
				'failures' => $failures,
				'mode'     => $mode,
			),
			false
		);
		return $failures;
	}

	/**
	 * @param array|WP_Error $result
	 * @return int Seconds from a Retry-After header, 0 when absent or unusable.
	 */
	private static function retry_after( $result ) {
		$value = function_exists( 'wp_remote_retrieve_header' ) ? wp_remote_retrieve_header( $result, 'retry-after' ) : '';
		return ( is_string( $value ) && ctype_digit( $value ) ) ? min( (int) $value, Aopy_Commands::MAX_POLL_SECONDS ) : 0;
	}

	/**
	 * Aopy's clock: the poll answer's own `server_time` when it is plausible,
	 * else this store's clock plus the offset the API client learned.
	 *
	 * @param array $parsed
	 * @return int
	 */
	private static function server_now( $parsed ) {
		if ( isset( $parsed['server_time'] ) && is_int( $parsed['server_time'] ) && abs( $parsed['server_time'] - time() ) <= DAY_IN_SECONDS ) {
			return $parsed['server_time'];
		}
		return Aopy_Api_Client::server_now();
	}

	/**
	 * Spreads a pace a little (also used for the verdict retries).
	 *
	 * @param int   $seconds
	 * @param float $spread Fraction, e.g. 0.2 for +-20 %.
	 * @return int
	 */
	public static function jitter( $seconds, $spread ) {
		// random_int, not mt_rand (Plugin Check error); wp_rand absint()s a negative bound, so shift it.
		try {
			$r = random_int( -1000, 1000 );
		} catch ( Exception $e ) {
			$r = wp_rand( 0, 2000 ) - 1000;
		}
		$factor = 1 + ( $r / 1000 ) * $spread;
		return max( 1, (int) round( $seconds * $factor ) );
	}
}
