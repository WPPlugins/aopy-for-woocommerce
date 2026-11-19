<?php
/**
 * class-cdm-api-client.php
 *
 * Talks to Aopy's PUBLIC tracking endpoints, /api/track and
 * /api/track/identify, authenticated via the `rk_` REST-key credential class
 * (Authorization: Bearer rk_...).
 *
 * WHY A HEADER, NOT A BODY FIELD, AND WHY NO ORIGIN CHECK APPLIES HERE: the
 * `rk_` key is a real secret (only its SHA-256 hash is stored server-side,
 * shown to the merchant once) -- the OAuth-standard Bearer-header shape is
 * what every HTTP client already knows how to send. `Origin` is a
 * BROWSER-enforced header; this call originates in PHP's own process on the
 * merchant's server, so there genuinely is none to send -- Aopy's
 * validateRestKey() does not check Origin for exactly that reason (a
 * server-to-server credential has no browser to contain). This mirrors
 * Klaviyo's and Omnisend's own shipped WordPress.org plugins: both
 * authenticate outbound calls with a pasted API key and perform no Origin
 * check at all.
 *
 * FAILURE MODE: every call is best-effort from WordPress' point of view --
 * a failed send here must NEVER block or slow the customer's checkout. Errors
 * are only logged (error_log, WordPress' own honest failure surface), never
 * thrown back at the caller in a way that could interrupt order processing.
 *
 * NO CALL IN THIS CLASS RUNS IN A SHOPPER'S REQUEST (1.6.1, R3-9). Until then
 * add-to-cart, checkout and payment each made a synchronous POST with an 8 s
 * timeout inside the shopper's own request, so an Aopy slowdown added up to
 * 8 s to every add-to-cart on every store. Storefront sends now build their
 * body in Aopy_Api_Bodies (so the envelope has ONE definition) and
 * hand it to Aopy_Send_Queue, which delivers it from Action Scheduler through
 * deliver(). What still calls post() directly runs in wp-admin or in Action
 * Scheduler: the connection test, the heartbeat, the refund hook and the
 * queued/retried sends themselves.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Api_Client {

	const DEFAULT_BASE_URL = 'https://app.aopy.com';
	const TIMEOUT_SECONDS   = 8;

	/**
	 * LAST-SEND DIAGNOSTICS. Written by post(), the one funnel every outbound
	 * call in this plugin goes through, and rendered on the settings screen.
	 *
	 * Before 1.3.0 the ONLY record of a failure was an error_log line in
	 * wp-content/debug.log -- a file that is off by default on production
	 * WordPress. A merchant with a revoked key therefore had a plugin that said
	 * "Tracking is active" and sent nothing, with no surface anywhere in
	 * wp-admin that could contradict it.
	 */
	const OPTION_LAST_SEND_OK    = 'aopy_last_send_ok_at';
	const OPTION_LAST_SEND_ERROR = 'aopy_last_send_error';

	/**
	 * A successful send rewrites OPTION_LAST_SEND_OK, and a busy store sends on
	 * every add-to-cart. Re-writing a wp_options row per cart event would be a
	 * real write amplification for a purely diagnostic timestamp, so the value
	 * is refreshed at most this often. "Last successful send: 4 minutes ago" is
	 * the same answer as "37 seconds ago" for every question a merchant asks it.
	 */
	const OK_TIMESTAMP_THROTTLE_SECONDS = 60;

	/** Seconds this store's clock is behind (+) or ahead (-) of Aopy's, learned from a clock_skew 401. */
	const OPTION_CLOCK_OFFSET        = 'aopy_clock_offset';
	const MAX_CLOCK_OFFSET_SECONDS   = 86400;
	const MIN_SERVER_TIME            = 1700000000;

	/**
	 * PUBLIC (not private) so Aopy_Connect can mint the one-click `connect/plugin`
	 * URL against the same origin every outbound call already uses -- the
	 * connect flow must never invent a second source for this value.
	 *
	 * @return string
	 */
	public static function base_url() {
		$url = get_option( 'aopy_api_base_url', self::DEFAULT_BASE_URL );
		$url = is_string( $url ) && '' !== trim( $url ) ? trim( $url ) : self::DEFAULT_BASE_URL;
		return rtrim( $url, '/' );
	}

	private static function rest_key() {
		$key = get_option( 'aopy_rest_key', '' );
		return is_string( $key ) ? trim( $key ) : '';
	}

	/** @return bool True once the merchant has pasted a REST key. */
	public static function is_configured() {
		return '' !== self::rest_key();
	}

	/**
	 * POSTs a JSON body to one of Aopy's tracking endpoints, authenticated
	 * via the rk_ REST key. Returns the raw wp_remote_post() result (a
	 * WP_Error, or a response array) so callers can inspect status codes if
	 * they need to -- this class does not swallow the outcome, it only
	 * guarantees the outcome is never fatal to the caller.
	 *
	 * @param string $path '/api/track' or '/api/track/identify'.
	 * @param array  $body Already-shaped wire body (see Aopy_Order_Tracker /
	 *                     Aopy_Cart_Tracker for the exact shapes sent).
	 * @return array|WP_Error
	 */
	private static function post( $path, $body ) {
		if ( ! self::is_configured() ) {
			$error = new WP_Error( 'aopy_not_configured', 'Aopy: REST key is not configured (Settings > Aopy).' );
			self::record_failure( $path, $error->get_error_message() );
			return $error;
		}

		$json     = (string) wp_json_encode( $body );
		$response = self::send_with_skew_retry( 'POST', $path, $json );

		if ( is_wp_error( $response ) ) {
			self::log_error( $path, $response->get_error_message() );
			self::record_failure( $path, $response->get_error_message() );
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 400 ) {
			$detail = 'HTTP ' . $code . ': ' . wp_remote_retrieve_body( $response );
			self::log_error( $path, $detail );
			self::record_failure( $path, $detail );
			return $response;
		}

		self::record_success();

		return $response;
	}

	/**
	 * One signed request, resent once re-signed when Aopy answers 401 clock_skew.
	 *
	 * A store with a wrong clock is told the server's time. The offset is learned
	 * and the SAME bytes are resent once; a still-failing or unusable answer is
	 * returned as is and stays retryable (send_failed).
	 *
	 * @param string $method 'POST' or 'GET'.
	 * @param string $path   Endpoint path.
	 * @param string $json   The exact body bytes to send and sign ('' for a GET).
	 * @return array|WP_Error
	 */
	private static function send_with_skew_retry( $method, $path, $json ) {
		$response   = self::send_signed( $method, $path, $json );
		$server_now = self::clock_skew_server_time( $response );
		if ( null !== $server_now ) {
			$offset = $server_now - time();
			if ( self::clock_offset() !== $offset ) {
				update_option( self::OPTION_CLOCK_OFFSET, $offset, false );
			}
			$response = self::send_signed( $method, $path, $json );
		}
		return $response;
	}

	/**
	 * One signed request, stamped with the store clock plus the learned offset.
	 * A GET signs "<ts>." (an empty body), exactly what the server verifies.
	 *
	 * @param string $method 'POST' or 'GET'.
	 * @param string $path   Endpoint path.
	 * @param string $json   The exact body bytes to send and sign.
	 * @return array|WP_Error
	 */
	private static function send_signed( $method, $path, $json ) {
		// X-Aopy-Site-Url (1.9.0): which site sends this, so Aopy can refuse a
		// cloned site (a staging copy carrying the live key) on the command
		// routes instead of letting it take the live store's coupons.
		$auth = array_merge(
			array(
				'Authorization'   => 'Bearer ' . self::rest_key(),
				'X-Aopy-Site-Url' => home_url(),
			),
			self::signature_headers( self::rest_key(), (string) self::server_now(), $json )
		);
		if ( 'GET' === $method ) {
			return wp_remote_get(
				self::base_url() . $path,
				array(
					'timeout' => self::TIMEOUT_SECONDS,
					'headers' => $auth,
				)
			);
		}
		return wp_remote_post(
			self::base_url() . $path,
			array(
				'timeout' => self::TIMEOUT_SECONDS,
				'headers' => array_merge( array( 'Content-Type' => 'application/json' ), $auth ),
				'body'    => $json,
			)
		);
	}

	/** @return int Seconds to add to this store's clock to match Aopy's; 0 until a correction. */
	private static function clock_offset() {
		$value = get_option( self::OPTION_CLOCK_OFFSET, 0 );
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/** @return int Aopy's clock as best this store knows it: local time plus the learned offset. */
	public static function server_now() {
		return time() + self::clock_offset();
	}

	/**
	 * The server's clock from a clock_skew answer, or null when the answer is not
	 * one or its `now` cannot be trusted: not an integer, before 2023, or more than
	 * 24 h from this store's clock (a bad value must never move every signature).
	 *
	 * @param array|WP_Error $result
	 * @return int|null
	 */
	private static function clock_skew_server_time( $result ) {
		$parsed = Aopy_Send_Result::clock_skew_body( $result );
		if ( null === $parsed || ! isset( $parsed['now'] ) || ! is_int( $parsed['now'] ) ) {
			return null;
		}
		$now = $parsed['now'];
		if ( $now < self::MIN_SERVER_TIME || abs( $now - time() ) > self::MAX_CLOCK_OFFSET_SECONDS ) {
			return null;
		}
		return $now;
	}

	/**
	 * Request signing (PLAN-v3 L01-T9, contract agreed with the server side
	 * 2026-10-03): v1 = hex HMAC-SHA256 over "<unix seconds>.<raw body>", keyed
	 * with the hex SHA-256 of the rk_ key -- the value the server already keeps
	 * (tracking_keys.rest_key_hash), so no second secret is ever distributed.
	 * The server refuses a timestamp more than 300 s off, so a captured request
	 * cannot be replayed later.
	 *
	 * @param string $rest_key The rk_ key, as sent in the Bearer header.
	 * @param string $ts       Unix seconds.
	 * @param string $json     The exact body bytes sent.
	 * @return array Two headers.
	 */
	public static function signature_headers( $rest_key, $ts, $json ) {
		$key = hash( 'sha256', $rest_key );
		return array(
			'X-Aopy-Timestamp' => $ts,
			'X-Aopy-Signature' => 'v1=' . hash_hmac( 'sha256', $ts . '.' . $json, $key ),
		);
	}

	/**
	 * Posts an already-built body. Called by Aopy_Send_Queue from inside an
	 * Action Scheduler action, never from a shopper's request.
	 *
	 * @param string $path Endpoint path.
	 * @param array  $body Body built by one of the *_body() methods.
	 * @return array|WP_Error
	 */
	public static function deliver( $path, $body ) {
		return self::post( $path, $body );
	}

	/** The answer rules live in Aopy_Send_Result; kept here because every send path asks this class. */
	public static function send_failed( $result ) {
		return Aopy_Send_Result::send_failed( $result );
	}

	/** @see Aopy_Send_Result::send_rejected() */
	public static function send_rejected( $result ) {
		return Aopy_Send_Result::send_rejected( $result );
	}

	/**
	 * @return string|null ISO-8601 timestamp of the last successful send, or
	 *                     null when this store has never had one.
	 */
	public static function last_send_ok_at() {
		$value = get_option( self::OPTION_LAST_SEND_OK, '' );
		return ( is_string( $value ) && '' !== $value ) ? $value : null;
	}

	/**
	 * @return string|null Human-readable last failure, or null when the last
	 *                     send succeeded.
	 */
	public static function last_send_error() {
		$value = get_option( self::OPTION_LAST_SEND_ERROR, '' );
		return ( is_string( $value ) && '' !== $value ) ? $value : null;
	}

	private static function record_success() {
		// Clearing the stored error is the point: a merchant who fixes a bad
		// key must see the red state go away on the next real event, not keep
		// reading a failure that no longer applies.
		if ( '' !== (string) get_option( self::OPTION_LAST_SEND_ERROR, '' ) ) {
			update_option( self::OPTION_LAST_SEND_ERROR, '', false );
		}

		$previous = self::last_send_ok_at();
		if ( $previous ) {
			$previous_ts = strtotime( $previous );
			if ( $previous_ts && ( time() - $previous_ts ) < self::OK_TIMESTAMP_THROTTLE_SECONDS ) {
				return;
			}
		}
		update_option( self::OPTION_LAST_SEND_OK, gmdate( 'c' ), false );
	}

	/**
	 * @param string $path
	 * @param string $message
	 */
	private static function record_failure( $path, $message ) {
		// Truncated: a 4xx body from a validation failure can be kilobytes of
		// Zod issues, and this row is read by a settings page, not a debugger.
		$stored = sprintf( '%s -- %s: %s', gmdate( 'c' ), $path, substr( (string) $message, 0, 500 ) );
		update_option( self::OPTION_LAST_SEND_ERROR, $stored, false );
	}

	/**
	 * Links an anonymous visitor id to a real email -- mirrors
	 * POST /api/track/identify's identifySchema exactly (aid/email/
	 * firstName/lastName/phone/customFields/c).
	 *
	 * THE CONSENT STATE IS PASSED IN, NEVER ASSUMED (1.3.0). This method used
	 * to hardcode `c: 'granted'`, which was defensible only while the caller
	 * had already gated on a grant. It no longer has -- checkout identification
	 * now runs on every checkout and states the shopper's real answer, and
	 * Aopy's own isIdentifyAllowed() applies the organization's consent mode to
	 * it. Hardcoding a grant here would have turned that server-side gate into
	 * a rubber stamp for people who never agreed to anything.
	 *
	 * @param string $aid     Per-order/per-session anonymous id.
	 * @param string $email   Customer email.
	 * @param array  $extra   Optional firstName/lastName/phone/customFields.
	 * @param string $consent granted|denied|unknown (Aopy_Consent::state()).
	 * @return array|WP_Error
	 */
	public static function identify( $aid, $email, $extra, $consent ) {
		return self::post( '/api/track/identify', Aopy_Api_Bodies::identify_body( $aid, $email, $extra, $consent ) );
	}

	/**
	 * Sends a completed order to Aopy's MONEY-ADJACENT order confirmation
	 * endpoint -- mirrors POST /api/track/order-confirm's `.strict()`
	 * orderConfirmSchema EXACTLY (orderId/currency/total/customerEmail/
	 * customerPhone/customerFirstName/customerLastName/lineItems/
	 * clientIpAddress/clientUserAgent/storeUrl/placedAt/aid/consent).
	 *
	 * Still a DIFFERENT wire shape from track()'s { aid, events, c } envelope,
	 * and the two must never share a body-builder: this endpoint has no
	 * `c`/`event`/`properties` fields, spells consent `consent`, and being
	 * `.strict()` it 400s on any unrecognized key -- a shared builder would
	 * lose a real order to a field name that is right on the other rail.
	 * `aid` IS accepted here as of the 2026-08-17 server-rail change, and is
	 * what stitches the purchase onto the browsing that preceded it; it is
	 * omitted entirely when the order carries no frozen visit id.
	 *
	 * Authenticated the same way as every other call in this class (Bearer
	 * rk_... via self::post(), no Origin header sent or required -- see this
	 * file's own header for why that is correct for a server-to-server PHP
	 * call).
	 *
	 * @param array $body Already-shaped per Aopy_Order_Tracker::build_order_confirm_body().
	 * @return array|WP_Error
	 */
	public static function track_order( $body ) {
		return self::post( '/api/track/order-confirm', $body );
	}

	/**
	 * Sends a refund to Aopy's refund endpoint -- mirrors POST
	 * /api/track/order-refund's `.strict()` orderRefundSchema exactly
	 * (orderId/refundId/currency/refundedAmount/remainingValue/customerEmail/
	 * refundedAt/storeUrl/aid/consent). Authenticated identically to every
	 * other call here.
	 *
	 * Without this a refunded order stayed a conversion forever: the merchant's
	 * Google Ads and GA4 reporting kept counting a sale that had been given
	 * back, so ROAS overstated by the whole refund rate.
	 *
	 * @param array $body Already-shaped per Aopy_Refund_Tracker.
	 * @return array|WP_Error
	 */
	public static function track_refund( $body ) {
		return self::post( '/api/track/order-refund', $body );
	}

	/**
	 * Public failure surface for callers OUTSIDE this class that need to
	 * record a send-related failure in the same place and format as this
	 * client's own transport errors -- notably Aopy_Retry, which reports a
	 * retry chain giving up. Keeping one logging surface means a merchant
	 * grepping debug.log for "[Aopy]" finds every failure, not the
	 * subset that happened to originate inside this file.
	 *
	 * @param string $path
	 * @param string $message
	 */
	public static function log_failure( $path, $message ) {
		self::log_error( $path, $message );
	}

	/**
	 * Reports this installation to Aopy -- versions, HPOS state, consent-API
	 * state, opt-in state, last successful send.
	 *
	 * WHY THE PLUGIN VOLUNTEERS THIS: the merchant-facing side of the
	 * integration lives in the Aopy dashboard, which until now could not tell a
	 * store that had never installed the plugin from one where it was installed
	 * and silently failing. Support had no way to answer "is it running?"
	 * without asking the merchant to read a log file.
	 *
	 * @param array $body Already-shaped per Aopy_Heartbeat::build_body().
	 * @return array|WP_Error
	 */
	public static function heartbeat( $body ) {
		return self::post( '/api/track/plugin-heartbeat', $body );
	}

	/**
	 * Asks Aopy for this store's next command (1.9.0, Aopy_Commands). Signed
	 * like every other call. Deliberately NOT through post(): its answer never
	 * touches the last-send diagnostics, because a server that does not have the
	 * route yet answers 404 and that must not paint the settings screen red on
	 * a store whose orders are all arriving.
	 *
	 * @return array|WP_Error
	 */
	public static function poll_commands() {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'aopy_not_configured', 'Aopy: REST key is not configured (Settings > Aopy).' );
		}
		return self::send_with_skew_retry( 'GET', '/api/track/plugin-commands', '' );
	}

	/**
	 * Reports what this store did with one command. Same diagnostics rule as
	 * poll_commands().
	 *
	 * @param array $body { id, accepted[], rejected[], skipped[] }.
	 * @return array|WP_Error
	 */
	public static function post_command_result( $body ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'aopy_not_configured', 'Aopy: REST key is not configured (Settings > Aopy).' );
		}
		return self::send_with_skew_retry( 'POST', '/api/track/plugin-commands/result', (string) wp_json_encode( $body ) );
	}

	private static function log_error( $path, $message ) {
		// WordPress has no built-in Sentry-equivalent; error_log (visible in
		// wp-content/debug.log with WP_DEBUG_LOG) is the standard, honest
		// plugin-failure surface -- never silent, never thrown into the
		// customer-facing checkout flow.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( sprintf( '[Aopy] %s failed: %s', $path, $message ) );
	}
}
