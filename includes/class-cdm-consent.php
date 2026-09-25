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
 *      -> state()
 *
 * WHAT THIS DOES NOT DO: grant by absence. state() answers `unknown` when no
 * consent plugin is installed, never `granted`. `unknown` is not permission --
 * it hands the decision to Aopy's server-side gate, which applies the
 * organization's own consent mode (default `strict`, which drops it). The
 * difference from 1.2.2 is that the drop is now RECORDED and VISIBLE instead
 * of being an invisible client-side silence.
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
	 * @return bool Whether ANY plugin implementing the WP Consent API is
	 *              active. Rendered on the settings screen, sent in the
	 *              heartbeat, and the difference between "the shopper said no"
	 *              and "nobody ever asked".
	 */
	public static function is_consent_api_present() {
		return function_exists( 'wp_has_consent' );
	}

	/**
	 * @return bool True only when a consent plugin is active AND has recorded a
	 *              'statistics' grant for this visitor.
	 */
	public static function is_tracking_allowed() {
		if ( ! self::is_consent_api_present() ) {
			return false;
		}
		return (bool) wp_has_consent( 'statistics' );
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
		if ( ! self::is_consent_api_present() ) {
			return false;
		}
		return (bool) wp_has_consent( 'marketing' );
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
	 *   pz  preferences  (personalization)
	 * There is no WP Consent API category for US-state sale/sharing, so `ss`
	 * is not stated and stays unknown server-side.
	 *
	 * Same honesty rule as state(): a bare `false` from wp_has_consent() is
	 * "unknown" (banner still open OR declined -- indistinguishable here),
	 * and a purpose is 'denied' only for the statistics withdrawal this
	 * plugin watched happen. Without the consent API every purpose is unknown.
	 *
	 * @return array {an, ad, pz} of granted|denied|unknown.
	 */
	public static function purposes() {
		$an = self::state();
		if ( ! self::is_consent_api_present() ) {
			return array( 'an' => $an, 'ad' => self::STATE_UNKNOWN, 'pz' => self::STATE_UNKNOWN );
		}
		return array(
			'an' => $an,
			'ad' => wp_has_consent( 'marketing' ) ? self::STATE_GRANTED : self::STATE_UNKNOWN,
			'pz' => wp_has_consent( 'preferences' ) ? self::STATE_GRANTED : self::STATE_UNKNOWN,
		);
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
	 * MAY WE HAND THE SDK OUR VISITOR ID? Only on an affirmative statistics
	 * grant.
	 *
	 * cdm.adoptAid() writes the SDK's `_cdm_aid` cookie IMMEDIATELY, from the
	 * queued-call replay inside init(), which runs before /api/track/config has
	 * answered and therefore before the SDK's own consent gate exists. Seeding
	 * unconditionally would make this plugin the cause of a pre-consent cookie
	 * on a strict-mode store -- exactly the thing the plugin refuses to do
	 * anywhere else. Seeded only when the shopper has actually granted; skipped
	 * otherwise, at the cost of the SDK minting an id of its own that session.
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
	 * 'denied'   -- this session HELD a grant and no longer does. A real,
	 *               observed withdrawal, which is the only refusal this plugin
	 *               can prove.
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
		if ( self::is_tracking_allowed() ) {
			return self::STATE_GRANTED;
		}
		// A withdrawal ALREADY delivered this session is still a refusal.
		// sync() clears SESSION_GRANTED_KEY when it delivers one, so reading
		// only that flag would quietly downgrade a stated "no" back to
		// "unknown" for every later request in the same session -- and
		// `unknown` is exactly what lets the organization's consent mode
		// re-permit what the shopper just refused.
		if ( self::session_flag( self::SESSION_WITHDRAWN_KEY ) || self::session_flag( self::SESSION_GRANTED_KEY ) ) {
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
	 * previously saw a grant, and now does not. An unanswered banner never
	 * recorded a grant, so it never produces a fabricated refusal.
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
	 *                this file's header, job 3).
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
		if ( ! $aid ) {
			// A real refusal with no visitor to file it under. state() still
			// reports it as denied off the session flag; there is simply no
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
