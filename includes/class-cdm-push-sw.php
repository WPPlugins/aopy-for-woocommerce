<?php
/**
 * Web-push service worker route (DESIGN-PUSH.md section 1.2, PUSH-SPIKE.md section 3).
 *
 * Serves /aopy-push-sw.js from the site's OWN origin (a service worker must be same-origin) as a one-line
 * stub that imports the real worker from Aopy. The stub must stay byte-identical to PUSH_SW_STUB_BODY in
 * src/lib/push/shopify-app-proxy.ts; tests/guards/push-sw-stub-parity.test.ts enforces it.
 * Worker scope is /aopy-push/ (a worker's scope cannot be wider than its path allows without a header, and
 * /aopy-push-sw.js can control any path, so we register it with scope /aopy-push/ only).
 *
 * Cache plugins must NOT cache this file (it must answer with application/javascript, never an HTML page):
 *  - WP Rocket: Settings > Advanced Rules > Never Cache URL(s): /aopy-push-sw.js
 *  - LiteSpeed Cache: Cache > Excludes > Do Not Cache URIs: /aopy-push-sw.js
 *  - Cloudflare: Cache Rule, URI Path equals /aopy-push-sw.js, Bypass cache.
 *
 * @package Aopy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Push_SW {

	const STUB          = 'importScripts("https://app.aopy.com/push/v1/sw-core.js");' . "\n";
	const QUERY_VAR     = 'aopy_push_sw';
	const RULES_OPTION  = 'aopy_push_sw_rules_version';
	const SW_PATH       = '/aopy-push-sw.js';
	const SW_SCOPE      = '/aopy-push/';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'add_rewrite' ), 10 );
		add_action( 'init', array( __CLASS__, 'maybe_flush' ), 99 );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'serve' ), 0 );
	}

	public static function add_rewrite() {
		add_rewrite_rule( '^aopy-push-sw\.js$', 'index.php?' . self::QUERY_VAR . '=1', 'top' );
	}

	public static function query_vars( $vars ) {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/** Flush once per plugin version, so an update that ships or changes the rule takes effect. */
	public static function maybe_flush() {
		if ( get_option( self::RULES_OPTION ) === AOPY_WOOCOMMERCE_VERSION ) {
			return;
		}
		flush_rewrite_rules( false );
		update_option( self::RULES_OPTION, AOPY_WOOCOMMERCE_VERSION, false );
	}

	/** Activation hook: the class is loaded by the main file just before, so the rule exists when we flush. */
	public static function activate() {
		self::add_rewrite();
		flush_rewrite_rules( false );
		update_option( self::RULES_OPTION, AOPY_WOOCOMMERCE_VERSION, false );
	}

	public static function deactivate() {
		flush_rewrite_rules( false );
		delete_option( self::RULES_OPTION );
	}

	public static function serve() {
		if ( '1' !== (string) get_query_var( self::QUERY_VAR ) ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the shared constant cache plugins read.
		}
		status_header( 200 );
		header( 'Content-Type: application/javascript; charset=utf-8' );
		header( 'Cache-Control: no-cache' );
		header( 'X-Content-Type-Options: nosniff' );
		echo self::STUB; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant JavaScript, not user input.
		exit;
	}
}
