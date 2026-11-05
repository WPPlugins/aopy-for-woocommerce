<?php
/**
 * class-cdm-send-result.php
 *
 * How the plugin reads Aopy's answer to a send: delivered, retryable, or
 * rejected for good. Moved out of class-cdm-api-client.php (1.11.0) with no
 * change; Aopy_Api_Client keeps send_failed() and send_rejected() as thin
 * wrappers, because every send path asks that class.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Send_Result {
	/**
	 * @param array|WP_Error $result
	 * @return array|null Decoded body of a 401 `clock_skew` answer, else null.
	 */
	public static function clock_skew_body( $result ) {
		if ( is_wp_error( $result ) || 401 !== (int) wp_remote_retrieve_response_code( $result ) ) {
			return null;
		}
		$parsed = json_decode( (string) wp_remote_retrieve_body( $result ), true );
		return ( is_array( $parsed ) && isset( $parsed['error'] ) && 'clock_skew' === $parsed['error'] ) ? $parsed : null;
	}

	/**
	 * A send counts as FAILED-BUT-RETRYABLE whenever it did not land (no 2xx)
	 * and Aopy did not reject it for good (send_rejected()). The data is kept and
	 * sent again on the retry ladder.
	 *
	 * 1.11.0 (R1-531): until then only a transport error, 429 and 5xx were
	 * retryable and every other 4xx was terminal. On 2026-11-03 Vercel answered
	 * every route with a 402 page for 5 h 24 min, and that rule flagged every
	 * order rejected and dropped storefront, opt-in and refund sends. A 402, a
	 * 408, a WAF 403 or a CDN 404 comes from something in front of Aopy and says
	 * nothing about the request, so it is retryable like a 5xx.
	 *
	 * ONE DEFINITION, deliberately. This lived privately in Aopy_Order_Tracker
	 * while Aopy_Refund_Tracker had its own weaker rule -- `is_wp_error` only --
	 * so a refund that got a 500 was marked sent and never retried, silently
	 * leaving a retracted conversion standing at the ad platforms (D-14).
	 *
	 * @param array|WP_Error $result Raw return value of any method on this class.
	 * @return bool
	 */
	public static function send_failed( $result ) {
		if ( is_wp_error( $result ) ) {
			return true;
		}
		$code = (int) wp_remote_retrieve_response_code( $result );
		return ( $code < 200 || $code >= 300 ) && ! self::send_rejected( $result );
	}

	/**
	 * A send was PERMANENTLY REJECTED: a 4xx whose JSON body says `final: true`.
	 * Only Aopy's own route sets that marker, and only on an answer the same
	 * request will always get (a revoked key, a malformed body, an unknown
	 * store). It is not retried -- but it is NOT "tracked" either (audit F23,
	 * 1.3.1): a rejected order is an explicit, repairable state with its own
	 * resend action.
	 *
	 * A bodyless or unmarked 4xx cannot carry the marker, so it is never final
	 * (R1-531). A 401 `clock_skew` stays retryable even if marked: the key is
	 * fine, only this store's clock is off, and the next send signs with the
	 * offset learned from that answer.
	 *
	 * @param array|WP_Error $result Raw return value of any method on this class.
	 * @return bool
	 */
	public static function send_rejected( $result ) {
		if ( is_wp_error( $result ) ) {
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $result );
		if ( $code < 400 || $code >= 500 || null !== self::clock_skew_body( $result ) ) {
			return false;
		}
		$parsed = json_decode( (string) wp_remote_retrieve_body( $result ), true );
		return is_array( $parsed ) && isset( $parsed['final'] ) && true === $parsed['final'];
	}

	/**
	 * The OLD (1.10.x) failure rule: transport error, 429, 5xx or clock_skew.
	 * For the command poll and its verdicts only, whose 4xx answers set the poll
	 * pace and hold no store data. Never use it for a send that holds an order,
	 * a refund, an opt-in or a storefront event: those use send_failed().
	 *
	 * @param array|WP_Error $result
	 * @return bool
	 */
	public static function server_unavailable( $result ) {
		if ( is_wp_error( $result ) ) {
			return true;
		}
		$code = (int) wp_remote_retrieve_response_code( $result );
		return ( 429 === $code || $code >= 500 || null !== self::clock_skew_body( $result ) );
	}

	/**
	 * @param array|WP_Error $result
	 * @return int|null Seconds from a Retry-After header, whole seconds or an
	 *                  HTTP-date (RFC 7231 IMF-fixdate), clamped to 1 s .. 1 day;
	 *                  null when absent or unparseable.
	 */
	public static function retry_after( $result ) {
		$value = ( ! is_wp_error( $result ) && function_exists( 'wp_remote_retrieve_header' ) ) ? wp_remote_retrieve_header( $result, 'retry-after' ) : '';
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = trim( $value );
		if ( '' !== $value && ctype_digit( $value ) ) {
			$seconds = (int) $value;
		} else {
			$at = self::http_date( $value );
			if ( null === $at ) {
				return null;
			}
			$seconds = $at - time();
		}
		return max( 1, min( $seconds, DAY_IN_SECONDS ) );
	}

	/**
	 * Parses an IMF-fixdate ("Wed, 05 Nov 2026 10:00:00 GMT"). Strict on
	 * purpose: strtotime() would read "soon" or "-5" as a time. The weekday is
	 * not checked; the date fields decide.
	 *
	 * @param string $value
	 * @return int|null Unix time, null when not an IMF-fixdate.
	 */
	private static function http_date( $value ) {
		$months = array( 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec' );
		if ( ! preg_match( '/^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), (\d{2}) ([A-Z][a-z]{2}) (\d{4}) (\d{2}):(\d{2}):(\d{2}) GMT$/', $value, $m ) ) {
			return null;
		}
		$month = array_search( $m[2], $months, true );
		if ( false === $month ) {
			return null;
		}
		$month++;
		$day  = (int) $m[1];
		$year = (int) $m[3];
		$hour = (int) $m[4];
		$min  = (int) $m[5];
		$sec  = (int) $m[6];
		if ( ! checkdate( $month, $day, $year ) || $hour > 23 || $min > 59 || $sec > 60 ) {
			return null;
		}
		return gmmktime( $hour, $min, min( $sec, 59 ), $month, $day, $year );
	}

	/**
	 * @param array|WP_Error $result
	 * @return string The `error` field of a JSON answer, '' when there is none.
	 */
	public static function error_code( $result ) {
		if ( is_wp_error( $result ) ) {
			return '';
		}
		$parsed = json_decode( (string) wp_remote_retrieve_body( $result ), true );
		return ( is_array( $parsed ) && isset( $parsed['error'] ) && is_string( $parsed['error'] ) ) ? $parsed['error'] : '';
	}

	/**
	 * Operator-readable, bounded description of a rejected response.
	 *
	 * @param array|WP_Error $result
	 * @return string
	 */
	public static function rejection_detail( $result ) {
		if ( is_wp_error( $result ) ) {
			return substr( (string) $result->get_error_message(), 0, 500 );
		}
		$code = (int) wp_remote_retrieve_response_code( $result );
		$body = (string) wp_remote_retrieve_body( $result );
		return substr( 'HTTP ' . $code . ': ' . $body, 0, 500 );
	}
}
