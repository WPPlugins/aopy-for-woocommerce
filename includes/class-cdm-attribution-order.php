<?php
/**
 * class-cdm-attribution-order.php
 *
 * The checkout snapshot frozen onto the order (consent, purposes, their
 * evidence, attribution, visit id) and its readers, used from contexts with no
 * shopper (payment callbacks, admin, cron). Moved out of
 * class-cdm-attribution.php (1.15.2) with no change; that file's header
 * explains why consent is decided once, at checkout, and Aopy_Attribution
 * keeps the constants and the public names.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Attribution_Order {

	/**
	 * Freezes consent + attribution + the session id onto the order. MUST be
	 * called from within the customer's own checkout request -- that is the
	 * last moment any of these three are readable (see class-cdm-attribution.php's header).
	 *
	 * DOES NOT SAVE. The caller writes several unrelated pieces of meta onto the
	 * same order in the same request (the checkout-started guard, this
	 * snapshot, the marketing opt-in) and saves once. This method saving on its
	 * own cost an extra full order write per checkout and, worse, made the
	 * order's persisted state depend on which snapshot happened to run last.
	 *
	 * Calls Aopy_Consent::sync() rather than the bare predicate: checkout is the
	 * last point in the visit where this shopper's consent state is readable, so
	 * a refusal that follows a grant is delivered to Aopy here or never.
	 *
	 * @param WC_Order $order
	 * @return string The consent state that was frozen: granted|denied|unknown.
	 */
	public static function snapshot_to_order( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return Aopy_Consent::STATE_UNKNOWN;
		}

		$aid   = Aopy_Attribution::session_aid();
		$state = Aopy_Consent::sync( $aid );

		$order->update_meta_data( Aopy_Attribution::ORDER_META_CONSENT, $state );
		// The other purposes, frozen alongside (2026-09-07, CONTRACTS.md C1):
		// order-confirm/refund state them as `consentPurposes`, so a purchase
		// whose shopper refused 'marketing' never becomes an ad-platform send.
		// 1.15.2 (R1-878): with what that read looked at, naming this order.
		list( $purposes, $evidence ) = Aopy_Consent::purposes_with_evidence( (string) $order->get_id() );
		$order->update_meta_data( Aopy_Attribution::ORDER_META_CONSENT_PURPOSES, $purposes );
		Aopy_Consent_Evidence::freeze( $order, $evidence );

		$attribution = Aopy_Attribution_Capture::current();
		if ( ! empty( $attribution ) ) {
			$order->update_meta_data( Aopy_Attribution::ORDER_META_ATTRIBUTION, $attribution );
		}

		if ( $aid ) {
			$order->update_meta_data( Aopy_Attribution::ORDER_META_AID, $aid );
		}

		return $state;
	}

	/**
	 * Reads back the consent state frozen at checkout.
	 *
	 * ABSENT META MEANS UNKNOWN, DELIBERATELY. An order with no frozen decision
	 * was created outside the checkout flow this plugin observes -- an admin
	 * created it by hand, an importer inserted it, or it predates this plugin.
	 * None of those establish that the customer agreed to anything, and none of
	 * them are a refusal either.
	 *
	 * LEGACY VALUES: orders frozen by 1.2.2 or earlier carry 'yes' | 'no'.
	 * 'yes' was a real observed grant and reads back as granted. 'no' meant
	 * "wp_has_consent() said no", which -- on the fail-closed 1.2.2 gate --
	 * was true of every store with no consent plugin installed at all. Reading
	 * it back as `denied` would manufacture refusals for shoppers who were
	 * never asked, so it reads back as unknown.
	 *
	 * @param WC_Order $order
	 * @return string granted|denied|unknown
	 */
	public static function order_consent_state( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return Aopy_Consent::STATE_UNKNOWN;
		}

		$stored = $order->get_meta( Aopy_Attribution::ORDER_META_CONSENT, true );

		if ( Aopy_Consent::STATE_GRANTED === $stored || 'yes' === $stored ) {
			return Aopy_Consent::STATE_GRANTED;
		}
		if ( Aopy_Consent::STATE_DENIED === $stored ) {
			return Aopy_Consent::STATE_DENIED;
		}
		return Aopy_Consent::STATE_UNKNOWN;
	}

	/**
	 * The long-form `consentPurposes` body for the order rails, or null when
	 * nothing true can be said (no frozen purposes, or every one unknown).
	 *
	 * @param WC_Order $order
	 * @return array|null {analytics, advertising, personalization} subset.
	 */
	public static function order_consent_purposes( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		$stored = $order->get_meta( Aopy_Attribution::ORDER_META_CONSENT_PURPOSES, true );
		if ( ! is_array( $stored ) ) {
			return null;
		}
		$map  = array( 'an' => 'analytics', 'ad' => 'advertising', 'pz' => 'personalization' );
		$body = array();
		foreach ( $map as $short => $long ) {
			if ( isset( $stored[ $short ] ) && Aopy_Consent::STATE_UNKNOWN !== $stored[ $short ] ) {
				$body[ $long ] = $stored[ $short ];
			}
		}
		return empty( $body ) ? null : $body;
	}

	/**
	 * @param WC_Order $order
	 * @return array Frozen click ids / Meta cookies, or an empty array.
	 */
	public static function order_attribution( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return array();
		}
		$stored = $order->get_meta( Aopy_Attribution::ORDER_META_ATTRIBUTION, true );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * @param WC_Order $order
	 * @return string|null The session id this order was placed under, used to
	 *                     stitch the order's contact onto the anonymous cart
	 *                     events from the same visit.
	 */
	public static function order_aid( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		$aid = $order->get_meta( Aopy_Attribution::ORDER_META_AID, true );
		return ( is_string( $aid ) && '' !== $aid ) ? $aid : null;
	}
}
