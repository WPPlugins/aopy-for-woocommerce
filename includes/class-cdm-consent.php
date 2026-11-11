<?php
/**
 * class-cdm-consent.php
 *
 * Wraps the WP Consent API (https://github.com/rlankhorst/wp-consent-level-api),
 * the common interface implemented by Complianz, Cookiebot and CookieYes --
 * confirmed by each vendor's own docs (see the verified knowledge doc cited
 * in the main plugin file).
 *
 * WHY 'statistics', not 'analytics': the WP Consent API's five real
 * categories are functional, statistics, statistics-anonymous, marketing,
 * preferences -- there is NO 'analytics' category. Guessing a name match
 * would silently gate on a category that does not exist, which
 * wp_has_consent() would then always answer the SAME way regardless of the
 * merchant's actual banner configuration -- an invisible, permanent
 * misconfiguration. 'statistics' is the deliberate, correct mapping.
 *
 * ============================================================================
 * THE SPLIT (1.3.0) -- ONE GATE WAS DOING THREE DIFFERENT JOBS
 * ============================================================================
 * Until 1.2.2 a single is_tracking_allowed() decided everything, and it
 * returned FALSE whenever no consent-management plugin was installed at all --
 * the common case. The result, measured against the shipped plugin: a merchant
 * pasted a key, saw "Tracking is active", and received nothing, forever, with
 * no diagnostic anywhere. Fail-closed on the wrong question.
 *
 * The question is not one question. It is three, with three different lawful
 * bases and three different answers:
 *
 *   1. May we store an ADVERTISING identifier for this shopper (click ids,
 *      _fbp/_fbc)? Consent, marketing category. No consent plugin -> no.
 *      -> is_click_id_capture_allowed()
 *
 *   2. May the browser SDK read/write its own storage? Not our decision at
 *      all. cdm.js asks GET /api/track/config for the organization's consent
 *      mode and fails closed under `strict` on its own. The plugin enqueues
 *      the loader and stays out of it.
 *      -> is_behavioral_js_allowed()
 *
 *   3. May we report the ORDER the shopper just placed? That is a contract,
 *      not consent -- the same lawful basis under which the merchant already
 *      stores the order, charges the card and ships the goods. Orders,
 *      refunds, carts and checkouts are therefore SENT, always, carrying the
 *      shopper's real consent state in the envelope so Aopy's own ledger and
 *      per-organization consent mode decide what may then be done with it.
 *      One exception (R1-12): a cart event Aopy is certain to drop unread is
 *      not queued -- Aopy_Cart_Tracker::server_drops_it().
 *      -> state()
 *
 * WHAT THIS DOES NOT DO: grant by absence. state() answers `unknown` when no
 * consent plugin is installed, never `granted`. `unknown` is not permission --
 * it hands the decision to Aopy's server-side gate, which applies the
 * organization's own consent mode (default `strict`, which drops it). The
 * difference from 1.2.2 is that the drop is now RECORDED and VISIBLE instead
 * of being an invisible client-side silence -- except for the cart events of
 * Aopy_Cart_Tracker::server_drops_it(), which are not sent at all.
 *
 * WHY 'statistics' IS STILL THE BEHAVIOURAL CATEGORY AND 'marketing' THE
 * CLICK-ID ONE: a click id exists for one purpose, to attribute a sale to an
 * ad and to be shipped to an advertising platform. That is the marketing
 * category by every CMP's own definition. On-site measurement is statistics.
 * Mapping both onto 'statistics' asked for less permission than the data
 * actually needed.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Consent {

	/**
	 * WooCommerce session keys. Both are per-visitor session state, never
	 * options: consent belongs to the SHOPPER, and a site-wide flag would let
	 * one visitor's refusal silence (or one visitor's grant speak for) every
	 * other visitor on the store.
	 */
	const SESSION_GRANTED_KEY    = 'aopy_consent_granted';
	const SESSION_WITHDRAWN_KEY  = 'aopy_consent_withdrawal_sent';

	/** The three states Aopy's ingest API accepts in the `c` envelope field. */
	const STATE_GRANTED = 'granted';
	const STATE_DENIED  = 'denied';
	const STATE_UNKNOWN = 'unknown';

	/**
	 * Test seam: null detects the API; a bool stands in for it, because a test
	 * process cannot undefine wp_has_consent() once its double exists.
	 *
	 * @var bool|null
	 */
	public static $api_present_override = null;

	/**
	 * @return bool Whether ANY plugin implementing the WP Consent API is
	 *              active. Rendered on the settings screen, sent in the
	 *              heartbeat, and the difference between "the shopper said no"
	 *              and "nobody ever asked".
	 */
	public static function is_consent_api_present() {
		if ( null !== self::$api_present_override ) {
			return self::$api_present_override;
		}
		return function_exists( 'wp_has_consent' );
	}

	/**
	 * Test seam for the consent-plugin probe: null runs the real probe; an array
	 * lists the plugins (complianz, cookieyes, cookiebot) that count as present.
	 *
	 * @var array|null
	 */
	public static $plugin_probe_override = null;

	/**
	 * R1-730. Where this store reads the shopper's consent from, for the
	 * heartbeat and the settings screen. The WP Consent API wins because
	 * choice() reads only it when it is present; without it choice() reads the
	 * detected plugins' own cookies (Aopy_Consent_Cmp).
	 *
	 * @return string One of wp_consent_api|complianz|cookieyes|cookiebot|none.
	 */
	public static function consent_source() {
		if ( self::is_consent_api_present() ) {
			return 'wp_consent_api';
		}
		$found = self::detected_plugins();
		foreach ( array( 'complianz', 'cookieyes', 'cookiebot' ) as $name ) {
			if ( in_array( $name, $found, true ) ) {
				return $name;
			}
		}
		return 'none';
	}

	/**
	 * @return array Names of the active consent plugins, by a symbol each vendor's
	 *               wordpress.org plugin defines at load (plugins.svn.wordpress.org, trunk):
	 *               complianz-gdpr/complianz-gpdr.php:73 class COMPLIANZ (`cmplz_free` is the free build only);
	 *               cookie-law-info/cookie-law-info.php:49 CLI_VERSION, only when Aopy_Consent_Cmp::cookieyes_v3() (F7);
	 *               cookiebot/cookiebot.php:20 CYBOT_COOKIEBOT_PLUGIN_URL.
	 */
	public static function detected_plugins() {
		if ( null !== self::$plugin_probe_override ) {
			return self::$plugin_probe_override;
		}
		$found = array();
		if ( class_exists( 'COMPLIANZ', false ) ) {
			$found[] = 'complianz';
		}
		if ( Aopy_Consent_Cmp::cookieyes_v3() ) {
			$found[] = 'cookieyes';
		}
		if ( defined( 'CYBOT_COOKIEBOT_PLUGIN_URL' ) ) {
			$found[] = 'cookiebot';
		}
		return $found;
	}

	/**
	 * THE CHOICE, NOT THE PREDICATE (1.8.1, R2-5). wp_has_consent() is a
	 * "may this run" predicate, not evidence that the visitor agreed: per the WP
	 * Consent API docs it answers true for EVERY category when no consent
	 * plugin has set a consent type, and true for an unset category under
	 * opt-out. Reading its `true` as a grant fabricated consent on a store that
	 * had the API installed but no working banner.
	 *
	 * A purpose is therefore 'granted' only when ALL of these hold:
	 *   - a consent plugin has set a consent type (wp_get_consent_type() is
	 *     non-empty); without one nobody has ever asked the visitor;
	 *   - the visitor's own choice for THIS category is explicitly 'allow'.
	 * It is 'denied' on an explicit 'deny' under a set type, otherwise
	 * 'unknown' -- never a grant, so the SDK stays in its strict pre-choice
	 * behaviour. Categories never inherit from one another.
	 *
	 * OPT-OUT (consent type 'optout'): an unset choice is NOT a grant here
	 * either; only an explicit 'allow' counts. Opt-out law lets a site assume
	 * consent, but Aopy's ledger records affirmative grants, and the same
	 * install can serve EU visitors whose CMP geo-switches the type. Merchants
	 * lose nothing they could lawfully use: an opt-out visitor who never touches
	 * the banner stays `unknown`, and Aopy's per-organization consent mode
	 * decides. For 'optin' the API's own wp_has_consent() already means
	 * "allow cookie present"; for any other type the cookie itself is checked.
	 *
	 * NO WP CONSENT API (R1-730): the detected consent plugin's own cookies,
	 * Aopy_Consent_Cmp::purposes(); statistics answers `an`, marketing `ad`;
	 * a stored wp_consent_* deny still wins (below).
	 *
	 * COMPLIANZ, COOKIEYES OR COOKIEBOT BEHIND THE API (R1-743, TRACKING B's
	 * rule: a grant only from an explicit stored choice): they write API allows
	 * with no click (Complianz under forceEnableStats, complianz.js:1135, :1793,
	 * and under `other`, :1209), so only the plugin's own stored choice grants
	 * (Aopy_Consent_Cmp::purposes(): Complianz needs its allow cookie and
	 * banner-status=dismissed, and fails closed when its settings cannot be
	 * read; CookieYes its yes with consent:yes; Cookiebot an explicit answer),
	 * whether or not the API has answered yet. A deny from either side wins.
	 *
	 * WP CONSENT API COOKIES BESIDE A DETECTED PLUGIN (R1-730 part 2, the
	 * tracker's R1-746): a stored wp_consent_<category> deny wins over the
	 * plugin's grant, with or without the API's PHP side or its consent type,
	 * as the tracker combines its wp adapter on a CMP page
	 * (src/tracker/consent/cmp/index.ts applyCombined). See wp_cookie_denied().
	 *
	 * @param string $category WP Consent API category (statistics|marketing|preferences).
	 * @return string One of granted|denied|unknown.
	 */
	public static function choice( $category ) {
		$purpose = array( 'statistics' => 'an', 'marketing' => 'ad' );
		$cmps    = self::detected_plugins();
		if ( ! self::is_consent_api_present() ) {
			if ( ! isset( $purpose[ $category ] ) ) {
				return self::STATE_UNKNOWN;
			}
			$own = Aopy_Consent_Cmp::purposes( $cmps );
			return ( $cmps && self::wp_cookie_denied( $category ) ) ? self::STATE_DENIED : $own[ $purpose[ $category ] ];
		}
		$api = self::api_choice( $category );
		if ( ! $cmps ) {
			return $api;
		}
		$own = Aopy_Consent_Cmp::purposes( $cmps );
		$own = isset( $purpose[ $category ] ) ? $own[ $purpose[ $category ] ] : self::STATE_UNKNOWN;
		return ( self::STATE_DENIED === $api || self::wp_cookie_denied( $category ) ) ? self::STATE_DENIED : $own;
	}

	/**
	 * The tracker's wp adapter (src/tracker/consent/cmp/wp-consent.ts) reports
	 * nothing until wp_consent_statistics holds an answer, then each category's
	 * stored allow|deny; on a CMP page only its denials count. So, beside a
	 * detected plugin: true when statistics is answered and this category's
	 * cookie holds a deny (any copy, consent_cookie()). Its allow never grants.
	 *
	 * @param string $category statistics|marketing|preferences.
	 * @return bool
	 */
	private static function wp_cookie_denied( $category ) {
		return null !== self::consent_cookie( 'statistics' ) && 'deny' === self::consent_cookie( $category );
	}

	/**
	 * The WP Consent API's own answer, by the rules above.
	 *
	 * @param string $category
	 * @return string One of granted|denied|unknown.
	 */
	private static function api_choice( $category ) {
		if ( ! function_exists( 'wp_get_consent_type' ) ) {
			return self::STATE_UNKNOWN;
		}
		$type = wp_get_consent_type();
		if ( empty( $type ) || ! is_string( $type ) ) {
			return self::STATE_UNKNOWN;
		}
		$cookie = self::consent_cookie( $category );
		if ( 'deny' === $cookie ) {
			return self::STATE_DENIED;
		}
		if ( 'optin' === $type ) {
			return wp_has_consent( $category ) ? self::STATE_GRANTED : self::STATE_UNKNOWN;
		}
		// optout or an unknown type: the visitor must have said "allow" themselves.
		return ( 'allow' === $cookie && wp_has_consent( $category ) ) ? self::STATE_GRANTED : self::STATE_UNKNOWN;
	}

	/**
	 * @param string $category
	 * @return string|null The visitor's stored 'allow'|'deny' for the category, null when unset.
	 *                     Every copy is read (a host-only and a domain-wide one): one 'deny' wins.
	 */
	private static function consent_cookie( $category ) {
		$copies = Aopy_Consent_Cmp::cookie_values( self::cookie_prefix() . '_' . $category );
		// Exact strings, as the API itself writes and compares them.
		if ( in_array( 'deny', $copies, true ) ) {
			return 'deny';
		}
		return in_array( 'allow', $copies, true ) ? 'allow' : null;
	}

	/**
	 * The WP Consent API's cookie prefix: filter `wp_consent_cookie_prefix`,
	 * default `wp_consent` (wp-consent-level-api inc/class-wp-consent-api-config.php
	 * consent_cookie_prefix(); the cookie is "{prefix}_{category}" with value
	 * 'allow' or 'deny', inc/api-functions.php wp_set_consent()).
	 *
	 * @return string
	 */
	public static function cookie_prefix() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the WP Consent API's own filter, read, not invented.
		$prefix = function_exists( 'apply_filters' ) ? apply_filters( 'wp_consent_cookie_prefix', 'wp_consent' ) : 'wp_consent';
		return ( is_string( $prefix ) && '' !== $prefix ) ? $prefix : 'wp_consent';
	}

	/**
	 * @return bool True only when a consent plugin is active, has set a consent
	 *              type, and the visitor explicitly allowed 'statistics'.
	 */
	public static function is_tracking_allowed() {
		return self::STATE_GRANTED === self::choice( 'statistics' );
	}

	/**
	 * MAY WE STORE AN ADVERTISING IDENTIFIER? Click ids and the Meta cookies
	 * are shipped to Meta / Google / TikTok and exist for no other purpose, so
	 * they are the 'marketing' category, not 'statistics'. Absent consent API
	 * -> false: this one really is fail-closed, and stays that way.
	 *
	 * @return bool
	 */
	public static function is_click_id_capture_allowed() {
		return self::STATE_GRANTED === self::choice( 'marketing' );
	}

	/**
	 * THE FOUR PURPOSES, as the WP Consent API can honestly report them
	 * (Aopy tracking repair W1, 2026-09-07 -- audit F02, CONTRACTS.md C1).
	 *
	 * `c` (state()) is the statistics/analytics answer and the STORAGE gate.
	 * Before this method the server read that one "granted" as permission to
	 * ship hashed identifiers to Meta/Google/TikTok, which the shopper may
	 * have refused under 'marketing'. Each purpose is now stated on its own:
	 *   an  statistics   (same value state() reports)
	 *   ad  marketing    (advertising / user-data matching)
	 *   pz  marketing    (personalization; R1-736: the consent plugins feed
	 *                     Consent Mode's ad_personalization from marketing,
	 *                     as the tracker's adapters do; beside a detected
	 *                     plugin a wp_consent_preferences deny also denies it,
	 *                     as the tracker's wp adapter maps preferences to pz)
	 * There is no WP Consent API category for US-state sale/sharing, so `ss`
	 * is not stated and stays unknown server-side.
	 *
	 * Same honesty rule as state(): a bare `false` from wp_has_consent() is
	 * "unknown" (banner still open OR declined -- indistinguishable here), and
	 * a purpose is 'denied' only for an explicit "deny" choice (choice()) or
	 * the statistics withdrawal this plugin watched happen. Without a consent
	 * plugin that set a consent type or a readable plugin cookie, every purpose
	 * is unknown (R2-5).
	 *
	 * @return array {an, ad, pz} of granted|denied|unknown.
	 */
	public static function purposes() {
		$ad = self::choice( 'marketing' );
		$pz = ( self::detected_plugins() && self::wp_cookie_denied( 'preferences' ) ) ? self::STATE_DENIED : $ad;
		return array( 'an' => self::state(), 'ad' => $ad, 'pz' => $pz );
	}

	/**
	 * MAY THE BROWSER SDK RUN? Always, as far as this plugin is concerned.
	 *
	 * cdm.js resolves the organization's consent mode from
	 * GET /api/track/config and, under `strict`, stores nothing and sends
	 * nothing until the merchant's banner calls cdm.consent(true). Adding a
	 * SECOND gate here would mean a store with no WP Consent API plugin never
	 * loads the SDK at all -- which is the 1.2.2 defect, moved one layer down.
	 * The loader is a script tag; it is not itself storage.
	 *
	 * @return bool
	 */
	public static function is_behavioral_js_allowed() {
		return true;
	}

	/**
	 * MAY THE /aopy/v1/id ROUTE MINT OR REFRESH `_cdm_aid`? Only on an
	 * affirmative statistics grant.
	 *
	 * The route's Set-Cookie is this plugin writing an identifier itself, so
	 * without a grant it would make the plugin the cause of a pre-consent
	 * cookie on a strict-mode store -- exactly the thing the plugin refuses to
	 * do anywhere else. Without a grant the route only relays an existing
	 * cookie. The page never carries an id (R3-6: it is cacheable HTML).
	 *
	 * @return bool
	 */
	public static function is_identity_seed_allowed() {
		return self::is_tracking_allowed();
	}

	/**
	 * THE SHOPPER'S ACTUAL ANSWER, as this plugin can honestly report it.
	 *
	 * 'granted'  -- a consent plugin recorded a statistics grant.
	 * 'denied'   -- a stored explicit 'deny' for statistics, or a withdrawal
	 *               this session already delivered.
	 * 'unknown'  -- no consent plugin, or a banner that has not been answered.
	 *               NOT permission: Aopy's server applies the organization's
	 *               consent mode to it, which defaults to strict.
	 *
	 * WHY A BARE `false` IS NOT REPORTED AS 'denied': wp_has_consent() returning
	 * false covers both "declined" and "the banner is still on screen", and this
	 * plugin cannot tell them apart without guessing at consent-plugin
	 * internals. 'denied' is a strong, sticky claim -- it blocks identification
	 * in EVERY consent mode server-side -- so it is stated only for a refusal
	 * this plugin watched happen.
	 *
	 * @return string One of granted|denied|unknown.
	 */
	public static function state() {
		$statistics = self::choice( 'statistics' );
		if ( self::STATE_GRANTED === $statistics ) {
			return self::STATE_GRANTED;
		}
		// An explicit "deny" under a set consent type is a stated refusal (R2-5).
		if ( self::STATE_DENIED === $statistics ) {
			return self::STATE_DENIED;
		}
		// A withdrawal ALREADY delivered this session is still a refusal.
		// sync() clears SESSION_GRANTED_KEY when it delivers one, so reading
		// only that flag would quietly downgrade a stated "no" back to
		// "unknown" for every later request in the same session -- and
		// `unknown` is exactly what lets the organization's consent mode
		// re-permit what the shopper just refused. A grant that is now merely
		// unknown is no refusal (F3): Complianz's "Manage consent" shows the
		// banner again and keeps the allow cookies.
		if ( self::session_flag( self::SESSION_WITHDRAWN_KEY ) ) {
			return self::STATE_DENIED;
		}
		return self::STATE_UNKNOWN;
	}

	/**
	 * @param string $key Session key.
	 * @return bool Whether that session flag is set to 'yes'.
	 */
	private static function session_flag( $key ) {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return false;
		}
		return 'yes' === WC()->session->get( $key );
	}

	/**
	 * The gate every tracker calls: answers is_tracking_allowed(), and on the
	 * way DELIVERS a withdrawal when this visitor's answer flipped from a
	 * grant to a refusal.
	 *
	 * THE CLASS THIS KILLS (2026-08-18, proven live in the browser SDK and
	 * mirrored here): every consent gate in this plugin was a BRANCH and only
	 * a branch -- `granted` sent, anything else `return`ed. A refusal
	 * therefore produced no row anywhere, and Aopy's ad-platform fan-out
	 * (run-order-capi-fanout.ts) answers "may we ship this person's hashed
	 * email to Meta?" from the newest `consent_update` row it can find. A
	 * shopper who granted, was identified onto a contact, and then withdrew
	 * kept their last STORED answer -- "granted" -- forever, because going
	 * quiet is indistinguishable from never having been here.
	 *
	 * ONLY A SEEN GRANT CAN BE WITHDRAWN. `wp_has_consent()` returning false
	 * covers two different situations -- "declined" and "the banner has not
	 * been answered yet" -- and this plugin cannot tell them apart from that
	 * boolean without guessing at consent-plugin internals (see this file's
	 * header on why guessing is banned here). So the withdrawal fires on a
	 * TRANSITION we observed ourselves: a session in which this plugin
	 * previously saw a grant, and now sees an explicit deny (the consent
	 * plugin's or the API's stored 'deny'). A grant that turned unknown
	 * (a banner shown again, F3) waits; an unanswered banner never recorded a
	 * grant, so neither produces a fabricated refusal.
	 *
	 * At most ONCE per WooCommerce session, and only with a session aid --
	 * the same id the grants were filed under. Without it the refusal has no
	 * visitor to name and Aopy's ledger has nothing to anchor it to.
	 *
	 * ONE DEFINITION OF THE ANSWER. This method records the transition and then
	 * answers with state() -- it does not compute a state of its own. The two
	 * used to be separate implementations of the same mapping, which is how a
	 * session flag updated in one and read in the other silently disagree.
	 *
	 * @param string|null $aid Session visitor id (Aopy_Attribution::session_aid()).
	 * @return string The shopper's state right now: granted|denied|unknown.
	 *                Callers put this in the `c` envelope field; since 1.3.0 it
	 *                is NOT a gate -- orders and carts are sent either way (see
	 *                this file's header, job 3, and its one cart exception).
	 */
	public static function sync( $aid ) {
		self::maybe_deliver_withdrawal( $aid );
		return self::state();
	}

	/**
	 * Records the grant, or delivers the refusal that followed one.
	 *
	 * @param string|null $aid
	 */
	private static function maybe_deliver_withdrawal( $aid ) {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			// No session store -- no transition can be observed, and nothing
			// here may invent one.
			return;
		}

		if ( self::is_tracking_allowed() ) {
			WC()->session->set( self::SESSION_GRANTED_KEY, 'yes' );
			// A re-grant RE-ARMS the withdrawal (audit F03): grant -> deny ->
			// grant -> deny is two refusals, and the second must be delivered
			// too. The latch below only protects against re-sending the SAME
			// refusal on every request of a still-refused session.
			WC()->session->set( self::SESSION_WITHDRAWN_KEY, 'no' );
			return;
		}

		if ( 'yes' === WC()->session->get( self::SESSION_WITHDRAWN_KEY ) ) {
			return; // Already delivered.
		}
		if ( 'yes' !== WC()->session->get( self::SESSION_GRANTED_KEY ) ) {
			return; // Never granted in this session -- nothing to withdraw.
		}
		if ( self::STATE_DENIED !== self::choice( 'statistics' ) ) {
			return; // Unknown is no refusal: the grant stays armed for a later deny.
		}
		if ( ! $aid ) {
			// A real refusal with no visitor to file it under. state() still
			// reports it as denied off the stored deny; there is simply no
			// request that could carry it.
			return;
		}

		// Set BEFORE the send: a transport failure must not turn into one
		// outbound request per add-to-cart for the rest of the session.
		WC()->session->set( self::SESSION_WITHDRAWN_KEY, 'yes' );
		WC()->session->set( self::SESSION_GRANTED_KEY, 'no' );

		// Queued: sync() runs on every storefront page load and add-to-cart.
		// The purposes are read now, in the shopper's request.
		Aopy_Send_Queue::consent_denied( $aid );
	}
}
