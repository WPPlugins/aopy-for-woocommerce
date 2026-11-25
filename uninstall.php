<?php
/**
 * Uninstall handler for Aopy for WooCommerce.
 *
 * Runs ONLY on delete (not deactivate). WordPress loads this file
 * automatically when the plugin is removed, so it must never assume the
 * plugin's own classes are loaded -- nothing here calls into includes/.
 *
 * WHAT IS DELETED: every option this plugin writes, including the stored `rk_`
 * REST key and the cached `tk_` public key. Leaving a credential behind in
 * wp_options after a merchant has explicitly removed the plugin is the actual
 * hazard here -- a later database export, migration, or site clone would carry
 * a live key for an account the merchant believes is disconnected.
 *
 * THE LIST IS DUPLICATED HERE ON PURPOSE. This file must never load the
 * plugin's classes (see above), so it cannot read the OPTION_ constants that
 * name these rows. A new option added anywhere in includes/ has to be added
 * here by hand -- which is exactly why they are grouped and commented by owner
 * rather than listed flat.
 *
 * WHAT IS DELIBERATELY NOT DELETED: the `_aopy_tracking_sent` order meta flag.
 * That flag is this plugin's idempotency record -- it is what stops one order
 * being reported to Aopy twice. Deleting it would mean that if the merchant
 * ever reinstalls, previously-reported orders look unreported, and any
 * backfill would double-count real conversions into their ad accounts.
 * Order meta also belongs to the merchant's own commerce records, not to us.
 * Aopy-side data is not touched either -- this file runs on the WordPress
 * server and has no authority over a remote account; the readme points
 * merchants at their Aopy account for that.
 *
 * @package Aopy_For_WooCommerce
 */

// Guard: WordPress defines this only during a genuine uninstall. Without it,
// a direct request to this file would wipe live settings.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// STOP QUEUED WORK BEFORE DELETING THE OPTIONS THAT DRIVE IT (I10,
// 2026-09-07). Action Scheduler stores its queue in its own tables, entirely
// independent of wp_options -- deleting the options above never touches it.
// Left alone, the daily aopy_plugin_heartbeat recurring action, and any
// aopy_retry_order_send / aopy_retry_refund_send chain still in flight, keep
// firing into a plugin that no longer has any classes loaded to catch the
// hook, forever (and survive a later reinstall). Names are hardcoded rather
// than read from class constants for the same reason the option list above
// is: this file must never load includes/.
//
// HOOK ONLY, NO GROUP (1.6.1). Action Scheduler cancels "every action of a
// hook" only when it is given the hook ALONE; given a hook plus a group it
// cancels just the actions whose args are exactly array(), which no retry or
// queued send has. Until 1.6.1 this block passed the group, so every
// order/refund retry chain survived uninstall -- measured on a real
// WooCommerce 11.1 install. The hook names are this plugin's own.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'aopy_plugin_heartbeat' );
	as_unschedule_all_actions( 'aopy_retry_order_send' );
	as_unschedule_all_actions( 'aopy_retry_refund_send' );
	as_unschedule_all_actions( 'aopy_send_queued' );
	// Opt-in retry chain and the one-shot outage re-send (class-cdm-retry.php, 1.11.0).
	as_unschedule_all_actions( 'aopy_retry_optin_send' );
	as_unschedule_all_actions( 'aopy_requeue_outage_rejects' );
	// Order status posts and their one-time heal pass (class-cdm-status-tracker.php, 1.12.0).
	as_unschedule_all_actions( 'aopy_status_send' );
	as_unschedule_all_actions( 'aopy_status_heal' );
	// Coupon-command poll chain and verdict retries (class-cdm-commands.php, 1.9.0).
	as_unschedule_all_actions( 'aopy_command_poll' );
	as_unschedule_all_actions( 'aopy_command_result' );
	// Catalogue pass chain (class-cdm-catalogue.php, 1.10.0).
	as_unschedule_all_actions( 'aopy_catalogue_pass' );
	// Review push chain (class-cdm-reviews-push.php, 1.10.2).
	as_unschedule_all_actions( 'aopy_reviews_push' );
}

// Queued storefront sends keep their body in one `aopy_sq_<job>` option each
// (class-cdm-send-queue.php), and changed reviews one `aopy_rdh_<id>` or
// `aopy_rdl_<id>` row each (class-cdm-reviews-queue.php). Their names are per
// item, so they are cleared by prefix; the actions that would have drained them
// were unscheduled above.
function aopy_uninstall_delete_queued_sends() {
	global $wpdb;
	foreach ( array( 'aopy_sq_', 'aopy_rdh_', 'aopy_rdl_' ) as $aopy_prefix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prefix delete at uninstall; no WordPress API deletes options by prefix.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $aopy_prefix ) . '%' ) );
	}
}
if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $aopy_sq_site ) {
		switch_to_blog( $aopy_sq_site );
		aopy_uninstall_delete_queued_sends();
		restore_current_blog();
	}
} else {
	aopy_uninstall_delete_queued_sends();
}

$aopy_options = array(
	// Merchant-entered settings (class-cdm-settings.php).
	'aopy_rest_key',
	'aopy_api_base_url',
	'aopy_tracking_enabled',
	// One-click connect: the pending { nonce, created_at } state
	// (class-cdm-connect.php). Never holds a credential itself -- the nonce
	// is single-use and short-lived -- but it is this plugin's own option
	// all the same.
	'aopy_connect_state',
	'aopy_connected_org',
	// Checkout opt-in (class-cdm-optin.php).
	'aopy_checkout_optin_enabled',
	'aopy_checkout_optin_label',
	'aopy_checkout_optin_remote_rev',
	'aopy_checkout_optin_local_saved_at',
	'aopy_checkout_optin_label_saved_at',
	// Ad-sharing checkout box: switch, shop name, privacy page, last Aopy ask, WordPress "off" time (class-cdm-ad-share.php).
	'aopy_ad_share_enabled',
	'aopy_ad_share_shop',
	'aopy_ad_share_privacy_url',
	'aopy_ad_share_remote_rev',
	'aopy_ad_share_local_off_at',
	// Send diagnostics (class-cdm-api-client.php).
	'aopy_last_send_ok_at',
	'aopy_last_send_error',
	'aopy_clock_offset',
	// Storefront send-queue index: order and size of the queued sends (class-cdm-send-queue.php, 1.11.0).
	'aopy_send_queue_index',
	// Last withdrawal-index prune (class-cdm-consent-queue.php, 1.11.0).
	'aopy_consent_prune_at',
	// Heartbeat state, including the cached public tracking key
	// (class-cdm-heartbeat.php).
	'aopy_public_key',
	'aopy_consent_mode',
	'aopy_consent_mode_at',
	'aopy_consent_refused_at',
	'aopy_app_base_url',
	'aopy_integration_linked',
	'aopy_last_heartbeat_at',
	'aopy_site_url_mismatch',
	'aopy_heartbeat_due',
	'aopy_version_seen',
	'aopy_connect_refused',
	'aopy_data_path',
	'aopy_price_drop_active',
	'aopy_back_in_stock_active',
	'aopy_store_block_off_until',
	// Order-rail consent evidence switched off for a day after a 400 (class-cdm-consent-evidence.php, 1.15.2).
	'aopy_consent_evidence_off_until',
	// WoodMart price tracker forwarding switch (class-cdm-theme-price-tracker.php, 1.15.0).
	'aopy_theme_price_tracker_active',
	// Coupon commands: poll backoff, recent verdicts, run lock (class-cdm-commands.php).
	'aopy_cmd_backoff',
	'aopy_cmd_done',
	'aopy_cmd_lock',
	// Last refresh heartbeat a poll answer asked for (class-cdm-commands-poller.php, 1.15.4).
	'aopy_poll_refresh_at',
	// Catalogue push: Aopy's contract version, the pass in flight, its lock,
	// the last complete pass and the next due time (class-cdm-catalogue.php).
	'aopy_cat_push',
	'aopy_cat_run',
	'aopy_cat_lock',
	'aopy_cat_last_full',
	'aopy_cat_next_at',
	// Review push: Aopy's contract version, the full pass and the changes
	// stream in flight, the lock, the due flag, the last complete pass, the
	// version it ran for and the queued action's time (class-cdm-reviews-push.php,
	// class-cdm-reviews-queue.php). The changed rows are cleared by prefix above.
	'aopy_rev_push',
	'aopy_rev_run',
	'aopy_rev_chg',
	'aopy_rev_lock',
	'aopy_rev_full_due',
	'aopy_rev_last_full',
	'aopy_rev_version',
	'aopy_rev_next_at',
	// Status heal pass: done flag, the order ids left, the waits for Aopy's
	// answer (class-cdm-status-tracker.php, 1.12.0).
	'aopy_status_heal_done',
	'aopy_status_heal_ids',
	'aopy_status_heal_waits',
	// Web-push service-worker rewrite rule version (class-cdm-push-sw.php).
	'aopy_push_sw_rules_version',
);

// Transients the plugin writes (class-cdm-theme-price-tracker.php, 1.15.0): the
// hourly forwarding count and the once-a-day log gates. They expire on their
// own, but a removed plugin leaves nothing behind.
$aopy_transients = array(
	'aopy_theme_pt_hour',
	'aopy_theme_pt_log_error',
	'aopy_theme_pt_log_buffer',
	'aopy_theme_pt_log_answer',
	'aopy_theme_pt_log_tracking_off',
	'aopy_theme_pt_log_throttle',
);

foreach ( $aopy_options as $aopy_option ) {
	delete_option( $aopy_option );
}
foreach ( $aopy_transients as $aopy_transient ) {
	delete_transient( $aopy_transient );
}

// Multisite: options are per-site, so a network-wide delete must clear each
// site's copy. get_sites() exists on single-site installs too but returns an
// empty result, so this is safe either way.
if ( is_multisite() ) {
	$aopy_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $aopy_site_ids as $aopy_site_id ) {
		switch_to_blog( $aopy_site_id );
		foreach ( $aopy_options as $aopy_option ) {
			delete_option( $aopy_option );
		}
		foreach ( $aopy_transients as $aopy_transient ) {
			delete_transient( $aopy_transient );
		}
		restore_current_blog();
	}
}
