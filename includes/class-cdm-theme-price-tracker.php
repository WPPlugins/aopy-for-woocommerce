<?php
/**
 * 1.15.0: a sign-up in the WoodMart theme's own price tracker ("Urmărește
 * prețul") becomes an Aopy price alert, so a store keeps its theme pop-up and
 * hides the Aopy button. Off unless Aopy says the store's Price Alert flow
 * takes these sign-ups (heartbeat `theme_price_tracker_active`).
 *
 * WoodMart's handler is closed source and may end in die(), so a hook after it
 * may never run, and its nonce action is unknown. This hook runs first, never
 * prints, exits or throws, buffers WoodMart's answer, and at `shutdown`
 * forwards only a sign-up WoodMart itself answered "signed". PHP runs shutdown
 * functions before it flushes output buffers, and priority 0 runs before
 * core's wp_ob_end_flush_all (priority 1). The send goes through the queue, so
 * the shopper's request never waits for Aopy.
 *
 * No cookie-consent gate: a typed email and a click on the theme's button are
 * the shopper's own request, and Aopy asks them to confirm by email.
 *
 * @package Aopy_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Aopy_Theme_Price_Tracker {

	/** '1' = Aopy's Price Alert flow takes WoodMart sign-ups (Aopy_Heartbeat stores it). */
	const OPTION_ACTIVE = 'aopy_theme_price_tracker_active';

	/** WoodMart's admin-ajax action for "add to price tracker". */
	const AJAX_ACTION = 'woodmart_add_to_price_tracker';

	/** The route's `targetPrice` shape: anything else would make Aopy refuse the whole sign-up. */
	const TARGET_PRICE = '/^\d{1,7}(\.\d{1,2})?$/';

	/** The route's `pageUrl` limit. */
	const MAX_URL = 500;

	const ROUTE = '/api/track/plugin-price-alert';

	/**
	 * Sign-ups forwarded per hour, store-wide. WoodMart's guest nonce is shared
	 * by every logged-out visitor, so a script can get "signed" answers at will:
	 * this cap keeps such a flood from filling the shared send queue (500 jobs)
	 * and from spending the store's Aopy confirmation-mail budget. A real store
	 * sees a few sign-ups a day. Store-wide, not per IP: behind a proxy or CDN
	 * REMOTE_ADDR is the proxy, and a forwarded header is the client's to forge.
	 */
	const HOURLY_CAP = 30;

	/** { start, count } of the current hour's forwarded sign-ups. */
	const HOUR_TRANSIENT = 'aopy_theme_pt_hour';

	/** @var array|null { body, level } read by begin() in this request. */
	private static $pending = null;

	public static function init() {
		if ( '1' !== get_option( self::OPTION_ACTIVE, '0' ) || ! Aopy_Api_Client::is_configured() ) {
			return;
		}
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( __CLASS__, 'begin' ), -1000 );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( __CLASS__, 'begin' ), -1000 );
	}

	/** Reads the sign-up and starts buffering WoodMart's answer. */
	public static function begin() {
		try {
			if ( null !== self::$pending ) {
				return;
			}
			$body = self::read_signup();
			if ( null === $body ) {
				return;
			}
			self::$pending = array(
				'body'  => $body,
				'level' => ob_get_level(),
			);
			ob_start();
			add_action( 'shutdown', array( __CLASS__, 'finish' ), 0 );
		} catch ( Throwable $e ) {
			self::log_daily( 'error', 'theme price tracker: ' . $e->getMessage() );
		}
	}

	/** Reads WoodMart's answer and queues the sign-up it accepted. The buffer is left for PHP to flush. */
	public static function finish() {
		$pending       = self::$pending;
		self::$pending = null;
		if ( null === $pending ) {
			return;
		}
		try {
			if ( ob_get_level() !== $pending['level'] + 1 ) {
				self::log_daily( 'buffer', 'the output buffer around the WoodMart answer changed; sign-up not forwarded' );
				return;
			}
			$answer = json_decode( (string) ob_get_contents(), true );
			if ( ! is_array( $answer ) || ! isset( $answer['data'] ) || ! is_array( $answer['data'] ) || ! isset( $answer['data']['state'] ) ) {
				self::log_daily( 'answer', 'WoodMart answer not understood; sign-up not forwarded' );
				return;
			}
			$data = $answer['data'];
			if ( 'signed' !== $data['state'] ) {
				return;
			}
			if ( ( isset( $answer['success'] ) && false === $answer['success'] ) || ( isset( $data['success'] ) && false === $data['success'] ) ) {
				return;
			}
			// The merchant's tracking switch wins, as it does for the Aopy button; the lost sign-up is logged.
			if ( ! get_option( 'aopy_tracking_enabled', true ) ) {
				self::log_daily( 'tracking_off', 'Aopy tracking is off in the plugin settings; WoodMart price tracker sign-ups are not sent to Aopy' );
				return;
			}
			if ( ! self::take_hourly_slot() ) {
				self::log_daily( 'throttle', 'more than ' . self::HOURLY_CAP . ' WoodMart price tracker sign-ups this hour; the rest of the hour is not sent to Aopy' );
				return;
			}
			Aopy_Send_Queue::price_alert( $pending['body'] );
		} catch ( Throwable $e ) {
			self::log_daily( 'error', 'theme price tracker: ' . $e->getMessage() );
		}
	}

	/** @return array|null The route body, or null when there is no valid email or product. */
	private static function read_signup() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WoodMart checks its own nonce; only a sign-up it answered "signed" is forwarded.
		// A logged-in shopper's pop-up has no email field and WoodMart signs their account: the account email wins over
		// a posted one, so a crafted post cannot have Aopy mail an address WoodMart never signed.
		$email = '';
		if ( is_user_logged_in() ) {
			$user  = wp_get_current_user();
			$email = isset( $user->user_email ) ? sanitize_email( (string) $user->user_email ) : '';
		}
		if ( '' === $email && isset( $_POST['user_email'] ) && is_string( $_POST['user_email'] ) ) {
			$email = sanitize_email( wp_unslash( $_POST['user_email'] ) );
		}
		if ( '' === $email || ! is_email( $email ) || strlen( $email ) > 254 ) {
			return null;
		}
		$product_id = self::posted_id( 'product_id' );
		if ( $product_id <= 0 ) {
			return null;
		}
		$body = array(
			'source'            => 'woodmart',
			'productExternalId' => (string) $product_id,
		);
		$variation_id = self::posted_id( 'variation_id' );
		if ( $variation_id > 0 ) {
			$body['variationExternalId'] = (string) $variation_id;
		}
		$body['email'] = $email;
		$target        = self::target_price();
		if ( null !== $target ) {
			$body['targetPrice'] = $target;
		}
		$body['lang']    = 0 === strpos( strtolower( (string) determine_locale() ), 'ro' ) ? 'ro' : 'en';
		$body['pageUrl'] = self::page_url( $product_id );
		return $body;
	}

	/** @param string $key */
	private static function posted_id( $key ) {
		return ( isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ) ? absint( $_POST[ $key ] ) : 0;
	}

	/** @return string|null "149,99" and "149.99" both give "149.99"; empty, zero or out of the route's shape gives null. */
	private static function target_price() {
		if ( ! isset( $_POST['desired_price'] ) || ! is_scalar( $_POST['desired_price'] ) || ! function_exists( 'wc_format_decimal' ) ) {
			return null;
		}
		$raw = trim( sanitize_text_field( wp_unslash( (string) $_POST['desired_price'] ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( '' === $raw ) {
			return null;
		}
		$price = (string) wc_format_decimal( $raw, 2 );
		return ( preg_match( self::TARGET_PRICE, $price ) && (float) $price > 0 ) ? $price : null;
	}

	/**
	 * Aopy refuses a page on another host, so a referer from elsewhere falls back to the product page.
	 *
	 * @param int $product_id
	 */
	private static function page_url( $product_id ) {
		foreach ( array( wp_get_referer(), get_permalink( $product_id ) ) as $url ) {
			if ( is_string( $url ) && strlen( $url ) <= self::MAX_URL && preg_match( '#^https?://#i', $url ) && self::on_site( $url ) ) {
				return $url;
			}
		}
		return home_url();
	}

	/** @param string $url */
	private static function on_site( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$site = wp_parse_url( home_url(), PHP_URL_HOST );
		return is_string( $host ) && is_string( $site ) && strtolower( $host ) === strtolower( $site );
	}

	/**
	 * One log line per kind a day, so a theme update that changes WoodMart's answer is seen without filling the log.
	 *
	 * @param string $kind
	 * @param string $message
	 */
	private static function log_daily( $kind, $message ) {
		$transient = 'aopy_theme_pt_log_' . $kind;
		if ( false !== get_transient( $transient ) ) {
			return;
		}
		set_transient( $transient, 1, DAY_IN_SECONDS );
		Aopy_Api_Client::log_failure( self::ROUTE, $message );
	}

	/** @return bool True when this hour still has room under HOURLY_CAP; counts the sign-up. */
	private static function take_hourly_slot() {
		$now  = time();
		$hour = get_transient( self::HOUR_TRANSIENT );
		if ( ! is_array( $hour ) || ! isset( $hour['start'], $hour['count'] ) || $now - (int) $hour['start'] >= HOUR_IN_SECONDS ) {
			$hour = array(
				'start' => $now,
				'count' => 0,
			);
		}
		if ( (int) $hour['count'] >= self::HOURLY_CAP ) {
			return false;
		}
		$hour['count'] = (int) $hour['count'] + 1;
		set_transient( self::HOUR_TRANSIENT, $hour, HOUR_IN_SECONDS );
		return true;
	}

	/** Test seam: forgets this request's sign-up. */
	public static function reset_for_tests() {
		self::$pending = null;
	}
}
