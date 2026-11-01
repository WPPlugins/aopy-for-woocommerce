<?php
/**
 * class-cdm-commands.php (1.9.0)
 *
 * Creates the discount codes Aopy asks for, on a store whose firewall blocks
 * Aopy's own calls into WooCommerce.
 *
 * ============================================================================
 * WHY THE STORE ASKS, INSTEAD OF AOPY CALLING IN
 * ============================================================================
 * Some hosts (Cloudflare Bot Fight Mode is the common one) refuse every request
 * from Aopy's servers to /wp-json, so Aopy cannot create the coupons a campaign
 * or an automation promised. This store can still reach Aopy, so it asks: every
 * 15 minutes while idle, every 30 seconds while Aopy says a command waits. Aopy
 * sets that pace in each answer (`next_poll_s`).
 *
 * WHAT A COMMAND CAN DO: create WooCommerce coupons with the fields below and
 * nothing else. A command is data, never code: no field is executed, included
 * or evaluated, and a field this version does not know makes the plugin refuse
 * the whole command rather than create a coupon with fewer limits than Aopy
 * meant (a coupon is money).
 *
 * ============================================================================
 * GUARANTEES
 * ============================================================================
 * - Never in a shopper's request: the poll is an Action Scheduler action, the
 *   only thing that runs it. Without Action Scheduler this class does nothing
 *   and tells Aopy so (no `coupon_commands_v1` capability in the heartbeat).
 * - Bounded: one command per poll, at most 250 codes, 20 seconds. Codes not
 *   reached are reported `skipped` and are never created later.
 * - Idempotent: a command id seen before is answered with the stored verdict,
 *   never run again; a code that already exists with this command's
 *   `aopy_owner` counts as created; one that exists otherwise is refused.
 * - Expiry: a command past its `expires_at` (Aopy's clock, from the poll
 *   answer) creates nothing, so a batch Aopy already wrote off never becomes
 *   live coupons later.
 * - Old Aopy: a 4xx on these routes means the feature is not live there yet;
 *   the poll backs off from 1 hour to 1 day and the settings screen's
 *   last-send diagnostics are never touched by it.
 *
 * Wire contract: GET /api/track/plugin-commands answers
 * { command: { id, kind: 'create_coupons', expires_at, spec, codes[] } | null,
 *   next_poll_s, server_time }; POST /api/track/plugin-commands/result takes
 * { id, accepted[], rejected[], skipped[] }. Both signed like every call
 * (Aopy_Api_Client::signature_headers).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Commands {

	const POLL_HOOK   = 'aopy_command_poll';
	const RESULT_HOOK = 'aopy_command_result';
	const GROUP       = 'aopy';
	const CAPABILITY  = 'coupon_commands_v1';

	/** { failures: int, mode: 'down'|'not_live' } while polls fail; absent when healthy. */
	const OPTION_BACKOFF = 'aopy_cmd_backoff';
	/** Recent verdicts, by command id: { at, posted, accepted[], rejected[], skipped[] }. */
	const OPTION_DONE = 'aopy_cmd_done';
	/** Held only while a command runs, so two runners never create the same code twice. */
	const OPTION_LOCK = 'aopy_cmd_lock';

	const IDLE_SECONDS         = 900;
	const FIRST_POLL_SECONDS   = 60;
	const MIN_POLL_SECONDS     = 30;
	const MAX_POLL_SECONDS     = 3600;
	const DOWN_MAX_SECONDS     = 3600;
	const NOT_LIVE_SECONDS     = 3600;
	const NOT_LIVE_MAX_SECONDS = 86400;
	const POLL_JITTER          = 0.1;
	const BUDGET_SECONDS       = 20;
	const MAX_CODES            = 250;
	const RESULT_RETRY_SECONDS = array( 60, 180, 540 );
	const RESULT_JITTER        = 0.2;
	const DONE_TTL_SECONDS     = 10800; // Commands expire after 45 min; 3 h covers every redelivery.
	const DONE_MAX             = 20;
	const LOCK_TTL_SECONDS     = 120;
	const OWNER_META           = 'aopy_owner';
	const COMMAND_META         = 'aopy_command_id';

	/** Test seam: a callable returning seconds as a float. Null = microtime(true). */
	public static $clock = null;

	public static function init() {
		add_action( self::POLL_HOOK, array( __CLASS__, 'poll' ) );
		add_action( self::RESULT_HOOK, array( __CLASS__, 'retry_result' ), 10, 2 );
		// Self-healing chain, like the heartbeat's schedule: an admin visit
		// restarts a poll chain a lost action broke.
		add_action( 'admin_init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/** @return bool Whether this install can run commands at all. */
	public static function is_supported() {
		return function_exists( 'as_schedule_single_action' )
			&& function_exists( 'as_has_scheduled_action' )
			&& class_exists( 'WC_Coupon' )
			&& function_exists( 'wc_get_coupon_id_by_code' );
	}

	/** @return array Capabilities reported in the heartbeat's `store` block. */
	public static function capabilities() {
		return self::is_supported() ? array( self::CAPABILITY ) : array();
	}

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
	public static function ensure_scheduled( $delay = self::FIRST_POLL_SECONDS ) {
		if ( ! self::is_supported() || ! self::should_poll() ) {
			return;
		}
		self::schedule_poll( (int) $delay );
	}

	/** Deactivation: drop every queued poll and result retry. */
	public static function unschedule_all() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			// Hook only: cancels every queued copy whatever its args.
			as_unschedule_all_actions( self::POLL_HOOK );
			as_unschedule_all_actions( self::RESULT_HOOK );
		}
	}

	/** Forgets the poll backoff (a new key may be a new workspace, with the feature live). */
	public static function reset_state() {
		delete_option( self::OPTION_BACKOFF );
	}

	/**
	 * @param int $delay
	 */
	private static function schedule_poll( $delay ) {
		if ( self::has_pending_poll() ) {
			return; // One chain, never two.
		}
		as_schedule_single_action( time() + max( 1, $delay ), self::POLL_HOOK, array(), self::GROUP );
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
			return as_has_scheduled_action( self::POLL_HOOK, array(), self::GROUP );
		}
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => self::POLL_HOOK,
				'args'     => array(),
				'group'    => self::GROUP,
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
		if ( ! self::is_supported() || ! self::should_poll() ) {
			return;
		}
		$delay = self::handle_poll_response( Aopy_Api_Client::poll_commands() );
		self::schedule_poll( $delay );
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
		if ( Aopy_Api_Client::send_failed( $result ) ) {
			// Transport error, 5xx or an unrecoverable clock skew: Aopy or the
			// network is down. Back off from the idle pace, never faster than it.
			$failures = self::note_failure( 'down' );
			return (int) min( self::IDLE_SECONDS * pow( 2, $failures - 1 ), self::DOWN_MAX_SECONDS );
		}
		if ( $code >= 400 || $code < 200 ) {
			// 404/405/400/401/403: this Aopy does not serve commands (yet), or the
			// key was revoked. Nothing here can fix it; ask rarely.
			$failures = self::note_failure( 'not_live' );
			return (int) min( self::NOT_LIVE_SECONDS * pow( 2, $failures - 1 ), self::NOT_LIVE_MAX_SECONDS );
		}

		if ( false !== get_option( self::OPTION_BACKOFF, false ) ) {
			delete_option( self::OPTION_BACKOFF );
		}

		$parsed = json_decode( (string) wp_remote_retrieve_body( $result ), true );
		if ( ! is_array( $parsed ) ) {
			return self::jitter( self::IDLE_SECONDS, self::POLL_JITTER );
		}
		if ( isset( $parsed['command'] ) && is_array( $parsed['command'] ) ) {
			self::execute( $parsed['command'], self::server_now( $parsed ) );
		}
		$next = ( isset( $parsed['next_poll_s'] ) && is_int( $parsed['next_poll_s'] ) ) ? $parsed['next_poll_s'] : self::IDLE_SECONDS;
		$next = max( self::MIN_POLL_SECONDS, min( self::MAX_POLL_SECONDS, $next ) );
		// Idle polls are spread a little so stores updated together do not all
		// ask in the same second; a waiting command keeps its exact pace.
		return $next >= self::IDLE_SECONDS ? self::jitter( $next, self::POLL_JITTER ) : $next;
	}

	/**
	 * @param string $mode
	 * @return int Consecutive failures, this one included.
	 */
	private static function note_failure( $mode ) {
		$state    = get_option( self::OPTION_BACKOFF, array() );
		$previous = ( is_array( $state ) && isset( $state['failures'], $state['mode'] ) && $mode === $state['mode'] ) ? (int) $state['failures'] : 0;
		$failures = min( 10, $previous + 1 );
		update_option(
			self::OPTION_BACKOFF,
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
		return ( is_string( $value ) && ctype_digit( $value ) ) ? min( (int) $value, self::MAX_POLL_SECONDS ) : 0;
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
	 * Runs one command and posts its verdict.
	 *
	 * @param array $command
	 * @param int   $server_now
	 */
	private static function execute( $command, $server_now ) {
		$id = ( isset( $command['id'] ) && is_string( $command['id'] ) ) ? $command['id'] : '';
		if ( ! preg_match( '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $id ) ) {
			return; // No id Aopy would accept a verdict for.
		}
		if ( ! isset( $command['kind'] ) || 'create_coupons' !== $command['kind'] ) {
			return; // A kind this version cannot run: Aopy ages it out.
		}

		$done = self::done_ledger();
		if ( isset( $done[ $id ] ) ) {
			// Redelivered: Aopy did not get the verdict. Send the same one again.
			self::post_result( $id, 0 );
			return;
		}

		$expires = ( isset( $command['expires_at'] ) && is_string( $command['expires_at'] ) ) ? strtotime( $command['expires_at'] ) : false;
		if ( ! $expires || $expires <= $server_now ) {
			return; // Refused: Aopy has written this batch off, or is about to.
		}

		$codes = array();
		foreach ( ( isset( $command['codes'] ) && is_array( $command['codes'] ) ) ? $command['codes'] : array() as $code ) {
			if ( is_string( $code ) && '' !== $code && strlen( $code ) <= 64 ) {
				$codes[] = $code;
			}
		}
		if ( array() === $codes ) {
			return;
		}

		if ( ! self::acquire_lock() ) {
			return; // Another runner holds this store's commands; Aopy redelivers.
		}
		try {
			$done = self::done_ledger();
			if ( isset( $done[ $id ] ) ) {
				self::post_result( $id, 0 );
				return;
			}
			$verdict = self::create_coupons( $id, isset( $command['spec'] ) ? $command['spec'] : null, $codes );
			self::remember( $id, $verdict );
		} finally {
			delete_option( self::OPTION_LOCK );
		}
		self::post_result( $id, 0 );
	}

	/**
	 * @param string $id
	 * @param mixed  $spec
	 * @param array  $codes
	 * @return array { accepted[], rejected[], skipped[] }, codes as Aopy sent them.
	 */
	private static function create_coupons( $id, $spec, $codes ) {
		$verdict = array(
			'accepted' => array(),
			'rejected' => array(),
			'skipped'  => array(),
		);

		$plan = self::coupon_plan( $spec );
		if ( null === $plan ) {
			// A field this version cannot honour, or no owner to make reruns
			// safe: create nothing rather than a coupon with fewer limits.
			$verdict['rejected'] = $codes;
			return $verdict;
		}

		$started = self::clock();
		foreach ( $codes as $index => $code ) {
			if ( $index >= self::MAX_CODES || ( self::clock() - $started ) >= self::BUDGET_SECONDS ) {
				$verdict['skipped'] = array_slice( $codes, $index );
				break;
			}
			$verdict[ self::create_one( $id, $code, $plan ) ? 'accepted' : 'rejected' ][] = $code;
		}
		return $verdict;
	}

	/**
	 * @param string $id
	 * @param string $code
	 * @param array  $plan
	 * @return bool Whether the code now exists as this owner's coupon.
	 */
	private static function create_one( $id, $code, $plan ) {
		try {
			$existing = (int) wc_get_coupon_id_by_code( $code );
			if ( $existing > 0 ) {
				$coupon = new WC_Coupon( $existing );
				return (string) $coupon->get_meta( self::OWNER_META, true ) === $plan['owner'];
			}
			$coupon = new WC_Coupon();
			$coupon->set_code( $code );
			foreach ( $plan['setters'] as $setter => $value ) {
				$coupon->{$setter}( $value );
			}
			foreach ( $plan['meta'] as $key => $value ) {
				$coupon->update_meta_data( $key, $value );
			}
			$coupon->update_meta_data( self::COMMAND_META, $id );
			return (int) $coupon->save() > 0;
		} catch ( Throwable $e ) {
			Aopy_Api_Client::log_failure( '/api/track/plugin-commands', 'coupon create failed: ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * Turns a command's coupon fields into WC_Coupon setter calls, with every
	 * value checked. WooCommerce reads a date without a zone in the shop's own
	 * zone, the same rule its REST API applies to `date_expires`.
	 *
	 * @param mixed $spec
	 * @return array|null { setters: {setter: value}, meta: {key: value}, owner } or null to refuse.
	 */
	public static function coupon_plan( $spec ) {
		if ( ! is_array( $spec ) ) {
			return null;
		}
		$setters = array();
		$meta    = array();
		foreach ( $spec as $key => $value ) {
			switch ( $key ) {
				case 'code':
					if ( '' !== $value ) {
						return null; // Codes come only from the command's codes list.
					}
					break;
				case 'discount_type':
					if ( ! in_array( $value, array( 'percent', 'fixed_cart' ), true ) ) {
						return null;
					}
					$setters['set_discount_type'] = $value;
					break;
				case 'amount':
				case 'minimum_amount':
					if ( ! is_string( $value ) || ! preg_match( '/^\d{1,12}(\.\d{1,6})?$/', $value ) ) {
						return null;
					}
					$setters[ 'set_' . $key ] = $value;
					break;
				case 'date_expires':
					if ( null === $value ) {
						break;
					}
					if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})?)?$/', $value ) ) {
						return null;
					}
					$setters['set_date_expires'] = $value;
					break;
				case 'individual_use':
				case 'free_shipping':
					if ( ! is_bool( $value ) ) {
						return null;
					}
					$setters[ 'set_' . $key ] = $value;
					break;
				case 'usage_limit':
				case 'usage_limit_per_user':
					if ( ! is_int( $value ) || $value < 0 ) {
						return null;
					}
					$setters[ 'set_' . $key ] = $value;
					break;
				case 'product_ids':
					if ( ! is_array( $value ) ) {
						return null;
					}
					foreach ( $value as $product_id ) {
						if ( ! is_int( $product_id ) || $product_id <= 0 ) {
							return null;
						}
					}
					$setters['set_product_ids'] = array_values( $value );
					break;
				case 'email_restrictions':
					if ( ! is_array( $value ) ) {
						return null;
					}
					foreach ( $value as $email ) {
						if ( ! is_string( $email ) || ! is_email( $email ) ) {
							return null;
						}
					}
					$setters['set_email_restrictions'] = array_values( $value );
					break;
				case 'meta_data':
					if ( ! is_array( $value ) ) {
						return null;
					}
					foreach ( $value as $entry ) {
						if (
							! is_array( $entry ) || ! isset( $entry['key'], $entry['value'] )
							|| ! is_string( $entry['key'] ) || ! is_string( $entry['value'] )
							|| ! preg_match( '/^aopy_[a-z0-9_]{1,40}$/', $entry['key'] )
							|| strlen( $entry['value'] ) > 200
						) {
							return null; // Only Aopy's own meta, never a WooCommerce or theme key.
						}
						$meta[ $entry['key'] ] = $entry['value'];
					}
					break;
				default:
					return null;
			}
		}
		if ( ! isset( $setters['set_discount_type'], $setters['set_amount'] ) ) {
			return null;
		}
		if ( empty( $meta[ self::OWNER_META ] ) ) {
			return null;
		}
		return array(
			'setters' => $setters,
			'meta'    => $meta,
			'owner'   => $meta[ self::OWNER_META ],
		);
	}

	/**
	 * Posts a stored verdict; a transport error, 5xx or 429 is retried at
	 * 60/180/540 s (+-20 %), well inside the command's 45-minute life. A 4xx is
	 * Aopy's final word (unknown command, foreign codes) and is not repeated.
	 *
	 * @param string $id
	 * @param int    $attempt 0 for the first send.
	 */
	private static function post_result( $id, $attempt ) {
		$done = self::done_ledger();
		if ( ! isset( $done[ $id ] ) ) {
			return;
		}
		$entry  = $done[ $id ];
		$result = Aopy_Api_Client::post_command_result(
			array(
				'id'       => $id,
				'accepted' => array_values( $entry['accepted'] ),
				'rejected' => array_values( $entry['rejected'] ),
				'skipped'  => array_values( $entry['skipped'] ),
			)
		);
		$code = is_wp_error( $result ) ? 0 : (int) wp_remote_retrieve_response_code( $result );
		if ( $code >= 200 && $code < 300 ) {
			if ( empty( $entry['posted'] ) ) {
				$done[ $id ]['posted'] = true;
				update_option( self::OPTION_DONE, $done, false );
			}
			return;
		}
		$retries = self::RESULT_RETRY_SECONDS;
		if ( Aopy_Api_Client::send_failed( $result ) && $attempt < count( $retries ) && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + self::jitter( $retries[ $attempt ], self::RESULT_JITTER ), self::RESULT_HOOK, array( $id, $attempt + 1 ), self::GROUP );
			return;
		}
		Aopy_Api_Client::log_failure( '/api/track/plugin-commands/result', 'verdict for ' . $id . ' not delivered: ' . Aopy_Api_Client::rejection_detail( $result ) );
	}

	/**
	 * Action Scheduler retry of a verdict.
	 *
	 * @param string $id
	 * @param int    $attempt
	 */
	public static function retry_result( $id, $attempt ) {
		if ( is_string( $id ) ) {
			self::post_result( $id, (int) $attempt );
		}
	}

	/** @return array The verdict ledger, pruned of entries older than DONE_TTL_SECONDS. */
	private static function done_ledger() {
		$done = get_option( self::OPTION_DONE, array() );
		if ( ! is_array( $done ) ) {
			return array();
		}
		$cutoff = time() - self::DONE_TTL_SECONDS;
		foreach ( $done as $id => $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['at'], $entry['accepted'], $entry['rejected'], $entry['skipped'] ) || (int) $entry['at'] < $cutoff ) {
				unset( $done[ $id ] );
			}
		}
		return $done;
	}

	/**
	 * @param string $id
	 * @param array  $verdict
	 */
	private static function remember( $id, $verdict ) {
		$done        = self::done_ledger();
		$done[ $id ] = array(
			'at'       => time(),
			'posted'   => false,
			'accepted' => $verdict['accepted'],
			'rejected' => $verdict['rejected'],
			'skipped'  => $verdict['skipped'],
		);
		if ( count( $done ) > self::DONE_MAX ) {
			$done = array_slice( $done, -self::DONE_MAX, null, true );
		}
		update_option( self::OPTION_DONE, $done, false );
	}

	/** @return bool Whether this runner now holds the command lock. */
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

	/**
	 * @param int   $seconds
	 * @param float $spread Fraction, e.g. 0.2 for +-20 %.
	 * @return int
	 */
	private static function jitter( $seconds, $spread ) {
		// random_int, not mt_rand (Plugin Check error); wp_rand absint()s a negative bound, so shift it.
		try {
			$r = random_int( -1000, 1000 );
		} catch ( Exception $e ) {
			$r = wp_rand( 0, 2000 ) - 1000;
		}
		$factor = 1 + ( $r / 1000 ) * $spread;
		return max( 1, (int) round( $seconds * $factor ) );
	}

	/** @return float */
	private static function clock() {
		return null !== self::$clock ? (float) call_user_func( self::$clock ) : microtime( true );
	}
}
