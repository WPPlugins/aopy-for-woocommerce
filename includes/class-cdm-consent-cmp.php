<?php
/**
 * class-cdm-consent-cmp.php
 *
 * R1-730. The consent plugins' own stored answers, for a store without the WP
 * Consent API: Complianz, CookieYes and Cookiebot read from their cookies by
 * the rules of the tracker's adapters (src/tracker/consent/cmp/
 * {complianz,cookieyes,cookiebot}.ts), proven over
 * tests/fixtures/cmp-consent-cases.json. Aopy_Consent::choice() is the only
 * caller and lays a stored wp_consent_* deny over these answers (the
 * fixture's "beside a WP Consent API deny" cases); this class decides nothing
 * on its own.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Consent_Cmp {

	/**
	 * Test seam: null reads Complianz itself; an array stands in for its
	 * {prefix, force_stats, consenttype}.
	 *
	 * @var array|null
	 */
	public static $complianz_settings_override = null;

	/**
	 * Test seams for cookieyes_v3(): null reads CookieYes; a string stands in
	 * for CLI_VERSION ('' = not defined), a bool for cky_is_legacy().
	 *
	 * @var string|null
	 */
	public static $cookieyes_version_override = null;
	/** @var bool|null */
	public static $cookieyes_legacy_override = null;

	/**
	 * Whether CookieYes writes the `cookieyes-consent` cookie this plugin reads.
	 * Only its 3.x front end does (cookie-law-info 3.0.0 lite/frontend/js/script.js:44;
	 * 3.5.8 :53-55). The older "GDPR Cookie Consent" (2.1.3 defines CLI_VERSION
	 * at cookie-law-info.php:73) writes `viewed_cookie_policy` instead, and a 3.x
	 * install never migrated off its settings still loads that legacy front end
	 * (3.5.8 cookie-law-info.php:139-152 cky_is_legacy()).
	 *
	 * @return bool
	 */
	public static function cookieyes_v3() {
		$version = null !== self::$cookieyes_version_override ? self::$cookieyes_version_override : ( defined( 'CLI_VERSION' ) ? (string) CLI_VERSION : '' );
		if ( '' === $version || version_compare( $version, '3.0.0', '<' ) ) {
			return false;
		}
		if ( null !== self::$cookieyes_legacy_override ) {
			return ! self::$cookieyes_legacy_override;
		}
		return ! ( function_exists( 'cky_is_legacy' ) && cky_is_legacy() );
	}

	/**
	 * The detected plugins' stored answers. Several plugins: per purpose a
	 * denial wins, then a grant, as in the tracker. A plugin not detected is not
	 * read: its leftover cookie is no answer from this store's banner.
	 *
	 * @param array $found Detected plugin names (complianz|cookieyes|cookiebot).
	 * @return array {an, ad, pz} of granted|denied|unknown.
	 */
	public static function purposes( $found ) {
		$answer = array( 'an' => Aopy_Consent::STATE_UNKNOWN, 'ad' => Aopy_Consent::STATE_UNKNOWN, 'pz' => Aopy_Consent::STATE_UNKNOWN );
		$read   = array();
		if ( in_array( 'complianz', $found, true ) ) {
			$read[] = self::complianz_purposes();
		}
		if ( in_array( 'cookieyes', $found, true ) ) {
			$read[] = self::cookieyes_purposes();
		}
		if ( in_array( 'cookiebot', $found, true ) ) {
			$read[] = self::cookiebot_purposes();
		}
		foreach ( $read as $one ) {
			foreach ( $answer as $k => $v ) {
				if ( Aopy_Consent::STATE_DENIED === $one[ $k ] || ( Aopy_Consent::STATE_UNKNOWN === $v && Aopy_Consent::STATE_GRANTED === $one[ $k ] ) ) {
					$answer[ $k ] = $one[ $k ];
				}
			}
		}
		return $answer;
	}

	/**
	 * Complianz: `<prefix><category>` = allow|deny, `<prefix>banner-status` =
	 * dismissed once the banner was closed. A denial counts under every consent type;
	 * a grant needs the `optin` type and `dismissed`. Under
	 * forceEnableStats Complianz writes statistics=allow on every load
	 * (complianz.js:1135), so analytics follows the marketing answer. Without
	 * its settings only a stored deny under the default prefix counts, and none
	 * on a multisite root.
	 *
	 * @return array {an, ad, pz}
	 */
	private static function complianz_purposes() {
		$s = self::complianz_settings();
		if ( null !== $s ) {
			Aopy_Consent_Evidence::note( 'opt:complianz.consenttype', $s['consenttype'] );
			Aopy_Consent_Evidence::note( 'opt:complianz.force_stats', self::complianz_forced( $s ) ? 'true' : 'false' );
			Aopy_Consent_Evidence::type( $s['consenttype'] );
		}
		if ( null === $s && self::cookie_name_starts( 'cmplz_rt_' ) ) {
			return array( 'an' => Aopy_Consent::STATE_UNKNOWN, 'ad' => Aopy_Consent::STATE_UNKNOWN, 'pz' => Aopy_Consent::STATE_UNKNOWN );
		}
		$prefix    = null === $s ? 'cmplz_' : $s['prefix'];
		$grants    = null !== $s && self::complianz_grants( $s );
		$dismissed = Aopy_Consent::STATE_GRANTED === self::stated( self::cookie_values( $prefix . 'banner-status' ), 'dismissed', 'show' );
		$forced    = null !== $s && self::complianz_forced( $s );
		$value     = function ( $category ) use ( $prefix, $grants, $dismissed ) {
			$v = self::stated( self::cookie_values( $prefix . $category ), 'allow', 'deny' );
			if ( Aopy_Consent::STATE_DENIED === $v ) {
				return $v;
			}
			return ( $grants && $dismissed ) ? $v : Aopy_Consent::STATE_UNKNOWN;
		};
		$ad = $value( 'marketing' );
		return array( 'an' => $forced ? $ad : $value( 'statistics' ), 'ad' => $ad, 'pz' => $ad );
	}

	/**
	 * Complianz's own values for this visitor, as its REST banner data computes
	 * them (complianz-gdpr 7.5.7, r3796305: rest-api/rest-api.php:171-176, which
	 * complianz.js:1121 merges over the page's cookiebanner/class-cookiebanner.php:1413-1445):
	 * prefix from cmplz_banner_loader::get_cookie_prefix() (class-banner-loader.php:347,
	 * `cmplz_rt_` on a multisite main site without set_cookies_on_root),
	 * consenttype = cmplz_user_consenttype over get_default_consenttype(),
	 * forceEnableStats = ! cookie_warning_required_stats( cmplz_user_region ).
	 *
	 * @return array|null {prefix, force_stats, consenttype}; null when unreadable.
	 */
	public static function complianz_settings() {
		if ( null !== self::$complianz_settings_override ) {
			return self::$complianz_settings_override;
		}
		if ( ! class_exists( 'COMPLIANZ', false ) || ! isset( COMPLIANZ::$banner_loader, COMPLIANZ::$company ) ) {
			return null;
		}
		try {
			$loader  = COMPLIANZ::$banner_loader;
			$company = COMPLIANZ::$company;
			$prefix  = $loader->get_cookie_prefix();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Complianz's own filters, read, not invented.
			$type = apply_filters( 'cmplz_user_consenttype', $company->get_default_consenttype() );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- as above.
			$region = apply_filters( 'cmplz_user_region', $company->get_default_region() );
			$force  = ! $loader->cookie_warning_required_stats( $region );
		} catch ( Throwable $e ) {
			return null;
		}
		if ( ! is_string( $prefix ) || 1 !== preg_match( '/^cmplz_/', $prefix ) ) {
			return null;
		}
		return array( 'prefix' => $prefix, 'force_stats' => $force, 'consenttype' => is_string( $type ) ? $type : '' );
	}

	/**
	 * @param array $s complianz_settings().
	 * @return bool Whether a stored allow can grant: only the explicit opt-in type; every other type, or none, grants nothing.
	 */
	public static function complianz_grants( $s ) {
		return isset( $s['consenttype'] ) && 'optin' === $s['consenttype'];
	}

	/**
	 * @param array $s complianz_settings().
	 * @return bool forceEnableStats: Complianz writes statistics=allow on every load, so it is no answer.
	 */
	public static function complianz_forced( $s ) {
		return in_array( $s['force_stats'], array( true, 1, '1', 'true' ), true );
	}

	/**
	 * CookieYes v3 (cookie-law-info 3.5.8, lite/frontend/js/script.js:53-68):
	 * `cookieyes-consent` = comma-joined `key:value` pairs; `action:yes` once the
	 * visitor acted (:1031, :1084, :1100). Nothing counts before an action, a
	 * category `no` after one is a refusal, a `yes` grants only with
	 * `consent:yes`. All copies are read together: a `no` in any copy wins.
	 *
	 * @return array {an, ad, pz}
	 */
	private static function cookieyes_purposes() {
		$copies = self::cookie_values( 'cookieyes-consent' );
		$all    = ',' . implode( ',,', $copies ) . ',';
		$has    = function ( $pair ) use ( $all ) {
			return false !== strpos( $all, ',' . $pair . ',' );
		};
		$value  = function ( $category ) use ( $copies, $has ) {
			if ( ! $copies || ! $has( 'action:yes' ) ) {
				return Aopy_Consent::STATE_UNKNOWN;
			}
			if ( $has( $category . ':no' ) ) {
				return Aopy_Consent::STATE_DENIED;
			}
			return ( $has( $category . ':yes' ) && $has( 'consent:yes' ) ) ? Aopy_Consent::STATE_GRANTED : Aopy_Consent::STATE_UNKNOWN;
		};
		$ad = $value( 'advertisement' );
		return array( 'an' => $value( 'analytics' ), 'ad' => $ad, 'pz' => $ad );
	}

	/**
	 * Cookiebot: `CookieConsent` (cookiebot 4.8.1, src/lib/Cookie_Consent.php:53-63):
	 * `0` = the visitor declined, necessary cookies only -> denied; `-1` =
	 * outside a consent region, every category accepted with no click; `-2` =
	 * no response; else `{...,statistics:true|false,marketing:true|false,
	 * method:'explicit'|'implied',...}`. R1-735 (TRACKING B, both sides): only
	 * an `explicit` answer counts; `implied` (Cookiebot's uc.js also marks `-1`
	 * and a copy without a method as implied) is unknown for every purpose.
	 * One `false` in any counted copy is a refusal.
	 *
	 * @return array {an, ad, pz}
	 */
	private static function cookiebot_purposes() {
		$an = array();
		$ad = array();
		foreach ( self::cookie_values( 'CookieConsent' ) as $copy ) {
			if ( '0' === $copy ) {
				$an[] = 'false';
				$ad[] = 'false';
				continue;
			}
			if ( ! preg_match( '/[{,]\s*method\s*:\s*\'explicit\'\s*[,}]/', $copy ) ) {
				continue;
			}
			if ( preg_match( '/[{,]\s*statistics\s*:\s*(true|false)\s*[,}]/', $copy, $m ) ) {
				$an[] = $m[1];
			}
			if ( preg_match( '/[{,]\s*marketing\s*:\s*(true|false)\s*[,}]/', $copy, $m ) ) {
				$ad[] = $m[1];
			}
		}
		$ad = self::stated( $ad, 'true', 'false' );
		return array( 'an' => self::stated( $an, 'true', 'false' ), 'ad' => $ad, 'pz' => $ad );
	}

	/**
	 * Across every copy: one $no is a refusal; a grant needs a $yes and no $no.
	 *
	 * @param array  $values
	 * @param string $yes
	 * @param string $no
	 * @return string granted|denied|unknown
	 */
	private static function stated( $values, $yes, $no ) {
		if ( in_array( $no, $values, true ) ) {
			return Aopy_Consent::STATE_DENIED;
		}
		return in_array( $yes, $values, true ) ? Aopy_Consent::STATE_GRANTED : Aopy_Consent::STATE_UNKNOWN;
	}

	/**
	 * Every copy of a cookie, decoded. A host-only and a domain-wide copy of one
	 * name both arrive in the Cookie header, and PHP's $_COOKIE keeps only one,
	 * so $_COOKIE is read only when there is no header. A copy that is not
	 * valid percent-encoding or not UTF-8 is no answer, as decodeURIComponent
	 * throws in the tracker. What it returns is the read Aopy_Consent_Evidence
	 * records (R1-878).
	 *
	 * @param string $name Exact cookie name.
	 * @return string[]
	 */
	public static function cookie_values( $name ) {
		if ( ! isset( $_SERVER['HTTP_COOKIE'] ) || ! is_string( $_SERVER['HTTP_COOKIE'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared to literals, never stored or output.
			$one = isset( $_COOKIE[ $name ] ) && is_string( $_COOKIE[ $name ] ) ? wp_unslash( $_COOKIE[ $name ] ) : null;
			$out = null === $one ? array() : array( $one );
			Aopy_Consent_Evidence::cookie( $name, $out );
			return $out;
		}
		$out = array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- parsed and compared to literals, never stored or output.
		foreach ( explode( ';', wp_unslash( $_SERVER['HTTP_COOKIE'] ) ) as $pair ) {
			$pair = ltrim( $pair, ' ' );
			$eq   = strpos( $pair, '=' );
			if ( false === $eq || substr( $pair, 0, $eq ) !== $name ) {
				continue;
			}
			$raw = substr( $pair, $eq + 1 );
			if ( preg_match( '/%(?![0-9A-Fa-f]{2})/', $raw ) ) {
				continue;
			}
			$value = rawurldecode( $raw );
			if ( 1 === preg_match( '//u', $value ) ) {
				$out[] = $value;
			}
		}
		Aopy_Consent_Evidence::cookie( $name, $out );
		return $out;
	}

	/**
	 * @param string $start
	 * @return bool Whether a cookie whose name starts with $start was sent.
	 */
	private static function cookie_name_starts( $start ) {
		$header = isset( $_SERVER['HTTP_COOKIE'] ) && is_string( $_SERVER['HTTP_COOKIE'] ) ? $_SERVER['HTTP_COOKIE'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- prefix test only.
		if ( '' === $header ) {
			foreach ( array_keys( $_COOKIE ) as $key ) {
				if ( 0 === strpos( (string) $key, $start ) ) {
					return true;
				}
			}
			return false;
		}
		return false !== strpos( '; ' . preg_replace( '/;\s*/', '; ', $header ), '; ' . $start );
	}
}
