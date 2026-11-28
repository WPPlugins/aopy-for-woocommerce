<?php
/**
 * class-cdm-send-gate.php
 *
 * R1-868 (tracking-coordination): the plugin sends what Aopy would keep. One
 * definition, read by the cart tracker and the checkout half of the order
 * tracker; the paid-order call (Aopy_Order_Tracker::track_order) is never
 * gated and keeps its consent fields.
 *
 *   granted  -> sent, every mode
 *   denied   -> nothing, every mode (the PII-free withdrawal is not a send
 *               this gate sees: Aopy_Consent_Withdrawal queues it)
 *   unknown  -> sent only when the cached mode is legitimate; strict and
 *               anonymous send nothing (anonymous would only store it
 *               stripped of the identifier the plugin keys it on)
 *
 * Server parity: src/lib/tracking/consent.ts evaluateConsentGate and
 * isIdentifyAllowed. The mode is the tracking key's consent mode as the
 * heartbeat already stores it (aopy_consent_mode, aopy_consent_mode_at).
 * Missing, a value outside the three modes, a fetch time older than 48 h or
 * later than now: strict. A send Aopy refuses for consent sets strict at once
 * (observe_answer), until the next successful heartbeat states the mode again.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Send_Gate {

	/**
	 * The heartbeat's own cache (Aopy_Heartbeat::OPTION_CONSENT_MODE and the
	 * unix time of the last SUCCESSFUL heartbeat that stated it; a failed one
	 * stamps neither). No other success time exists: aopy_last_heartbeat_at is
	 * stamped on failure too, so without a fetch time the mode is strict.
	 */
	const OPTION_MODE    = 'aopy_consent_mode';
	const OPTION_MODE_AT = 'aopy_consent_mode_at';

	/** Unix time Aopy last refused a plugin send for consent (condition 1). */
	const OPTION_REFUSED_AT = 'aopy_consent_refused_at';

	/** A mode older than this is not trusted: the daily heartbeat missed twice. */
	const MAX_AGE_SECONDS = 172800; // 48 h.

	/** The visitor-keyed endpoints this gate governs (never the order, refunds or price alerts). */
	const VISITOR_PATHS = array( '/api/track', '/api/track/identify' );

	const MODE_STRICT     = 'strict';
	const MODE_LEGITIMATE = 'legitimate';
	const MODE_ANONYMOUS  = 'anonymous';

	/**
	 * @param string $state What Aopy_Consent::sync() answered: granted|denied|unknown.
	 * @return bool Whether a visitor-keyed send (cart, checkout identify, startedCheckout) may be queued.
	 */
	public static function may_send( $state ) {
		if ( Aopy_Consent::STATE_GRANTED === $state ) {
			return true;
		}
		if ( Aopy_Consent::STATE_UNKNOWN === $state ) {
			return self::MODE_LEGITIMATE === self::mode();
		}
		return false;
	}

	/** @return string The cached consent mode, strict whenever it cannot be trusted. */
	public static function mode() {
		$mode = get_option( self::OPTION_MODE, '' );
		$at   = get_option( self::OPTION_MODE_AT, null );
		if ( ! self::is_mode( $mode ) || ! is_numeric( $at ) ) {
			return self::MODE_STRICT;
		}
		$age = time() - (int) $at;
		if ( $age < 0 || $age > self::MAX_AGE_SECONDS ) {
			return self::MODE_STRICT;
		}
		// A refusal at or after the last successful heartbeat holds strict until the next one.
		if ( (int) get_option( self::OPTION_REFUSED_AT, 0 ) >= (int) $at ) {
			return self::MODE_STRICT;
		}
		return $mode;
	}

	/**
	 * Security review 1: re-checked when a queued visitor send is posted. A
	 * stored refusal (c=denied), an unanswered banner the mode no longer
	 * allows, or a withdrawal for the same visitor queued at or after this job
	 * drops it. A grant queued after that withdrawal is newer and still goes.
	 *
	 * @param string $path
	 * @param array  $body
	 * @param int    $created Unix time the job was queued.
	 */
	public static function still_allowed( $path, $body, $created ) {
		if ( ! in_array( $path, self::VISITOR_PATHS, true ) || ! is_array( $body ) ) {
			return true;
		}
		$state = isset( $body['c'] ) ? $body['c'] : '';
		if ( Aopy_Consent::STATE_GRANTED !== $state && ! self::may_send( $state ) ) {
			return false;
		}
		if ( isset( $body['aid'] ) && is_string( $body['aid'] ) ) {
			$withdrawn = Aopy_Consent_Queue::pending_since( $body['aid'] );
			if ( null !== $withdrawn && $withdrawn >= $created ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Condition 1: Aopy answered a plugin send as refused for consent. The
	 * server's refusals are 2xx bodies (identify: reason consent_required,
	 * src/app/api/track/identify/route.ts; /api/track on the rk_ rail: stored 0,
	 * reason consent_denied, src/lib/tracking/ingest/consent-step.ts), so the
	 * queue hands every delivered answer here. A refusal of a send that was not
	 * itself a denial (c=unknown, or c=granted) holds strict until the next
	 * successful heartbeat. A withdrawal (c=denied) is answered consent_denied
	 * in every mode, so its answer never does.
	 *
	 * @param string         $path   The endpoint the body went to.
	 * @param array          $body   The body that was sent.
	 * @param array|WP_Error $result The HTTP answer.
	 */
	public static function observe_answer( $path, $body, $result ) {
		if ( is_wp_error( $result ) || ( is_array( $body ) && isset( $body['c'] ) && Aopy_Consent::STATE_DENIED === $body['c'] ) ) {
			return;
		}
		$code = (int) wp_remote_retrieve_response_code( $result );
		if ( $code < 200 || $code >= 300 ) {
			return;
		}
		$parsed = json_decode( (string) wp_remote_retrieve_body( $result ), true );
		$reason = ( is_array( $parsed ) && isset( $parsed['reason'] ) && is_string( $parsed['reason'] ) ) ? $parsed['reason'] : '';
		$refused = ( '/api/track/identify' === $path && 'consent_required' === $reason )
			|| ( '/api/track' === $path && in_array( $reason, array( 'consent_denied', 'consent_required' ), true ) );
		if ( $refused ) {
			update_option( self::OPTION_REFUSED_AT, time(), false );
		}
	}

	/** @param mixed $mode */
	private static function is_mode( $mode ) {
		return is_string( $mode ) && in_array( $mode, array( self::MODE_STRICT, self::MODE_LEGITIMATE, self::MODE_ANONYMOUS ), true );
	}
}
