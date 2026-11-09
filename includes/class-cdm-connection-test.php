<?php
/**
 * class-cdm-connection-test.php
 *
 * The settings screen's "Send test event" button. Moved out of
 * class-cdm-api-client.php (1.11.0) with no change in what it sends or reports.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Connection_Test {
	/**
	 * MERCHANT-DRIVEN CONNECTION TEST -- the thing 1.2.2 documented and did not
	 * have.
	 *
	 * A 4xx is terminal only when Aopy's own route marks it `final: true`
	 * (Aopy_Send_Result, 1.11.0); such a rejection is "left for the merchant to
	 * fix via the connection test on the settings screen". Before this test
	 * existed, a revoked or mistyped key was a permanent, invisible
	 * outage: the settings page said "Tracking is active" and meant only "a
	 * string starting with rk_ is stored".
	 *
	 * Sends a real, minimal batch on the real rail with the real key, so a pass
	 * proves the whole path -- DNS, TLS, the merchant's outbound firewall, the
	 * key itself, and the organization's consent mode -- rather than any subset
	 * of it a synthetic ping would prove.
	 *
	 * `c: unknown` because there is no shopper here: this is the merchant
	 * pressing a button in wp-admin. Under a strict-mode organization Aopy
	 * answers 200 with `stored: 0, reason: consent_denied`, which is a PASS for
	 * connectivity and is reported as exactly that -- not as a failure, and not
	 * as an unqualified success either.
	 *
	 * @return array { ok: bool, status: int, message: string }
	 */
	public static function run() {
		if ( ! Aopy_Api_Client::is_configured() ) {
			return array(
				'ok'      => false,
				'status'  => 0,
				'message' => __( 'No REST key is saved yet.', 'aopy-for-woocommerce' ),
			);
		}

		$result = Aopy_Api_Client::deliver(
			'/api/track',
			array(
				'aid'      => 'wc_test_' . substr( md5( home_url() . (string) time() ), 0, 16 ),
				'c'        => Aopy_Consent::STATE_UNKNOWN,
				'storeUrl' => home_url(),
				'events'   => array(
					array(
						'event'      => 'test_ping',
						'timestamp'  => (int) round( microtime( true ) * 1000 ),
						'properties' => array( 'source' => 'woocommerce_plugin_settings' ),
					),
				),
			)
		);

		if ( is_wp_error( $result ) ) {
			return array(
				'ok'      => false,
				'status'  => 0,
				'message' => $result->get_error_message(),
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $result );
		$body   = (string) wp_remote_retrieve_body( $result );
		$parsed = json_decode( $body, true );
		$reason = ( is_array( $parsed ) && isset( $parsed['reason'] ) ) ? (string) $parsed['reason'] : '';

		if ( $status < 200 || $status >= 300 ) {
			$message = ( is_array( $parsed ) && isset( $parsed['message'] ) )
				? (string) $parsed['message']
				: substr( $body, 0, 300 );
			return array(
				'ok'      => false,
				'status'  => $status,
				'message' => '' !== $message ? $message : __( 'Aopy rejected the test event.', 'aopy-for-woocommerce' ),
				'code'    => Aopy_Send_Result::error_code( $result ),
			);
		}

		// A 2xx that is not Aopy's JSON answer (a proxy's page, or an error body) proves nothing.
		// The real route answers {"success":true,"received":n,"stored":n,...} and never an `error` field.
		if ( ! is_array( $parsed ) || isset( $parsed['error'] ) ) {
			return array(
				'ok'      => false,
				'status'  => 0,
				'message' => 'Unexpected answer from Aopy.',
				'code'    => '',
			);
		}

		if ( 'events_rejected' === $reason ) {
			// The key and the transport are proven -- Aopy authenticated the
			// request -- but it refused the payload. Reporting this as an
			// unqualified success would be the "green install that collects
			// nothing" failure this button exists to end.
			return array(
				'ok'      => true,
				'status'  => $status,
				'message' => __( 'Connected and authenticated, but Aopy rejected the test payload. Your key works; please report this to Aopy support.', 'aopy-for-woocommerce' ),
			);
		}

		if ( 'consent_denied' === $reason || 'consent_required' === $reason ) {
			return array(
				'ok'      => true,
				'status'  => $status,
				'message' => __( 'Connected. Aopy accepted the request and deliberately did not store the test event, because your Aopy account is set to strict consent and a settings-page test has no shopper consent behind it. Real orders are unaffected.', 'aopy-for-woocommerce' ),
			);
		}

		return array(
			'ok'      => true,
			'status'  => $status,
			'message' => __( 'Connected. Aopy accepted and stored the test event.', 'aopy-for-woocommerce' ),
		);
	}
}
