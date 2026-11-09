<?php
/**
 * class-cdm-identity.php
 *
 * GET /wp-json/aopy/v1/id -- the first-party identity route (1.7.0, L01-T9,
 * .claude/handoffs/2026-09-24_server-side-tracking-layer/findings/v3/L01-collector-edge.md
 * section 5.4).
 *
 * WHY THIS ROUTE EXISTS. WebKit caps the expiry of ANY cookie a script
 * writes with `document.cookie` at 7 days (24 h after a decorated-link
 * referrer) -- "ITP ... caps the expiry of any cookies set in the HTTP
 * response to 7 days" applies to the RESPONSE too when the response comes
 * from a third party, but a response from the merchant's OWN host is not
 * third-party at all, so it is never capped. cdm.js's own `_cdm_aid` write
 * (core/cookies.ts, JS `document.cookie=`) is exactly the capped kind. This
 * route is the one place in the whole tracking stack that runs ON the
 * merchant's own domain and can therefore hand back a `Set-Cookie` that
 * WebKit has no reason to shorten -- the only fix for Safari's 7-day
 * visitor-id churn that does not require a CNAME/reverse-proxy tier.
 *
 * cdm.js calls this ONCE PER SESSION, never per beacon (L01 5.4) -- beacons
 * keep going straight to the collector origin. That is what makes a PHP hop
 * affordable at beacon volume: this route runs at session-start frequency,
 * not event frequency.
 *
 * WHAT IT NEVER DOES, on purpose, because it runs on every storefront
 * session across every install:
 *   - no database write (no $wpdb, no update_option, no WC()->session --
 *     the latter is why the consent check below is
 *     is_identity_seed_allowed(), never Aopy_Consent::state(): state()
 *     touches WC()->session to track a withdrawal transition, which this
 *     route has no business paying for on every call);
 *   - no outbound HTTP call.
 * The only I/O is reading $_COOKIE, its no-cache headers and, at most, one
 * setcookie() call.
 *
 * NEVER CACHED (R1-604). The answer and its Set-Cookie belong to one browser.
 * A store cache that ignored the old lone `no-store` served one shopper's
 * answer to the next, and its Set-Cookie wrote the first shopper's id into the
 * second one's browser before any script ran. So every cache layer a store
 * runs gets the signal it reads: DONOTCACHEPAGE and WordPress's no-cache
 * headers (page-cache plugins), LiteSpeed's action and header, the CDN and
 * Cloudflare headers, and `Vary: Cookie`. The heartbeat reports
 * capabilities() so Aopy turns the tracker's call on only for a plugin that
 * sends them.
 *
 * CONSENT: no cookie is minted OR refreshed without a statistics grant --
 * the gate is Aopy_Consent::is_identity_seed_allowed(). This route is the
 * plugin's only path that hands the browser an id (R3-6: the inline loader
 * never prints one, because it is cacheable HTML).
 * Without a grant this route answers no id at all (R1-604: relaying the
 * request's own cookie bought nothing, and from a cache it was another
 * shopper's id) and sends no Set-Cookie. It never plants a new identifier
 * pre-consent and never re-arms an existing one for a visitor who has not
 * granted.
 *
 * resolve() below is the whole decision, kept pure and separate from
 * set_cookie() (the one side effect) on purpose: PHP's CLI SAPI latches
 * headers_sent() true after this test suite's own `echo` calls, so the real
 * setcookie() is never exercised in tests/run.php -- only resolve()'s
 * decision and register_routes()'s wiring are. The cookie flags themselves
 * (Secure/HttpOnly/SameSite/Max-Age) are guarded at the source-string level
 * by tests/unit/woocommerce/id-route.test.ts.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Identity {

	/** Same cookie name and shape Aopy_Tracker_Script/Aopy_Attribution already read. */
	const COOKIE_NAME = '_cdm_aid';

	/** Chrome (and now the wider spec) caps any cookie's Max-Age at 400 days; matches L01 5.4. */
	const COOKIE_DAYS = 400;

	/** Same generous, never-real shape cap as Aopy_Attribution::COOKIE_AID_MAX_LENGTH. */
	const MAX_LENGTH = 128;

	/**
	 * R1-604: the headers every answer carries, one per cache layer. The REST
	 * server appends its own `Vary: Origin` after these are sent.
	 */
	const NO_CACHE_HEADERS = array(
		'Cache-Control'                => 'private, no-store, max-age=0',
		'CDN-Cache-Control'            => 'no-store',
		'Cloudflare-CDN-Cache-Control' => 'no-store',
		'X-LiteSpeed-Cache-Control'    => 'no-cache',
		// nginx fastcgi_cache: its common recipe ignores Cache-Control and Set-Cookie, but honours this.
		'X-Accel-Expires'              => '0',
		'Vary'                         => 'Cookie',
	);

	/**
	 * Test seam: null asks headers_sent(); a bool stands in for it, because the
	 * CLI test run has printed output, so its headers are always sent.
	 *
	 * @var bool|null
	 */
	public static $headers_sent_override = null;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * R1-604: the heartbeat's store block carries this, so Aopy knows the route
	 * sends NO_CACHE_HEADERS and may turn the tracker's call on for this store.
	 *
	 * @return string[]
	 */
	public static function capabilities() {
		return array( 'identity_route_v2' );
	}

	public static function register_routes() {
		register_rest_route(
			'aopy/v1',
			'/id',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle' ),
				// Explicit, not omitted: a public GET with no shopper data in
				// the request needs no nonce and no capability check, but WP
				// 5.5+ warns on every route that leaves this implicit.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Unused -- the route takes no input.
	 * @return WP_REST_Response
	 */
	public static function handle( $request ) {
		// Before any output: a page-cache plugin decides at shutdown.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the shared constant cache plugins read.
		}
		// Always defined in WordPress; the plugin's CLI test doubles define it late.
		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}
		do_action( 'litespeed_control_set_nocache', 'aopy identity route' );

		$headers_sent = null !== self::$headers_sent_override ? self::$headers_sent_override : headers_sent();
		$decision     = self::resolve( self::existing_cookie(), Aopy_Consent::is_identity_seed_allowed(), ! $headers_sent );

		if ( $decision['write'] ) {
			self::set_cookie( $decision['aid'] );
		}

		$response = rest_ensure_response( array( 'aid' => $decision['aid'] ) );
		foreach ( self::NO_CACHE_HEADERS as $name => $value ) {
			$response->header( $name, $value );
		}
		return $response;
	}

	/**
	 * The pure decision -- no I/O, the part the PHP test suite exercises
	 * directly.
	 *
	 * @param string|null $existing A validated `_cdm_aid` already on the
	 *                              request, or null.
	 * @param bool        $consent  Aopy_Consent::is_identity_seed_allowed().
	 * @param bool        $can_send Whether headers can still go out (false:
	 *                              output started earlier).
	 * @return array{aid: string|null, write: bool} `write` means "mint or
	 *              refresh the cookie"; `aid` is what the JSON body reports:
	 *              exactly the id this response's Set-Cookie writes, else
	 *              null (R1-604). The tracker's R3-23 repair reads it: when
	 *              the refresh wrote back an id the server had moved that
	 *              browser off, the tracker writes its replacement again.
	 */
	public static function resolve( $existing, $consent, $can_send = true ) {
		if ( ! $can_send ) {
			// R1-604: neither the no-cache headers nor the Set-Cookie can leave,
			// so an id in this body would reach a cache with no headers telling
			// it not to store it. None is named and nothing is minted.
			return array(
				'aid'   => null,
				'write' => false,
			);
		}
		if ( ! $consent ) {
			// No id and no write. A grant seen earlier this session may since
			// have been withdrawn; refreshing the cookie here would re-arm an
			// identity the shopper no longer allows -- nothing NEW is
			// planted or extended without a live grant. The request's own
			// cookie is not echoed either (R1-604): nothing was written, so
			// the tracker has nothing to learn from it.
			return array(
				'aid'   => null,
				'write' => false,
			);
		}
		if ( null !== $existing ) {
			// Refresh only -- never overwrite an established visitor's id,
			// the same rule Aopy_Attribution::session_aid() follows when it
			// prefers this cookie.
			return array(
				'aid'   => $existing,
				'write' => true,
			);
		}
		return array(
			'aid'   => self::mint(),
			'write' => true,
		);
	}

	/**
	 * `anon_` + 22 alnum chars -- the exact shape src/tracker/core/util.ts's
	 * generateId() mints client-side, so a server- and client-minted id are
	 * indistinguishable to every other reader of this cookie.
	 *
	 * @return string
	 */
	private static function mint() {
		return 'anon_' . wp_generate_password( 22, false, false );
	}

	/**
	 * Reads and validates the SDK's own `_cdm_aid` cookie -- same charset
	 * rule as Aopy_Attribution::cookie_aid() (opaque token shape only, never
	 * trusted for content). A value that fails the check is treated exactly
	 * like no cookie at all.
	 *
	 * @return string|null
	 */
	private static function existing_cookie() {
		if ( empty( $_COOKIE[ self::COOKIE_NAME ] ) || ! is_string( $_COOKIE[ self::COOKIE_NAME ] ) ) {
			return null;
		}
		$raw = sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE_NAME ] ) );
		if ( '' === $raw || strlen( $raw ) > self::MAX_LENGTH ) {
			return null;
		}
		if ( ! preg_match( '/^[A-Za-z0-9_.:-]+$/', $raw ) ) {
			return null;
		}
		return $raw;
	}

	/**
	 * The one side effect this route performs.
	 *
	 * Not HttpOnly: cdm.js reads this cookie itself via `document.cookie`
	 * (src/tracker/core/cookies.ts getCookie()), the same way it reads the
	 * one it writes on its own -- an HttpOnly cookie here would be invisible
	 * to the SDK and defeat the whole point of syncing the two. Secure is
	 * conditioned on is_ssl() rather than hard-coded true: WooCommerce
	 * checkout requires HTTPS in practice, but a `secure` cookie sent to a
	 * plain-HTTP install is silently dropped by the browser, which would be
	 * worse than the 7-day JS cookie this route exists to outlive.
	 *
	 * @param string $aid
	 */
	private static function set_cookie( $aid ) {
		setcookie(
			self::COOKIE_NAME,
			$aid,
			array(
				'expires'  => time() + self::COOKIE_DAYS * DAY_IN_SECONDS,
				'path'     => '/',
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			)
		);
	}
}
