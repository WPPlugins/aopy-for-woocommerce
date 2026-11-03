<?php
/**
 * class-cdm-cache-compat.php
 *
 * Keeps page-speed plugins from delaying or combining Aopy's tracker loader
 * (1.7.0, L07-T11).
 *
 * WHY: WP Rocket's "Delay JavaScript execution", LiteSpeed Cache's JS
 * deferral, SiteGround Optimizer, Autoptimize and Cloudflare Rocket Loader all
 * hold inline scripts until the visitor first moves the mouse or taps. The
 * loader (Aopy_Tracker_Script, handle `aopy-tracker-loader`) is an inline
 * script, so on those stores a visitor who reads a page and leaves is never
 * counted -- the page view that browse-abandonment needs most. Server-side
 * cart and order events are immune (they are PHP hooks); only the browser
 * tracker needs this.
 *
 * WHAT: each plugin's own documented exclusion filter gets the loader's
 * markers appended, and the inline tag gets the attributes those tools honour
 * (`data-cfasync="false"` for Rocket Loader, `data-no-optimize` / `data-no-defer`
 * for LiteSpeed, `nowprocket` for WP Rocket). Filters of plugins that are not
 * installed never fire, so this costs nothing where it does not apply.
 *
 * Cached HTML never carries a visitor id: the loader holds only the public tk_
 * key, the API origin and this site's /aopy/v1/id address. The id comes from
 * the browser's own `_cdm_aid` cookie or from that route, which answers
 * Cache-Control: no-store (R3-6; tests/run.php asserts it).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Cache_Compat {

	/** Substrings that identify the loader's inline script and the SDK file. */
	const PATTERNS = array( 'aopy-tracker-loader', '/tracker/v1/cdm.min.js', 'window.cdm' );

	public static function init() {
		// Array-of-patterns filters.
		foreach ( array(
			'rocket_delay_js_exclusions',           // WP Rocket: delay JS execution.
			'rocket_exclude_defer_js',              // WP Rocket: load JS deferred.
			'rocket_exclude_js',                    // WP Rocket: minify/combine.
			'rocket_excluded_inline_js_content',    // WP Rocket: combine inline JS.
			'litespeed_optm_js_defer_exc',          // LiteSpeed: defer / delay.
			'litespeed_optimize_js_excludes',       // LiteSpeed: minify/combine.
			'sgo_javascript_combine_excluded_inline_content', // SiteGround: combine inline.
		) as $filter ) {
			add_filter( $filter, array( __CLASS__, 'append_patterns' ) );
		}
		// SiteGround's async/combine exclusions take script HANDLES.
		add_filter( 'sgo_js_async_exclude', array( __CLASS__, 'append_handle' ) );
		add_filter( 'sgo_javascript_combine_exclude', array( __CLASS__, 'append_handle' ) );
		// Autoptimize takes one comma-separated string.
		add_filter( 'autoptimize_filter_js_exclude', array( __CLASS__, 'append_csv' ) );
		// WordPress 6.3+: attributes on the inline tag itself.
		add_filter( 'wp_inline_script_attributes', array( __CLASS__, 'loader_attributes' ), 10, 2 );
	}

	/**
	 * @param mixed $list Whatever the plugin passed; an array is expected.
	 * @return array
	 */
	public static function append_patterns( $list ) {
		$list = is_array( $list ) ? $list : ( is_string( $list ) && '' !== $list ? array( $list ) : array() );
		foreach ( self::PATTERNS as $pattern ) {
			if ( ! in_array( $pattern, $list, true ) ) {
				$list[] = $pattern;
			}
		}
		return $list;
	}

	/**
	 * @param mixed $handles
	 * @return array
	 */
	public static function append_handle( $handles ) {
		$handles = is_array( $handles ) ? $handles : array();
		if ( ! in_array( Aopy_Tracker_Script::HANDLE, $handles, true ) ) {
			$handles[] = Aopy_Tracker_Script::HANDLE;
		}
		return $handles;
	}

	/**
	 * @param mixed $csv
	 * @return string
	 */
	public static function append_csv( $csv ) {
		$parts = array_filter( array_map( 'trim', explode( ',', is_string( $csv ) ? $csv : '' ) ), 'strlen' );
		foreach ( self::PATTERNS as $pattern ) {
			if ( ! in_array( $pattern, $parts, true ) ) {
				$parts[] = $pattern;
			}
		}
		return implode( ', ', $parts );
	}

	/**
	 * Only the loader's own inline tag (id `aopy-tracker-loader-js-after`).
	 *
	 * @param array  $attributes
	 * @param string $javascript
	 * @return array
	 */
	public static function loader_attributes( $attributes, $javascript = '' ) {
		if ( ! is_array( $attributes ) || ! isset( $attributes['id'] ) || Aopy_Tracker_Script::HANDLE . '-js-after' !== $attributes['id'] ) {
			return $attributes;
		}
		$attributes['data-cfasync']     = 'false';
		$attributes['data-no-optimize'] = '1';
		$attributes['data-no-defer']    = '1';
		$attributes['nowprocket']       = true;
		return $attributes;
	}
}
