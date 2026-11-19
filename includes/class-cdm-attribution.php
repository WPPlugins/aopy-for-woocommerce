<?php
/**
 * class-cdm-attribution.php
 *
 * Captures the ad-attribution signals and the CONSENT DECISION at the moment
 * the customer's browser is actually present, and freezes both onto the order
 * so they can be read back later from a context where no browser exists.
 *
 * ============================================================================
 * WHY THIS CLASS HAD TO EXIST (2026-08-12)
 * ============================================================================
 * The order tracker used to send its conversion from
 * woocommerce_checkout_order_processed, which runs inside the customer's own
 * page request -- so calling wp_has_consent() there read the right person's
 * cookies by accident. That hook fires BEFORE payment (WooCommerce issue
 * #28113), so the conversion moved to woocommerce_payment_complete /
 * woocommerce_order_status_processing.
 *
 * Those hooks routinely run with NO customer browser attached:
 *   - a gateway IPN/webhook callback (Stripe, PayPal, Netopia) is a
 *     server-to-server POST from the gateway -- $_COOKIE is the GATEWAY's,
 *     which is to say empty;
 *   - an admin marking an order Processing in wp-admin runs as the ADMIN,
 *     so wp_has_consent() would read the STAFF MEMBER's consent cookie to
 *     decide whether a CUSTOMER's personal data may be sent to Meta;
 *   - WP-Cron / WP-CLI have no cookies at all.
 *
 * Evaluating consent there would therefore be either wrong (staff cookie
 * decides for a customer) or catastrophically fail-closed (IPN callbacks have
 * no cookies, and that is how most card payments confirm -- every one of them
 * would silently drop its conversion). Neither failure is visible from the
 * outside: orders keep completing, and the ad platforms simply never hear.
 *
 * So consent is decided ONCE, at checkout, in the customer's own request, and
 * stored on the order as an immutable record. Everything downstream reads the
 * frozen decision. It is also better GDPR hygiene than re-deriving it: the
 * order carries a per-order audit trail of exactly what the visitor had
 * consented to at the moment they bought.
 *
 * ============================================================================
 * WHY _fbc/_fbp ARE READ FROM COOKIES RATHER THAN BUILT FROM `fbclid`
 * ============================================================================
 * The obvious approach -- grab `fbclid` off the landing URL and stash it for
 * later -- forces a storage write on a visitor who has not consented yet (the
 * banner appears on that same first pageview), which is the exact thing
 * ePrivacy consent governs. Rather than store pre-consent, this class reads
 * the `_fbc`/`_fbp` cookies the merchant's OWN Meta Pixel writes. Meta's pixel
 * derives `_fbc` from `fbclid` itself, and the merchant's consent-management
 * platform already gates whether that pixel runs at all. So a consented
 * visitor has `_fbc` and we forward it; a non-consented visitor has no cookie
 * and there is nothing to forward. The consent decision stays where it
 * belongs -- with the merchant's CMP -- and this plugin never has to store an
 * identifier before permission exists.
 *
 * Raw click ids ARE captured from the URL, but only when consent is ALREADY
 * granted on that request (a returning visitor, or a CMP configured to grant
 * by default outside the EU). Fail-closed, consistent with Aopy_Consent.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Attribution {

	/** WooCommerce session key holding captured click ids for this visit. */
	const SESSION_KEY = 'aopy_attribution';

	/** Frozen-at-checkout attribution payload (array). */
	const ORDER_META_ATTRIBUTION = '_aopy_attribution';

	/**
	 * Frozen-at-checkout consent decision.
	 *
	 * 1.2.2 and earlier wrote 'yes' | 'no' here. 1.3.0 writes the real
	 * three-valued state -- granted | denied | unknown -- because 'no' was
	 * conflating "this shopper refused" with "nobody ever asked", and those two
	 * are answered differently by Aopy's consent ledger. order_consent_state()
	 * reads the legacy values back, so orders placed before the upgrade keep
	 * meaning exactly what they meant when they were written.
	 */
	const ORDER_META_CONSENT = '_aopy_consent';

	/** {an, ad, pz} frozen at checkout beside ORDER_META_CONSENT (2026-09-07). */
	const ORDER_META_CONSENT_PURPOSES = '_aopy_consent_purposes';

	/** The WooCommerce session id this order was placed under. */
	const ORDER_META_AID = '_aopy_aid';

	/**
	 * Click-id query params worth forwarding, one per ad platform. Each maps
	 * to a real field an ad platform's conversion API accepts -- never a
	 * speculative "might be useful later" list, because every value here ends
	 * up as personal data transmitted to a third party.
	 *
	 * gbraid/wbraid are Google's iOS-privacy-era replacements for gclid; they
	 * arrive INSTEAD of gclid, never alongside, so all three are captured.
	 */
	const CLICK_ID_PARAMS = array( 'fbclid', 'gclid', 'gbraid', 'wbraid', 'ttclid' );

	/**
	 * The three Google click ids are ALTERNATIVES for one click, and Google
	 * rejects an upload carrying two of them. A newly captured one replaces the
	 * others (Aopy tracking repair W4, 2026-09-07, audit F10).
	 */
	const GOOGLE_CLICK_PARAMS = array( 'gclid', 'gbraid', 'wbraid' );

	/** Meta Pixel's own first-party cookies -- see this file's header. */
	const META_COOKIES = array( '_fbp', '_fbc' );

	/**
	 * Session-scoped key: capture instant (ms since epoch) per click id, so
	 * the server can tell which of several banked clicks is the newest.
	 */
	const CAPTURED_AT_KEY = 'ts';

	/** cdm.js's own click-id cookie (CONFIG.ATTRIBUTION_COOKIE); same `ts` shape as the session. */
	const TRACKER_ATTRIBUTION_COOKIE = '_cdm_attr';

	public static function init() {
		// `wp` runs on front-end page requests once the query is resolved and
		// WooCommerce's session is available. Not admin, not REST, not cron.
		add_action( 'wp', array( __CLASS__, 'capture_from_request' ) );
	}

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
		Aopy_Consent::sync( self::session_aid() );

		// STORING an advertising identifier is the marketing category, and this
		// one stays fail-closed: a click id exists to be shipped to Meta,
		// Google or TikTok and has no other use. No consent plugin, or no
		// marketing grant, means it is not recorded at all -- not recorded and
		// then withheld. See this file's header for why that is less crippling
		// than it looks (_fbc covers the consented case via the merchant's own
		// pixel, whose own CMP already governs it).
		if ( ! Aopy_Consent::is_click_id_capture_allowed() ) {
			return;
		}

		$existing = WC()->session->get( self::SESSION_KEY );
		$captured = is_array( $existing ) ? $existing : array();
		$changed  = false;

		foreach ( self::CLICK_ID_PARAMS as $param ) {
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
				if ( ! isset( $captured[ self::CAPTURED_AT_KEY ] ) || ! is_array( $captured[ self::CAPTURED_AT_KEY ] ) ) {
					$captured[ self::CAPTURED_AT_KEY ] = array();
				}
				$captured[ self::CAPTURED_AT_KEY ][ $param ] = (int) round( microtime( true ) * 1000 );
				// ONE Google click per conversion: the newest replaces the rest.
				if ( in_array( $param, self::GOOGLE_CLICK_PARAMS, true ) ) {
					foreach ( self::GOOGLE_CLICK_PARAMS as $other ) {
						if ( $other !== $param ) {
							unset( $captured[ $other ], $captured[ self::CAPTURED_AT_KEY ][ $other ] );
						}
					}
				}
			}
		}

		if ( $changed ) {
			WC()->session->set( self::SESSION_KEY, $captured );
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
				$stored = WC()->session->get( self::SESSION_KEY );
				if ( is_array( $stored ) ) {
					$attribution = $stored;
				}
			}
			$attribution = self::merge_click_ids( $attribution, self::tracker_cookie_click_ids() );

			foreach ( self::META_COOKIES as $cookie ) {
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
		if ( empty( $_COOKIE[ self::TRACKER_ATTRIBUTION_COOKIE ] ) || ! is_string( $_COOKIE[ self::TRACKER_ATTRIBUTION_COOKIE ] ) ) {
			return array();
		}
		// Sanitized field by field below, after the JSON decode.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw = wp_unslash( $_COOKIE[ self::TRACKER_ATTRIBUTION_COOKIE ] );
		if ( strlen( $raw ) > 4096 ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		$times = ( isset( $decoded[ self::CAPTURED_AT_KEY ] ) && is_array( $decoded[ self::CAPTURED_AT_KEY ] ) ) ? $decoded[ self::CAPTURED_AT_KEY ] : array();
		$out   = array();
		foreach ( self::CLICK_ID_PARAMS as $param ) {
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
					$out[ self::CAPTURED_AT_KEY ][ $param ] = $at;
				}
			}
		}
		return $out;
	}

	/**
	 * Session click ids plus the tracker's, the newer capture winning per id,
	 * and still ONE Google click (the newest) per conversion.
	 *
	 * @param array $session From the WooCommerce session (may hold _fbp/_fbc too).
	 * @param array $cookie  From tracker_cookie_click_ids().
	 * @return array
	 */
	private static function merge_click_ids( $session, $cookie ) {
		if ( empty( $cookie ) ) {
			return $session;
		}
		$merged       = $session;
		$session_time = ( isset( $session[ self::CAPTURED_AT_KEY ] ) && is_array( $session[ self::CAPTURED_AT_KEY ] ) ) ? $session[ self::CAPTURED_AT_KEY ] : array();
		$cookie_time  = isset( $cookie[ self::CAPTURED_AT_KEY ] ) ? $cookie[ self::CAPTURED_AT_KEY ] : array();
		foreach ( self::CLICK_ID_PARAMS as $param ) {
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
				$merged[ self::CAPTURED_AT_KEY ][ $param ] = $cookie_at;
			}
		}

		$google = array();
		foreach ( self::GOOGLE_CLICK_PARAMS as $param ) {
			if ( isset( $merged[ $param ] ) ) {
				$google[ $param ] = isset( $merged[ self::CAPTURED_AT_KEY ][ $param ] ) ? (int) $merged[ self::CAPTURED_AT_KEY ][ $param ] : 0;
			}
		}
		if ( count( $google ) > 1 ) {
			// Newest wins; a tie goes to the first in GOOGLE_CLICK_PARAMS order.
			// An explicit loop, not arsort(): PHP 7.4's sort is not stable.
			$keep = null;
			foreach ( $google as $param => $at ) {
				if ( null === $keep || $at > $google[ $keep ] ) {
					$keep = $param;
				}
			}
			foreach ( array_keys( $google ) as $param ) {
				if ( $param !== $keep ) {
					unset( $merged[ $param ], $merged[ self::CAPTURED_AT_KEY ][ $param ] );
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

	/**
	 * Freezes consent + attribution + the session id onto the order. MUST be
	 * called from within the customer's own checkout request -- that is the
	 * last moment any of these three are readable (see this file's header).
	 *
	 * DOES NOT SAVE. The caller writes several unrelated pieces of meta onto the
	 * same order in the same request (the checkout-started guard, this
	 * snapshot, the marketing opt-in) and saves once. This method saving on its
	 * own cost an extra full order write per checkout and, worse, made the
	 * order's persisted state depend on which snapshot happened to run last.
	 *
	 * Calls Aopy_Consent::sync() rather than the bare predicate: checkout is the
	 * last point in the visit where this shopper's consent state is readable, so
	 * a refusal that follows a grant is delivered to Aopy here or never.
	 *
	 * @param WC_Order $order
	 * @return string The consent state that was frozen: granted|denied|unknown.
	 */
	public static function snapshot_to_order( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return Aopy_Consent::STATE_UNKNOWN;
		}

		$aid   = self::session_aid();
		$state = Aopy_Consent::sync( $aid );

		$order->update_meta_data( self::ORDER_META_CONSENT, $state );
		// The other purposes, frozen alongside (2026-09-07, CONTRACTS.md C1):
		// order-confirm/refund state them as `consentPurposes`, so a purchase
		// whose shopper refused 'marketing' never becomes an ad-platform send.
		$order->update_meta_data( self::ORDER_META_CONSENT_PURPOSES, Aopy_Consent::purposes() );

		$attribution = self::current();
		if ( ! empty( $attribution ) ) {
			$order->update_meta_data( self::ORDER_META_ATTRIBUTION, $attribution );
		}

		if ( $aid ) {
			$order->update_meta_data( self::ORDER_META_AID, $aid );
		}

		return $state;
	}

	/**
	 * Reads back the consent state frozen at checkout.
	 *
	 * ABSENT META MEANS UNKNOWN, DELIBERATELY. An order with no frozen decision
	 * was created outside the checkout flow this plugin observes -- an admin
	 * created it by hand, an importer inserted it, or it predates this plugin.
	 * None of those establish that the customer agreed to anything, and none of
	 * them are a refusal either.
	 *
	 * LEGACY VALUES: orders frozen by 1.2.2 or earlier carry 'yes' | 'no'.
	 * 'yes' was a real observed grant and reads back as granted. 'no' meant
	 * "wp_has_consent() said no", which -- on the fail-closed 1.2.2 gate --
	 * was true of every store with no consent plugin installed at all. Reading
	 * it back as `denied` would manufacture refusals for shoppers who were
	 * never asked, so it reads back as unknown.
	 *
	 * @param WC_Order $order
	 * @return string granted|denied|unknown
	 */
	public static function order_consent_state( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return Aopy_Consent::STATE_UNKNOWN;
		}

		$stored = $order->get_meta( self::ORDER_META_CONSENT, true );

		if ( Aopy_Consent::STATE_GRANTED === $stored || 'yes' === $stored ) {
			return Aopy_Consent::STATE_GRANTED;
		}
		if ( Aopy_Consent::STATE_DENIED === $stored ) {
			return Aopy_Consent::STATE_DENIED;
		}
		return Aopy_Consent::STATE_UNKNOWN;
	}

	/**
	 * The long-form `consentPurposes` body for the order rails, or null when
	 * nothing true can be said (no frozen purposes, or every one unknown).
	 *
	 * @param WC_Order $order
	 * @return array|null {analytics, advertising, personalization} subset.
	 */
	public static function order_consent_purposes( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		$stored = $order->get_meta( self::ORDER_META_CONSENT_PURPOSES, true );
		if ( ! is_array( $stored ) ) {
			return null;
		}
		$map  = array( 'an' => 'analytics', 'ad' => 'advertising', 'pz' => 'personalization' );
		$body = array();
		foreach ( $map as $short => $long ) {
			if ( isset( $stored[ $short ] ) && Aopy_Consent::STATE_UNKNOWN !== $stored[ $short ] ) {
				$body[ $long ] = $stored[ $short ];
			}
		}
		return empty( $body ) ? null : $body;
	}

	/**
	 * @param WC_Order $order
	 * @return array Frozen click ids / Meta cookies, or an empty array.
	 */
	public static function order_attribution( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return array();
		}
		$stored = $order->get_meta( self::ORDER_META_ATTRIBUTION, true );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * @param WC_Order $order
	 * @return string|null The session id this order was placed under, used to
	 *                     stitch the order's contact onto the anonymous cart
	 *                     events from the same visit.
	 */
	public static function order_aid( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		$aid = $order->get_meta( self::ORDER_META_AID, true );
		return ( is_string( $aid ) && '' !== $aid ) ? $aid : null;
	}

	/**
	 * Max length of a trusted `_cdm_aid` cookie value. The SDK mints
	 * `anon_` + 22 chars (27 total), and so does the /aopy/v1/id route; a
	 * server-issued rotation (`rotate_aid`) is the same shape. 128 is a
	 * generous cap, never a real one -- see cookie_aid()'s header.
	 */
	const COOKIE_AID_MAX_LENGTH = 128;

	/**
	 * The visitor id: the browser's own persistent `_cdm_aid` cookie when one
	 * exists, otherwise WooCommerce's per-session customer id.
	 *
	 * WHY THE COOKIE COMES FIRST (regression, 2026-09-25). PHP used to key
	 * every cart and order event on `wc_session_<customer_id>` unconditionally
	 * -- fresh every time WooCommerce rotates the session (a new browser
	 * session, cache purge, or simply the session cookie expiring), which is
	 * routine for a RETURNING visitor days later. The browser, meanwhile, kept
	 * one stable `_cdm_aid` across that whole span (the SDK's own mint, or
	 * the /aopy/v1/id route in class-cdm-identity.php). A returning
	 * visitor's second session therefore split into two profiles: whatever the
	 * SDK's page views used against whatever PHP's cart/order events used --
	 * silently, since both sides "worked" on their own.
	 *
	 * `_cdm_aid` is the more durable of the two identities whenever it exists,
	 * so it is preferred outright, not merely as a tie-break. This mirrors
	 * the /aopy/v1/id route's own rule (never overwrite an established
	 * `_cdm_aid`): PHP defers to the browser's id once one exists. The page
	 * itself never carries an id (R3-6: it is cacheable HTML).
	 *
	 * @return string|null
	 */
	public static function session_aid() {
		$cookie_aid = self::cookie_aid();
		if ( null !== $cookie_aid ) {
			return $cookie_aid;
		}

		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return null;
		}
		$customer_id = WC()->session->get_customer_id();
		if ( ! $customer_id ) {
			return null;
		}
		return 'wc_session_' . $customer_id;
	}

	/**
	 * Reads and validates the SDK's own `_cdm_aid` cookie -- see
	 * Aopy_Tracker_Script::SDK_COOKIE, the same name it is read under there.
	 *
	 * TRUSTED ONLY FOR SHAPE, NEVER FOR CONTENT: this value becomes the `aid`
	 * this shopper's events are filed under, never anything more sensitive
	 * (no SQL, no file path, no HTML). A visitor can set any cookie on their
	 * own browser, so the check is a format/length gate against a garbage or
	 * hostile value reaching the outbound request body or a database row --
	 * not an authentication check, because there is no identity here to
	 * authenticate. A value that fails the check is treated exactly like a
	 * visitor with no cookie: PHP falls back to the WooCommerce session id.
	 *
	 * @return string|null
	 */
	private static function cookie_aid() {
		if ( empty( $_COOKIE[ Aopy_Tracker_Script::SDK_COOKIE ] ) ) {
			return null;
		}
		// An array cookie (`_cdm_aid[]=x`) sanitizes to '' and is rejected below.
		$raw = sanitize_text_field( wp_unslash( $_COOKIE[ Aopy_Tracker_Script::SDK_COOKIE ] ) );
		if ( '' === $raw || strlen( $raw ) > self::COOKIE_AID_MAX_LENGTH ) {
			return null;
		}
		// Same charset the server's own eid schema accepts (opaque token
		// shape): letters, digits, underscore, dot, colon, hyphen.
		if ( ! preg_match( '/^[A-Za-z0-9_.:-]+$/', $raw ) ) {
			return null;
		}
		return $raw;
	}
}
