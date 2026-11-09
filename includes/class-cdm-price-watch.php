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
 * WHY GATED ON THE TRACKER'S OWN GATE, NOT RE-TESTED CONDITIONS
 * ============================================================================
 * Re-deriving "is the tracker allowed to load" here would be a second copy of
 * the tracker's gate that could silently drift from it, so the button asks
 * Aopy_Tracker_Script::should_load(), the same function enqueue() asks --
 * tracking disabled, consent not yet allowed, or no public key yet all
 * answer the same way here as they do for the tracker itself. No button is
 * better than a button whose one click throws into the console. Until 1.9.0
 * it asked wp_script_is() instead, which is always false on a block theme:
 * the product template renders before wp_head enqueues anything.
 *
 * ============================================================================
 * WHERE IT RENDERS: CLASSIC AND BLOCK THEMES (1.9.1)
 * ============================================================================
 * A classic theme gets it from woocommerce_single_product_summary. A block
 * theme (Twenty Twenty-Five, the WordPress default) renders a block template,
 * so the button is appended to the add-to-cart block instead, directly under
 * it. A block theme whose product template is WooCommerce's "Classic
 * Template" block renders the classic PHP template, so there the summary
 * action prints it, as on a classic theme. Measured in WordPress Playground (WP 7.1.4, WooCommerce 11.2.1): 1.9.0
 * showed no button on a block theme. A once-per-product guard keeps it to one
 * button whatever fires.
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
 *
 * ============================================================================
 * THE BACK IN STOCK BUTTON (1.13.0)
 * ============================================================================
 * Same page spots and tracker gate as the price button, but shown only while
 * Aopy says '1' (the feature is new, so a store that never heard stays hidden)
 * and only on a product the shopper cannot buy. A variable product with some
 * stock starts hidden and follows the picked variation; one with no stock
 * offers nothing to pick, so it shows at once. The id sent is the parent's, as
 * above; the tracker reads the picked size from `variation_id` itself, at click
 * and at submit. The email form opens from the tracker's chunk and writes the
 * status line after a signup, so this script never claims one.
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
		add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'render_in_summary' ), 35 );
		// Block themes: the add-to-cart block of the single-product template.
		add_filter( 'render_block_woocommerce/add-to-cart-form', array( __CLASS__, 'append_to_block' ), 10, 3 );
		add_filter( 'render_block_woocommerce/add-to-cart-with-options', array( __CLASS__, 'append_to_block' ), 10, 3 );
	}

	/**
	 * Classic themes, and block themes whose product template is WooCommerce's
	 * "Classic Template" block (it renders the classic PHP template, with no
	 * add-to-cart block to append to). On a block template WooCommerce's
	 * compatibility layer also fires this action, but between the price and
	 * the add-to-cart form (seen live on WC 11.2.1), so there the block filter
	 * places it instead.
	 */
	public static function render_in_summary() {
		if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() && ! self::is_legacy_template() ) {
			return;
		}
		self::render_buttons();
	}

	/**
	 * @param WC_Product|string $product See render_button().
	 */
	private static function render_buttons( $product = null ) {
		self::render_button( $product );
		self::render_back_in_stock_button( $product );
	}

	/**
	 * Whether the block template this request renders holds WooCommerce's
	 * "Classic Template" block. Read from the template WordPress resolved,
	 * not guessed from the theme.
	 *
	 * @return bool
	 */
	private static function is_legacy_template() {
		$template = isset( $GLOBALS['_wp_current_template_content'] ) ? $GLOBALS['_wp_current_template_content'] : '';
		return is_string( $template ) && function_exists( 'has_block' ) && has_block( 'woocommerce/legacy-template', $template );
	}

	/** @var array<int,bool> Product ids whose button this request already printed. */
	private static $rendered = array();

	/** @var array<int,bool> Same, for the Back in Stock button. */
	private static $rendered_stock = array();

	/**
	 * Appends the button under the add-to-cart block of the product page
	 * itself, never under a block that shows some other product.
	 *
	 * @param string        $content
	 * @param array         $parsed_block
	 * @param WP_Block|null $instance
	 * @return string
	 */
	public static function append_to_block( $content, $parsed_block = array(), $instance = null ) {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return $content;
		}
		$product_id = ( $instance && ! empty( $instance->context['postId'] ) ) ? (int) $instance->context['postId'] : (int) get_queried_object_id();
		if ( $product_id !== (int) get_queried_object_id() ) {
			return $content;
		}
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof WC_Product ) {
			return $content;
		}
		ob_start();
		self::render_buttons( $product );
		return $content . ob_get_clean();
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

	/**
	 * @param WC_Product|string $product The block path passes the product; the
	 *                                   classic action passes nothing (WordPress
	 *                                   hands an empty string), so the global is used.
	 */
	public static function render_button( $product = null ) {
		// See this file's header for why this is asked rather than re-tested.
		if ( ! Aopy_Tracker_Script::should_load() ) {
			return;
		}

		// 1.11.0: Aopy says '0' when this store has no active Price Drop
		// automation (or its workspace is locked). Never stored (an older Aopy)
		// keeps the button, so an old server cannot make it vanish.
		$active = get_option( 'aopy_price_drop_active', null );
		if ( false === $active || 0 === $active || '0' === $active ) {
			return;
		}

		$product = self::page_product( $product );
		if ( ! $product ) {
			return;
		}

		$product_id = (int) $product->get_id();
		if ( ! $product_id || isset( self::$rendered[ $product_id ] ) ) {
			return;
		}
		self::$rendered[ $product_id ] = true;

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
		self::attach_script( self::build_inline_script( $dom_id, $status_id, (string) $product_id ) );
	}

	/**
	 * @param WC_Product|string|null $product
	 * @return WC_Product|null The product passed in, else the page's own.
	 */
	private static function page_product( $product ) {
		if ( ! $product instanceof WC_Product ) {
			$product = isset( $GLOBALS['product'] ) ? $GLOBALS['product'] : null;
		}
		return $product instanceof WC_Product ? $product : null;
	}

	/**
	 * A block theme renders the buttons before wp_enqueue_scripts has run, and
	 * an inline script added to an unregistered handle is silently dropped.
	 *
	 * @param string $js
	 */
	private static function attach_script( $js ) {
		if ( ! wp_script_is( self::HANDLE, 'registered' ) ) {
			self::register_script();
		}
		wp_enqueue_script( self::HANDLE );
		wp_add_inline_script( self::HANDLE, $js );
	}

	/**
	 * @param WC_Product|string $product As for render_button().
	 */
	public static function render_back_in_stock_button( $product = null ) {
		if ( ! Aopy_Tracker_Script::should_load() ) {
			return;
		}
		if ( '1' !== get_option( Aopy_Heartbeat::OPTION_BACK_IN_STOCK_ACTIVE, null ) ) {
			return;
		}

		$product = self::page_product( $product );
		if ( ! $product ) {
			return;
		}

		$in_stock          = $product->is_in_stock();
		$follows_variation = $in_stock && $product->is_type( 'variable' );
		if ( $in_stock && ! $follows_variation ) {
			return;
		}

		$product_id = (int) $product->get_id();
		if ( ! $product_id || isset( self::$rendered_stock[ $product_id ] ) ) {
			return;
		}
		self::$rendered_stock[ $product_id ] = true;

		$dom_id    = 'aopy-back-in-stock-' . $product_id;
		$status_id = $dom_id . '-status';

		?>
		<div class="aopy-back-in-stock"<?php echo $follows_variation ? ' hidden' : ''; ?>>
			<button
				type="button"
				id="<?php echo esc_attr( $dom_id ); ?>"
				class="aopy-back-in-stock-button button"
			><?php esc_html_e( 'Notify me when back in stock', 'aopy-for-woocommerce' ); ?></button>
			<span id="<?php echo esc_attr( $status_id ); ?>" class="aopy-back-in-stock-status" aria-live="polite"></span>
		</div>
		<?php
		self::attach_script( self::build_back_in_stock_script( $dom_id, $status_id, (string) $product_id, $follows_variation ) );
	}

	/**
	 * @param string $dom_id
	 * @param string $status_id
	 * @param string $product_id
	 * @param bool   $follows_variation
	 * @return string
	 */
	private static function build_back_in_stock_script( $dom_id, $status_id, $product_id, $follows_variation ) {
		$copy = array(
			'checking' => __( 'Checking…', 'aopy-for-woocommerce' ),
			'failed'   => __( 'Something went wrong — please try again.', 'aopy-for-woocommerce' ),
		);

		return '(function () {' .
			'var btn = document.getElementById(' . wp_json_encode( $dom_id ) . ');' .
			'var status = document.getElementById(' . wp_json_encode( $status_id ) . ');' .
			'if (!btn || !status) return;' .
			'var wrap = btn.parentNode;' .
			'var productId = ' . wp_json_encode( $product_id ) . ';' .
			'var copy = ' . wp_json_encode( $copy ) . ';' .
			'function reflect(result) {' .
				'if (!result) { btn.disabled = false; status.textContent = copy.failed; return; }' .
				'if (result.subscribed) { btn.disabled = true; return; }' .
				'btn.disabled = false;' .
				'status.textContent = "";' .
				'if (result.reason === "in_stock") { wrap.hidden = true; }' .
			'}' .
			'btn.addEventListener("click", function () {' .
				'if (typeof window.cdm === "undefined" || typeof window.cdm.watchProduct !== "function") {' .
					'status.textContent = copy.failed;' .
					'return;' .
				'}' .
				'btn.disabled = true;' .
				'status.textContent = copy.checking;' .
				'window.cdm.watchProduct(productId, reflect, { kind: "back_in_stock" });' .
			'});' .
			( $follows_variation ? self::variation_script() : '' ) .
		'})();';
	}

	/**
	 * WooCommerce fires these as jQuery events, on the form of whichever
	 * product changed, so another product's form on the page must not move this
	 * button. A theme that defers jQuery has it by DOMContentLoaded, before
	 * WooCommerce reads a preselected variation.
	 *
	 * @return string JavaScript that runs inside the button's own closure.
	 */
	private static function variation_script() {
		return 'var picked;' .
			'function follow(show, id) {' .
				'wrap.hidden = !show;' .
				'if (id === picked) return;' .
				'picked = id;' .
				'btn.disabled = false;' .
				'status.textContent = "";' .
			'}' .
			'function own(form) { return form.getAttribute("data-product_id") === productId; }' .
			'function bind() {' .
				'if (!window.jQuery) return;' .
				'window.jQuery(document)' .
					'.on("found_variation", "form.variations_form", function (e, v) {' .
						'if (own(this) && v) follow(!v.is_in_stock, v.variation_id);' .
					'})' .
					'.on("reset_data", "form.variations_form", function () {' .
						'if (own(this)) follow(false, 0);' .
					'});' .
			'}' .
			'if (window.jQuery) { bind(); } else { document.addEventListener("DOMContentLoaded", bind); }';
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
