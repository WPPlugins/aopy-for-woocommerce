<?php
/**
 * class-cdm-ad-share-links.php
 *
 * The withdrawal line for the ad-sharing box (R1-884): in the customer's order e-mails (HTML and plain
 * text, never the admin's) and on the order page (My Account and the classic thank-you page). The link
 * opens Aopy's one-button page; it carries the store's public key, the order id, the sha256 of the
 * order key (never the key, which opens the order on the shop) and the language the shopper read.
 * Printed only for this order's own yes, while the box is on, in the frozen language.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Ad_Share_Links {

	public static function init() {
		add_action( 'woocommerce_email_order_meta', array( __CLASS__, 'email_line' ), 20, 4 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'order_page_line' ), 20, 1 );
	}

	/**
	 * @param WC_Order $order
	 * @return string|null The withdrawal address, or null when the order shows no line.
	 */
	public static function withdraw_url( $order ) {
		$link = self::link( $order );
		return null === $link ? null : $link[1];
	}

	/**
	 * woocommerce_email_order_meta.
	 *
	 * @param WC_Order $order
	 * @param bool     $sent_to_admin
	 * @param bool     $plain_text
	 * @param mixed    $email Unused.
	 */
	public static function email_line( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		if ( $sent_to_admin ) {
			return;
		}
		$link = self::link( $order );
		if ( null === $link ) {
			return;
		}
		if ( $plain_text ) {
			// A plain-text e-mail is not HTML: the fixed line and an address built from encoded parts.
			echo "\n" . Aopy_Ad_Share_Texts::withdraw_line( $link[0], $link[1] ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			return;
		}
		self::print_html( $link );
	}

	/**
	 * woocommerce_order_details_after_order_table.
	 *
	 * @param WC_Order $order
	 */
	public static function order_page_line( $order ) {
		$link = self::link( $order );
		if ( null !== $link ) {
			self::print_html( $link );
		}
	}

	/**
	 * @param WC_Order $order
	 * @return array|null array( language, address )
	 */
	private static function link( $order ) {
		if ( ! $order instanceof WC_Order || ! Aopy_Ad_Share::is_enabled() ) {
			return null;
		}
		$record = Aopy_Ad_Share::order_record( $order );
		$key    = Aopy_Heartbeat::public_key();
		$secret = (string) $order->get_order_key();
		if ( null === $record || null === $key || '' === $secret ) {
			return null;
		}
		$query = array(
			's' => $key,
			'o' => (string) $order->get_id(),
			't' => hash( 'sha256', $secret ),
			'l' => $record['language'],
		);
		return array( $record['language'], Aopy_Heartbeat::app_base_url() . '/ad-sharing/withdraw?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) );
	}

	/** The line with the address as a link; text and address escaped. */
	private static function print_html( $link ) {
		$parts = explode( '{link}', (string) Aopy_Ad_Share_Texts::withdraw_line( $link[0], '{link}' ), 2 );
		echo '<p class="aopy-ad-share-withdraw">' . esc_html( $parts[0] ) . '<a href="' . esc_url( $link[1] ) . '">' . esc_html( $link[1] ) . '</a>' . esc_html( $parts[1] ?? '' ) . '</p>';
	}
}
