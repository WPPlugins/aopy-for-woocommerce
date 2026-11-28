<?php
/**
 * class-cdm-heartbeat.php
 *
 * Tells Aopy that this plugin exists, what it is running on, and whether it is
 * actually working -- and reads back the one thing the plugin cannot know on
 * its own, the organization's PUBLIC tracking key.
 *
 * ============================================================================
 * WHY A HEARTBEAT AT ALL
 * ============================================================================
 * The merchant-facing half of this integration lives in the Aopy dashboard,
 * and until now that dashboard could not distinguish a store that had never
 * installed the plugin from one where it was installed, misconfigured and
 * silently sending nothing. Every support conversation started with "can you
 * open wp-content/debug.log". The heartbeat replaces that with a fact the
 * dashboard already holds by the time anyone asks.
 *
 * It also closes the loop the other way. The browser SDK needs the org's
 * PUBLIC key (tk_...), which is a different credential from the rk_ REST key
 * the merchant pasted here -- asking them to paste a second key to get on-site
 * behaviour was the kind of step that does not get completed. The heartbeat is
 * authenticated with the key they already gave us, and the response carries the
 * public one.
 *
 * ============================================================================
 * WHAT IS SENT, AND WHAT IS NOT
 * ============================================================================
 * Sent: plugin/WooCommerce/WordPress/PHP versions, the site URL, whether HPOS
 * is on, whether a WP Consent API plugin is present, whether the checkout
 * opt-in is enabled, and the timestamp of the last successful send. Since
 * 1.9.0 also the shop's currency, time zone and site title, and whether this
 * install can run Aopy's coupon commands (`store`, see store_block()). That is
 * an installation profile.
 *
 * NOT sent: any shopper, order, product, email, or count of any of them, with
 * one exception since 1.10.2: on a store Aopy reads through the plugin, the
 * number of approved product reviews (`review_count`), one COUNT, so Aopy can
 * see a review push that missed some. This
 * request describes the software, never the store's customers. It is also the
 * one call in this plugin that runs on a schedule with no shopper present,
 * which is exactly why it must stay that way.
 *
 * ============================================================================
 * CADENCE
 * ============================================================================
 * Daily through Action Scheduler (WooCommerce's own scheduler, already a
 * dependency), plus once shortly after activation, plus on every settings save,
 * plus opportunistically after a successful order send. The last one is
 * throttled: it exists so a busy store self-reports without a dedicated cron
 * tick, not so a Black Friday sends one heartbeat per order.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Heartbeat {

	const HOOK  = 'aopy_plugin_heartbeat';
	const GROUP = 'aopy';

	/** Set at activation; drained on the next admin request. See maybe_send_due(). */
	const OPTION_DUE = 'aopy_heartbeat_due';

	/** Response fields, cached so the settings page and the script enqueue can
	 *  read them without a network call on every page load. */
	const OPTION_PUBLIC_KEY   = 'aopy_public_key';
	const OPTION_CONSENT_MODE = 'aopy_consent_mode';
	const OPTION_APP_BASE_URL = 'aopy_app_base_url';
	const OPTION_LINKED       = 'aopy_integration_linked';
	const OPTION_LAST_AT      = 'aopy_last_heartbeat_at';
	const OPTION_MISMATCH     = 'aopy_site_url_mismatch';

	/** Shortest gap between two order-triggered heartbeats. */
	const AFTER_ORDER_THROTTLE_SECONDS = 21600; // 6 hours.

	/**
	 * 1.9.0: the plugin version the last request saw. Autoloaded, so the check
	 * on every request reads memory, never the database.
	 */
	const OPTION_VERSION_SEEN = 'aopy_version_seen';

	/** 1.9.0: why Aopy refused to connect this store through the plugin, as Aopy said it. */
	const OPTION_CONNECT_REFUSED = 'aopy_connect_refused';

	/** 1.9.0: how Aopy reads this store's data, when Aopy says ('plugin' or 'rest'). */
	const OPTION_DATA_PATH = 'aopy_data_path';

	/** 1.9.0: until when the `store` block is left out because Aopy refused it. */
	const OPTION_STORE_OFF_UNTIL = 'aopy_store_block_off_until';

	/** 1.11.0: '1'/'0' whether Aopy has an active price-drop automation for this store (absent = an older Aopy that does not say). */
	const OPTION_PRICE_DROP_ACTIVE = 'aopy_price_drop_active';

	/** 1.13.0: '1'/'0' whether Aopy has an active Back in Stock automation for this store (absent = no button). */
	const OPTION_BACK_IN_STOCK_ACTIVE = 'aopy_back_in_stock_active';

	/** 1.15.0: '1'/'0' whether Aopy's Price Alert flow takes WoodMart price-tracker sign-ups (absent = off). */
	const OPTION_THEME_PRICE_TRACKER_ACTIVE = 'aopy_theme_price_tracker_active';

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'send' ) );

		// A plugin UPDATE fires no activation hook, and upgrader_process_complete
		// runs the OLD code during the update (1.8 never knew 1.9 exists), so the
		// new version notices itself on its first request instead.
		add_action( 'init', array( __CLASS__, 'maybe_note_version_change' ) );

		// Self-healing schedule: registered from init() rather than only from
		// the activation hook, so a store whose Action Scheduler tables were
		// rebuilt, or which was activated before this version existed, picks the
		// schedule back up on its own instead of going quiet forever.
		add_action( 'admin_init', array( __CLASS__, 'ensure_scheduled' ) );

		// Activation cannot send: WordPress includes the plugin file AFTER
		// plugins_loaded has already fired for the request, so none of this
		// plugin's classes are loaded when activate_ runs. The activation hook
		// therefore only sets a flag, and the next admin request drains it.
		add_action( 'admin_init', array( __CLASS__, 'maybe_send_due' ) );
	}

	/** Called from the activation hook in the main plugin file. */
	public static function mark_due() {
		update_option( self::OPTION_DUE, '1', false );
	}

	/**
	 * Runs on every request (init), so it costs one autoloaded option read and
	 * nothing else. On the first request after the version changed it records
	 * the new version and asks for one heartbeat: in wp-admin through the due
	 * flag (admin_init drains it in the same request); on the storefront through
	 * an Action Scheduler action, because a shopper's request never waits for
	 * Aopy. Without Action Scheduler the due flag waits for the next admin visit.
	 */
	public static function maybe_note_version_change() {
		if ( AOPY_WOOCOMMERCE_VERSION === (string) get_option( self::OPTION_VERSION_SEEN, '' ) ) {
			return;
		}
		update_option( self::OPTION_VERSION_SEEN, AOPY_WOOCOMMERCE_VERSION, true );
		if ( class_exists( 'Aopy_Catalogue' ) ) {
			Aopy_Catalogue::on_version_change(); // A new version sends a full catalogue pass.
		}
		if ( ! Aopy_Api_Client::is_configured() ) {
			return;
		}
		if ( class_exists( 'Aopy_Retry' ) ) {
			Aopy_Retry::on_version_change(); // G7: orders rejected while Aopy was unreachable are sent again once.
		}
		$is_admin = function_exists( 'is_admin' ) && is_admin();
		if ( ! $is_admin && function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_has_scheduled_action' ) ) {
			// Its own args, so it is told apart from the daily recurring action
			// (args array()), which is always pending.
			if ( ! as_has_scheduled_action( self::HOOK, array( 'version_change' ), self::GROUP ) ) {
				as_enqueue_async_action( self::HOOK, array( 'version_change' ), self::GROUP );
			}
			return;
		}
		self::mark_due();
	}

	public static function maybe_send_due() {
		if ( '1' !== (string) get_option( self::OPTION_DUE, '' ) ) {
			return;
		}
		delete_option( self::OPTION_DUE );
		if ( Aopy_Api_Client::is_configured() ) {
			self::send();
		}
	}

	public static function ensure_scheduled() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) || ! function_exists( 'as_next_scheduled_action' ) ) {
			return;
		}
		if ( as_next_scheduled_action( self::HOOK, array(), self::GROUP ) ) {
			return; // Already queued -- never stack a second daily chain.
		}
		as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::HOOK, array(), self::GROUP );
	}

	/**
	 * Opportunistic heartbeat on the back of a proven-good order send.
	 * Throttled hard: this runs inside a payment-complete hook.
	 */
	public static function maybe_send_after_order() {
		$last = get_option( self::OPTION_LAST_AT, '' );
		if ( is_string( $last ) && '' !== $last ) {
			$last_ts = strtotime( $last );
			if ( $last_ts && ( time() - $last_ts ) < self::AFTER_ORDER_THROTTLE_SECONDS ) {
				return;
			}
		}
		self::send();
	}

	/**
	 * Builds and sends the heartbeat, then applies the response.
	 *
	 * Never throws and never surfaces an error to the merchant: a heartbeat is
	 * diagnostics. A store whose heartbeat fails must keep tracking orders.
	 */
	public static function send() {
		if ( ! Aopy_Api_Client::is_configured() ) {
			return;
		}

		$body   = self::build_body();
		$result = Aopy_Api_Client::heartbeat( $body );

		// An Aopy that predates the `store` block refuses the whole body (its
		// schema is strict). The heartbeat itself must still arrive, so the same
		// body goes once more without the block, and the block stays off for a
		// day before it is offered again.
		if ( isset( $body['store'] ) && ! is_wp_error( $result ) && 400 === (int) wp_remote_retrieve_response_code( $result ) ) {
			update_option( self::OPTION_STORE_OFF_UNTIL, time() + DAY_IN_SECONDS, false );
			unset( $body['store'], $body['review_count'] );
			$result = Aopy_Api_Client::heartbeat( $body );
		}

		// Recorded even on failure: "last heartbeat attempted" is what stops
		// maybe_send_after_order() from retrying on every single order while
		// Aopy is unreachable.
		update_option( self::OPTION_LAST_AT, gmdate( 'c' ), false );

		if ( is_wp_error( $result ) ) {
			return;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $result ) ) {
			return;
		}

		$parsed = json_decode( (string) wp_remote_retrieve_body( $result ), true );
		if ( ! is_array( $parsed ) ) {
			return;
		}

		self::apply_response( $parsed );
	}

	/**
	 * @return array The /api/track/plugin-heartbeat body. The endpoint's schema
	 *               is `.strict()`, so an extra key 400s the whole request --
	 *               this array is the contract, not a superset of it.
	 */
	public static function build_body() {
		$body = array(
			'plugin_version'         => AOPY_WOOCOMMERCE_VERSION,
			'wc_version'             => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'wp_version'             => (string) get_bloginfo( 'version' ),
			'php_version'            => PHP_VERSION,
			'consent_api_present'    => Aopy_Consent::is_consent_api_present(),
			'consent_source'         => Aopy_Consent::consent_source(),
			'site_url'               => home_url(),
			'hpos'                   => self::hpos_enabled(),
			'checkout_optin_enabled' => Aopy_Optin::is_enabled(),
			'last_send_ok_at'        => Aopy_Api_Client::last_send_ok_at(),
		);
		// 1.15.0: the last Aopy rev handled; 1.15.1: the opt-in wording in use; R1-884: the ad-sharing box's switch, rev and privacy page.
		$body = array_merge( $body, Aopy_Optin_Remote::body_fields(), class_exists( 'Aopy_Ad_Share_Remote' ) ? Aopy_Ad_Share_Remote::body_fields() : array() );
		// 1.15.6 (R1-1044): the "Automatic updates" switch as WordPress will act on it. Absent (null) where there is no switch to read (multisite, WordPress before 5.5) or a filter threw, so Aopy shows "unknown". A read only: the merchant's click is the one writer.
		$auto_update = class_exists( 'Aopy_Auto_Update' ) ? Aopy_Auto_Update::reported_state() : null;
		if ( null !== $auto_update ) {
			$body['auto_update_enabled'] = $auto_update;
		}
		$off_until = (int) get_option( self::OPTION_STORE_OFF_UNTIL, 0 );
		if ( $off_until <= time() ) {
			$body['store'] = self::store_block();
			// 1.10.2 (R3-4): a plugin-path store's approved product reviews; null elsewhere.
			$review_count = class_exists( 'Aopy_Reviews_Push' ) ? Aopy_Reviews_Push::review_count() : null;
			if ( null !== $review_count ) {
				$body['review_count'] = $review_count;
			}
		}
		return $body;
	}

	/** @return array See Aopy_Heartbeat_Store::store_block(). */
	public static function store_block() {
		return Aopy_Heartbeat_Store::store_block();
	}

	/**
	 * @param string $value
	 * @param int    $max
	 * @return string See Aopy_Heartbeat_Store::utf16_truncate().
	 */
	public static function utf16_truncate( $value, $max ) {
		return Aopy_Heartbeat_Store::utf16_truncate( $value, $max );
	}

	/**
	 * @param array $parsed Decoded response body.
	 */
	private static function apply_response( $parsed ) {
		$linked = ! empty( $parsed['integration_linked'] );
		update_option( self::OPTION_LINKED, $linked ? '1' : '0', false );

		// 1.9.0: Aopy says why it did not connect this store through the plugin
		// (unsigned, host_mismatch, no_currency, store_connected_elsewhere, ...).
		// Stored as Aopy sent it, bounded; absent means nothing was refused.
		$refused = ( isset( $parsed['connect_refused'] ) && is_string( $parsed['connect_refused'] ) )
			? substr( sanitize_text_field( $parsed['connect_refused'] ), 0, 64 )
			: '';
		self::store_if_changed( self::OPTION_CONNECT_REFUSED, $refused );

		$data_path = ( isset( $parsed['data_path'] ) && in_array( $parsed['data_path'], array( 'plugin', 'rest' ), true ) ) ? $parsed['data_path'] : '';
		self::store_if_changed( self::OPTION_DATA_PATH, $data_path );

		// 1.15.0: `checkout_optin_request` rides every answer until Aopy sees it handled; R1-884: so does `ad_share_request`.
		Aopy_Optin_Remote::on_answer( $parsed, self::HOOK, self::GROUP );
		class_exists( 'Aopy_Ad_Share_Remote' ) && Aopy_Ad_Share_Remote::on_answer( $parsed, self::HOOK, self::GROUP );

		// 1.10.0: `catalogue_push` (absent = off) starts or stops the catalogue push.
		if ( class_exists( 'Aopy_Catalogue' ) ) {
			Aopy_Catalogue::apply_server_answer( $parsed );
		}
		// 1.10.2: `review_push` (absent = off) starts or stops the review push.
		if ( class_exists( 'Aopy_Reviews_Push' ) ) {
			Aopy_Reviews_Push::apply_server_answer( $parsed );
		}

		// 1.11.0: `price_drop_active` (a boolean) shows or hides the price-watch
		// button. Absent = an older Aopy: the stored value stays untouched.
		if ( isset( $parsed['price_drop_active'] ) && is_bool( $parsed['price_drop_active'] ) ) {
			self::store_if_changed( self::OPTION_PRICE_DROP_ACTIVE, $parsed['price_drop_active'] ? '1' : '0' );
		}

		// 1.13.0: `back_in_stock_active` (a boolean) shows or hides the Back in
		// Stock button. Absent = an Aopy that does not say: the stored value stays.
		if ( isset( $parsed['back_in_stock_active'] ) && is_bool( $parsed['back_in_stock_active'] ) ) {
			self::store_if_changed( self::OPTION_BACK_IN_STOCK_ACTIVE, $parsed['back_in_stock_active'] ? '1' : '0' );
		}

		// 1.15.0: `theme_price_tracker_active` (a boolean) starts or stops forwarding
		// WoodMart price-tracker sign-ups. Absent = an Aopy that does not say: the stored value stays.
		if ( isset( $parsed['theme_price_tracker_active'] ) && is_bool( $parsed['theme_price_tracker_active'] ) ) {
			self::store_if_changed( self::OPTION_THEME_PRICE_TRACKER_ACTIVE, $parsed['theme_price_tracker_active'] ? '1' : '0' );
		}

		// A linked store keeps its command poll alive (a no-op when one is queued).
		if ( $linked && class_exists( 'Aopy_Commands' ) ) {
			Aopy_Commands::ensure_scheduled();
		}

		// A store that is NOT linked to a connected WooCommerce integration gets
		// no public key, and must not keep using a stale one from a previous
		// link: the SDK would then load under an organization this store is no
		// longer attached to.
		if ( ! $linked ) {
			delete_option( self::OPTION_PUBLIC_KEY );
			delete_option( self::OPTION_MISMATCH );
			return;
		}

		if ( isset( $parsed['public_key'] ) && is_string( $parsed['public_key'] ) && '' !== $parsed['public_key'] ) {
			update_option( self::OPTION_PUBLIC_KEY, $parsed['public_key'], false );
		}
		if ( isset( $parsed['consent_mode'] ) && is_string( $parsed['consent_mode'] ) ) {
			update_option( self::OPTION_CONSENT_MODE, $parsed['consent_mode'], false );
			update_option( 'aopy_consent_mode_at', time(), false );
		}
		if ( isset( $parsed['app_base_url'] ) && is_string( $parsed['app_base_url'] ) && '' !== $parsed['app_base_url'] ) {
			update_option( self::OPTION_APP_BASE_URL, esc_url_raw( $parsed['app_base_url'] ), false );
		}

		// The server tells us when the site URL it has on file for the connected
		// store is not this site. That is a real, common failure -- a merchant
		// connects staging and installs the plugin on production, or migrates a
		// domain -- and it makes every order this plugin sends resolve to the
		// wrong store or to none.
		update_option( self::OPTION_MISMATCH, ! empty( $parsed['site_url_mismatch'] ) ? '1' : '0', false );
	}

	/** @return bool See Aopy_Heartbeat_Store::hpos_enabled(). */
	public static function hpos_enabled() {
		return Aopy_Heartbeat_Store::hpos_enabled();
	}

	/** @return string|null The cached public (tk_) key, or null when unlinked. */
	public static function public_key() {
		$value = get_option( self::OPTION_PUBLIC_KEY, '' );
		return ( is_string( $value ) && '' !== $value ) ? $value : null;
	}

	/** @return string The app origin to load the tracker from. */
	public static function app_base_url() {
		$value = get_option( self::OPTION_APP_BASE_URL, '' );
		if ( is_string( $value ) && '' !== $value ) {
			return rtrim( $value, '/' );
		}
		// Falls back to the API base the merchant already configured -- on every
		// normal install they are the same origin, and on a support-directed
		// staging override they should be.
		$api = get_option( 'aopy_api_base_url', Aopy_Api_Client::DEFAULT_BASE_URL );
		return rtrim( is_string( $api ) && '' !== $api ? $api : Aopy_Api_Client::DEFAULT_BASE_URL, '/' );
	}

	/** @return bool Whether Aopy reports this store linked to an integration. */
	public static function is_linked() {
		return '1' === (string) get_option( self::OPTION_LINKED, '' );
	}

	/** @return bool Whether Aopy reports a site-URL mismatch. */
	public static function has_site_url_mismatch() {
		return '1' === (string) get_option( self::OPTION_MISMATCH, '' );
	}

	/** @return string|null ISO-8601 timestamp of the last heartbeat attempt. */
	public static function last_at() {
		$value = get_option( self::OPTION_LAST_AT, '' );
		return ( is_string( $value ) && '' !== $value ) ? $value : null;
	}

	/**
	 * @param string $option
	 * @param string $value '' deletes the option.
	 */
	private static function store_if_changed( $option, $value ) {
		if ( '' === $value ) {
			if ( false !== get_option( $option, false ) ) {
				delete_option( $option );
			}
			return;
		}
		if ( get_option( $option, '' ) !== $value ) {
			update_option( $option, $value, false );
		}
	}

	/** @return string|null Why Aopy refused a plugin connect, or null when it did not. */
	public static function connect_refused() {
		$value = get_option( self::OPTION_CONNECT_REFUSED, '' );
		return ( is_string( $value ) && '' !== $value ) ? $value : null;
	}

	/**
	 * The settings screen's sentence for a refused plugin connect: what
	 * happened and what the merchant does next. One place for the wording.
	 *
	 * @return string|null Null when nothing was refused.
	 */
	public static function connect_refused_message() {
		$reason = self::connect_refused();
		if ( null === $reason ) {
			return null;
		}
		switch ( $reason ) {
			case 'unsigned':
				return __( 'Aopy could not confirm this request came from this plugin. Update the Aopy plugin to the latest version.', 'aopy-for-woocommerce' );
			case 'host_mismatch':
				return __( 'Aopy has a different website address for your WooCommerce store than this site. In Aopy, open Integrations > WooCommerce and check the store address.', 'aopy-for-woocommerce' );
			case 'no_currency':
				return __( 'Your store has no currency set. Set it in WooCommerce > Settings > General; Aopy checks again within a day.', 'aopy-for-woocommerce' );
			case 'store_connected_elsewhere':
				return __( 'This store is already connected to another Aopy workspace. Disconnect it there first, or contact Aopy support.', 'aopy-for-woocommerce' );
			case 'store_limit':
				return __( 'Your Aopy workspace already has a connected store, and a workspace holds one store. Disconnect the other store in Aopy first.', 'aopy-for-woocommerce' );
			case 'flag_off':
				return __( 'Connecting through this plugin is switched off for your Aopy workspace. Contact Aopy support.', 'aopy-for-woocommerce' );
			case 'lookup_failed':
				return __( 'Aopy could not finish connecting this store just now. It tries again by itself within a day; there is nothing to do.', 'aopy-for-woocommerce' );
			default:
				/* translators: %s: the short reason code Aopy sent. */
				return sprintf( __( 'Aopy could not connect this store through the plugin (reason: %s). Contact Aopy support.', 'aopy-for-woocommerce' ), $reason );
		}
	}

	/** @return string|null 'plugin' or 'rest' when Aopy said how it reads this store, else null. */
	public static function data_path() {
		$value = get_option( self::OPTION_DATA_PATH, '' );
		return ( is_string( $value ) && '' !== $value ) ? $value : null;
	}

	/** Forgets what Aopy said about the previous connection (a new key may be a new workspace). */
	public static function reset_connection_state() {
		delete_option( self::OPTION_CONNECT_REFUSED );
		delete_option( self::OPTION_DATA_PATH );
		delete_option( self::OPTION_STORE_OFF_UNTIL );
		if ( class_exists( 'Aopy_Catalogue' ) ) {
			Aopy_Catalogue::unschedule_all(); // Never continue the old workspace's pass.
		}
		if ( class_exists( 'Aopy_Reviews_Push' ) ) {
			Aopy_Reviews_Push::unschedule_all();
		}
	}

	/** @return string|null The organization's consent mode, as Aopy reports it. */
	public static function consent_mode() {
		$value = get_option( self::OPTION_CONSENT_MODE, '' );
		return ( is_string( $value ) && '' !== $value ) ? $value : null;
	}
}
