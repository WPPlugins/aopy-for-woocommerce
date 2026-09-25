<?php
/**
 * class-cdm-order-tracker.php
 *
 * Turns a WooCommerce checkout into exactly two Aopy signals, at the two
 * moments that actually mean something:
 *
 *   1. CHECKOUT STARTED -- an order row exists, the customer's email is known,
 *      payment has NOT happened. Identity + an abandoned-checkout signal.
 *   2. PAYMENT CONFIRMED -- money has actually moved. The conversion, sent
 *      exactly once, fanned out to Meta / TikTok / Google Ads / GA4.
 *
 * ============================================================================
 * THE BUG THIS FILE WAS REWRITTEN TO FIX (2026-08-12)
 * ============================================================================
 * Both hooks this class used to fire its CONVERSION from --
 * woocommerce_checkout_order_processed and its Store API twin
 * woocommerce_store_api_checkout_order_processed -- run AFTER the order row is
 * created but BEFORE the payment gateway is called. That is not a subtlety of
 * our reading; it is a known defect in WooCommerce core with its own open
 * issue (woocommerce/woocommerce#28113, "fires before order is actually
 * processed"), reproducible by checking out with a card that declines: the
 * hook fires anyway.
 *
 * So every shopper who reached the payment step and then bounced -- closed the
 * tab at the card form, failed 3-D Secure, had the card declined, abandoned a
 * redirect gateway -- was reported to Meta, TikTok, Google Ads and GA4 as a
 * PURCHASE. Consequences, in descending order of damage:
 *   - the ad platforms' bidding models were trained on conversions that never
 *     happened, so budget chased traffic that does not buy;
 *   - reported ROAS was inflated by exactly the checkout-abandonment rate,
 *     which for a typical store is a large fraction of all checkouts;
 *   - post_purchase automations emailed people who had not purchased, and
 *     attributed revenue that did not exist.
 * Nothing about this is visible from inside WooCommerce: the orders are real
 * rows, merely unpaid ones.
 *
 * The conversion now fires on payment. The pre-payment hook is kept -- it is
 * genuinely useful, just not as a conversion -- and repurposed for what it
 * honestly marks: checkout started.
 *
 * ============================================================================
 * WHY THREE HOOKS FOR ONE CONVERSION
 * ============================================================================
 * woocommerce_payment_complete alone is not enough. It fires when a GATEWAY
 * confirms payment, so it covers cards/PayPal/Stripe but never fires for the
 * payment methods that dominate Romanian e-commerce: cash on delivery, and
 * bank transfer confirmed by hand. Those orders reach `processing` (or
 * `completed`) without any gateway involved.
 *
 * Registering all three and letting the once-only guard collapse them is the
 * correct shape: every real "the merchant has the money" transition is
 * covered, and the guard means an order moving processing -> completed sends
 * one conversion, not two. `on-hold` and `pending` are deliberately NOT
 * registered -- an awaiting-bank-transfer order is not a conversion yet.
 *
 * WHY CRUD API ONLY, NEVER RAW wpdb: HPOS (High-Performance Order Storage)
 * has been the default since WooCommerce 8.2. A direct wpdb query against
 * wp_postmeta for order data silently returns NOTHING on an HPOS store.
 * Every field this class reads comes from WC_Order's own accessor methods.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Order_Tracker {

	/** Order meta marking "conversion already sent to Aopy".
	 *
	 *  Unlike the previous version of this class, this flag now does real
	 *  work: three separate hooks can fire for one order (payment_complete,
	 *  then status_processing, then status_completed), and this is what makes
	 *  them collapse into a single send. It remains a courtesy guard rather
	 *  than the correctness mechanism -- Aopy's deriveEventUid() collapses
	 *  order_complete onto one row per order_id server-side regardless -- but
	 *  it is what keeps a normal order lifecycle from making three
	 *  round-trips instead of one. */
	const TRACKED_META_KEY = '_aopy_tracking_sent';

	/** Aopy PERMANENTLY rejected the conversion (4xx, not 429). Distinct from
	 *  TRACKED_META_KEY on purpose (1.3.1, audit F23): a rejected order is
	 *  neither sent nor retrying -- it waits for the merchant to fix the cause
	 *  (usually the REST key) and press "Resend rejected orders". */
	const REJECTED_META_KEY       = '_aopy_tracking_rejected';
	const REJECTED_ERROR_META_KEY = '_aopy_tracking_rejected_error';

	/** Marks that the checkout-started signal has been handled, so the classic
	 *  and Store API hooks cannot both run for one order.
	 *
	 *  CLAIMED BEFORE THE WORK, NOT AFTER IT (fixed 1.3.0, D-18). Until now
	 *  this was written on the very last line, so the four early returns above
	 *  it -- no email, no session id, and both consent branches -- left the flag
	 *  unset and the second hook re-ran the entire body for the same order. It
	 *  happened to be harmless because both hooks returned at the same place,
	 *  which is a property of today's code, not of the guard: the comment
	 *  claimed an exclusion the code did not implement. */
	const CHECKOUT_META_KEY = '_aopy_checkout_started_sent';

	public static function init() {
		// ---- Checkout started (PRE-payment, customer's browser present) ----
		// Classic checkout (shortcode-based /checkout/ page).
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'handle_classic_checkout_started' ), 20, 1 );
		// Checkout Block (Store API) -- separate hook, per WooCommerce's own
		// FAQ: "woocommerce_checkout_order_processed will not fire on Store
		// API requests from the blocks." The block has been the default for
		// NEW stores since WooCommerce 8.3, so omitting it silently drops a
		// growing share of real checkouts.
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'handle_block_checkout_started' ), 20, 1 );

		// ---- Conversion (POST-payment) ----
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'handle_payment_complete' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'handle_status_transition' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'handle_status_transition' ), 20, 1 );
	}

	// =====================================================================
	// Checkout started
	// =====================================================================

	/** @param int $order_id */
	public static function handle_classic_checkout_started( $order_id ) {
		self::handle_checkout_started( wc_get_order( $order_id ) );
	}

	/** @param WC_Order $order */
	public static function handle_block_checkout_started( $order ) {
		self::handle_checkout_started( $order );
	}

	/**
	 * Runs inside the customer's own checkout request -- the last point at
	 * which their consent state, their ad click ids and their WooCommerce
	 * session id are all readable. Freezes all three onto the order (see
	 * class-cdm-attribution.php's header for why that is mandatory rather
	 * than merely convenient), then links the anonymous session to the real
	 * email and records the checkout-started event.
	 *
	 * @param WC_Order|false|null $order
	 */
	private static function handle_checkout_started( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( ! get_option( 'aopy_tracking_enabled', true ) || ! Aopy_Api_Client::is_configured() ) {
			return;
		}
		if ( 'yes' === $order->get_meta( self::CHECKOUT_META_KEY, true ) ) {
			return;
		}

		// Claim the order before anything below can return -- see the constant.
		$order->update_meta_data( self::CHECKOUT_META_KEY, 'yes' );

		// Freeze consent + attribution onto the order, unconditionally. An
		// "unknown" is as important to record as a "yes": it is what stops the
		// payment-time send from having to guess, and it is the per-order audit
		// trail of what the customer had agreed to when they bought.
		// snapshot_to_order() also delivers a withdrawal that happened during
		// this visit -- checkout is the last request in which it is visible.
		$consent = Aopy_Attribution::snapshot_to_order( $order );

		// The marketing checkbox, frozen in the same request for the same
		// reason: the payment-time hook usually runs without the shopper.
		Aopy_Optin::snapshot_to_order( $order );

		// One save for all three writes.
		$order->save();

		$email = $order->get_billing_email();
		if ( ! is_email( $email ) ) {
			return;
		}

		$aid = Aopy_Attribution::session_aid();
		if ( ! $aid ) {
			// Without a session id there is no anonymous profile to attach
			// this identity to, and checkout_start would land contactless --
			// which is exactly the state that made cart events unenrollable.
			// Nothing useful to send; the payment-time conversion path does
			// not depend on this and still runs.
			return;
		}

		// THIS is what makes abandoned-cart/checkout automations work at all.
		// Aopy's abandoned-cart detector requires contact_id IS NOT NULL; the
		// cart tracker deliberately sends anonymously (no email exists yet
		// mid-session), so without this call every cart event from this
		// plugin stayed permanently contactless and enrolled nobody, ever.
		// Identifying here back-fills the whole session's anonymous events
		// onto the real contact.
		//
		// Both sends are QUEUED (R3-9, 1.6.1): this is the shopper's checkout
		// request. Bodies are built now, consent included. Queued IN ORDER --
		// anything this request buffered, identify, then startedCheckout --
		// and flushed at once rather than at shutdown: a cash-on-delivery or
		// on-site card payment queues the ORDER later in this same request,
		// and a checkout arriving after its own purchase reads as abandoned.
		Aopy_Send_Queue::flush();
		Aopy_Send_Queue::identify(
			$aid,
			$email,
			array_filter(
				array(
					'firstName' => $order->get_billing_first_name(),
					'lastName'  => $order->get_billing_last_name(),
					'phone'     => $order->get_billing_phone(),
				),
				static function ( $v ) {
					return is_string( $v ) && '' !== $v;
				}
			),
			$consent
		);

		Aopy_Send_Queue::track(
			$aid,
			array(
				array(
					'event'      => 'startedCheckout',
					// One checkout per order, so its event id is derived from
					// the order: a re-run of this hook cannot mint a second one.
					'eid'        => 'wc_co_' . substr( md5( home_url() . '|' . $order->get_id() ), 0, 24 ),
					'properties' => array(
						'orderId'  => (string) $order->get_id(),
						'value'    => (float) $order->get_total(),
						'currency' => $order->get_currency(),
						'items'    => self::build_line_items( $order ),
					),
				),
			),
			$consent
		);
		Aopy_Send_Queue::flush();
	}

	// =====================================================================
	// Conversion
	// =====================================================================

	/** @param int $order_id */
	public static function handle_payment_complete( $order_id ) {
		self::queue_conversion( wc_get_order( $order_id ) );
	}

	/** @param int $order_id */
	public static function handle_status_transition( $order_id ) {
		self::queue_conversion( wc_get_order( $order_id ) );
	}

	/**
	 * The payment hooks QUEUE the conversion rather than send it (R3-9,
	 * 1.6.1). woocommerce_payment_complete runs inside the shopper's checkout
	 * request for on-site card gateways, and the `processing` transition runs
	 * there for cash on delivery -- an inline send held the thank-you page for
	 * up to 8 s. Nothing here is read from the shopper: send_conversion() reads
	 * only what snapshot_to_order() froze onto the order, so it gives the same
	 * body from Action Scheduler.
	 *
	 * @param WC_Order|false|null $order
	 */
	private static function queue_conversion( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( ! get_option( 'aopy_tracking_enabled', true ) || ! Aopy_Api_Client::is_configured() ) {
			return;
		}
		if ( 'yes' === $order->get_meta( self::TRACKED_META_KEY, true ) ) {
			return;
		}
		Aopy_Retry::enqueue_order_send( $order );
	}

	/**
	 * Sends the order to Aopy's money-adjacent endpoint, which is what
	 * actually reaches Meta / TikTok / Google Ads / GA4. Runs from Action
	 * Scheduler (queue_conversion() and the retry chain), or inline only when
	 * Action Scheduler is missing -- see Aopy_Retry::enqueue_order_send().
	 *
	 * CONSENT IS READ FROM THE ORDER, NEVER RE-EVALUATED. By the time this
	 * runs the requester is usually a payment gateway's IPN callback or a
	 * logged-in admin, so wp_has_consent() would be answering about the wrong
	 * person -- or, in the IPN case, about nobody at all, silently dropping
	 * every card conversion. See class-cdm-attribution.php's header.
	 *
	 * CONSENT IS STATED, NOT USED AS A GATE (changed 1.3.0). Until now a
	 * non-granted order returned here and the sale was never reported. That was
	 * the wrong instrument twice over: it asked a cookie-consent question about
	 * a transaction the merchant performs under contract -- the same basis on
	 * which they already store the order, charge the card and ship it -- and on
	 * a store with no consent-management plugin installed it silently discarded
	 * EVERY order the plugin ever saw, which is the shape of D-02. The order is
	 * now always reported, carrying the frozen state, and Aopy's own consent
	 * ledger and per-organization consent mode decide what may be done with it
	 * -- notably whether the buyer's hashed email may be shipped to Meta.
	 *
	 * @param WC_Order|false|null $order
	 * @param int                 $attempt Retry attempt number (0 = first try).
	 */
	public static function send_conversion( $order, $attempt = 0 ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( ! get_option( 'aopy_tracking_enabled', true ) || ! Aopy_Api_Client::is_configured() ) {
			return;
		}

		// Once-only guard -- three hooks converge here for one order.
		if ( 'yes' === $order->get_meta( self::TRACKED_META_KEY, true ) ) {
			return;
		}

		$email = $order->get_billing_email();
		if ( ! is_email( $email ) ) {
			// Aopy's /api/track/order-confirm requires customerEmail, and an
			// order with no resolvable contact is not actionable on any
			// segment or automation condition.
			return;
		}

		$result = Aopy_Api_Client::track_order( self::build_order_confirm_body( $order ) );

		if ( Aopy_Api_Client::send_rejected( $result ) ) {
			// PERMANENT REJECTION (1.3.1, audit F23). Not retried -- repeating
			// the same request cannot succeed -- and NOT marked tracked either:
			// the flag used to be set here, which made a wrong-key rejection
			// look identical to a delivered sale and skipped the order forever
			// once the key was fixed. Recorded as its own state; the settings
			// screen counts these and offers a resend after repair.
			$order->update_meta_data( self::REJECTED_META_KEY, 'yes' );
			$order->update_meta_data( self::REJECTED_ERROR_META_KEY, Aopy_Api_Client::rejection_detail( $result ) );
			$order->save();
			return;
		}

		if ( Aopy_Api_Client::send_failed( $result ) ) {
			// Do NOT mark the order tracked. An earlier version set the flag
			// even on failure, reasoning that Aopy-side order_id dedup would
			// absorb a later retry -- but that only holds if the event ever
			// ARRIVED. On a failed send there is nothing to dedup against, so
			// the flag simply blocked every future attempt and the
			// conversion was lost permanently.
			//
			// Leaving it unset is necessary but not sufficient: the
			// post-payment hooks fire once per order, so without an explicit
			// retry a transient network blip still loses the sale. Hand it to
			// the retry queue, which is safe precisely BECAUSE the server
			// dedups on order_id -- a retry can never double-count.
			Aopy_Retry::schedule_order_retry( $order->get_id(), $attempt );
			return;
		}

		$order->update_meta_data( self::TRACKED_META_KEY, 'yes' );
		// A successful resend clears an earlier rejection.
		$order->delete_meta_data( self::REJECTED_META_KEY );
		$order->delete_meta_data( self::REJECTED_ERROR_META_KEY );
		$order->save();

		// The marketing opt-in, if the shopper ticked it. Sent only after the
		// order is PAID and only after the conversion landed: a checkbox on an
		// abandoned or declined checkout is not a subscriber, and a marketing
		// grant filed for an order Aopy never received has nothing to attach to.
		Aopy_Optin::deliver_for_order( $order );

		// Piggy-back the installation heartbeat on a send that already proved
		// the transport works, so a healthy store reports itself without a
		// dedicated request and a broken one is not asked to make two failing
		// calls instead of one. Throttled inside; see Aopy_Heartbeat.
		Aopy_Heartbeat::maybe_send_after_order();
	}

	/**
	 * Orders Aopy permanently rejected, newest first. Bounded: this feeds a
	 * status row and a resend button, not a report.
	 *
	 * @param int $limit
	 * @return WC_Order[]
	 */
	public static function rejected_orders( $limit = 200 ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$orders = wc_get_orders(
			array(
				'limit'      => (int) $limit,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_key'   => self::REJECTED_META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => 'yes', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return is_array( $orders ) ? $orders : array();
	}

	/**
	 * Clears the rejection on every rejected order and hands each one to the
	 * retry chain (attempt 0). The chain re-runs send_conversion(), which
	 * either lands the conversion (and clears the rejection for good) or
	 * records a fresh rejection with the new reason. Safe to press twice:
	 * the server dedups on order id, and the once-only tracked guard holds.
	 *
	 * @param int $limit
	 * @return int Orders re-queued.
	 */
	public static function resend_rejected( $limit = 200 ) {
		$count = 0;
		foreach ( self::rejected_orders( $limit ) as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$order->delete_meta_data( self::REJECTED_META_KEY );
			$order->save();
			Aopy_Retry::schedule_order_retry( $order->get_id(), 0 );
			$count++;
		}
		return $count;
	}

	/**
	 * Builds the POST /api/track/order-confirm wire body -- MUST match
	 * `orderConfirmSchema` in src/app/api/track/order-confirm/route.ts
	 * EXACTLY (that schema is `.strict()`: any unrecognized top-level key
	 * 400s the whole request).
	 *
	 * Optional string fields are omitted entirely rather than sent as ''
	 * -- an empty string is valid Zod-wise, but omitting is the honest
	 * "WooCommerce didn't have one" signal.
	 *
	 * @param WC_Order $order
	 * @return array
	 */
	private static function build_order_confirm_body( $order ) {
		$body = array(
			'orderId'       => (string) $order->get_id(),
			'currency'      => $order->get_currency(),
			'total'         => (float) $order->get_total(),
			'customerEmail' => $order->get_billing_email(),
			'lineItems'     => self::build_line_items( $order ),
			// WHICH STORE this order came from. `orders.integration_id` is NOT
			// NULL server-side and the order's dedup key is namespaced by the
			// store, so a request that cannot name its store is answered with
			// 409 store_ambiguous rather than filed under a guess. home_url()
			// is WordPress's own canonical site URL and is matched by exact
			// hostname against the org's connected integrations.
			'storeUrl'      => home_url(),
			// The real placement time, so a backfilled or delayed send does not
			// land in the merchant's reports as "today".
			'placedAt'      => $order->get_date_created()
				? $order->get_date_created()->format( 'c' )
				: gmdate( 'c' ),
		);

		// WHAT THE CUSTOMER AGREED TO, frozen onto the order at checkout by
		// Aopy_Attribution::snapshot_to_order(). Stating it is what puts a row in
		// the consent ledger the ad fan-out reads before shipping this buyer's
		// hashed email to Meta/Google -- a gate can only honour a decision it
		// can see.
		//
		// OMITTED WHEN UNKNOWN, deliberately. orderConfirmSchema accepts
		// granted|denied only, and requires neither: the ORDER is never refused
		// for want of a consent statement. Sending 'granted' for a shopper
		// nobody ever asked would have this plugin manufacture the exact
		// permission the ledger exists to check; sending 'denied' would
		// manufacture a refusal, which blocks identification in every consent
		// mode. Saying nothing is the only true statement available.
		$consent_state = Aopy_Attribution::order_consent_state( $order );
		if ( Aopy_Consent::STATE_UNKNOWN !== $consent_state ) {
			$body['consent'] = $consent_state;
		}
		$consent_purposes = Aopy_Attribution::order_consent_purposes( $order );
		if ( null !== $consent_purposes ) {
			$body['consentPurposes'] = $consent_purposes;
		}

		// WHO was browsing. Frozen onto the order during the customer's own
		// checkout request -- the last moment the WooCommerce session is
		// readable (a later admin-context hook sees the STAFF member's session,
		// not the buyer's). This is what stitches the purchase onto the cart and
		// product-view events this same plugin already sent under the same id;
		// without it the merchant keeps the sale and the 30-day retention cron
		// deletes the journey that produced it.
		//
		// Read back rather than re-derived, and omitted entirely when absent --
		// the endpoint is `.strict()`, so an empty string would be a 400 that
		// loses a real order.
		$order_aid = Aopy_Attribution::order_aid( $order );
		if ( $order_aid ) {
			$body['aid'] = $order_aid;
		}

		$optional = array(
			'customerPhone'     => $order->get_billing_phone(),
			'customerFirstName' => $order->get_billing_first_name(),
			'customerLastName'  => $order->get_billing_last_name(),
			// WC_Order's own IP/UA accessors -- the same ad-platform match
			// keys the Shopify/WooCommerce order webhooks pass.
			'clientIpAddress'   => $order->get_customer_ip_address(),
			'clientUserAgent'   => $order->get_customer_user_agent(),
		);
		foreach ( $optional as $key => $value ) {
			if ( is_string( $value ) && '' !== $value ) {
				$body[ $key ] = $value;
			}
		}

		// Ad-platform match keys frozen at checkout. `_fbp`/`_fbc` are sent
		// under the names Meta's own Conversions API uses; the raw click ids
		// let the server construct an fbc/gclid when no cookie was present.
		$attribution = Aopy_Attribution::order_attribution( $order );
		$map         = array(
			'_fbp'   => 'fbp',
			'_fbc'   => 'fbc',
			'fbclid' => 'fbclid',
			'gclid'  => 'gclid',
			'gbraid' => 'gbraid',
			'wbraid' => 'wbraid',
			'ttclid' => 'ttclid',
		);
		foreach ( $map as $stored_key => $wire_key ) {
			if ( ! empty( $attribution[ $stored_key ] ) ) {
				$body[ $wire_key ] = (string) $attribution[ $stored_key ];
			}
		}

		// GA4 identity frozen at checkout (W4, audit F05). Without gaClientId
		// the server sends no GA4 purchase -- it never fabricates one.
		if ( ! empty( $attribution['_ga'] ) ) {
			$body['gaClientId'] = (string) $attribution['_ga'];
		}
		if ( ! empty( $attribution['_ga_sid'] ) ) {
			$body['gaSessionId'] = (string) $attribution['_ga_sid'];
		}

		// Traffic source (W4, audit F13). WooCommerce's own Order Attribution
		// feature (WC 8.5+) already froze the visit's UTMs, landing page and
		// referrer onto the order under its own consent handling; forwarding
		// them is what puts a Woo order on the channel reports beside Shopify's
		// (which has carried `landing_site`/`referring_site` from the start).
		// WC's placeholder values -- "(direct)", "(none)", "(not set)" -- are
		// not a source and are not sent.
		//
		// utm_term and utm_content name the ad group and the ad (TikTok's
		// __AID_NAME__ / __CID_NAME__). Without them a Woo shop only ever got
		// products per campaign, while Shopify shops got all three levels. Both
		// are in WooCommerce core's OrderAttributionMeta::$default_fields, and
		// order-confirm/route.ts already accepts them at the same 500 bound.
		$wc_attribution = array(
			'_wc_order_attribution_utm_source'    => array( 'utmSource', 200 ),
			'_wc_order_attribution_utm_medium'    => array( 'utmMedium', 200 ),
			'_wc_order_attribution_utm_campaign'  => array( 'utmCampaign', 500 ),
			'_wc_order_attribution_utm_term'      => array( 'utmTerm', 500 ),
			'_wc_order_attribution_utm_content'   => array( 'utmContent', 500 ),
			'_wc_order_attribution_session_entry' => array( 'landingSite', 2000 ),
			'_wc_order_attribution_referrer'      => array( 'referringSite', 2000 ),
		);
		foreach ( $wc_attribution as $meta_key => $spec ) {
			$value = $order->get_meta( $meta_key, true );
			if ( ! is_string( $value ) ) {
				continue;
			}
			$value = trim( $value );
			if ( '' === $value || '(' === substr( $value, 0, 1 ) ) {
				continue;
			}
			$body[ $spec[0] ] = substr( $value, 0, $spec[1] );
		}

		return $body;
	}

	/**
	 * Per-line-item data, mapped to the endpoint's lineItemSchema
	 * (id/sku/name/category/quantity/price -- price is the MAJOR-unit
	 * PER-UNIT price, never a pre-multiplied line total).
	 *
	 * @param WC_Order $order
	 * @return array
	 */
	private static function build_line_items( $order ) {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			/** @var WC_Order_Item_Product $item */
			$product  = $item->get_product();
			$quantity = max( 1, (int) $item->get_quantity() );
			// get_total() is the LINE total, so it is divided by quantity
			// here to recover the per-unit price the endpoint expects.
			$unit_price = round( ( (float) $item->get_total() + (float) $item->get_total_tax() ) / $quantity, 2 );

			$items[] = array(
				'id'       => (string) $item->get_product_id(),
				'sku'      => $product ? (string) $product->get_sku() : '',
				'name'     => $item->get_name(),
				'category' => self::first_category_name( $product ),
				'quantity' => $quantity,
				'price'    => $unit_price,
			);
		}
		return $items;
	}

	/**
	 * @param WC_Product|false|null $product
	 * @return string First assigned product category name, or empty when the
	 *                product has none / could not be resolved.
	 */
	private static function first_category_name( $product ) {
		if ( ! $product ) {
			return '';
		}
		$term_ids = $product->get_category_ids();
		if ( empty( $term_ids ) ) {
			return '';
		}
		$term = get_term( $term_ids[0], 'product_cat' );
		return ( $term && ! is_wp_error( $term ) ) ? $term->name : '';
	}
}
