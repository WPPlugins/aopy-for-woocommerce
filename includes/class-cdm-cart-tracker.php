<?php
/**
 * class-cdm-cart-tracker.php
 *
 * Sends a cart_add event on woocommerce_add_to_cart -- the single highest-
 * value signal this plugin can add beyond the order_complete DONE bar: prior
 * to this plugin, WooCommerce merchants (38-59% of the Romanian market) had
 * ZERO abandoned-cart signal in Aopy. Order-only tracking cannot power an
 * abandoned-cart automation at all; cart_add is what that automation class
 * conditions on.
 *
 * IDENTITY MODEL, DELIBERATELY DIFFERENT FROM THE ORDER TRACKER: a cart add
 * happens mid-session, BEFORE any checkout email exists. There is no email
 * to identify() yet, so this event is sent PURELY ANONYMOUS (no identify()
 * call at all) -- Aopy's own /api/track path handles an anonymous aid with
 * no linked contact exactly like the browser SDK does (an anonymous_profiles
 * row, mergeable later). The aid MUST be STABLE across the whole WooCommerce
 * session (unlike the order tracker's one-shot per-order id) so a later
 * checkout-complete event, or a future browser-side identify(), can be
 * stitched to the same visitor -- WooCommerce's own session id
 * (WC()->session->get_customer_id()) already exists precisely for this
 * purpose and is what this class reuses, never inventing a second one.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Cart_Tracker {

	public static function init() {
		// woocommerce_add_to_cart fires AFTER the item is actually added
		// (not on the add-to-cart FORM submit, which could still fail
		// validation) -- see WooCommerce core: this is the
		// do_action( 'woocommerce_add_to_cart', $cart_item_key, $product_id,
		// $quantity, $variation_id, $variation, $cart_item_data ) signature.
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'handle_add_to_cart' ), 20, 4 );
	}

	/**
	 * @param string $cart_item_key
	 * @param int    $product_id
	 * @param int    $quantity
	 * @param int    $variation_id
	 */
	public static function handle_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id ) {
		if ( ! get_option( 'aopy_tracking_enabled', true ) ) {
			return;
		}

		if ( ! Aopy_Api_Client::is_configured() ) {
			return;
		}

		// The visitor id is resolved BEFORE consent is read, because a
		// WITHDRAWAL has to name the visitor it withdraws for -- see
		// Aopy_Consent::sync(). Resolving it is a session read, never a send.
		$aid = Aopy_Attribution::session_aid();

		// sync(), not the bare predicate: a refusal that FOLLOWS a grant is
		// delivered to Aopy here rather than merely returning.
		//
		// NOT A GATE ANY MORE (1.3.0). This used to drop the event whenever the
		// answer was anything but a grant, which on a store with no
		// consent-management plugin meant every cart_add ever, forever -- and a
		// cart_add is the ONE signal an abandoned-cart automation conditions on,
		// so the whole feature was dark on the majority of installs. The event
		// is now sent with the shopper's real answer in the envelope, and
		// Aopy's per-organization consent mode decides whether it is stored.
		// Under the default `strict` mode an `unknown` batch is still dropped --
		// but now it is dropped by a rule the merchant configured and can see,
		// with a consent-ledger row, instead of by a silent client-side branch.
		$consent = Aopy_Consent::sync( $aid );

		if ( ! $aid ) {
			// No WooCommerce session available (should not normally happen
			// once a cart exists, but WC()->session can legitimately be
			// unset very early in some contexts) -- nothing stable to key
			// this event on, so skip rather than mint a one-shot id that
			// could never be stitched to anything later.
			return;
		}

		// The PARENT product id is the canonical key (= products.external_id;
		// the Woo catalog sync stores parent products only). The variation id
		// travels in its own slot, never in `id` -- see
		// src/lib/events/resolve-product-key.ts for the contract.
		$parent_id    = (int) $product_id;
		$variation_id = (int) $variation_id;
		$product      = wc_get_product( $variation_id ? $variation_id : $parent_id );
		if ( ! $product ) {
			return;
		}

		$properties = array(
			'id'       => (string) $parent_id,
			'sku'      => (string) $product->get_sku(),
			'name'     => $product->get_name(),
			'quantity' => max( 1, (int) $quantity ),
			'price'    => (float) wc_get_price_including_tax( $product ),
			'currency' => get_woocommerce_currency(),
		);
		if ( $variation_id ) {
			$properties['variant_id'] = (string) $variation_id;
		}

		Aopy_Api_Client::track(
			$aid,
			array(
				array(
					'event'      => 'addedToCart',
					'properties' => $properties,
				),
			),
			$consent
		);
	}

	// session_aid() used to live here as a private duplicate. It now has ONE
	// definition, Aopy_Attribution::session_aid() -- the order tracker needs
	// the identical value to stitch a checkout onto the cart events from the
	// same visit, and two copies of an identity rule is exactly how the two
	// sides drift apart and stop matching.
}
