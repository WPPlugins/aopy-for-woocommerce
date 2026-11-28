<?php
/**
 * Plugin Name: Aopy for WooCommerce
 * Description: Connects your WooCommerce store to Aopy (aopy.com) for email marketing, abandoned-cart recovery and automation. Adds a checkout newsletter opt-in and one-click cart-recovery links, and reports orders and refunds server-side. GDPR-aware via the WP Consent API.
 * Version: 1.15.6
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * WC tested up to: 11.2
 * Author: Aopy
 * Author URI: https://aopy.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: aopy-for-woocommerce
 * Domain Path: /languages
 *
 * There is deliberately NO plugin-homepage header above. WordPress.org's
 * upload validator rejects a submission that gives the plugin and author
 * homepages the same value, and it accepts either one alone. aopy.com
 * describes the company and the service, not this plugin specifically, so the
 * author one is the honest half to keep. Add the plugin one back only if a
 * public page about the plugin itself ever exists -- aopy.com's WooCommerce
 * page is NOT one, it redirects to the app login. Rejected on upload
 * 2026-09-11.
 *
 * ============================================================================
 * WHY THIS PLUGIN EXISTS (task #20, 2026-07-26)
 * ============================================================================
 * WooCommerce is 38-59% of the Romanian e-commerce market and had ZERO
 * tracking signal into Aopy before this plugin -- no order data, no
 * abandoned-cart signal, nothing. Klaviyo and Omnisend (the two directly
 * comparable shipped WordPress.org plugins in this exact space) both
 * authenticate outbound calls with a merchant-pasted API key and run
 * entirely server-side (PHP hooks), never a browser snippet. This plugin
 * follows the same shape: paste one key (Settings > Aopy), the
 * plugin does the rest.
 *
 * TRANSPORT: cart events go to Aopy's public /api/track endpoint; ORDER
 * events go to the money-adjacent /api/track/order-confirm endpoint (GAP B
 * fix, 2026-08-12 -- see includes/class-cdm-order-tracker.php's header for
 * why /api/track alone left every order's ad-platform fan-out unfired).
 * Both are authenticated via the Authorization: Bearer <rk_...> header --
 * the REST-key credential class Aopy's ingest API added specifically for
 * this plugin (see includes/class-cdm-api-client.php's header for the full
 * contract). This is a DIFFERENT, simpler integration path from Aopy's existing OAuth
 * "Connect your store" flow (which syncs historical orders via WooCommerce's
 * own REST API) -- this plugin adds live BEHAVIORAL signal server-side,
 * the equivalent of Aopy's Shopify Web Pixel for WooCommerce merchants.
 *
 * ============================================================================
 * THREE VENDOR-VERIFIED FACTS THIS PLUGIN IS BUILT AROUND
 * ============================================================================
 * 1. HPOS (High-Performance Order Storage) has been the DEFAULT since
 *    WooCommerce 8.2 (Oct 2023). A direct $wpdb query against wp_postmeta for
 *    order data silently returns NOTHING on a modern store -- this plugin
 *    reads orders ONLY through the CRUD API (wc_get_order()), never raw
 *    postmeta. Compatibility is declared below, before WooCommerce inits.
 *
 * 2. woocommerce_checkout_order_processed does NOT fire for orders placed
 *    through the Checkout Block (Store API) -- WooCommerce's own FAQ, verbatim:
 *    "woocommerce_checkout_order_processed will not fire on Store API
 *    requests from the blocks." The block flow has its own separate hook,
 *    woocommerce_store_api_checkout_order_processed. ~13% of live stores run
 *    the block checkout today and rising (it has been the default for NEW
 *    stores since WC 8.3). A plugin hooking only the classic event silently
 *    misses that slice of real orders -- this plugin registers BOTH.
 *
 *    BOTH OF THEM FIRE BEFORE PAYMENT, though (woocommerce/woocommerce#28113),
 *    so neither can be a conversion: an order exists there, but no money has
 *    moved. They mark CHECKOUT STARTED. The conversion fires separately, on
 *    woocommerce_payment_complete plus the processing/completed status
 *    transitions -- see includes/class-cdm-order-tracker.php's header for the
 *    full reasoning and for why all three are needed to cover cash on
 *    delivery and bank transfer.
 *
 * 3. The WP Consent API's five real categories are functional, statistics,
 *    statistics-anonymous, marketing, preferences -- there is NO "analytics"
 *    category. This plugin maps on-site measurement to 'statistics' and
 *    advertising click identifiers to 'marketing' deliberately (see
 *    class-cdm-consent.php) rather than guessing a name match.
 *
 * ============================================================================
 * WHAT CHANGED IN 1.3.0, AND WHY
 * ============================================================================
 * 1.2.2 had one consent gate answering three different questions, and it
 * returned "no" whenever no consent-management plugin was installed -- the
 * common case. A merchant installed the plugin, pasted a key, read "Tracking is
 * active" on the settings screen, and received nothing, forever, with no
 * diagnostic anywhere. Three separate defects made that state undetectable:
 * the gate itself, a settings page whose "active" claim could not be false, and
 * a comment promising a connection test that did not exist.
 *
 * 1.3.0 splits the gate by question (class-cdm-consent.php), reports orders
 * under the merchant's contractual basis while STATING the shopper's real
 * consent so Aopy's own ledger decides, and gives the settings screen a real
 * status panel plus a "Send test event" button that proves the whole path.
 *
 * It also closes the plugin's distribution and feedback loops: a heartbeat that
 * tells Aopy this installation exists and returns the public tracking key, an
 * on-site tracker enqueued from that key, a self-hosted update channel, a
 * checkout newsletter opt-in for both checkouts, and cart-recovery deep links.
 *
 * Full vendor research: .claude/knowledge/raw/2026-07-26_woocommerce-plugin-contract-verified.md
 * ============================================================================
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

define( 'AOPY_WOOCOMMERCE_VERSION', '1.15.6' );
define( 'AOPY_WOOCOMMERCE_PLUGIN_FILE', __FILE__ );
define( 'AOPY_WOOCOMMERCE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

/**
 * HPOS compatibility declaration -- MUST run on before_woocommerce_init,
 * before WooCommerce itself finishes loading. FeaturesUtil may not exist yet
 * at plugin-load time on an older WooCommerce, hence the class_exists guard
 * (never a hard dependency the whole plugin file would fatal on).
 *
 * cart_checkout_blocks (1.9.1): the opt-in is a registered Additional Checkout
 * Field, and the order hooks cover the Store API. Proven in WordPress
 * Playground on WooCommerce 11.2.1 before declaring: a ticked box on the block
 * checkout saved `_wc_other/aopy/marketing-optin` = 1 and `_aopy_optin` = yes,
 * an unticked one saved neither.
 */
add_action(
	'before_woocommerce_init',
	function() {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

// 1.11.0: the bundled translations (languages/). On `init`, as WordPress 6.7+
// expects, so no translated string is read before it.
add_action(
	'init',
	function() {
		load_plugin_textdomain( 'aopy-for-woocommerce', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
);

/**
 * Bootstrap. Waits for plugins_loaded so WooCommerce (a soft dependency, not
 * bundled) is guaranteed loaded before this plugin touches any WC_* class --
 * activating this plugin without WooCommerce active must show an admin
 * notice, never a fatal white-screen.
 */
add_action(
	'plugins_loaded',
	function() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function() {
					echo '<div class="notice notice-error"><p>' .
						esc_html__( 'Aopy requires WooCommerce to be installed and active.', 'aopy-for-woocommerce' ) .
						'</p></div>';
				}
			);
			return;
		}

		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-consent.php';
	require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-consent-withdrawal.php';
	require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-send-gate.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-consent-evidence.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-consent-cmp.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-attribution.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-attribution-capture.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-attribution-order.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-send-result.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-api-bodies.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-api-client.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-connection-test.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-consent-queue.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-send-queue.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-optin.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-optin-remote.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-ad-share-texts.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-ad-share.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-ad-share-remote.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-ad-share-links.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-heartbeat-store.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-heartbeat.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-commands-plan.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-commands-results.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-commands-runner.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-commands-poller.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-commands.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-catalogue-payload.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-catalogue-pass.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-catalogue.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-reviews-queue.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-reviews-payload.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-reviews-dirty.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-reviews-changes.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-reviews-pass.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-reviews-push.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-settings.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-settings-status.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-settings-parts.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-settings-text.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-settings-form.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-auto-update.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-connect.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-retry.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-order-body.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-order-tracker.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-cart-tracker.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-refund-tracker.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-status-tracker.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-tracker-script.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-cache-compat.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-identity.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-popups.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-price-watch.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-theme-price-tracker.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-deep-links.php';
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-push-sw.php';
		// No self-updater (removed 1.4.0). WordPress.org guideline 8 prohibits
		// "serving updates or otherwise installing plugins ... from servers
		// other than WordPress.org's", so the directory build must never
		// carry one. Updates reach every install through WordPress.org, which
		// matches them to this plugin's folder name -- a store that installed
		// the direct-download zip (folder `aopy/`) receives directory updates
		// automatically once the listing at slug `aopy` exists.

		Aopy_Settings::init();
		Aopy_Connect::init();
		Aopy_Attribution::init();
		Aopy_Send_Queue::init();
		Aopy_Retry::init();
		Aopy_Order_Tracker::init();
		Aopy_Cart_Tracker::init();
		Aopy_Refund_Tracker::init();
		Aopy_Status_Tracker::init();
		Aopy_Optin::init();
		Aopy_Ad_Share::init();
		Aopy_Heartbeat::init();
		Aopy_Commands::init();
		Aopy_Catalogue::init();
		Aopy_Reviews_Push::init();
		Aopy_Tracker_Script::init();
		Aopy_Cache_Compat::init();
		Aopy_Identity::init();
		Aopy_Popups::init();
		Aopy_Price_Watch::init();
		Aopy_Theme_Price_Tracker::init();
		Aopy_Deep_Links::init();
		Aopy_Push_SW::init();
	}
);

/**
 * Activation.
 *
 * Deliberately does almost nothing. WordPress includes this file and fires the
 * activation hook AFTER plugins_loaded has already run for the request, so the
 * bootstrap above has not executed and none of this plugin's classes exist
 * here. Anything more ambitious than a flag would be a fatal on activation --
 * the one error a merchant cannot recover from without FTP.
 *
 * The flag is drained by Aopy_Heartbeat on the next admin request, which is the
 * plugins-list page the merchant is redirected to a moment later.
 */
register_activation_hook(
	__FILE__,
	function() {
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-push-sw.php';
		Aopy_Push_SW::activate();
		if ( class_exists( 'Aopy_Heartbeat' ) ) {
			Aopy_Heartbeat::mark_due();
			return;
		}
		// Ordinary activation path: the class genuinely is not loaded yet. The
		// literal is Aopy_Heartbeat::OPTION_DUE, whose only other reader is the
		// class itself.
		update_option( 'aopy_heartbeat_due', '1', false );
	}
);

/**
 * Deactivation: drop the /aopy-push-sw.js rewrite rule, the coupon-command
 * poll (1.9.0), the catalogue pass (1.10.0) and the review push (1.10.2), so a
 * deactivated plugin asks Aopy for nothing. A re-activation sends the whole
 * catalogue and every approved review again.
 */
register_deactivation_hook(
	__FILE__,
	function() {
		require_once AOPY_WOOCOMMERCE_PLUGIN_DIR . 'includes/class-cdm-push-sw.php';
		Aopy_Push_SW::deactivate();
		if ( class_exists( 'Aopy_Commands' ) ) {
			Aopy_Commands::unschedule_all();
		}
		if ( class_exists( 'Aopy_Catalogue' ) ) {
			Aopy_Catalogue::unschedule_all();
		}
		if ( class_exists( 'Aopy_Reviews_Push' ) ) {
			Aopy_Reviews_Push::unschedule_all();
		}
	}
);
