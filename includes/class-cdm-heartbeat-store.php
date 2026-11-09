<?php
/**
 * class-cdm-heartbeat-store.php
 *
 * The shop facts the heartbeat reports, read from WordPress and WooCommerce.
 * Holds no state and sends nothing: Aopy_Heartbeat builds the body, sends it and
 * applies the answer, and keeps its public methods for these three facts.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Heartbeat_Store {

	/**
	 * 1.9.0: the shop facts Aopy needs to connect a store whose own REST API a
	 * firewall blocks (a signed heartbeat is then the connect). Software and shop
	 * settings only: never a shopper, an order or a count.
	 *
	 * The time zone is wp_timezone_string(), never the timezone_string option
	 * (empty on a site set to a UTC offset): Aopy writes coupon expiry dates in
	 * this zone, and WooCommerce reads a date without a zone as this zone.
	 *
	 * @return array { currency: string|null, timezone, site_title, capabilities[] }
	 */
	public static function store_block() {
		$currency = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
		$timezone = function_exists( 'wp_timezone_string' ) ? (string) wp_timezone_string() : '';
		$title    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		return array(
			'currency'     => preg_match( '/^[A-Z]{3}$/', $currency ) ? $currency : null,
			'timezone'     => self::utf16_truncate( $timezone, 64 ),
			'site_title'   => self::utf16_truncate( $title, 200 ),
			'capabilities' => array_merge(
				class_exists( 'Aopy_Commands' ) ? Aopy_Commands::capabilities() : array(),
				class_exists( 'Aopy_Catalogue' ) ? Aopy_Catalogue::capabilities() : array(),
				class_exists( 'Aopy_Reviews_Push' ) ? Aopy_Reviews_Push::capabilities() : array(),
				// R1-604: a capability, not a top-level key: the heartbeat schema is strict.
				class_exists( 'Aopy_Identity' ) ? Aopy_Identity::capabilities() : array()
			),
		);
	}

	/**
	 * Cuts a string to at most $max UTF-16 units, the unit Aopy's length limit
	 * counts (an emoji is two). Never splits a character; invalid UTF-8 becomes ''.
	 *
	 * @param string $value
	 * @param int    $max
	 * @return string
	 */
	public static function utf16_truncate( $value, $max ) {
		$chars = preg_split( '//u', $value, -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $chars ) {
			return '';
		}
		$out   = '';
		$units = 0;
		foreach ( $chars as $char ) {
			$len = strlen( $char ) >= 4 ? 2 : 1;
			if ( $units + $len > $max ) {
				break;
			}
			$units += $len;
			$out   .= $char;
		}
		return $out;
	}

	/**
	 * @return bool Whether the store keeps orders in the HPOS tables.
	 *
	 * Read through WooCommerce's own utility, never inferred from a version
	 * number: HPOS has been the DEFAULT since 8.2 but is switchable per store,
	 * and a plugin that assumes the default is a plugin that reads the wrong
	 * table on the stores that changed it.
	 */
	public static function hpos_enabled() {
		if (
			class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' )
		) {
			return (bool) \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		}
		return false;
	}
}
