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

	/**
	 * Unix time of the last SUCCESSFUL heartbeat that stated the consent mode,
	 * written by Aopy_Heartbeat (not aopy_last_heartbeat_at, which is stamped on
	 * failure too). Absent until the first such heartbeat after the 1.10.1
	 * update: server_drops_it() never skips before it.
	 */
	const OPTION_CONSENT_MODE_AT = 'aopy_consent_mode_at';

	/** The daily heartbeat plus 2 h of scheduler slack. */
	const MODE_FRESH_SECONDS = 93600;

	/**
	 * Quantity increases seen in this request, by cart item key, waiting for
	 * `shutdown`. WC_Cart::add_to_cart() on an item ALREADY in the cart calls
	 * set_quantity() -- which fires woocommerce_after_cart_item_quantity_update
	 * -- and THEN fires woocommerce_add_to_cart, which sends its own
	 * addedToCart. So an increase is only sent if no add_to_cart for the same
	 * key followed it in the request; otherwise one click would count twice.
	 *
	 * @var array<string, array{product_id:int, variation_id:int, quantity:int}>
	 */
	private static $pending_increase = array();

	/** @var bool Whether flush_increases() is hooked on shutdown. */
	private static $increase_flush_hooked = false;

	public static function init() {
		// woocommerce_add_to_cart fires AFTER the item is actually added
		// (not on the add-to-cart FORM submit, which could still fail
		// validation) -- see WooCommerce core: this is the
		// do_action( 'woocommerce_add_to_cart', $cart_item_key, $product_id,
		// $quantity, $variation_id, $variation, $cart_item_data ) signature.
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'handle_add_to_cart' ), 20, 4 );
		// 1.7.0 (L07-T10b): the rest of the cart, server-side, queued like the
		// add. Both fire for the classic cart AND the block cart (the Store API
		// calls WC()->cart->remove_cart_item() / set_quantity()).
		add_action( 'woocommerce_cart_item_removed', array( __CLASS__, 'handle_item_removed' ), 20, 2 );
		add_action( 'woocommerce_cart_item_restored', array( __CLASS__, 'handle_item_restored' ), 20, 2 );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( __CLASS__, 'handle_quantity_update' ), 20, 4 );
	}

	/**
	 * @param string $cart_item_key
	 * @param int    $product_id
	 * @param int    $quantity
	 * @param int    $variation_id
	 */
	public static function handle_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id ) {
		// This add is the send; the set_quantity() inside it must not be a second.
		unset( self::$pending_increase[ (string) $cart_item_key ] );
		self::send_cart_event( 'addedToCart', $product_id, $variation_id, $quantity );
	}

	/**
	 * woocommerce_cart_item_removed( $cart_item_key, $cart ): the item is
	 * already in $cart->removed_cart_contents.
	 *
	 * @param string $cart_item_key
	 * @param object $cart WC_Cart.
	 */
	public static function handle_item_removed( $cart_item_key, $cart = null ) {
		unset( self::$pending_increase[ (string) $cart_item_key ] );
		$item = self::cart_item( $cart, 'removed_cart_contents', $cart_item_key );
		if ( null !== $item ) {
			self::send_cart_event( 'removedFromCart', $item['product_id'], $item['variation_id'], $item['quantity'] );
		}
	}

	/**
	 * "Undo" after a removal: the item is back in the cart.
	 *
	 * @param string $cart_item_key
	 * @param object $cart WC_Cart.
	 */
	public static function handle_item_restored( $cart_item_key, $cart = null ) {
		$item = self::cart_item( $cart, 'cart_contents', $cart_item_key );
		if ( null !== $item ) {
			self::send_cart_event( 'addedToCart', $item['product_id'], $item['variation_id'], $item['quantity'] );
		}
	}

	/**
	 * A quantity change on the cart page or the block cart. A decrease is a
	 * removal of the difference; an increase is an add of the difference,
	 * held until shutdown (see $pending_increase).
	 *
	 * @param string $cart_item_key
	 * @param int    $quantity     New quantity.
	 * @param int    $old_quantity Previous quantity.
	 * @param object $cart         WC_Cart.
	 */
	public static function handle_quantity_update( $cart_item_key, $quantity, $old_quantity = 0, $cart = null ) {
		$delta = (int) $quantity - (int) $old_quantity;
		if ( 0 === $delta ) {
			return;
		}
		$item = self::cart_item( $cart, 'cart_contents', $cart_item_key );
		if ( null === $item ) {
			return;
		}
		if ( $delta < 0 ) {
			self::send_cart_event( 'removedFromCart', $item['product_id'], $item['variation_id'], -$delta );
			return;
		}
		self::$pending_increase[ (string) $cart_item_key ] = array(
			'product_id'   => $item['product_id'],
			'variation_id' => $item['variation_id'],
			'quantity'     => $delta,
		);
		if ( ! self::$increase_flush_hooked ) {
			// Priority 0: before Aopy_Send_Queue::flush (priority 1).
			add_action( 'shutdown', array( __CLASS__, 'flush_increases' ), 0 );
			self::$increase_flush_hooked = true;
		}
	}

	/** Sends the increases no add_to_cart claimed. Hooked on shutdown. */
	public static function flush_increases() {
		$pending                 = self::$pending_increase;
		self::$pending_increase  = array();
		foreach ( $pending as $item ) {
			self::send_cart_event( 'addedToCart', $item['product_id'], $item['variation_id'], $item['quantity'] );
		}
		if ( ! empty( $pending ) ) {
			// Queue them now: a callback added to `shutdown` while it runs is
			// not guaranteed to run on every WordPress version.
			Aopy_Send_Queue::flush();
		}
	}

	/**
	 * One line of a WC_Cart array property, as ids + quantity, or null.
	 *
	 * @param object $cart
	 * @param string $property cart_contents | removed_cart_contents.
	 * @param string $key
	 * @return array{product_id:int, variation_id:int, quantity:int}|null
	 */
	private static function cart_item( $cart, $property, $key ) {
		if ( ! is_object( $cart ) || ! isset( $cart->{$property} ) || ! is_array( $cart->{$property} ) ) {
			return null;
		}
		$lines = $cart->{$property};
		if ( ! isset( $lines[ $key ] ) || ! is_array( $lines[ $key ] ) ) {
			return null;
		}
		$line = $lines[ $key ];
		return array(
			'product_id'   => isset( $line['product_id'] ) ? (int) $line['product_id'] : 0,
			'variation_id' => isset( $line['variation_id'] ) ? (int) $line['variation_id'] : 0,
			'quantity'     => isset( $line['quantity'] ) ? (int) $line['quantity'] : 1,
		);
	}

	/**
	 * One cart event for the WooCommerce session's visitor, queued (never sent
	 * inside the shopper's request).
	 *
	 * @param string $verb         addedToCart | removedFromCart.
	 * @param int    $product_id
	 * @param int    $variation_id
	 * @param int    $quantity
	 */
	private static function send_cart_event( $verb, $product_id, $variation_id, $quantity ) {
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
		// The one exception is server_drops_it() below.
		$consent = Aopy_Consent::sync( $aid );

		if ( self::server_drops_it( $consent ) ) {
			return;
		}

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

		// Queued, never sent inline (R3-9, 1.6.1): this runs inside the
		// shopper's add-to-cart request. The body -- consent included -- is
		// built now; Action Scheduler posts it. See Aopy_Send_Queue.
		Aopy_Send_Queue::track(
			$aid,
			array(
				array(
					'event'      => $verb,
					'properties' => $properties,
				),
			),
			$consent
		);
	}

	/**
	 * R1-12: whether Aopy is certain to drop this cart event unread. Its strict
	 * mode stores only `granted` (src/lib/tracking/consent.ts:515-522) and
	 * records nothing for `unknown`, and with no consent source this plugin can
	 * read (Aopy_Consent::consent_source() 'none') it can only ever say
	 * `unknown`. Queuing it anyway cost the store about 11 queries and 3 writes
	 * per cart action, plus a job and a POST.
	 *
	 * Any doubt sends, as before: a readable source (the WP Consent API, or
	 * Complianz, CookieYes or Cookiebot read directly, R1-730: a banner may still grant),
	 * a `denied` (the server records it), or a mode that is not a strict one
	 * Aopy confirmed to a linked store in a successful heartbeat within
	 * MODE_FRESH_SECONDS. A merchant who leaves strict therefore loses cart
	 * events for at most that long, and never while heartbeats fail. Cart
	 * events only: checkout and orders go through Aopy_Order_Tracker untouched.
	 *
	 * @param string $consent What Aopy_Consent::sync() answered.
	 * @return bool
	 */
	private static function server_drops_it( $consent ) {
		if ( Aopy_Consent::STATE_UNKNOWN !== $consent || 'none' !== Aopy_Consent::consent_source() ) {
			return false;
		}
		if ( 'strict' !== Aopy_Heartbeat::consent_mode() || ! Aopy_Heartbeat::is_linked() ) {
			return false;
		}
		$age = time() - (int) get_option( self::OPTION_CONSENT_MODE_AT, 0 );
		return $age >= 0 && $age <= self::MODE_FRESH_SECONDS;
	}

	/** Test seam: forgets this request's pending increases. */
	public static function reset_for_tests() {
		self::$pending_increase      = array();
		self::$increase_flush_hooked = false;
	}

	// session_aid() used to live here as a private duplicate. It now has ONE
	// definition, Aopy_Attribution::session_aid() -- the order tracker needs
	// the identical value to stitch a checkout onto the cart events from the
	// same visit, and two copies of an identity rule is exactly how the two
	// sides drift apart and stop matching.
}
