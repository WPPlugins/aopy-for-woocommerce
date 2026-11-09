<?php
/**
 * class-cdm-settings-text.php
 *
 * Turns what the plugin stores (ISO times, "HTTP 402: {...}" reasons) into the
 * sentences the settings screen shows. The raw text is returned too, so the
 * screen can keep it behind an (i) for support. Nothing here reads or writes
 * an option.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Settings_Text {

	/**
	 * "2 minutes ago" for a recent time, the site's own date and time after two
	 * days. Never a raw ISO string.
	 *
	 * @param string|null $iso
	 * @param string      $none Shown when there is no time.
	 * @return string
	 */
	public static function when( $iso, $none ) {
		$ts = is_string( $iso ) && '' !== $iso ? strtotime( $iso ) : false;
		if ( false === $ts ) {
			return $none;
		}
		$now = time();
		if ( $ts > $now - 60 && $ts <= $now + 300 ) {
			return __( 'Just now', 'aopy-for-woocommerce' );
		}
		if ( $ts < $now && $now - $ts < 2 * DAY_IN_SECONDS ) {
			/* translators: %s: a span of time such as "5 minutes". */
			return sprintf( __( '%s ago', 'aopy-for-woocommerce' ), human_time_diff( $ts, $now ) );
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
	}

	/**
	 * A stored rejection reason as one plain sentence that says what to do.
	 * Unknown reasons get a generic line, never an empty cell.
	 *
	 * The `error` code of the JSON answer decides, because a status alone says
	 * nothing: a 402, a bodyless 403 or a CDN 404 comes from something in front
	 * of Aopy (Aopy_Send_Result::send_failed()). The codes are what
	 * /api/track/order-confirm, order-refund and order-status answer. The body
	 * may be cut at 500 characters, so the code is matched, not decoded.
	 *
	 * @param string $raw "HTTP <status>: <body>", "retry_exhausted after N
	 *                    attempts; last answer: <same or transport error>", or a
	 *                    transport error.
	 * @return string
	 */
	public static function reason( $raw ) {
		$raw = (string) $raw;

		if ( 0 === strpos( $raw, Aopy_Retry::EXHAUSTED ) ) {
			if ( 1 !== preg_match( '/last answer: (.*)$/s', $raw, $m ) || 'none recorded' === $m[1] ) {
				return __( 'Aopy could not be reached after several tries. Resend once this site can reach Aopy.', 'aopy-for-woocommerce' );
			}
			$raw = $m[1];
		}

		if ( 1 === preg_match( '/^HTTP (\d{3})/', $raw, $m ) ) {
			return self::http_reason( (int) $m[1], $raw );
		}
		if ( false !== strpos( $raw, 'not configured' ) ) {
			return __( 'No key was saved when this was sent. Press Send test event to check the key you have now.', 'aopy-for-woocommerce' );
		}
		if ( 1 === preg_match( '/curl|timed out|timeout|could not resolve|failed to connect|connection|ssl/i', $raw ) ) {
			return __( 'This site could not reach Aopy. Check that your server allows outgoing HTTPS.', 'aopy-for-woocommerce' );
		}
		return __( 'Something went wrong sending this to Aopy. Press Send test event, or contact Aopy support.', 'aopy-for-woocommerce' );
	}

	/**
	 * @param int    $status
	 * @param string $raw The stored "HTTP <status>: <body>".
	 * @return string
	 */
	private static function http_reason( $status, $raw ) {
		$code = 1 === preg_match( '/"error"\s*:\s*"([a-z_]+)"/', $raw, $m ) ? $m[1] : '';

		if ( '' !== $code && $status >= 500 ) {
			return __( 'Aopy had a problem on its side. Resend in a few minutes.', 'aopy-for-woocommerce' );
		}

		switch ( $code ) {
			case 'invalid_key':
			case 'key_inactive':
				return __( 'Aopy no longer accepts this store\'s key. Press Reconnect to get a new one.', 'aopy-for-woocommerce' );
			case 'bad_signature':
			case 'signature_required':
				return __( 'Aopy could not confirm this came from this plugin. Update the Aopy plugin, then resend.', 'aopy-for-woocommerce' );
			case 'clock_skew':
				return __( 'This server\'s clock is wrong, so Aopy refused the send. Correct the server time, then resend.', 'aopy-for-woocommerce' );
			case 'store_ambiguous':
				return __( 'This site\'s address does not match the store connected in Aopy. Press Reconnect.', 'aopy-for-woocommerce' );
			case 'order_not_found':
			case 'contact_not_found':
				return __( 'Aopy has not received this order yet. Resend in a few minutes.', 'aopy-for-woocommerce' );
			case 'invalid_total':
				return __( 'Aopy could not read this order\'s total. Check the total on the order, then resend.', 'aopy-for-woocommerce' );
			case 'validation_failed':
				// WordPress's is_email() lets through addresses Aopy's check refuses.
				if ( false !== strpos( $raw, '"customerEmail"' ) ) {
					return __( 'Aopy did not accept the customer email on this order. Correct it on the order, then resend.', 'aopy-for-woocommerce' );
				}
				return __( 'Aopy could not read this item as sent. Update the Aopy plugin, or contact Aopy support.', 'aopy-for-woocommerce' );
			case 'invalid_json':
				return __( 'Aopy could not read this item as sent. Update the Aopy plugin, or contact Aopy support.', 'aopy-for-woocommerce' );
			case 'payload_too_large':
				return __( 'This order is too large for Aopy to accept. Contact Aopy support.', 'aopy-for-woocommerce' );
			case 'rate_limited':
			case 'throttled':
				return __( 'Aopy was busy. Resend in a few minutes.', 'aopy-for-woocommerce' );
			case 'internal_error':
			case 'contact_resolution_failed':
			case 'order_persist_failed':
			case 'degraded':
				return __( 'Aopy had a problem on its side. Resend in a few minutes.', 'aopy-for-woocommerce' );
		}

		if ( '' !== $code ) {
			return __( 'Aopy could not accept this item as sent. Contact Aopy support if it keeps coming back.', 'aopy-for-woocommerce' );
		}
		return 429 === $status
			? __( 'Aopy was busy. Resend in a few minutes.', 'aopy-for-woocommerce' )
			: __( 'Aopy was not available. Resend in a few minutes.', 'aopy-for-woocommerce' );
	}

	/**
	 * Whether the stored last send failure says Aopy refused this store's key
	 * or its signature. Only a new connection fixes these, so the screen shows
	 * the store as needing action, never as connected.
	 *
	 * @param string|null $stored The stored "<ISO time> -- <path>: <message>".
	 * @return bool
	 */
	public static function key_refused( $stored ) {
		return in_array( self::stored_code( $stored ), array( 'invalid_key', 'key_inactive' ), true );
	}

	/**
	 * Whether the last send failure says Aopy could not confirm the plugin's
	 * signature. The key was accepted and a new key signs the same way, so the
	 * fix is updating the plugin, never Reconnect.
	 *
	 * @param string|null $stored
	 * @return bool
	 */
	public static function signature_refused( $stored ) {
		return in_array( self::stored_code( $stored ), array( 'bad_signature', 'signature_required' ), true );
	}

	/**
	 * Whether a new connection fixes an answer with this error code.
	 *
	 * @param string $code
	 * @return bool
	 */
	public static function needs_reconnect( $code ) {
		return in_array( $code, array( 'invalid_key', 'key_inactive', 'store_ambiguous' ), true );
	}

	/**
	 * The error code in the stored last send failure, '' when it has none.
	 *
	 * @param string|null $stored
	 * @return string
	 */
	private static function stored_code( $stored ) {
		$raw = (string) $stored;
		if ( 1 === preg_match( '/^(\S+) -- [^:]*: (.*)$/s', $raw, $m ) ) {
			$raw = $m[2];
		}
		if ( 0 === strpos( $raw, Aopy_Retry::EXHAUSTED ) && 1 === preg_match( '/last answer: (.*)$/s', $raw, $m ) ) {
			$raw = $m[1];
		}
		if ( 1 !== preg_match( '/^HTTP \d{3}/', $raw ) || 1 !== preg_match( '/"error"\s*:\s*"([a-z_]+)"/', $raw, $m ) ) {
			return '';
		}
		return $m[1];
	}

	/**
	 * The stored last send failure ("<ISO time> -- <path>: <message>") as a
	 * plain sentence, the time it happened, and the raw text for the (i).
	 *
	 * @param string $stored
	 * @return array{plain:string,when:string,raw:string}
	 */
	public static function send_error( $stored ) {
		$stored = (string) $stored;
		$when   = '';
		$reason = $stored;
		if ( 1 === preg_match( '/^(\S+) -- [^:]*: (.*)$/s', $stored, $m ) ) {
			$when   = self::when( $m[1], '' );
			$reason = $m[2];
		}
		return array(
			'plain' => self::reason( $reason ),
			'when'  => $when,
			'raw'   => $stored,
		);
	}
}
