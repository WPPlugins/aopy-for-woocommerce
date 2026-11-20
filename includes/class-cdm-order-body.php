<?php
/**
 * class-cdm-order-body.php
 *
 * The order-confirm wire body and its line items, read from the order only
 * (never from the shopper's request). Moved out of class-cdm-order-tracker.php
 * (1.11.0) with no change.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Order_Body {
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
	public static function build_order_confirm_body( $order ) {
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
		// R1-884: the shopper's yes to the ad-sharing box, frozen on this order at checkout. Never a no.
		$ad_share = class_exists( 'Aopy_Ad_Share' ) ? Aopy_Ad_Share::body_field( $order ) : null;
		if ( null !== $ad_share ) {
			$body['adShareConsent'] = $ad_share;
		}
		// 1.15.2 (R1-878): what the checkout read to reach that answer, frozen
		// with it. Absent on an older order, and while the field is off for the
		// day after an Aopy that predates it refused it (Aopy_Api_Client).
		$consent_evidence = Aopy_Consent_Evidence::order_field( $order );
		if ( null !== $consent_evidence ) {
			$body['consentEvidence'] = $consent_evidence;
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

		// 1.12.0 (R1-612): lets Aopy match this order to the browser's own record of
		// it. Only the sha256; the key itself opens the order's page and stays here.
		$order_key_sha256 = Aopy_Status_Tracker::order_key_sha256( $order );
		if ( null !== $order_key_sha256 ) {
			$body['orderKeySha256'] = $order_key_sha256;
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
	public static function build_line_items( $order ) {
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
