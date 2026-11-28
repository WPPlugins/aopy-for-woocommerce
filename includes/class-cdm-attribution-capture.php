<?php
/**
 * class-cdm-attribution-capture.php
 *
 * The click ids, the Meta cookies and the GA4 ids of the CURRENT request:
 * captured into the WooCommerce session on each page view and read back at
 * checkout. Moved out of class-cdm-attribution.php (1.15.2) with no change;
 * that file's header explains why capture is gated and where consent is
 * decided, and Aopy_Attribution keeps the constants and the public names.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Attribution_Capture {

	/**
	 * Records click ids present on the CURRENT request into the WooCommerce
	 * session, so they survive the visitor's journey from the ad landing page
	 * to the checkout that happens several pageviews later.
	 *
	 * LAST-CLICK WINS: a visitor who arrives from a Google ad, leaves, then
	 * returns from a Facebook ad and buys is a Facebook conversion by every
	 * ad platform's own attribution model. Each captured param therefore
	 * overwrites its previous value rather than being preserved first-touch.
	 */
	public static function capture_from_request() {
		if ( is_admin() || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}

		// OBSERVE FIRST, THEN GATE -- and they are two different questions.
		//
		// This hook runs on EVERY front-end page load, which makes it the
		// plugin's highest-frequency consent observation point by a wide
		// margin: a shopper who grants, browses, then revokes without ever
		// adding to cart or reaching checkout is seen HERE and nowhere else.
		// sync() is what delivers that withdrawal to Aopy, once per session, so
		// it must run before any early return -- a gate that returns first
		// leaves the shopper's stale "yes" on file forever, which is the exact
		// class 1.2.2 fixed and this reordering must not reopen.
		Aopy_Consent::sync( Aopy_Attribution::session_aid() );

		// STORING an advertising identifier is the marketing category, and this
		// one stays fail-closed: a click id exists to be shipped to Meta,
		// Google or TikTok and has no other use. No consent plugin, or no
		// marketing grant, means it is not recorded at all -- not recorded and
		// then withheld. See class-cdm-attribution.php's header for why that is less crippling
		// than it looks (_fbc covers the consented case via the merchant's own
		// pixel, whose own CMP already governs it).
		if ( ! Aopy_Consent::is_click_id_capture_allowed() ) {
			return;
		}

		$existing = WC()->session->get( Aopy_Attribution::SESSION_KEY );
		$captured = is_array( $existing ) ? $existing : array();
		$changed  = false;

		foreach ( Aopy_Attribution::CLICK_ID_PARAMS as $param ) {
			// Reading an attribution query param is not a form submission --
			// there is no nonce to verify, and the value is sanitized and
			// length-capped immediately below before any storage.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( ! isset( $_GET[ $param ] ) ) {
				continue;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$value = sanitize_text_field( wp_unslash( $_GET[ $param ] ) );
			if ( '' === $value ) {
				continue;
			}
			// Hard cap: a click id is an opaque token well under 512 chars.
			// A longer value is someone probing, not an ad click, and must
			// never reach a session store or an outbound request body.
			$value = substr( $value, 0, 512 );

			if ( ! isset( $captured[ $param ] ) || $captured[ $param ] !== $value ) {
				$captured[ $param ] = $value;
				$changed            = true;
				if ( ! isset( $captured[ Aopy_Attribution::CAPTURED_AT_KEY ] ) || ! is_array( $captured[ Aopy_Attribution::CAPTURED_AT_KEY ] ) ) {
					$captured[ Aopy_Attribution::CAPTURED_AT_KEY ] = array();
				}
				$captured[ Aopy_Attribution::CAPTURED_AT_KEY ][ $param ] = (int) round( microtime( true ) * 1000 );
				// 1.15.5 (R1-1037): every Google kind is kept here, each with its
				// own time. The one Google id that leaves the plugin is chosen when
				// the attribution is read (merge_click_ids), gclid first. One URL
				// can carry gclid AND gbraid; deleting the others at capture kept
				// the gbraid and lost the gclid.
			}
		}

		if ( $changed ) {
			WC()->session->set( Aopy_Attribution::SESSION_KEY, $captured );
		}
	}

	/**
	 * The full attribution picture for the CURRENT request: click ids banked
	 * in the session, plus the Meta cookies as they stand right now.
	 *
	 * @return array
	 */
	public static function current() {
		$attribution = array();

		// Same marketing gate capture_from_request() applies. Reading _fbp/_fbc
		// out of the merchant's own pixel cookies and forwarding them to Aopy is
		// still US processing an advertising identifier, and gating only the
		// capture side while this one stayed open would have made the gate
		// decorative for every store whose Meta Pixel writes cookies of its own.
		if ( Aopy_Consent::is_click_id_capture_allowed() ) {
			if ( function_exists( 'WC' ) && WC()->session ) {
				$stored = WC()->session->get( Aopy_Attribution::SESSION_KEY );
				if ( is_array( $stored ) ) {
					$attribution = $stored;
				}
			}
			$attribution = self::merge_click_ids( $attribution, self::tracker_cookie_click_ids() );

			foreach ( Aopy_Attribution::META_COOKIES as $cookie ) {
				if ( empty( $_COOKIE[ $cookie ] ) ) {
					continue;
				}
				$value = sanitize_text_field( wp_unslash( $_COOKIE[ $cookie ] ) );
				if ( '' !== $value ) {
					$attribution[ $cookie ] = substr( $value, 0, 512 );
				}
			}
		}

		// GA4 identity (W4, audit F05). `_ga` is written by the merchant's own
		// gtag under the STATISTICS category, not marketing: it names a browser
		// to the merchant's own analytics property. Without it Aopy sends NO
		// GA4 purchase at all -- the server never fabricates a client id, since
		// a fabricated one is a phantom user in the merchant's reports. Read
		// under the statistics grant, independently of the marketing gate above.
		if ( Aopy_Consent::STATE_GRANTED === Aopy_Consent::state() ) {
			$client_id = self::ga4_client_id_from_cookie();
			if ( null !== $client_id ) {
				$attribution['_ga'] = $client_id;
				$session_id = self::ga4_session_id_from_cookies();
				if ( null !== $session_id ) {
					$attribution['_ga_sid'] = $session_id;
				}
			}
		}

		return $attribution;
	}

	/**
	 * Click ids the storefront tracker banked in its `_cdm_attr` cookie.
	 *
	 * capture_from_request() sees the ad's landing URL on the very request that
	 * shows the cookie banner, so a shopper who accepts on that first page never
	 * has the click in the session: the URL was read before the grant existed.
	 * The tracker writes `_cdm_attr` only once it may collect, which is after
	 * that grant. Seen live 2026-10-03 (TasteWP store, order 19): gclid in the
	 * landing URL and in `_cdm_attr`, marketing granted, no `_aopy_attribution`.
	 * Callers keep the marketing gate; this only parses.
	 *
	 * @return array Click ids plus their `ts` capture instants, or an empty array.
	 */
	private static function tracker_cookie_click_ids() {
		if ( empty( $_COOKIE[ Aopy_Attribution::TRACKER_ATTRIBUTION_COOKIE ] ) || ! is_string( $_COOKIE[ Aopy_Attribution::TRACKER_ATTRIBUTION_COOKIE ] ) ) {
			return array();
		}
		// Sanitized field by field below, after the JSON decode.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw = wp_unslash( $_COOKIE[ Aopy_Attribution::TRACKER_ATTRIBUTION_COOKIE ] );
		if ( strlen( $raw ) > 4096 ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		$times = ( isset( $decoded[ Aopy_Attribution::CAPTURED_AT_KEY ] ) && is_array( $decoded[ Aopy_Attribution::CAPTURED_AT_KEY ] ) ) ? $decoded[ Aopy_Attribution::CAPTURED_AT_KEY ] : array();
		$out   = array();
		foreach ( Aopy_Attribution::CLICK_ID_PARAMS as $param ) {
			if ( ! isset( $decoded[ $param ] ) || ! is_string( $decoded[ $param ] ) ) {
				continue;
			}
			$value = substr( sanitize_text_field( $decoded[ $param ] ), 0, 512 );
			if ( '' === $value ) {
				continue;
			}
			$out[ $param ] = $value;
			// The cookie is the visitor's to edit: a capture instant outside
			// [now - 90 days, now + 5 min] is not trusted, or a planted future
			// `ts` would pin one click over every real one for the cookie's life.
			$now_ms = (int) round( microtime( true ) * 1000 );
			if ( isset( $times[ $param ] ) && is_numeric( $times[ $param ] ) ) {
				$at = (int) $times[ $param ];
				if ( $at >= $now_ms - 90 * DAY_IN_SECONDS * 1000 && $at <= $now_ms + 300000 ) {
					$out[ Aopy_Attribution::CAPTURED_AT_KEY ][ $param ] = $at;
				}
			}
		}
		return $out;
	}

	/**
	 * Session click ids plus the tracker's, the newer capture winning per id,
	 * and still ONE Google click per conversion: the strongest kind present
	 * (gclid, then gbraid, then wbraid: the order of GOOGLE_CLICK_PARAMS), never
	 * the newest across kinds (R1-1037), unless it is aged (see below). Within
	 * one kind the newest wins.
	 *
	 * The session may hold several Google kinds since 1.15.5, so the Google
	 * choice runs on the session-only path too.
	 *
	 * @param array $session From the WooCommerce session (may hold _fbp/_fbc too).
	 * @param array $cookie  From tracker_cookie_click_ids().
	 * @return array
	 */
	private static function merge_click_ids( $session, $cookie ) {
		$merged = $session;
		if ( ! empty( $cookie ) ) {
			$session_time = ( isset( $session[ Aopy_Attribution::CAPTURED_AT_KEY ] ) && is_array( $session[ Aopy_Attribution::CAPTURED_AT_KEY ] ) ) ? $session[ Aopy_Attribution::CAPTURED_AT_KEY ] : array();
			$cookie_time  = isset( $cookie[ Aopy_Attribution::CAPTURED_AT_KEY ] ) ? $cookie[ Aopy_Attribution::CAPTURED_AT_KEY ] : array();
			foreach ( Aopy_Attribution::CLICK_ID_PARAMS as $param ) {
				if ( ! isset( $cookie[ $param ] ) ) {
					continue;
				}
				$cookie_at  = isset( $cookie_time[ $param ] ) ? (int) $cookie_time[ $param ] : 0;
				$session_at = isset( $session_time[ $param ] ) ? (int) $session_time[ $param ] : 0;
				if ( isset( $session[ $param ] ) && $cookie_at <= $session_at ) {
					continue;
				}
				$merged[ $param ] = $cookie[ $param ];
				if ( $cookie_at > 0 ) {
					$merged[ Aopy_Attribution::CAPTURED_AT_KEY ][ $param ] = $cookie_at;
				}
			}
		}

		// A Google id with no usable capture time, or older than 90 days, is
		// demoted: it loses to any fresher id of another kind (an aged gclid can
		// no longer be credited, 1.15.4 sent the fresher one) and, alone, is sent
		// as before. 90 days is the longest Google conversion window we know of;
		// not verified against Google's docs.
		$oldest  = (int) round( microtime( true ) * 1000 ) - 90 * DAY_IN_SECONDS * 1000;
		$present = array();
		$fresh   = array();
		foreach ( Aopy_Attribution::GOOGLE_CLICK_PARAMS as $param ) {
			if ( ! isset( $merged[ $param ] ) ) {
				continue;
			}
			$present[] = $param;
			$at        = isset( $merged[ Aopy_Attribution::CAPTURED_AT_KEY ][ $param ] ) ? (int) $merged[ Aopy_Attribution::CAPTURED_AT_KEY ][ $param ] : 0;
			if ( $at >= $oldest ) {
				$fresh[] = $param;
			}
		}
		$pool = empty( $fresh ) ? $present : $fresh;
		$keep = empty( $pool ) ? null : $pool[0];
		if ( null !== $keep ) {
			foreach ( Aopy_Attribution::GOOGLE_CLICK_PARAMS as $param ) {
				if ( $param !== $keep ) {
					unset( $merged[ $param ], $merged[ Aopy_Attribution::CAPTURED_AT_KEY ][ $param ] );
				}
			}
		}
		return $merged;
	}

	/**
	 * `_ga` = GA1.1.<X>.<Y>; the Measurement Protocol client id is "X.Y".
	 *
	 * @return string|null
	 */
	public static function ga4_client_id_from_cookie() {
		if ( empty( $_COOKIE['_ga'] ) ) {
			return null;
		}
		$raw   = sanitize_text_field( wp_unslash( $_COOKIE['_ga'] ) );
		$parts = explode( '.', $raw );
		if ( count( $parts ) < 4 || '' === $parts[2] || '' === $parts[3] ) {
			return null;
		}
		$client_id = $parts[2] . '.' . $parts[3];
		return preg_match( '/^[0-9]{1,20}\.[0-9]{1,20}$/', $client_id ) ? $client_id : null;
	}

	/**
	 * `_ga_<container>` = GS1.1.<sid>.<n>... (older gtag) or GS2.1.s<sid>$o<n>...
	 * (2025+ gtag). The container id is unknown to this plugin, so the cookie
	 * jar is scanned by prefix; the first parseable one wins.
	 *
	 * @return string|null
	 */
	public static function ga4_session_id_from_cookies() {
		foreach ( $_COOKIE as $name => $raw ) {
			if ( ! is_string( $name ) || 0 !== strpos( $name, '_ga_' ) || ! is_string( $raw ) ) {
				continue;
			}
			$parts = explode( '.', sanitize_text_field( wp_unslash( $raw ) ) );
			if ( count( $parts ) < 3 ) {
				continue;
			}
			$third = $parts[2];
			if ( 'GS2' === $parts[0] && 's' === substr( $third, 0, 1 ) ) {
				$dollar = strpos( $third, '$' );
				$third  = false === $dollar ? substr( $third, 1 ) : substr( $third, 1, $dollar - 1 );
			}
			if ( preg_match( '/^[0-9]{6,20}$/', $third ) ) {
				return $third;
			}
		}
		return null;
	}
}
