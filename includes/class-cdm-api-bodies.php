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
	 * the body reads the shopper's purposes in the shopper's request.
	 *
	 * @param string $aid
	 * @param string $email
	 * @param array  $extra
	 * @param string $consent
	 * @return array
	 */
	public static function identify_body( $aid, $email, $extra, $consent ) {
		return array_merge(
			array(
				'aid'   => $aid,
				'email' => $email,
				'c'     => $consent,
				'cp'    => Aopy_Consent::purposes(),
			),
			$extra
		);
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
	 * @return array The /api/track body, delivered later by Aopy_Send_Queue.
	 *               `cp` is read here, in the shopper's request -- the worker
	 *               that posts it has no shopper and no consent cookies.
	 */
	public static function track_body( $aid, $events, $consent ) {
		return array(
			'aid'      => $aid,
			'events'   => $events,
			'c'        => $consent,
			// Purpose-specific consent (2026-09-07). `c` alone is
			// measurement consent; without `cp.ad === 'granted'` Aopy ships
			// no hashed identifier to any ad platform for this visitor.
			'cp'       => Aopy_Consent::purposes(),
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
	 * PII-FREE BY CONSTRUCTION: visitor id, decision, timestamp. No email, no
	 * order, no product, no properties, no storeUrl. This is the one request
	 * made on behalf of someone who said no.
	 *
	 * @param string $aid Session visitor id the grants were filed under.
	 * @return array The /api/track body, delivered later by Aopy_Send_Queue.
	 */
	public static function consent_denied_body( $aid ) {
		// A statistics withdrawal denies the storage purpose. The other
		// purposes are stated as the consent API reports them right now (a
		// shopper may keep marketing while refusing statistics, or the
		// reverse); the server takes the most restrictive reading per purpose.
		$purposes       = Aopy_Consent::purposes();
		$purposes['an'] = Aopy_Consent::STATE_DENIED;
		return array(
			'aid'    => $aid,
			'c'      => 'denied',
			'cp'     => $purposes,
			'events' => array(
				array(
					'event'     => 'consent_update',
					'timestamp' => (int) round( microtime( true ) * 1000 ),
				),
			),
		);
	}
}
