<?php
/**
 * class-cdm-api-bodies.php
 *
 * The wire bodies of /api/track and /api/track/identify, built in the
 * shopper's request and delivered later by Aopy_Send_Queue. Moved out of
 * class-cdm-api-client.php (1.11.0) with no change.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Api_Bodies {
	/**
	 * The /api/track/identify body. `cp` is read HERE, so a caller that queues
	 * the body reads the shopper's purposes in the shopper's request; `cev`
	 * (1.15.2, R1-878) is what that read looked at.
	 *
	 * @param string      $aid
	 * @param string      $email
	 * @param array       $extra
	 * @param string      $consent
	 * @param string|null $order_id The order whose checkout sends it (R1-875 N1), else null.
	 * @return array
	 */
	public static function identify_body( $aid, $email, $extra, $consent, $order_id = null ) {
		list( $purposes, $evidence ) = Aopy_Consent::purposes_with_evidence( $order_id );
		return array_merge(
			array(
				'aid'   => $aid,
				'email' => $email,
				'c'     => $consent,
				'cp'    => $purposes,
				'cev'   => $evidence,
			),
			$extra
		);
	}

	/**
	 * R1-874 (1.15.2): the identify of a checkout email opt-in. It is sent
	 * after payment, with no shopper present, so it states the tracking answer
	 * frozen at checkout, as the order rails do: `c`, `cp` and the evidence of
	 * that read, with `cts` = the order's creation time, the moment the order
	 * rails state too (placedAt), so an older answer never overrides a newer
	 * one. An order with no frozen visit id (the woo_optin_ fallback id) has no
	 * browser for purposes or evidence to belong to: `cp` is unknown and no
	 * `cev` is sent. An email opt-in is consent to emails, never to tracking.
	 *
	 * @param string   $aid
	 * @param string   $email
	 * @param array    $extra
	 * @param WC_Order $order
	 * @return array
	 */
	public static function order_identify_body( $aid, $email, $extra, $order ) {
		$browser  = null !== Aopy_Attribution::order_aid( $order );
		$frozen   = $browser ? $order->get_meta( Aopy_Attribution::ORDER_META_CONSENT_PURPOSES, true ) : null;
		$purposes = array();
		foreach ( array( 'an', 'ad', 'pz' ) as $purpose ) {
			$state                = ( is_array( $frozen ) && isset( $frozen[ $purpose ] ) ) ? $frozen[ $purpose ] : '';
			$purposes[ $purpose ] = in_array( $state, array( Aopy_Consent::STATE_GRANTED, Aopy_Consent::STATE_DENIED ), true ) ? $state : Aopy_Consent::STATE_UNKNOWN;
		}
		$body     = array(
			'aid'   => $aid,
			'email' => $email,
			'c'     => Aopy_Attribution::order_consent_state( $order ),
			'cp'    => $purposes,
		);
		$created = $order->get_date_created();
		if ( $created ) {
			$body['cts'] = (int) $created->getTimestamp() * 1000;
		}
		$evidence = $browser ? Aopy_Consent_Evidence::frozen( $order ) : null;
		if ( null !== $evidence ) {
			$body['cev'] = $evidence;
		}
		return array_merge( $body, $extra );
	}

	/**
	 * Builds a batch of one or more events -- mirrors POST /api/track's batchSchema
	 * (aid/events/c). No `tk` field: this plugin authenticates exclusively
	 * via the REST key, which resolves the organization on its own.
	 *
	 * @param string $aid     Same anonymous id passed to identify() for this
	 *                        visitor/order, so the event attributes to the
	 *                        contact identify() just linked.
	 * @param array  $events  Array of { event, properties } wire events.
	 * @param string $consent granted|denied|unknown (Aopy_Consent::state()).
	 *                        Stating it is mandatory on the REST rail -- a batch
	 *                        that omits `c` is logged today and 400s from
	 *                        SERVER_RAIL_CONSENT_REQUIRED_FROM. `unknown` is a
	 *                        valid, honest answer and hands the decision to the
	 *                        organization's own consent mode.
	 * @param string|null $order_id The order whose checkout sends it (R1-875 N1), else null.
	 * @return array The /api/track body, delivered later by Aopy_Send_Queue.
	 *               `cp` is read here, in the shopper's request -- the worker
	 *               that posts it has no shopper and no consent cookies.
	 */
	public static function track_body( $aid, $events, $consent, $order_id = null ) {
		list( $purposes, $evidence ) = Aopy_Consent::purposes_with_evidence( $order_id );
		return array(
			'aid'      => $aid,
			'events'   => $events,
			'c'        => $consent,
			// Purpose-specific consent (2026-09-07). `c` alone is
			// measurement consent; without `cp.ad === 'granted'` Aopy ships
			// no hashed identifier to any ad platform for this visitor.
			'cp'       => $purposes,
			// 1.15.2 (R1-878): what that same read looked at.
			'cev'      => $evidence,
			// WHICH store these events came from -- the same hint
			// order-confirm and order-refund already send. Only read on
			// this REST-key rail, and only for store-namespaced events
			// (order/refund/checkout); an org with a connected storefront
			// otherwise resolves to `ambiguous: multiple_stores` and those
			// events are dropped. Older plugin builds that omit it keep
			// working -- the field is optional server-side.
			'storeUrl' => home_url(),
			// WHO sent it (1.7.2): Aopy reads this plugin's cart events by its
			// own rules -- `price` is the unit price and a quantity change
			// sends only the difference -- and every other REST caller by the
			// documented contract. Top-level `ctxSrc`, the field this (v0)
			// body format carries; a `ctx` object would be dropped.
			'ctxSrc'   => 'woo_php',
		);
	}

	/**
	 * BUILDS A WITHDRAWAL -- the one body in this class that states
	 * `c => 'denied'`.
	 *
	 * Every other method here hardcodes `'granted'` because it only ever runs
	 * behind a passed consent gate, which left this plugin structurally
	 * unable to say the one thing a data subject is most entitled to have
	 * recorded. Aopy's /api/track writes the `consent_update` ledger row from
	 * the envelope's `c` BEFORE the gate drops the batch, so a denial batch
	 * is stored as a refusal and its carrier event is discarded -- which is
	 * exactly the intent.
	 *
	 * PII-FREE BY CONSTRUCTION: visitor id, decision, timestamp, and since
	 * 1.15.2 `cev`: the banner answers read (cookie names and answer words,
	 * never a consent platform's own visitor id). No email, no order, no
	 * product, no properties, no storeUrl. This is the one request made on
	 * behalf of someone who said no.
	 *
	 * @param string $aid Session visitor id the grants were filed under.
	 * @return array The /api/track body, delivered later by Aopy_Send_Queue.
	 */
	public static function consent_denied_body( $aid ) {
		// A statistics withdrawal denies the storage purpose. The other
		// purposes are stated as the consent API reports them right now (a
		// shopper may keep marketing while refusing statistics, or the
		// reverse); the server takes the most restrictive reading per purpose.
		list( $purposes, $evidence ) = Aopy_Consent::purposes_with_evidence();
		$purposes['an']              = Aopy_Consent::STATE_DENIED;
		return array(
			'aid'    => $aid,
			'c'      => 'denied',
			'cp'     => $purposes,
			'cev'    => $evidence,
			'events' => array(
				array(
					'event'     => 'consent_update',
					'timestamp' => (int) round( microtime( true ) * 1000 ),
				),
			),
		);
	}
}
