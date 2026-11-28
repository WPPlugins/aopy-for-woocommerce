<?php
/**
 * class-cdm-consent-withdrawal.php
 *
 * The grant -> refusal transition, split out of Aopy_Consent (R1-869), which
 * still answers the shopper's state. Aopy_Consent::sync() calls observe().
 *
 * THE CLASS THIS KILLS (2026-08-18, proven live in the browser SDK and
 * mirrored here): every consent gate in this plugin was a BRANCH and only
 * a branch -- `granted` sent, anything else `return`ed. A refusal
 * therefore produced no row anywhere, and Aopy's ad-platform fan-out
 * (run-order-capi-fanout.ts) answers "may we ship this person's hashed
 * email to Meta?" from the newest `consent_update` row it can find. A
 * shopper who granted, was identified onto a contact, and then withdrew
 * kept their last STORED answer -- "granted" -- forever, because going
 * quiet is indistinguishable from never having been here.
 *
 * ONLY A SEEN GRANT CAN BE WITHDRAWN. `wp_has_consent()` returning false
 * covers two different situations -- "declined" and "the banner has not
 * been answered yet" -- and this plugin cannot tell them apart from that
 * boolean without guessing at consent-plugin internals (see this file's
 * header on why guessing is banned here). So the withdrawal fires on a
 * TRANSITION we observed ourselves: a session in which this plugin
 * previously saw a grant, and now sees an explicit deny (the consent
 * plugin's or the API's stored 'deny'). A grant that turned unknown
 * (a banner shown again, F3) waits; an unanswered banner never recorded a
 * grant, so neither produces a fabricated refusal.
 *
 * At most ONCE per WooCommerce session, and only with a session aid --
 * the same id the grants were filed under. Without it the refusal has no
 * visitor to name and Aopy's ledger has nothing to anchor it to.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Consent_Withdrawal {

	/**
	 * R1-869 W2a: the tracker id (_cdm_aid) seen while the shopper had granted,
	 * latest wins. cdm.js deletes that cookie on the Deny click, before the
	 * refusal reaches PHP, so this is the only way the withdrawal can name the
	 * visitor the grants were filed under. WooCommerce session only (no cookie,
	 * no table). When a withdrawal is queued the id moves to
	 * SESSION_WITHDRAWAL_AID_KEY, so a later grant starts clean.
	 */
	const SESSION_GRANT_AID_KEY = 'aopy_consent_grant_aid';

	/**
	 * The ids the queued withdrawals name. Each is kept in the session until its
	 * withdrawal got a 2xx or the retry bound gave it up (checked on the
	 * shopper's next request, Aopy_Consent_Queue::is_pending), or the session ends.
	 */
	const SESSION_WITHDRAWAL_AID_KEY = 'aopy_consent_withdrawal_aid';

	/**
	 * R1-869 W2b + security review 1: the ids the plugin's own visitor sends
	 * (granted, or unknown on a legitimate store) went out under in this
	 * session, latest last, at most SENT_AIDS_MAX. A deny purges their queued
	 * jobs, and the withdrawal names every one of them (with the tracker ids).
	 */
	const SESSION_SENT_AIDS_KEY = 'aopy_consent_sent_aids';

	const SENT_AIDS_MAX = 4;

	/**
	 * Records the grant, or delivers the refusal that followed one.
	 *
	 * @param string|null $aid Aopy_Attribution::session_aid(): the validated
	 *                         tracker cookie, else 'wc_session_<customer id>'.
	 */
	public static function observe( $aid ) {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			// No session store -- no transition can be observed, and nothing
			// here may invent one.
			return;
		}
		$session = WC()->session;
		self::forget_when_settled( $session );

		if ( Aopy_Consent::is_tracking_allowed() ) {
			$session->set( Aopy_Consent::SESSION_GRANTED_KEY, 'yes' );
			// A re-grant RE-ARMS the withdrawal (audit F03): grant -> deny ->
			// grant -> deny is two refusals, and the second must be delivered
			// too. The latch below only protects against re-sending the SAME
			// refusal on every request of a still-refused session.
			$session->set( Aopy_Consent::SESSION_WITHDRAWN_KEY, 'no' );
			if ( self::is_tracker_id( $aid ) ) {
				$session->set( self::SESSION_GRANT_AID_KEY, $aid );
			}
			return;
		}

		if ( Aopy_Consent::STATE_DENIED !== Aopy_Consent::choice( 'statistics' ) ) {
			return; // Unknown is no refusal: the grant stays armed for a later deny.
		}
		$sent = self::sent_aids( $session );
		if ( 'yes' === $session->get( Aopy_Consent::SESSION_WITHDRAWN_KEY ) ) {
			return; // Already delivered.
		}
		if ( 'yes' !== $session->get( Aopy_Consent::SESSION_GRANTED_KEY ) && ! $sent ) {
			return; // Never granted and nothing sent in this session -- nothing to withdraw.
		}
		// Owner rule (R1-869 F3): one withdrawal under EVERY id the plugin can
		// name: the tracker id remembered from the grant, a tracker cookie
		// still readable now, and every id the plugin's own sends used in this
		// session (granted, or unknown on a legitimate store). Deduplicated.
		$file_under = self::withdrawal_aids( $aid, $sent );

		// Security review 1: nothing this visitor queued before the deny is posted after it.
		Aopy_Consent_Queue::purge_visitors( $file_under );
		$session->set( self::SESSION_SENT_AIDS_KEY, null );

		if ( ! $file_under ) {
			// A real refusal with no id the plugin's sends were filed under.
			// state() still reports it as denied off the stored deny; Aopy has
			// no profile to anchor it to (a REST-key refusal with no profile
			// writes no row), so nothing is sent.
			return;
		}

		// Queued: sync() runs on every storefront page load and add-to-cart.
		// The purposes are read now, in the shopper's request. Security
		// review 4: latched only once every one is queued; without Action
		// Scheduler or at the ceiling (both logged by the queue) the ids not
		// queued stay for a later request.
		$queued = array();
		$failed = array();
		foreach ( $file_under as $one ) {
			if ( Aopy_Send_Queue::consent_denied( $one ) ) {
				$queued[] = $one;
			} else {
				$failed[] = $one;
			}
		}
		self::hold( $session, $queued );
		if ( $failed ) {
			// Kept as they were: the next request tries again (the queued ones are restated).
			$session->set( self::SESSION_SENT_AIDS_KEY, $sent );
			return;
		}
		$session->set( Aopy_Consent::SESSION_WITHDRAWN_KEY, 'yes' );
		$session->set( Aopy_Consent::SESSION_GRANTED_KEY, 'no' );
		// The ids leave the grant keys (a later grant starts clean) and wait
		// under SESSION_WITHDRAWAL_AID_KEY until their withdrawals are settled.
		$session->set( self::SESSION_GRANT_AID_KEY, null );
	}

	/**
	 * Adds ids to the ones whose queued withdrawals the session holds.
	 *
	 * @param object   $session WC()->session.
	 * @param string[] $aids
	 */
	private static function hold( $session, $aids ) {
		$held = self::held( $session );
		$all  = array_values( array_unique( array_merge( $held, $aids ) ) );
		$session->set( self::SESSION_WITHDRAWAL_AID_KEY, $all ? $all : null );
	}

	/**
	 * @param object $session WC()->session.
	 * @return string[]
	 */
	private static function held( $session ) {
		$held = $session->get( self::SESSION_WITHDRAWAL_AID_KEY );
		return is_array( $held ) ? array_values( array_filter( $held, 'is_string' ) ) : array();
	}

	/**
	 * Erases each withdrawn id once its withdrawal is no longer stored: Aopy
	 * answered 2xx, or the retry bound gave it up.
	 *
	 * @param object $session WC()->session.
	 */
	private static function forget_when_settled( $session ) {
		if ( null === $session->get( self::SESSION_WITHDRAWAL_AID_KEY ) ) {
			return;
		}
		$still = array_values( array_filter( self::held( $session ), array( 'Aopy_Consent_Queue', 'is_pending' ) ) );
		$session->set( self::SESSION_WITHDRAWAL_AID_KEY, $still ? $still : null );
	}

	/**
	 * Called by Aopy_Send_Queue for every queued visitor-keyed send.
	 *
	 * @param string|null $aid
	 * @param string      $consent The consent state (c) the send states.
	 */
	public static function note_sent( $aid, $consent ) {
		if ( Aopy_Consent::STATE_DENIED === $consent || ! is_string( $aid ) || '' === $aid || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$sent   = array_values( array_diff( self::sent_aids( WC()->session ), array( $aid ) ) );
		$sent[] = $aid;
		WC()->session->set( self::SESSION_SENT_AIDS_KEY, array_slice( $sent, -self::SENT_AIDS_MAX ) );
	}

	/**
	 * @param object $session WC()->session.
	 * @return string[]
	 */
	private static function sent_aids( $session ) {
		$sent = $session->get( self::SESSION_SENT_AIDS_KEY );
		return is_array( $sent ) ? array_values( array_filter( $sent, 'is_string' ) ) : array();
	}

	/**
	 * The ids the withdrawals are filed under: the tracker id remembered from
	 * the grant, the tracker cookie if this request still has it, and every id
	 * the plugin's own sends used (W2b), once each.
	 *
	 * @param string|null $aid  Aopy_Attribution::session_aid() now.
	 * @param string[]    $sent
	 * @return string[]
	 */
	private static function withdrawal_aids( $aid, $sent ) {
		$ids        = array();
		$remembered = WC()->session->get( self::SESSION_GRANT_AID_KEY );
		if ( self::is_tracker_id( $remembered ) ) {
			$ids[] = $remembered;
		}
		if ( self::is_tracker_id( $aid ) ) {
			$ids[] = $aid;
		}
		return array_values( array_unique( array_merge( $ids, $sent ) ) );
	}

	/**
	 * A tracker id, by the rule Aopy_Attribution::cookie_aid() validates the
	 * cookie with; never the plugin's own wc_session fallback.
	 *
	 * @param mixed $aid
	 */
	private static function is_tracker_id( $aid ) {
		return is_string( $aid )
			&& '' !== $aid
			&& strlen( $aid ) <= Aopy_Attribution::COOKIE_AID_MAX_LENGTH
			&& 0 !== strpos( $aid, 'wc_session_' )
			&& 1 === preg_match( '/^[A-Za-z0-9_.:-]+$/', $aid );
	}
}
