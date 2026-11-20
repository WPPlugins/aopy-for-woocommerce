<?php
/**
 * class-cdm-ad-share.php
 *
 * The checkout box "share my orders with Meta, Google and TikTok" (R1-884): shown, captured and frozen
 * on the order, and read back for the paid order's call to Aopy. Same shape as the email opt-in
 * (class-cdm-optin.php) with nothing shared: its own switch, field, meta keys and text, so ticking one
 * box never sets the other.
 *
 * It is about order data only. It never reads or changes the cookie answer, the visitor id or the
 * tracker, and it is offered whatever the banner answer was: a plain unticked box, never a pop-up.
 *
 * Every path fails closed. Off until Aopy switches it on, shown only in Romanian and English, never
 * pre-ticked, never required. Only a yes is frozen, with the text, version, language, time, shop and
 * privacy page the shopper saw, tied to its order id: a renewal or a copied order carrying the same
 * meta is not that order, so it never sends a grant. A checkout that did not show the box (a theme
 * without the hook, express buttons, admin, REST, pay-for-order, renewals) records nothing.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Ad_Share {

	/** '1' only after Aopy switched it on (Aopy_Ad_Share_Remote); absent = off, also on a new install. */
	const OPTION_ENABLED     = 'aopy_ad_share_enabled';
	const OPTION_SHOP        = 'aopy_ad_share_shop';
	const OPTION_PRIVACY_URL = 'aopy_ad_share_privacy_url';

	/** The last Aopy ask handled. Set only by an Aopy that knows the box, so it is also the sign that Aopy accepts adShareConsent. */
	const OPTION_REMOTE_REV = 'aopy_ad_share_remote_rev';

	/** When the merchant switched it off on the WordPress settings page (unix seconds). */
	const OPTION_LOCAL_OFF_AT = 'aopy_ad_share_local_off_at';

	const FIELD_NAME     = 'aopy_ad_share';
	const MARKER_NAME    = 'aopy_ad_share_shown';
	const BLOCK_FIELD_ID = 'aopy/ad-share';
	const BLOCK_META_KEY = '_wc_other/aopy/ad-share';

	const META_ANSWER      = '_aopy_ad_share';
	const META_VERSION     = '_aopy_ad_share_v';
	const META_TEXT        = '_aopy_ad_share_text';
	const META_LOCALE      = '_aopy_ad_share_locale';
	const META_AT          = '_aopy_ad_share_at';
	const META_SHOP        = '_aopy_ad_share_shop';
	const META_PRIVACY_URL = '_aopy_ad_share_privacy_url';
	const META_ORDER       = '_aopy_ad_share_order';

	/** Aopy's limits for the order-confirm field, in UTF-16 units. */
	const SHOP_MAX = 200;
	const URL_MAX  = 512;
	const TEXT_MAX = 1500;

	/** The block version registered in this request; the Store API submit records it. */
	public static $registered_version = null;

	/** True after this request's classic submit froze a yes on an order WooCommerce had not saved yet. */
	public static $stamp_due = false;

	public static function init() {
		self::ensure_install_default();
		add_action( 'woocommerce_review_order_before_submit', array( __CLASS__, 'render_classic' ) );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'capture_classic' ), 20, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'stamp_classic_order' ), 30, 1 );
		add_action( 'woocommerce_init', array( __CLASS__, 'register_block_field' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'capture_block' ), 20, 1 );
		Aopy_Ad_Share_Remote::init();
		Aopy_Ad_Share_Links::init();
	}

	/** Stores the off default once, so the checkout's switch read is an autoloaded option, never a query for a missing row. */
	public static function ensure_install_default() {
		if ( null === get_option( self::OPTION_ENABLED, null ) ) {
			add_option( self::OPTION_ENABLED, '0' );
		}
	}

	/** @return bool The switch alone. */
	public static function is_enabled() {
		return '1' === (string) get_option( self::OPTION_ENABLED, '' );
	}

	/** @return bool Whether an Aopy ask was handled, which only an Aopy that accepts the box sends. */
	public static function server_supports() {
		return '' !== (string) get_option( self::OPTION_REMOTE_REV, '' );
	}

	/**
	 * A shop name the box may show, or null: 1..200 UTF-16 units, no markup, line break or placeholder.
	 *
	 * @param mixed $shop
	 * @return string|null
	 */
	public static function clean_shop( $shop ) {
		if ( ! is_string( $shop ) ) {
			return null;
		}
		$shop = trim( $shop );
		if ( '' === $shop || 1 !== preg_match( '//u', $shop ) || 1 === preg_match( '/[<>{}\x00-\x1F\x7F]/', $shop ) ) {
			return null;
		}
		return Aopy_Heartbeat_Store::utf16_truncate( $shop, self::SHOP_MAX ) === $shop ? $shop : null;
	}

	/**
	 * A privacy page address the box may link to, or null: https, at most 512 characters, nothing that
	 * could leave an HTML attribute.
	 *
	 * @param mixed $url
	 * @return string|null
	 */
	public static function clean_privacy_url( $url ) {
		if ( ! is_string( $url ) || strlen( $url ) > self::URL_MAX || 0 !== strpos( $url, 'https://' ) ) {
			return null;
		}
		if ( 1 === preg_match( '/[\s"\'<>\x60\\\\{}]/', $url ) || false === filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return null;
		}
		return $url;
	}

	/**
	 * The one gate before the box is offered: switched on from Aopy, an Aopy that accepts it, a shop
	 * name and privacy page to fill it with, a store that reports orders to Aopy, and a public key to
	 * build the withdrawal link the text promises.
	 *
	 * @return bool
	 */
	public static function is_offerable() {
		return self::is_enabled()
			&& self::server_supports()
			&& null !== self::clean_shop( get_option( self::OPTION_SHOP, '' ) )
			&& null !== self::clean_privacy_url( get_option( self::OPTION_PRIVACY_URL, '' ) )
			&& (bool) get_option( 'aopy_tracking_enabled', true )
			&& Aopy_Api_Client::is_configured()
			&& null !== Aopy_Heartbeat::public_key();
	}

	/** @return string|null ro|en when the box is offered in this request, else null. */
	public static function offer_language() {
		return self::is_offerable() ? Aopy_Ad_Share_Texts::language( determine_locale() ) : null;
	}

	// =====================================================================
	// Classic checkout
	// =====================================================================

	public static function render_classic() {
		$language = self::offer_language();
		if ( null === $language ) {
			return;
		}
		$version = Aopy_Ad_Share_Texts::version( $language, 'classic' );
		$parts   = Aopy_Ad_Share_Texts::classic_parts( $version, get_option( self::OPTION_SHOP, '' ) );
		if ( null === $parts ) {
			return;
		}
		woocommerce_form_field(
			self::FIELD_NAME,
			array(
				'type'     => 'checkbox',
				'class'    => array( 'form-row', 'aopy-ad-share' ),
				'label'    => $parts[0],
				'required' => false,
				'default'  => 0,
			),
			0
		);
		echo '<p class="form-row aopy-ad-share-details"><a href="' . esc_url( get_option( self::OPTION_PRIVACY_URL, '' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $parts[1] ) . '</a></p>';
		echo '<input type="hidden" name="' . esc_attr( self::MARKER_NAME ) . '" value="' . esc_attr( $version ) . '" />';
	}

	/**
	 * 1 or on is a yes; anything else with the marker is a no; no marker, or a marker that is not a
	 * classic version, is "not shown". Only a yes is written. A no on a resubmitted order removes an
	 * earlier yes of that order.
	 *
	 * @param WC_Order $order
	 * @param array    $data Unused.
	 */
	public static function capture_classic( $order, $data = array() ) {
		if ( ! $order instanceof WC_Order || ! self::is_offerable() ) {
			return;
		}
		// WooCommerce checked its checkout nonce before this hook.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$marker = isset( $_POST[ self::MARKER_NAME ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::MARKER_NAME ] ) ) : '';
		$raw    = isset( $_POST[ self::FIELD_NAME ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD_NAME ] ) ) : '';
		// phpcs:enable
		if ( 'classic' !== Aopy_Ad_Share_Texts::version_surface( $marker ) ) {
			return;
		}
		if ( '1' === $raw || 'on' === $raw ) {
			self::$stamp_due = self::freeze( $order, $marker ) && (int) $order->get_id() <= 0;
			return;
		}
		self::$stamp_due = false;
		self::forget( $order );
	}

	/**
	 * A new classic order has no id while woocommerce_checkout_create_order runs; this ties its yes to
	 * the id once WooCommerce saved it. Only the yes this request's submit froze, and never over a tie
	 * to another order (a copied yes stays untied). Runs after the tracker's own save, so it saves itself.
	 *
	 * @param int $order_id
	 */
	public static function stamp_classic_order( $order_id ) {
		if ( ! self::$stamp_due ) {
			return;
		}
		self::$stamp_due = false;
		$order           = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || 'yes' !== $order->get_meta( self::META_ANSWER, true ) || (int) $order->get_id() <= 0 ) {
			return;
		}
		if ( '' !== (string) $order->get_meta( self::META_ORDER, true ) ) {
			return;
		}
		$order->update_meta_data( self::META_ORDER, (string) $order->get_id() );
		$order->save();
	}

	// =====================================================================
	// Checkout Block (Store API)
	// =====================================================================

	/** Location order (saved only on the order, never prefilled from the account), optional, no default. */
	public static function register_block_field() {
		self::$registered_version = null;
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		$language = self::offer_language();
		if ( null === $language ) {
			return;
		}
		$version = Aopy_Ad_Share_Texts::version( $language, 'block' );
		$label   = Aopy_Ad_Share_Texts::fill( $version, get_option( self::OPTION_SHOP, '' ), get_option( self::OPTION_PRIVACY_URL, '' ) );
		if ( null === $label ) {
			return;
		}
		self::$registered_version = $version;
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => self::BLOCK_FIELD_ID,
				'label'    => $label,
				'location' => 'order',
				'type'     => 'checkbox',
				'required' => false,
			)
		);
	}

	/**
	 * Freezes a ticked block box. WooCommerce has saved its additional fields by this hook (proven for
	 * the opt-in on WooCommerce 11.2.1, cdm-woocommerce.php). Only a yes is written and saved here; no
	 * other path ever turns WooCommerce's key into a yes, so an order whose value was unreadable here
	 * sends nothing.
	 *
	 * @param WC_Order $order
	 */
	public static function capture_block( $order ) {
		if ( ! $order instanceof WC_Order || null === self::$registered_version || ! self::is_offerable() ) {
			return;
		}
		if ( ! self::block_ticked( $order ) ) {
			return;
		}
		if ( self::freeze( $order, self::$registered_version ) ) {
			$order->save();
		}
	}

	/**
	 * WooCommerce's own key for the block box, read like the opt-in's resolve().
	 *
	 * @param WC_Order $order
	 * @return bool
	 */
	private static function block_ticked( $order ) {
		$value = $order->get_meta( self::BLOCK_META_KEY, true );
		return true === $value || 1 === $value || in_array( $value, array( '1', 'yes', 'true' ), true );
	}

	// =====================================================================
	// The frozen answer
	// =====================================================================

	/**
	 * @param WC_Order $order
	 * @param string   $version
	 * @return bool Whether a yes was written.
	 */
	private static function freeze( $order, $version ) {
		$shop = self::clean_shop( get_option( self::OPTION_SHOP, '' ) );
		$url  = self::clean_privacy_url( get_option( self::OPTION_PRIVACY_URL, '' ) );
		$text = Aopy_Ad_Share_Texts::fill( $version, $shop, $url );
		if ( null === $shop || null === $url || null === $text ) {
			return false;
		}
		$order->update_meta_data( self::META_ANSWER, 'yes' );
		$order->update_meta_data( self::META_VERSION, $version );
		$order->update_meta_data( self::META_TEXT, $text );
		$order->update_meta_data( self::META_LOCALE, Aopy_Ad_Share_Texts::version_language( $version ) );
		$order->update_meta_data( self::META_AT, gmdate( 'c' ) );
		$order->update_meta_data( self::META_SHOP, $shop );
		$order->update_meta_data( self::META_PRIVACY_URL, $url );
		if ( (int) $order->get_id() > 0 ) {
			$order->update_meta_data( self::META_ORDER, (string) $order->get_id() );
		} else {
			$order->delete_meta_data( self::META_ORDER );
		}
		return true;
	}

	/** @param WC_Order $order */
	private static function forget( $order ) {
		foreach ( array( self::META_ANSWER, self::META_VERSION, self::META_TEXT, self::META_LOCALE, self::META_AT, self::META_SHOP, self::META_PRIVACY_URL, self::META_ORDER ) as $key ) {
			$order->delete_meta_data( $key );
		}
	}

	/**
	 * This order's own frozen yes, checked again: tied to this order id, a known version, and a text
	 * that is still exactly its template filled with the frozen shop and address.
	 *
	 * @param WC_Order $order
	 * @return array|null {version, language, surface, text, shop, privacy_url, at}
	 */
	public static function order_record( $order ) {
		if ( ! $order instanceof WC_Order || 'yes' !== $order->get_meta( self::META_ANSWER, true ) ) {
			return null;
		}
		if ( (int) $order->get_id() <= 0 || (string) $order->get_id() !== (string) $order->get_meta( self::META_ORDER, true ) ) {
			return null;
		}
		$version = (string) $order->get_meta( self::META_VERSION, true );
		$shop    = self::clean_shop( $order->get_meta( self::META_SHOP, true ) );
		$url     = self::clean_privacy_url( $order->get_meta( self::META_PRIVACY_URL, true ) );
		$text    = (string) $order->get_meta( self::META_TEXT, true );
		$at      = (string) $order->get_meta( self::META_AT, true );
		if ( null === $shop || null === $url || Aopy_Ad_Share_Texts::fill( $version, $shop, $url ) !== $text ) {
			return null;
		}
		if ( Aopy_Heartbeat_Store::utf16_truncate( $text, self::TEXT_MAX ) !== $text || 1 !== preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/', $at ) ) {
			return null;
		}
		$language = Aopy_Ad_Share_Texts::version_language( $version );
		if ( (string) $order->get_meta( self::META_LOCALE, true ) !== $language ) {
			return null;
		}
		// Re-read at payment: a block resubmit with the box unticked leaves WooCommerce's key off.
		if ( 'block' === Aopy_Ad_Share_Texts::version_surface( $version ) && ! self::block_ticked( $order ) ) {
			return null;
		}
		return array(
			'version'     => $version,
			'language'    => $language,
			'surface'     => Aopy_Ad_Share_Texts::version_surface( $version ),
			'text'        => $text,
			'shop'        => $shop,
			'privacy_url' => $url,
			'at'          => $at,
		);
	}

	/**
	 * The order-confirm body's adShareConsent: this order's yes, only while the box is on and Aopy
	 * accepts the field. Null otherwise: the plugin never sends a no.
	 *
	 * @param WC_Order $order
	 * @return array|null
	 */
	public static function body_field( $order ) {
		if ( ! self::is_enabled() || ! self::server_supports() ) {
			return null;
		}
		$record = self::order_record( $order );
		if ( null === $record ) {
			return null;
		}
		return array(
			'textVersion' => $record['version'],
			'locale'      => $record['language'],
			'text'        => $record['text'],
			'shopName'    => $record['shop'],
			'privacyUrl'  => $record['privacy_url'],
			'decidedAt'   => $record['at'],
			'surface'     => $record['surface'],
		);
	}
}
