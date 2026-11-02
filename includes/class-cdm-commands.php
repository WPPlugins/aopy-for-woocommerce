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
 *
 * ============================================================================
 * LAYOUT
 * ============================================================================
 * This class is the stable entry point: the hooks, the option names, the pace
 * constants and every public method live here, and each public method hands
 * its work to one sibling class by responsibility:
 *   class-cdm-commands-poller.php   when to ask Aopy, the pace, the backoff.
 *   class-cdm-commands-runner.php   runs one command: expiry, lock, coupons.
 *   class-cdm-commands-plan.php     checks a command's coupon fields.
 *   class-cdm-commands-results.php  the verdict ledger and the verdict POST.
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
	 * Starts the poll chain when none is queued. Cheap no-op otherwise: it polls
	 * only for a store Aopy reports linked, and not for one Aopy says it reads
	 * through WooCommerce's own API (it never sends that store commands).
	 *
	 * @param int $delay Seconds until the first poll.
	 */
	public static function ensure_scheduled( $delay = self::FIRST_POLL_SECONDS ) {
		Aopy_Commands_Poller::ensure_scheduled( $delay );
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
	 * The Action Scheduler action (the POLL_HOOK callback): one poll, at most
	 * one command, then the next poll is queued at the pace the answer set. An
	 * unlinked store stops here and its chain ends (the heartbeat restarts it
	 * once Aopy links the store).
	 */
	public static function poll() {
		Aopy_Commands_Poller::poll();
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
		return Aopy_Commands_Plan::coupon_plan( $spec );
	}

	/**
	 * Action Scheduler retry of a verdict (the RESULT_HOOK callback).
	 *
	 * @param string $id
	 * @param int    $attempt
	 */
	public static function retry_result( $id, $attempt ) {
		Aopy_Commands_Results::retry_result( $id, $attempt );
	}
}
