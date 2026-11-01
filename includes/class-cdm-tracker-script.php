<?php
/**
 * class-cdm-tracker-script.php
 *
 * Puts Aopy's browser tracker on the storefront, without asking the merchant to
 * paste anything.
 *
 * ============================================================================
 * WHY THE PLUGIN NOW SHIPS THE SNIPPET
 * ============================================================================
 * This plugin is server-side by design and stays that way: orders, refunds and
 * carts are sent from PHP, immune to ad blockers and to the browser closing.
 * But PHP hooks cannot see a product page view, a search, or a session that
 * never reaches the cart -- and those are what browse-abandonment and
 * on-site personalisation are built on. Aopy's answer to that is cdm.js, and
 * until now getting it onto a WooCommerce store meant the merchant copying a
 * snippet out of the dashboard and into their theme's header.php or a third
 * "insert headers and footers" plugin. That step is where installations stop.
 *
 * The public key the snippet needs is not the key the merchant pasted here
 * (that one is the secret rk_ REST key), so the plugin cannot construct the
 * snippet on its own -- it learns the public tk_ key from the heartbeat
 * response. No key, no script tag.
 *
 * ============================================================================
 * CONSENT IS THE SDK'S DECISION, NOT THIS PLUGIN'S
 * ============================================================================
 * cdm.js asks GET /api/track/config for the organization's consent mode and,
 * under `strict` (the default), stores nothing and sends nothing until the
 * merchant's cookie banner calls cdm.consent(true). Adding a second gate in PHP
 * -- "only enqueue when wp_has_consent() says yes" -- would mean the majority
 * of stores, which run no WP Consent API plugin at all, never load the tracker
 * under any circumstances. That is the 1.2.2 failure moved one layer down. The
 * loader is a script tag; it is not itself storage.
 *
 * The ONE thing gated here is the identity pre-seed -- see the seed_aid()
 * comment for why that one really does write storage immediately.
 *
 * ============================================================================
 * THE SNIPPET IS A COPY. KEEP IT ONE.
 * ============================================================================
 * The authoritative loader is generateSnippet() in
 * src/features/tracking/components/tracking-snippet-display.tsx, and the method
 * list below must equal the function-valued keys of the `var cdm = { ... }`
 * literal in public/tracker/v1/cdm.js. A method missing from the list is
 * `undefined` on the merchant's page until the async bundle lands, so a theme
 * calling it throws a TypeError into the storefront and the call is lost --
 * exactly how cdm.consent(true), the documented remedy for strict mode, once
 * became unreachable. scripts/check-tracker-stub-api-parity.mjs enforces the
 * two JS/TS copies against each other; this PHP one is NOT yet in that
 * checker's registry (flagged for wiring).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Tracker_Script {

	const HANDLE = 'aopy-tracker-loader';

	/**
	 * Every public method on the SDK's `cdm` object except init/load (the stub
	 * defines its own load). See this file's header for the parity contract.
	 */
	const STUB_METHODS = array(
		'identify',
		'track',
		'page',
		'viewedProduct',
		'addedToCart',
		'removedFromCart',
		'startedCheckout',
		'checkoutStep',
		'completedOrder',
		'searched',
		'addedToWishlist',
		'removedFromWishlist',
		'watchProduct',
		'consent',
		'consentState',
		'reset',
		'visitorId',
		'adoptAid',
	);

	/** The SDK's own identity cookie. Read, never written by this plugin. */
	const SDK_COOKIE = '_cdm_aid';

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Whether this request loads the tracker. The one copy of the gate:
	 * enqueue() and Aopy_Price_Watch both ask it. A block theme renders the
	 * product template BEFORE wp_head, so a button there cannot wait to see
	 * whether enqueue() ran (1.9.1).
	 *
	 * @return bool
	 */
	public static function should_load() {
		if ( ! get_option( 'aopy_tracking_enabled', true ) ) {
			return false;
		}

		// Called, not assumed. It answers true unconditionally today -- the SDK
		// owns this decision, see its docblock -- and this is the one line that
		// would change if that ever stopped being right, rather than a rule
		// living only in a comment.
		if ( ! Aopy_Consent::is_behavioral_js_allowed() ) {
			return false;
		}

		// No public key: not linked yet, or the heartbeat has not answered.
		return Aopy_Heartbeat::public_key() && '' !== Aopy_Heartbeat::app_base_url();
	}

	public static function enqueue() {
		if ( ! self::should_load() ) {
			return;
		}

		$public_key = Aopy_Heartbeat::public_key();
		$app_url    = Aopy_Heartbeat::app_base_url();

		// A registered handle with no src is WordPress' own way to print inline
		// JavaScript. in_footer = false: the loader belongs in <head> so the
		// first pageview is recorded before the visitor can navigate away.
		wp_register_script( self::HANDLE, false, array(), AOPY_WOOCOMMERCE_VERSION, false );
		wp_enqueue_script( self::HANDLE );
		wp_add_inline_script( self::HANDLE, self::build_inline_script( $public_key, $app_url ) );
	}

	/**
	 * @param string $public_key tk_... public tracking key.
	 * @param string $app_url    Absolute Aopy origin, no trailing slash.
	 * @return string
	 */
	private static function build_inline_script( $public_key, $app_url ) {
		// wp_json_encode() for every interpolated value: these become JavaScript
		// string literals, and a hand-quoted one is an injection waiting for a
		// key or a base URL with a quote in it.
		$methods_json  = wp_json_encode( array_values( self::STUB_METHODS ) );
		$key_json      = wp_json_encode( $public_key );
		$app_json      = wp_json_encode( $app_url );
		$src_json      = wp_json_encode( $app_url . '/tracker/v1/cdm.min.js' );
		// This site's OWN identity route (class-cdm-identity.php, 1.7.0),
		// never Aopy's collector origin. rest_url(), not a hand-built path:
		// it is the one call that is correct under pretty permalinks, the
		// `?rest_route=` fallback and a subdirectory/multisite install alike.
		$identity_json = wp_json_encode( rest_url( 'aopy/v1/id' ) );

		$lines = array();

		// DOUBLE-INSTALL GUARD. A merchant who already pasted the dashboard
		// snippet into their theme has a working tracker; loading a second one
		// double-counts every pageview. `_tk` is set by the stub's own load(),
		// so its presence means some other copy of the snippet has already run.
		$lines[] = 'if (!(window.cdm && window.cdm._tk)) {';
		$lines[] = '!function(){var c=window.cdm=window.cdm||[];if(!c.init){';
		$lines[] = 'c.methods=' . $methods_json . ';';
		$lines[] = 'c.factory=function(m){return function(){c.push([m].concat([].slice.call(arguments)))}};';
		$lines[] = 'for(var i=0;i<c.methods.length;i++)c[c.methods[i]]=c.factory(c.methods[i]);';
		$lines[] = 'c.load=function(k,o){c._tk=k;c._opts=o||{};var s=document.createElement("script");s.async=1;';
		$lines[] = 's.src=' . $src_json . ';document.head.appendChild(s)};';
		$lines[] = '}}();';
		$lines[] = 'cdm.load(' . $key_json . ', { apiUrl: ' . $app_json . ', identityUrl: ' . $identity_json . ' });';

		$seed = self::seed_aid();
		if ( $seed ) {
			$lines[] = 'cdm.adoptAid(' . wp_json_encode( $seed ) . ');';
		}

		$lines[] = 'cdm.page();';
		if ( Aopy_Consent::is_consent_api_present() ) {
			$lines[] = self::consent_change_listener();
		}
		$lines[] = '}';

		return implode( "\n", $lines );
	}

	/**
	 * A choice made on the cookie banner AFTER the page loaded (1.7.0,
	 * L07-T11). The WP Consent API announces it as the
	 * `wp_listen_for_consent_change` event, detail = { category: "allow"|"deny" }.
	 * Without this the SDK kept the page-load answer until the next page, so a
	 * strict-mode store lost the whole first page of a visitor who clicked
	 * "accept", and kept buffering for one who withdrew.
	 *
	 * Categories map as in Aopy_Consent::purposes(): statistics -> analytics,
	 * marketing -> advertising, preferences -> personalization. A category the
	 * event did not name is read from the visitor's own stored
	 * `wp_consent_<category>` choice, NEVER from wp_has_consent(): that
	 * predicate is true for unset categories when no consent type is set or
	 * under opt-out, which would turn an unanswered purpose into a grant
	 * (R2-5). Unset = unknown; an analytics answer that is still unknown
	 * decides nothing, as in the SDK.
	 *
	 * @return string
	 */
	private static function consent_change_listener() {
		return 'document.addEventListener("wp_listen_for_consent_change",function(e){'
			. 'var d=(e&&e.detail)||{};'
			. 'function c(k){var p=' . wp_json_encode( Aopy_Consent::cookie_prefix() . '_' ) . '+k+"=",a=document.cookie.split("; ");for(var i=0;i<a.length;i++){if(a[i].indexOf(p)===0)return a[i].slice(p.length)}return null}'
			. 'function v(k){var s=d[k]||c(k);return s==="allow"?"granted":s==="deny"?"denied":"unknown"}'
			. 'var an=v("statistics");if(an==="unknown")return;'
			. 'cdm.consent({analytics:an,advertising:v("marketing"),personalization:v("preferences")})});';
	}

	/**
	 * The visitor id to hand the SDK, or null to let it mint its own.
	 *
	 * THE PROBLEM. PHP and the SDK must agree on one `aid` or the store gets two
	 * visitors for one person: the browsing lands on anonymous profile A and the
	 * cart and order events this plugin sends land on profile B. Abandoned-cart
	 * segments then match nobody, and the failure is completely silent. The
	 * WooCommerce session id is the one identity both layers can reach --
	 * sessionStorage, which the SDK uses under `anonymous` consent mode, is
	 * unreadable from PHP by construction.
	 *
	 * WHY THIS IS GATED WHEN ALMOST NOTHING ELSE IN 1.3.0 IS. cdm.adoptAid()
	 * writes the SDK's `_cdm_aid` cookie IMMEDIATELY -- the queued call is
	 * replayed inside init(), which runs before GET /api/track/config has
	 * answered and therefore before the SDK's own consent gate exists at all.
	 * Seeding unconditionally would make this plugin the cause of a pre-consent
	 * cookie on a strict-mode store: precisely the thing it refuses to do
	 * anywhere else, and the thing a merchant installs a consent plugin to
	 * prevent. So the seed happens only on an affirmative statistics grant.
	 *
	 * AND NEVER OVER AN ESTABLISHED VISITOR. If `_cdm_aid` already exists, the
	 * SDK has an identity with browsing history attached; overwriting it would
	 * orphan everything recorded under it. This mirrors the SDK's own rule for
	 * cross-domain hand-offs, where an incoming id is adopted only by a browser
	 * that has none.
	 *
	 * RESIDUAL GAP, stated rather than hidden: a store on `anonymous` consent
	 * mode with no WP Consent API plugin gets no seed, so its SDK and PHP ids
	 * diverge for that session. Closing it needs a consent-aware setter in the
	 * SDK, which is not this plugin's file to change.
	 *
	 * @return string|null
	 */
	private static function seed_aid() {
		if ( ! Aopy_Consent::is_identity_seed_allowed() ) {
			return null;
		}
		// Reading a cookie to decide NOT to write one. No sanitisation beyond
		// presence is needed or wanted: the value is never used, only counted.
		if ( ! empty( $_COOKIE[ self::SDK_COOKIE ] ) ) {
			return null;
		}
		return Aopy_Attribution::session_aid();
	}
}
