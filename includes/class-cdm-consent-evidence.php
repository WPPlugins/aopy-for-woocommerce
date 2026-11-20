<?php
/**
 * class-cdm-consent-evidence.php
 *
 * R1-878 (1.15.2). What this store read to reach the consent answer it sends:
 * the banner cookies, the WP Consent API calls and Complianz's settings. Sent
 * as `cev` on /api/track and /api/track/identify, and frozen onto the order
 * at checkout for the order rails (`consentEvidence`). Recorded only inside
 * Aopy_Consent::purposes_with_evidence(), so it is the very read that produced
 * `cp`, never a second one.
 *
 * A consent platform's own visitor id (Cookiebot's stamp, CookieYes's
 * consentid) is never recorded: those two cookies are listed pair by pair,
 * answers only. Aopy keeps a read only when its value is an answer word
 * (src/lib/tracking/consent-evidence.ts), so a raw cookie would be dropped.
 *
 * Limits, as Aopy's: 12 reads, a name up to 64 characters, a value up to 256,
 * the whole object up to 2 KB (the last reads go first to fit).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Consent_Evidence {

	/** Frozen at checkout beside the consent state and purposes (Aopy_Attribution::snapshot_to_order()). */
	const ORDER_META = '_aopy_consent_evidence';

	/** Until when the order rails send no consentEvidence: an Aopy that predates the field refused it with a 400. */
	const OPTION_OFF_UNTIL = 'aopy_consent_evidence_off_until';

	const MAX_READS = 12;
	const NAME_MAX  = 64;
	const VALUE_MAX = 256;
	const MAX_BYTES = 2048;

	/** The answer pairs of the two composite cookies; every other pair, the visitor id first, is skipped. */
	const COOKIEBOT_KEYS = array( 'necessary', 'preferences', 'statistics', 'marketing' );
	const COOKIEYES_KEYS = array( 'consent', 'action', 'necessary', 'functional', 'analytics', 'performance', 'advertisement', 'other' );

	/** @var array|null The recording in progress {read, seen, type, at}; null while nothing records. */
	private static $rec = null;

	/** Starts a recording; one already running is replaced. */
	public static function start() {
		self::$rec = array(
			'read' => array(),
			'seen' => array(),
			'type' => null,
			'at'   => null,
		);
	}

	/**
	 * Ends the recording.
	 *
	 * @param string|null $order_id The order whose checkout request made this read (R1-875 N1), or null.
	 * @return array The evidence: {v, pv, api, type?, cmps?, read, at?, ord?}.
	 */
	public static function stop( $order_id = null ) {
		$rec       = null === self::$rec ? array( 'read' => array(), 'type' => null, 'at' => null ) : self::$rec;
		self::$rec = null;
		$out       = array(
			'v'   => 1,
			'pv'  => defined( 'AOPY_WOOCOMMERCE_VERSION' ) ? (string) AOPY_WOOCOMMERCE_VERSION : '',
			'api' => Aopy_Consent::is_consent_api_present(),
		);
		if ( null !== $rec['type'] ) {
			$out['type'] = in_array( $rec['type'], array( 'optin', 'optout' ), true ) ? $rec['type'] : 'other';
		}
		$cmps = Aopy_Consent::detected_plugins();
		if ( $cmps ) {
			$out['cmps'] = array_values( $cmps );
		}
		$out['read'] = $rec['read'];
		if ( null !== $rec['at'] ) {
			$out['at'] = $rec['at'];
		}
		if ( null !== $order_id && 1 === preg_match( '/^[0-9]{1,20}$/', (string) $order_id ) ) {
			$out['ord'] = (string) $order_id;
		}
		while ( $out['read'] && strlen( (string) wp_json_encode( $out ) ) > self::MAX_BYTES ) {
			array_pop( $out['read'] );
		}
		return $out;
	}

	/**
	 * Records one read (a cookie value, an API answer, a setting), once.
	 *
	 * @param string $name
	 * @param string $value
	 */
	public static function note( $name, $value ) {
		if ( null === self::$rec ) {
			return;
		}
		$name  = self::clip( (string) $name, self::NAME_MAX );
		$value = self::clip( (string) $value, self::VALUE_MAX );
		$seen  = $name . "\0" . $value;
		if ( isset( self::$rec['seen'][ $seen ] ) || count( self::$rec['read'] ) >= self::MAX_READS ) {
			return;
		}
		self::$rec['seen'][ $seen ] = true;
		self::$rec['read'][]        = array(
			'n' => $name,
			'r' => $value,
		);
	}

	/**
	 * The consent type the answer was read under: the first non-empty one
	 * recorded (the WP Consent API's, else Complianz's).
	 *
	 * @param mixed $type
	 */
	public static function type( $type ) {
		if ( null !== self::$rec && null === self::$rec['type'] && is_string( $type ) && '' !== $type ) {
			self::$rec['type'] = $type;
		}
	}

	/**
	 * Every copy of one cookie, as Aopy_Consent_Cmp::cookie_values() read it.
	 *
	 * @param string   $name
	 * @param string[] $values
	 */
	public static function cookie( $name, $values ) {
		if ( null === self::$rec ) {
			return;
		}
		foreach ( $values as $value ) {
			if ( 'CookieConsent' === $name ) {
				self::cookiebot( $value );
			} elseif ( 'cookieyes-consent' === $name ) {
				self::cookieyes( $value );
			} else {
				self::note( $name, $value );
			}
		}
	}

	/**
	 * Cookiebot: `0`, `-1`, `-2` as they are; an answer object as its
	 * category answers plus whether it is explicit (the rule of
	 * Aopy_Consent_Cmp::cookiebot_purposes()), and the `utc` of an explicit one
	 * as `at`. Never its stamp.
	 *
	 * @param string $copy
	 */
	private static function cookiebot( $copy ) {
		if ( 1 !== preg_match( '/^\s*\{/', $copy ) ) {
			self::note( 'CookieConsent', $copy );
			return;
		}
		preg_match_all( '/[{,]\s*([A-Za-z]+)\s*:\s*\'?([^,\'}]*)\'?\s*(?=[,}])/', $copy, $matches, PREG_SET_ORDER );
		$pairs = array();
		foreach ( $matches as $pair ) {
			$pairs[ $pair[1] ] = trim( $pair[2] );
		}
		foreach ( self::COOKIEBOT_KEYS as $key ) {
			if ( isset( $pairs[ $key ] ) ) {
				self::note( 'CookieConsent.' . $key, $pairs[ $key ] );
			}
		}
		$explicit = 1 === preg_match( '/[{,]\s*method\s*:\s*\'explicit\'\s*[,}]/', $copy );
		self::note( 'CookieConsent.explicit', $explicit ? 'true' : 'false' );
		if ( $explicit && null === self::$rec['at'] && isset( $pairs['utc'] ) && 1 === preg_match( '/^[0-9]{13}$/', $pairs['utc'] ) ) {
			self::$rec['at'] = $pairs['utc'] + 0; // An int on 64-bit PHP; a float, never a clamped int, on 32-bit.
		}
	}

	/**
	 * CookieYes: `key:value` pairs; only the answer keys are listed.
	 *
	 * @param string $copy
	 */
	private static function cookieyes( $copy ) {
		foreach ( explode( ',', $copy ) as $pair ) {
			$colon = strpos( $pair, ':' );
			if ( false !== $colon && in_array( substr( $pair, 0, $colon ), self::COOKIEYES_KEYS, true ) ) {
				self::note( 'cookieyes-consent.' . substr( $pair, 0, $colon ), substr( $pair, $colon + 1 ) );
			}
		}
	}

	/**
	 * @param string $text
	 * @param int    $max Characters.
	 * @return string
	 */
	private static function clip( $text, $max ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max, 'UTF-8' ) : substr( $text, 0, $max );
	}

	/**
	 * Freezes the checkout's evidence onto the order. Does not save: the
	 * caller saves once (Aopy_Attribution::snapshot_to_order()).
	 *
	 * @param WC_Order $order
	 * @param array    $evidence
	 */
	public static function freeze( $order, $evidence ) {
		$order->update_meta_data( self::ORDER_META, $evidence );
	}

	/**
	 * @param WC_Order $order
	 * @return array|null The evidence frozen at checkout; null on an order from
	 *                    1.15.1 or older, or one made outside checkout. Read
	 *                    from the order only, never from this request.
	 */
	public static function frozen( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		$stored = $order->get_meta( self::ORDER_META, true );
		return ( is_array( $stored ) && ! empty( $stored ) ) ? $stored : null;
	}

	/**
	 * @param WC_Order $order
	 * @return array|null `consentEvidence` for order-confirm and order-refund, or
	 *                    null: none frozen, or the field is off for the day.
	 */
	public static function order_field( $order ) {
		return self::order_rail_off() ? null : self::frozen( $order );
	}

	/** @return bool Whether the order rails leave the field out for now. */
	public static function order_rail_off() {
		return (int) get_option( self::OPTION_OFF_UNTIL, 0 ) > time();
	}

	/** Aopy refused a body carrying the field: leave it out for a day, as the heartbeat does its store block. */
	public static function turn_order_rail_off() {
		update_option( self::OPTION_OFF_UNTIL, time() + DAY_IN_SECONDS, false );
	}
}
