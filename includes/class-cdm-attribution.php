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
	 * usually arrive instead of gclid, but one landing URL can carry gclid and
	 * gbraid together (kitpro.ro, R1-1037), so all three are captured.
	 */
	const CLICK_ID_PARAMS = array( 'fbclid', 'gclid', 'gbraid', 'wbraid', 'ttclid' );

	/**
	 * The three Google click ids are ALTERNATIVES for one click, and Google
	 * rejects an upload carrying two of them, so one leaves the plugin. The
	 * ORDER of this list is the priority, strongest first: gclid, gbraid, wbraid
	 * (R1-1037; Aopy tracking repair W4, 2026-09-07, audit F10).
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

	// The capture of the current request lives in Aopy_Attribution_Capture and
	// the order snapshot in Aopy_Attribution_Order (1.15.2, moved with no
	// change). These names stay so every caller and the `wp` hook are unchanged.

	/** @see Aopy_Attribution_Capture::capture_from_request() */
	public static function capture_from_request() {
		Aopy_Attribution_Capture::capture_from_request();
	}

	/**
	 * @see Aopy_Attribution_Capture::current()
	 * @return array
	 */
	public static function current() {
		return Aopy_Attribution_Capture::current();
	}

	/**
	 * @see Aopy_Attribution_Capture::ga4_client_id_from_cookie()
	 * @return string|null
	 */
	public static function ga4_client_id_from_cookie() {
		return Aopy_Attribution_Capture::ga4_client_id_from_cookie();
	}

	/**
	 * @see Aopy_Attribution_Capture::ga4_session_id_from_cookies()
	 * @return string|null
	 */
	public static function ga4_session_id_from_cookies() {
		return Aopy_Attribution_Capture::ga4_session_id_from_cookies();
	}

	/**
	 * @see Aopy_Attribution_Order::snapshot_to_order()
	 * @param WC_Order $order
	 * @return string granted|denied|unknown
	 */
	public static function snapshot_to_order( $order ) {
		return Aopy_Attribution_Order::snapshot_to_order( $order );
	}

	/**
	 * @see Aopy_Attribution_Order::order_consent_state()
	 * @param WC_Order $order
	 * @return string granted|denied|unknown
	 */
	public static function order_consent_state( $order ) {
		return Aopy_Attribution_Order::order_consent_state( $order );
	}

	/**
	 * @see Aopy_Attribution_Order::order_consent_purposes()
	 * @param WC_Order $order
	 * @return array|null
	 */
	public static function order_consent_purposes( $order ) {
		return Aopy_Attribution_Order::order_consent_purposes( $order );
	}

	/**
	 * @see Aopy_Attribution_Order::order_attribution()
	 * @param WC_Order $order
	 * @return array
	 */
	public static function order_attribution( $order ) {
		return Aopy_Attribution_Order::order_attribution( $order );
	}

	/**
	 * @see Aopy_Attribution_Order::order_aid()
	 * @param WC_Order $order
	 * @return string|null
	 */
	public static function order_aid( $order ) {
		return Aopy_Attribution_Order::order_aid( $order );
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
