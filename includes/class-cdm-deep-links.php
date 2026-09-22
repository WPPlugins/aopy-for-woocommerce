<?php
/**
 * class-cdm-deep-links.php
 *
 * One-click cart restore and coupon apply from an Aopy email or SMS.
 *
 *   https://shop.tld/?aopy_cart=12,88:91&aopy_code=COMEBACK10
 *
 * ============================================================================
 * WHY A LINK AND NOT A BUTTON IN THE STORE
 * ============================================================================
 * An abandoned-cart email whose call to action drops the shopper on an empty
 * cart page is an abandoned-cart email that does not work. The shopper left
 * because checking out was too much effort; asking them to rebuild the cart by
 * hand adds effort. Every comparable vendor ships this same mechanism --
 * TheMarketer's ?mktrAddCart, Klaviyo's ?wck_rebuild_cart, Omnisend's
 * ?omniCart -- for the same reason.
 *
 * The coupon half matters as much: a recovery email that promises 10% off and
 * then makes the shopper type the code at checkout loses a share of the people
 * it convinced.
 *
 * ============================================================================
 * WHY THERE IS NO NONCE HERE, DELIBERATELY
 * ============================================================================
 * This link is opened by a shopper clicking an email on a device that has never
 * seen the store, so there is no session to mint a nonce for and no user to
 * bind it to. WooCommerce's own ?add-to-cart= handler is unnonced for exactly
 * this reason.
 *
 * What that admits: a crafted link can put items in the cart of whoever clicks
 * it. That is the same authority the visitor already has over their own cart,
 * it touches nobody else's session, and it changes nothing that survives the
 * session. What it must NOT do -- and does not -- is carry, reveal or accept
 * any personal data, log anyone in, resolve to a contact, or write anything
 * outside the visitor's own WooCommerce session. Product ids and a coupon code
 * are the entire vocabulary.
 *
 * PARTIAL SUCCESS IS THE DESIGNED OUTCOME. A product deleted since the email
 * was sent, or an expired coupon, must not turn a recovery link into an error
 * page: whatever is still valid is added, the shopper is told what was not, and
 * they land on checkout either way.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Deep_Links {

	const PARAM_CART   = 'aopy_cart';
	const PARAM_COUPON = 'aopy_code';

	/**
	 * Hard cap on how many products one link may add. A recovery email restores
	 * a cart; it does not need to be able to enqueue five hundred add_to_cart
	 * calls, each of which loads a product and recalculates totals.
	 */
	const MAX_ITEMS = 20;

	public static function init() {
		// wp_loaded priority 25: WooCommerce's own add-to-cart form handler runs
		// on the same hook at 20, which is the precedent for "the cart exists
		// and is safe to write to here". Earlier than that and WC()->cart is not
		// yet built.
		add_action( 'wp_loaded', array( __CLASS__, 'maybe_handle' ), 25 );
	}

	public static function maybe_handle() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}

		// A marketing deep link, not a form submission: there is no nonce to
		// verify (see this file's header). Every value read below is cast to an
		// integer or run through WooCommerce's own coupon-code formatter before
		// it is used.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$has_cart   = isset( $_GET[ self::PARAM_CART ] );
		$has_coupon = isset( $_GET[ self::PARAM_COUPON ] );

		if ( ! $has_cart && ! $has_coupon ) {
			return;
		}

		$raw_cart   = $has_cart ? sanitize_text_field( wp_unslash( $_GET[ self::PARAM_CART ] ) ) : '';
		$raw_coupon = $has_coupon ? sanitize_text_field( wp_unslash( $_GET[ self::PARAM_COUPON ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$failed_items = 0;

		if ( '' !== $raw_cart ) {
			$failed_items = self::add_items( $raw_cart );
		}

		if ( '' !== $raw_coupon ) {
			self::apply_coupon( $raw_coupon );
		}

		if ( $failed_items > 0 ) {
			wc_add_notice(
				sprintf(
					/* translators: %d: number of products that could not be added. */
					_n(
						'%d product from your link is no longer available and was not added.',
						'%d products from your link are no longer available and were not added.',
						$failed_items,
						'aopy-for-woocommerce'
					),
					$failed_items
				),
				'notice'
			);
		}

		// Redirecting rather than rendering is what strips the parameters: the
		// shopper's address bar, browser history and any link they share carry
		// the checkout URL, not the campaign's cart payload.
		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	/**
	 * @param string $raw Comma-separated `product_id` or `product_id:variation_id`.
	 * @return int How many entries could not be added.
	 */
	private static function add_items( $raw ) {
		$entries = array_slice( explode( ',', $raw ), 0, self::MAX_ITEMS );
		$failed  = 0;

		foreach ( $entries as $entry ) {
			$parts        = explode( ':', trim( $entry ) );
			$product_id   = isset( $parts[0] ) ? absint( $parts[0] ) : 0;
			$variation_id = isset( $parts[1] ) ? absint( $parts[1] ) : 0;

			if ( ! $product_id ) {
				continue; // An empty segment from a trailing comma is not a failure.
			}

			// The id the shopper will actually buy is the variation when one is
			// named; validating the parent instead would let a link add a
			// variation that has since been deleted from a live parent.
			$check = wc_get_product( $variation_id ? $variation_id : $product_id );
			if ( ! $check || ! $check->is_purchasable() || ! $check->is_in_stock() ) {
				$failed++;
				continue;
			}

			// WC_Cart::add_to_cart returns false and raises its own notice on
			// failure (out of stock in the requested quantity, missing variation
			// attributes). Counted, never fatal.
			$added = WC()->cart->add_to_cart( $product_id, 1, $variation_id );
			if ( ! $added ) {
				$failed++;
			}
		}

		return $failed;
	}

	/**
	 * @param string $raw Coupon code as it appeared in the link.
	 */
	private static function apply_coupon( $raw ) {
		$code = wc_format_coupon_code( $raw );
		if ( '' === $code ) {
			return;
		}
		if ( WC()->cart->has_discount( $code ) ) {
			return; // Already on the cart -- applying again only adds a notice.
		}
		// apply_coupon() validates the code and raises WooCommerce's own
		// merchant-worded notice when it is expired, used up or not applicable.
		// Reusing that is better than inventing a second vocabulary for the same
		// failures in the same notice area.
		WC()->cart->apply_coupon( $code );
	}
}
