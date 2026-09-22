<?php
/**
 * class-cdm-price-watch.php
 *
 * The "Notify me when the price drops" BUTTON -- the shopper-facing half of
 * the price-drop rail.
 *
 * ============================================================================
 * WHY THIS CLASS EXISTS
 * ============================================================================
 * The server half has existed since POST /api/track/watch-product shipped:
 * it writes price_subscriptions, and Aopy_Tracker_Script already registers
 * `watchProduct` as a stub method (see that class's STUB_METHODS list), so
 * `window.cdm.watchProduct(productId)` has been callable on every store
 * running this plugin. Nothing ever called it -- the Price Drop Alert
 * automation's own detail page told merchants to "add the price-watch widget
 * to your store", an instruction with no widget behind it. This class is
 * that widget.
 *
 * ============================================================================
 * IDENTITY
 * ============================================================================
 * `products.external_id` for a WooCommerce-synced catalog is the PARENT
 * product's post id as a string (see Aopy_Cart_Tracker::handle_add_to_cart,
 * which sends the identical value for `id`) -- never a variation id, because
 * the catalog sync stores parent products only. On the single-product
 * template `$product` is always the parent (a shopper picks a variation
 * client-side, after load), so `$product->get_id()` already IS that id.
 *
 * ============================================================================
 * WHY GATED ON THE TRACKER HANDLE, NOT RE-TESTED CONDITIONS
 * ============================================================================
 * Same pattern as Aopy_Popups::assert_page_type(): re-deriving "is the
 * tracker allowed to load" here would be a second copy of
 * Aopy_Tracker_Script::enqueue()'s gate that could silently drift from it.
 * wp_script_is() asks whether that class actually decided to enqueue --
 * tracking disabled, consent not yet allowed, or no public key yet all
 * answer the same way here as they do for the tracker itself, for free. No
 * button is better than a button whose one click throws into the console.
 *
 * ============================================================================
 * WHAT A CLICK DOES, AND WHY THE COPY NEVER LIES
 * ============================================================================
 * cdm.watchProduct() answers `{subscribed, reason}` -- never throws, never a
 * console error. `not_identified` means this shopper has no linked email yet
 * (price_subscriptions.contact_id is NOT NULL, so nothing can be written for
 * an anonymous visitor). `consent_required` means the SDK's own consent gate
 * refused. Both are told to the shopper honestly rather than shown as
 * success, exactly like `subscribed`/`already_subscribed` are.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Price_Watch {

	const HANDLE = 'aopy-price-watch';

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_script' ) );
		// 35: after WooCommerce's own add-to-cart form (30), before the
		// default product meta line (40) -- directly under the button a
		// shopper who wants this was just looking at.
		add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'render_button' ), 35 );
	}

	/**
	 * A src-less handle in the FOOTER. The button renders mid-body, long after
	 * the head scripts are printed, so its behaviour can only be attached to a
	 * handle that has not printed yet -- and it must run after the markup it
	 * binds to exists.
	 */
	public static function register_script() {
		wp_register_script( self::HANDLE, false, array( Aopy_Tracker_Script::HANDLE ), AOPY_WOOCOMMERCE_VERSION, true );
	}

	public static function render_button() {
		if ( ! get_option( 'aopy_tracking_enabled', true ) ) {
			return;
		}

		// See this file's header for why this is asked rather than re-tested.
		if ( ! wp_script_is( Aopy_Tracker_Script::HANDLE, 'enqueued' ) ) {
			return;
		}

		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$product_id = $product->get_id();
		if ( ! $product_id ) {
			return;
		}

		$dom_id    = 'aopy-price-watch-' . (int) $product_id;
		$status_id = $dom_id . '-status';

		?>
		<div class="aopy-price-watch">
			<button
				type="button"
				id="<?php echo esc_attr( $dom_id ); ?>"
				class="aopy-price-watch-button button"
			><?php esc_html_e( 'Notify me when the price drops', 'aopy-for-woocommerce' ); ?></button>
			<span id="<?php echo esc_attr( $status_id ); ?>" class="aopy-price-watch-status" aria-live="polite"></span>
		</div>
		<?php
		wp_enqueue_script( self::HANDLE );
		wp_add_inline_script( self::HANDLE, self::build_inline_script( $dom_id, $status_id, (string) $product_id ) );
	}

	/**
	 * wp_json_encode() for every interpolated string -- these become JavaScript
	 * string literals, same rule as Aopy_Tracker_Script.
	 */
	private static function build_inline_script( $dom_id, $status_id, $product_id ) {
		$copy = array(
			'checking'          => __( 'Checking…', 'aopy-for-woocommerce' ),
			'subscribed'        => __( "You're on the list — we'll email you if the price drops.", 'aopy-for-woocommerce' ),
			'alreadySubscribed' => __( "You're already on the list for this product.", 'aopy-for-woocommerce' ),
			'notIdentified'     => __( 'Enter your email at checkout, or sign in, to get price-drop alerts.', 'aopy-for-woocommerce' ),
			'consentRequired'   => __( 'Allow marketing cookies to get price-drop alerts.', 'aopy-for-woocommerce' ),
			'failed'            => __( 'Something went wrong — please try again.', 'aopy-for-woocommerce' ),
		);

		return '(function () {' .
			'var btn = document.getElementById(' . wp_json_encode( $dom_id ) . ');' .
			'var status = document.getElementById(' . wp_json_encode( $status_id ) . ');' .
			'if (!btn || !status) return;' .
			'var productId = ' . wp_json_encode( $product_id ) . ';' .
			'var copy = ' . wp_json_encode( $copy ) . ';' .
			'function reflect(result) {' .
				'if (!result) { btn.disabled = false; status.textContent = copy.failed; return; }' .
				'if (result.subscribed) {' .
					'status.textContent = result.reason === "already_subscribed" ? copy.alreadySubscribed : copy.subscribed;' .
					'btn.disabled = true;' .
					'return;' .
				'}' .
				'btn.disabled = false;' .
				'if (result.reason === "not_identified") { status.textContent = copy.notIdentified; }' .
				'else if (result.reason === "consent_required") { status.textContent = copy.consentRequired; }' .
				'else { status.textContent = copy.failed; }' .
			'}' .
			'btn.addEventListener("click", function () {' .
				'if (typeof window.cdm === "undefined" || typeof window.cdm.watchProduct !== "function") {' .
					'status.textContent = copy.failed;' .
					'return;' .
				'}' .
				'btn.disabled = true;' .
				'status.textContent = copy.checking;' .
				'window.cdm.watchProduct(productId, reflect);' .
			'});' .
		'})();';
	}
}
