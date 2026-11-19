<?php
/**
 * class-cdm-optin.php
 *
 * The marketing opt-in checkbox at checkout, and the one call that turns a
 * ticked box into a recorded email consent in Aopy.
 *
 * ============================================================================
 * WHY THIS IS THE ONLY PLACE A WOOCOMMERCE SHOPPER CAN OPT IN
 * ============================================================================
 * Aopy's WooCommerce customer sync writes every synced customer with
 * consent_email = false, and correctly so: placing an order is not agreeing to
 * receive marketing. Until this class existed there was no path at all from a
 * WooCommerce store to a mailable contact -- a merchant connected their store,
 * got thousands of contacts, and could send to none of them, forever, with no
 * affordance anywhere to fix it. Every comparable plugin (Klaviyo, Omnisend,
 * TheMarketer) ships this checkbox for exactly that reason.
 *
 * ============================================================================
 * WHAT THIS DELIBERATELY DOES NOT DO
 * ============================================================================
 * 1. NOT PRE-TICKED. Ever, and not configurable. A pre-ticked marketing box is
 *    not consent under the GDPR (Planet49, C-673/17) and is a compliance
 *    liability for the merchant, not a growth setting for us.
 * 2. NO EMAIL CAPTURE BEFORE THE ORDER. TheMarketer's shipped plugin attaches
 *    a blur listener to the checkout email field and transmits the address the
 *    moment focus leaves it -- before the order is placed, and independently of
 *    the opt-in checkbox rendered fifteen lines away in its own source. That is
 *    the single largest compliance gap in that plugin and it is not copied
 *    here. Nothing about the checkbox leaves the store until the order is PAID.
 * 3. NO POSTMETA. The value is written with WC_Order::update_meta_data(), the
 *    CRUD API, so it lands wherever the store actually keeps orders. The same
 *    competitor declares HPOS compatibility and then persists this exact value
 *    with update_post_meta(), which on an HPOS store with posts-table sync off
 *    writes the shopper's consent record to a table nothing reads.
 *
 * ============================================================================
 * CLASSIC AND BLOCK CHECKOUT ARE TWO DIFFERENT MECHANISMS
 * ============================================================================
 * Classic checkout is a form: render an input, read $_POST. The Checkout Block
 * is a React app talking to the Store API, where $_POST does not exist and a
 * hand-rendered input cannot appear at all. WooCommerce's Additional Checkout
 * Fields API (WC 8.9+) is what covers it -- WooCommerce renders the control,
 * validates it, and persists it to order meta itself, which is why this class
 * needs no JavaScript build step of its own.
 *
 * The Block's value lands under WooCommerce's own meta key. resolve() reads
 * both, so an install where the Additional Fields API is unavailable degrades
 * to a store where the block checkout simply shows no checkbox -- never to one
 * where the checkbox is shown and the answer is dropped.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Optin {

	/** Whether the checkbox is rendered at all. */
	const OPTION_ENABLED = 'aopy_checkout_optin_enabled';

	/** Merchant-editable label. Per-store wording is a real requirement: the
	 *  sentence is the consent record, and a Romanian store's shoppers must be
	 *  asked in Romanian. */
	const OPTION_LABEL = 'aopy_checkout_optin_label';

	/** Normalised answer, 'yes' | 'no', written by both checkout flows. */
	const ORDER_META = '_aopy_optin';

	/** Set once the grant has been delivered, so the three post-payment hooks
	 *  and any retry cannot re-send it. */
	const ORDER_META_SENT = '_aopy_optin_sent';

	/** 1.11.0: why the grant was not recorded -- Aopy's final answer, or the retry ladder running out. */
	const ORDER_META_REJECTED = '_aopy_optin_rejected';

	/** Classic-checkout form field name. */
	const FIELD_NAME = 'aopy_optin';

	/** Additional Checkout Fields id for the Block. Namespaced per the API's
	 *  own requirement (`namespace/field-name`). */
	const BLOCK_FIELD_ID = 'aopy/marketing-optin';

	/** Where WooCommerce persists a location=order additional field. */
	const BLOCK_META_KEY = '_wc_other/aopy/marketing-optin';

	/** The provenance recorded in Aopy's consent ledger. */
	const CONSENT_SOURCE = 'woocommerce_checkout_optin';

	public static function init() {
		// Here, on plugins_loaded, and not on admin_init: the one-click connect
		// writes the REST key in a REST request, which never fires admin_init, so
		// an admin-only check would take a store connected after this version
		// for one set up before it.
		self::ensure_install_default();

		// Classic checkout: render, then capture into the order being built.
		add_action( 'woocommerce_review_order_before_submit', array( __CLASS__, 'render_classic_checkbox' ) );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'capture_classic_value' ), 20, 2 );

		// Checkout Block: WooCommerce renders and persists it for us.
		// Registration must happen on woocommerce_init per the API's contract.
		add_action( 'woocommerce_init', array( __CLASS__, 'register_block_field' ) );
	}

	/** @return bool Whether the merchant has the checkbox switched on. Off unless chosen. */
	public static function is_enabled() {
		return (bool) get_option( self::OPTION_ENABLED, false );
	}

	/** 1.15.0: the rev of the last switch change asked from Aopy that this store handled. */
	const OPTION_REMOTE_REV = 'aopy_checkout_optin_remote_rev';

	/** 1.15.0: when the merchant last flipped the switch on the WordPress settings page (unix seconds). */
	const OPTION_LOCAL_SAVED_AT = 'aopy_checkout_optin_local_saved_at';

	/** True while apply_remote_request() writes the option, so the settings sanitize does not stamp it as a WP save. */
	public static $applying_remote = false;

	/**
	 * 1.15.0: a switch change asked in Aopy, {enabled, rev, age_s} in every heartbeat
	 * response until this store reports it. Applied once per rev (compared as a number:
	 * 32-bit PHP decodes Date.now() as a float), never over a flip saved here after it.
	 *
	 * @param mixed    $req The response's checkout_optin_request.
	 * @param int|null $now Unix seconds; null = time().
	 * @return string applied | unchanged | stale | local_newer | invalid
	 */
	public static function apply_remote_request( $req, $now = null ) {
		$rev = is_array( $req ) && isset( $req['enabled'], $req['rev'], $req['age_s'] ) ? self::rev_digits( $req['rev'] ) : '';
		if ( '' === $rev || ! is_bool( $req['enabled'] ) || ! is_int( $req['age_s'] ) || $req['age_s'] < 0 ) {
			return 'invalid';
		}
		if ( (float) $rev <= (float) get_option( self::OPTION_REMOTE_REV, '0' ) ) {
			return 'stale';
		}
		update_option( self::OPTION_REMOTE_REV, $rev, false );

		$asked_at = ( null === $now ? time() : (int) $now ) - $req['age_s'];
		if ( (int) get_option( self::OPTION_LOCAL_SAVED_AT, 0 ) > $asked_at ) {
			return 'local_newer';
		}
		if ( self::is_enabled() === $req['enabled'] ) {
			return 'unchanged';
		}
		self::$applying_remote = true;
		try {
			update_option( self::OPTION_ENABLED, $req['enabled'] ? '1' : '0' );
		} finally {
			self::$applying_remote = false;
		}
		return 'applied';
	}

	/** A positive whole rev (int, whole float or digit string) as plain digits, or ''. */
	private static function rev_digits( $rev ) {
		$rev = is_int( $rev ) || ( is_float( $rev ) && floor( $rev ) === $rev && $rev < 1e15 ) ? sprintf( '%.0f', $rev ) : $rev;
		return is_string( $rev ) && preg_match( '/^[1-9][0-9]{0,14}$/', $rev ) ? $rev : '';
	}

	/**
	 * Stores the switch once, on the first request this version runs: on for a
	 * store already connected before it (the checkbox showed there by default,
	 * so it keeps showing), off for a new install. Storing both answers is what
	 * keeps a new install off after it connects. A saved choice is never
	 * touched. Costs one autoloaded get_option per request after that.
	 */
	public static function ensure_install_default() {
		if ( null !== get_option( self::OPTION_ENABLED, null ) ) {
			return;
		}
		$configured = '' !== trim( (string) get_option( 'aopy_rest_key', '' ) );
		add_option( self::OPTION_ENABLED, $configured ? '1' : '0' );
	}

	/**
	 * Whether a text holds an email address anywhere. The wording field sits
	 * before a password field, so a browser password manager can fill it with
	 * the saved login email; that address must never reach the checkout.
	 *
	 * @param mixed $text
	 * @return bool
	 */
	public static function looks_like_email( $text ) {
		return is_string( $text ) && 1 === preg_match( '/[^\s@]+@[^\s@]+\.[^\s@]+/', $text );
	}

	/** @return string The label shown next to the checkbox. */
	public static function label() {
		$stored = get_option( self::OPTION_LABEL, '' );
		if ( is_string( $stored ) && '' !== trim( $stored ) && ! self::looks_like_email( $stored ) ) {
			return trim( $stored );
		}
		return __( 'Email me offers and news from this store', 'aopy-for-woocommerce' );
	}

	// =====================================================================
	// Classic checkout
	// =====================================================================

	public static function render_classic_checkbox() {
		if ( ! self::is_enabled() ) {
			return;
		}

		// woocommerce_form_field() renders WooCommerce's own markup and escapes
		// the label itself, so the merchant's wording cannot become markup.
		woocommerce_form_field(
			self::FIELD_NAME,
			array(
				'type'    => 'checkbox',
				'class'   => array( 'form-row', 'aopy-optin' ),
				'label'   => self::label(),
				// NEVER pre-ticked -- see this file's header, point 1.
				'default' => 0,
			),
			// Same: no stored default is read back, so a repeat visit to
			// checkout starts unticked again.
			0
		);
	}

	/**
	 * Freezes the classic checkout's answer onto the order being created.
	 *
	 * woocommerce_checkout_create_order runs before WooCommerce saves the
	 * order, so update_meta_data() here costs no extra write, and it is the CRUD
	 * API rather than update_post_meta() so the value lands correctly on an
	 * HPOS store.
	 *
	 * @param WC_Order $order
	 * @param array    $data Posted checkout data (unused; the checkbox is not a
	 *                       registered WooCommerce field, so it is not in here).
	 */
	public static function capture_classic_value( $order, $data ) {
		if ( ! $order instanceof WC_Order || ! self::is_enabled() ) {
			return;
		}

		// WooCommerce verified its own checkout nonce
		// (woocommerce-process-checkout-nonce) before this hook runs -- this is
		// the order-creation step of that already-validated submission, not a
		// separate entry point.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw = isset( $_POST[ self::FIELD_NAME ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD_NAME ] ) ) : '';

		// Collapsed to a fixed 'yes'/'no', so nothing shopper-controlled reaches
		// storage. '0' is treated as unticked because a themed checkbox that
		// posts an explicit off-value is a real pattern, and reading it as a
		// consent would be the worst possible direction to get wrong.
		$ticked = ( '' !== $raw && '0' !== $raw );

		$order->update_meta_data( self::ORDER_META, $ticked ? 'yes' : 'no' );
	}

	// =====================================================================
	// Checkout Block (Store API)
	// =====================================================================

	/**
	 * Registers the checkbox with WooCommerce's Additional Checkout Fields API.
	 *
	 * Guarded on function_exists rather than on a version number: the API
	 * landed in WooCommerce 8.9 and the plugin's floor is 8.0, so a store
	 * between the two must lose the block checkbox and keep everything else,
	 * not fatal on activation.
	 */
	public static function register_block_field() {
		if ( ! self::is_enabled() ) {
			return;
		}
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		woocommerce_register_additional_checkout_field(
			array(
				'id'       => self::BLOCK_FIELD_ID,
				'label'    => self::label(),
				'location' => 'order',
				'type'     => 'checkbox',
				'required' => false,
			)
		);
	}

	// =====================================================================
	// Reading it back, and delivering it
	// =====================================================================

	/**
	 * The shopper's answer for this order, from whichever checkout produced it.
	 *
	 * @param WC_Order $order
	 * @return bool
	 */
	public static function resolve( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		$own = $order->get_meta( self::ORDER_META, true );
		if ( 'yes' === $own ) {
			return true;
		}
		if ( 'no' === $own ) {
			return false;
		}

		// No answer of our own: the Block checkout wrote WooCommerce's key and
		// this order never went through the classic hook. WooCommerce stores a
		// checkbox additional field as a boolean-ish scalar, so both the real
		// boolean and the '1'/'yes' string forms are accepted.
		$block = $order->get_meta( self::BLOCK_META_KEY, true );
		return ( true === $block || '1' === $block || 1 === $block || 'yes' === $block || 'true' === $block );
	}

	/**
	 * Normalises a Block answer into this plugin's own key, so one reader
	 * answers for both checkouts.
	 *
	 * WRITES ONLY A YES, NEVER A NO. This runs on
	 * woocommerce_store_api_checkout_order_processed, and whether WooCommerce
	 * has already persisted its additional checkout fields by that point is an
	 * ordering assumption nothing in this session could execute. Freezing a
	 * "no" on an unanswered read would silently discard every Block opt-in if
	 * that assumption is wrong -- an invisible failure, on the consent record,
	 * which is the worst possible place for one.
	 *
	 * Leaving it unset instead means "not answered yet", and resolve() falls
	 * through to WooCommerce's own key. deliver_for_order() re-resolves at
	 * PAYMENT time, long after any persistence order could matter, so the
	 * answer is correct either way and this method is an optimisation rather
	 * than a dependency.
	 *
	 * DOES NOT SAVE -- the caller batches this with the consent and attribution
	 * snapshots into one order write.
	 *
	 * @param WC_Order $order
	 */
	public static function snapshot_to_order( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$existing = $order->get_meta( self::ORDER_META, true );
		if ( 'yes' === $existing || 'no' === $existing ) {
			return; // The classic hook already answered.
		}
		if ( self::resolve( $order ) ) {
			$order->update_meta_data( self::ORDER_META, 'yes' );
		}
	}

	/**
	 * Turns a ticked box into a recorded marketing consent in Aopy.
	 *
	 * CALLED ONLY AFTER THE ORDER IS PAID AND ITS CONVERSION LANDED. A checkbox
	 * on an abandoned or declined checkout is not a subscriber -- the order row
	 * exists at checkout-started time, before any money moves (WooCommerce
	 * #28113), so subscribing there would mail everyone who reached the payment
	 * step and left.
	 *
	 * `c: granted` is the one place in this plugin that states a grant on the
	 * shopper's behalf, and it is the only place entitled to: the shopper
	 * ticked a box whose label is stored alongside the decision. This is
	 * independent of the site's cookie banner -- an email subscription and a
	 * statistics cookie are different permissions, asked separately, and a store
	 * with no consent-management plugin can still take a valid email opt-in.
	 *
	 * @param WC_Order $order
	 * @param int      $attempt Retry attempt (0 = the send right after the conversion landed).
	 */
	public static function deliver_for_order( $order, $attempt = 0 ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( ! get_option( 'aopy_tracking_enabled', true ) || ! Aopy_Api_Client::is_configured() ) {
			return;
		}
		if ( 'yes' === $order->get_meta( self::ORDER_META_SENT, true ) ) {
			return;
		}
		if ( ! self::resolve( $order ) ) {
			return;
		}

		$email = $order->get_billing_email();
		if ( ! is_email( $email ) ) {
			return;
		}

		$aid = Aopy_Attribution::order_aid( $order );
		if ( ! $aid ) {
			// No frozen visit id: an admin-created order, an importer, or a
			// shopper with no WooCommerce session. The grant is still real and
			// must still be recorded, so it is filed under an id derived from
			// the order itself. Deterministic, so a retry files it under the
			// same profile; hashed with the site URL, so two stores in one Aopy
			// organization cannot collide on order number 5.
			$aid = 'woo_optin_' . substr( md5( home_url() . '|' . $order->get_id() ), 0, 24 );
		}

		$extra = array_filter(
			array(
				'firstName' => $order->get_billing_first_name(),
				'lastName'  => $order->get_billing_last_name(),
				'phone'     => $order->get_billing_phone(),
			),
			static function ( $v ) {
				return is_string( $v ) && '' !== $v;
			}
		);

		// PROVENANCE. Without it the ledger records that someone said yes and
		// nothing about where, which is not a defensible consent record: a
		// merchant answering a data-subject request has to be able to say which
		// checkbox, on which order, on which store.
		$extra['customFields'] = array(
			'consent_source' => self::CONSENT_SOURCE,
			'order_id'       => (string) $order->get_id(),
			'store_url'      => home_url(),
		);

		$result = Aopy_Api_Client::identify( $aid, $email, $extra, Aopy_Consent::STATE_GRANTED );

		if ( Aopy_Api_Client::send_rejected( $result ) ) {
			// Aopy's final answer: recorded, never marked sent, not retried.
			$order->update_meta_data( self::ORDER_META_REJECTED, Aopy_Send_Result::rejection_detail( $result ) );
			$order->save();
			return;
		}

		if ( Aopy_Api_Client::send_failed( $result ) ) {
			// Left unmarked and handed to its own chain (1.11.0). Until then it
			// waited for "a later hook on the same order", which never came:
			// every later hook returns once the order is tracked, and this only
			// runs after it is. Each retry re-checks the tracking switch and the
			// key above, so switching tracking off stops the chain.
			Aopy_Retry::schedule_optin_retry( $order->get_id(), $attempt, $result );
			return;
		}

		// Only a 2xx gets here (R1-531): a 402 or a bodyless 4xx is not a recorded grant.
		$order->update_meta_data( self::ORDER_META_SENT, 'yes' );
		$order->delete_meta_data( self::ORDER_META_REJECTED );
		$order->save();
	}

	/**
	 * Orders whose opt-in Aopy did not record: its final answer, or the retry
	 * ladder running out. Read by the settings status panel and the Resend
	 * button, like rejected orders and refunds (1.11.0 review S1).
	 *
	 * @param int $limit
	 * @return WC_Order[] Newest first, at most $limit.
	 */
	public static function rejected_optin_orders( $limit = 200 ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$orders = wc_get_orders(
			array(
				'limit'        => (int) $limit,
				'orderby'      => 'date',
				'order'        => 'DESC',
				'meta_key'     => self::ORDER_META_REJECTED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare' => 'EXISTS',
			)
		);
		return is_array( $orders ) ? $orders : array();
	}

	/**
	 * Puts every rejected opt-in back on its retry chain at attempt 0. Without
	 * Action Scheduler nothing could send it, so the rejection stays visible.
	 *
	 * @param int $limit
	 * @return int Opt-ins re-queued.
	 */
	public static function resend_rejected( $limit = 200 ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return 0;
		}
		$count = 0;
		foreach ( self::rejected_optin_orders( $limit ) as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$order->delete_meta_data( self::ORDER_META_REJECTED );
			$order->save();
			$args = array( (int) $order->get_id(), 0 );
			if ( ! function_exists( 'as_has_scheduled_action' ) || ! as_has_scheduled_action( Aopy_Retry::OPTIN_RETRY_HOOK, $args, Aopy_Retry::GROUP ) ) {
				as_enqueue_async_action( Aopy_Retry::OPTIN_RETRY_HOOK, $args, Aopy_Retry::GROUP );
			}
			$count++;
		}
		return $count;
	}
}
