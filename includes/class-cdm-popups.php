<?php
/**
 * class-cdm-popups.php
 *
 * Popups on a WooCommerce storefront (1.5.0).
 *
 * ============================================================================
 * WHY WOOCOMMERCE STORES HAD NO POPUPS AT ALL
 * ============================================================================
 * Aopy's popup delivery used to be keyed by POPUP ID: a merchant copied a
 * snippet out of the dashboard for EACH popup and pasted it into their theme,
 * with the id hardcoded in it. Shopify escaped that through its own theme app
 * extension. Everyone else did not, and a WooCommerce store -- where this
 * plugin has been enqueuing the tracker since 1.3.0 -- got no popups
 * whatsoever while aopy.com's WooCommerce page promised them.
 *
 * The tracker now bootstraps popups from the TRACKING KEY it already holds
 * (see public/tracker/v1/cdm.js, CONFIG.POPUP_STOREFRONT_PATH), so this plugin
 * inherits every current and future popup for free the moment the tracker
 * loads. That leaves this class exactly two jobs the tracker cannot do from
 * the browser:
 *
 *   1. SAY WHAT THIS PAGE IS. Popup targeting is per page type, and only
 *      WordPress knows whether a URL is a product, a category or the cart --
 *      guessing it from the address is wrong on every store with a custom
 *      permalink structure, which is most of them.
 *
 *   2. GIVE AN INLINE POPUP SOMEWHERE TO LIVE. An overlay needs no placement;
 *      an embedded signup form needs a spot on the page that only the merchant
 *      can choose. The [aopy_form] shortcode is that spot.
 *
 * ============================================================================
 * CONSENT AND GATING ARE NOT DECIDED HERE
 * ============================================================================
 * The page-type assertion is attached to Aopy_Tracker_Script::HANDLE rather
 * than re-testing that class's conditions. wp_add_inline_script() on a handle
 * that was never registered is a silent no-op, so the assertion appears if and
 * only if the tracker itself was enqueued -- one gate, one place, and it can
 * never drift out of agreement with the tracker it describes. The SDK then
 * defers the popup fetch behind the same consent gate as event collection.
 *
 * The shortcode is NOT gated: it emits an empty container and no script, no
 * key and no visitor data. A container nothing ever mounts into is invisible,
 * whereas a container that disappears when a consent plugin is installed would
 * silently rearrange the merchant's footer.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Popups {

	/** Shortcode a merchant places where an inline popup should render. */
	const SHORTCODE = 'aopy_form';

	public static function init() {
		// Priority 20: Aopy_Tracker_Script registers its handle at the default
		// 10, and an inline script cannot attach to a handle that does not
		// exist yet.
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assert_page_type' ), 20 );
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'render_form_container' ) );
	}

	/**
	 * Tell the popup bundle what kind of page this is, before the loader runs.
	 */
	public static function assert_page_type() {
		// wp_json_encode() rather than a hand-quoted literal: this value becomes
		// a JavaScript string on the storefront, and hand-quoting is how an
		// injection gets in.
		$script = 'window.AopyPopups = window.AopyPopups || {}; window.AopyPopups.pageType = '
			. wp_json_encode( self::page_type() ) . ';';

		wp_add_inline_script( Aopy_Tracker_Script::HANDLE, $script, 'before' );
	}

	/**
	 * This page in the popup bundle's own vocabulary: home, product,
	 * collection, cart, checkout, search, blog, other.
	 *
	 * Mapped rather than passed through. WordPress has dozens of conditionals
	 * and WooCommerce adds more; anything this list does not name is 'other',
	 * so a template nobody built a popup for can never be mistaken for one that
	 * was.
	 *
	 * FRONT PAGE WINS over the shop archive on a store that uses the shop page
	 * as its front page, where both are true at once. A visitor standing on the
	 * site's front door is on the home page in any merchant's reading of the
	 * word, and the two orderings are otherwise equally defensible.
	 *
	 * @return string
	 */
	private static function page_type() {
		if ( is_front_page() ) {
			return 'home';
		}
		if ( is_product() ) {
			return 'product';
		}
		if ( is_cart() ) {
			return 'cart';
		}
		if ( is_checkout() ) {
			return 'checkout';
		}
		if ( is_search() ) {
			return 'search';
		}
		// is_product_taxonomy() is true for product categories and tags as well
		// as any custom product taxonomy, so naming those separately would only
		// be a narrower version of the same test.
		if ( is_shop() || is_product_taxonomy() ) {
			return 'collection';
		}
		if ( is_home() || is_singular( 'post' ) || is_category() || is_tag() || is_author() || is_date() ) {
			return 'blog';
		}
		return 'other';
	}

	/**
	 * [aopy_form id="<popup-uuid>"] -- the mount point for an inline popup.
	 *
	 * The id is validated as a UUID and not merely escaped. A shortcode
	 * attribute is merchant input that lands in an HTML attribute the popup
	 * bundle then uses as a lookup key: anything that is not a popup id is a
	 * typo at best, so a malformed one renders NOTHING rather than a container
	 * that waits forever for a popup that cannot exist.
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public static function render_form_container( $atts ) {
		$atts = shortcode_atts( array( 'id' => '' ), $atts, self::SHORTCODE );

		$id = is_string( $atts['id'] ) ? trim( $atts['id'] ) : '';
		if ( ! wp_is_uuid( $id ) ) {
			return '';
		}

		return '<div data-aopy-form="' . esc_attr( $id ) . '"></div>';
	}
}
