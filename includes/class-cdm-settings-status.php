<?php
/**
 * class-cdm-settings-status.php
 *
 * The read-only half of Settings > Aopy: the notices above the form and the
 * Status panel. Split out of class-cdm-settings.php (1.9.0) so that file keeps
 * the stored settings, their sanitizers and the admin-post handlers, and this
 * one keeps what the screen reports. Nothing here writes a setting.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Settings_Status {

	/**
	 * Every notice shown above the settings form, in screen order.
	 *
	 * @param bool        $configured  Whether a REST key is saved.
	 * @param array|false $test_result The connection test outcome for this user, if any.
	 */
	public static function render_notices( $configured, $test_result ) {
		?>
			<?php $connect_result = self::connect_result_notice(); ?>
			<?php if ( null !== $connect_result ) : ?>
				<div class="notice notice-<?php echo esc_attr( $connect_result['status'] ); ?> inline">
					<p><?php echo esc_html( $connect_result['message'] ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( is_array( $test_result ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( ! empty( $test_result['ok'] ) ? 'success' : 'error' ); ?> inline">
					<p>
						<strong><?php echo esc_html( ! empty( $test_result['ok'] ) ? __( 'Test event sent.', 'aopy-for-woocommerce' ) : __( 'Test event failed.', 'aopy-for-woocommerce' ) ); ?></strong>
						<?php if ( ! empty( $test_result['status'] ) ) : ?>
							<?php
							/* translators: %d: HTTP status code returned by Aopy. */
							echo ' ' . esc_html( sprintf( __( 'HTTP %d.', 'aopy-for-woocommerce' ), (int) $test_result['status'] ) );
							?>
						<?php endif; ?>
						<?php echo ' ' . esc_html( isset( $test_result['message'] ) ? (string) $test_result['message'] : '' ); ?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( $configured ) : ?>
				<div class="notice notice-success inline"><p>
					<?php esc_html_e( 'A REST key is saved. Use "Send test event" below to confirm it actually reaches Aopy.', 'aopy-for-woocommerce' ); ?>
				</p></div>
			<?php else : ?>
				<div class="notice notice-warning inline"><p>
					<?php esc_html_e( 'Not connected yet. Press Connect to Aopy above; nothing is sent until then.', 'aopy-for-woocommerce' ); ?>
				</p></div>
			<?php endif; ?>

			<?php if ( ! Aopy_Consent::is_consent_api_present() ) : ?>
				<div class="notice notice-warning inline">
					<p>
						<strong><?php esc_html_e( 'No consent-management plugin detected.', 'aopy-for-woocommerce' ); ?></strong>
						<?php esc_html_e( 'Orders, refunds and carts are still tracked -- an order is a contract, not a cookie. Advertising click identifiers and on-site behaviour are not, and will not be, until you install a plugin that supports the WP Consent API: Complianz, Cookiebot or CookieYes.', 'aopy-for-woocommerce' ); ?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( Aopy_Heartbeat::has_site_url_mismatch() ) : ?>
				<div class="notice notice-error inline">
					<p>
						<strong><?php esc_html_e( 'Store address mismatch.', 'aopy-for-woocommerce' ); ?></strong>
						<?php esc_html_e( 'Aopy has a different website address on file for your connected WooCommerce store than this site. Orders sent from here may be filed under the wrong store, or rejected. Reconnect the correct store in your Aopy dashboard.', 'aopy-for-woocommerce' ); ?>
					</p>
				</div>
			<?php endif; ?>

			<?php $aopy_refused = Aopy_Heartbeat::connect_refused_message(); ?>
			<?php if ( null !== $aopy_refused ) : ?>
				<div class="notice <?php echo 'lookup_failed' === Aopy_Heartbeat::connect_refused() ? 'notice-warning' : 'notice-error'; ?> inline">
					<p>
						<strong><?php esc_html_e( 'Aopy could not connect this store yet.', 'aopy-for-woocommerce' ); ?></strong>
						<?php echo esc_html( $aopy_refused ); ?>
					</p>
				</div>
			<?php endif; ?>
		<?php
	}

	/**
	 * Reads the one-click connect outcome from the query string
	 * Aopy_Connect::maybe_claim_code() redirects back with, and returns a
	 * single plain notice -- never the raw `aopy_reason` code, which is
	 * URL plumbing, not something a merchant should have to parse.
	 *
	 * @return array{status:string,message:string}|null
	 */
	private static function connect_result_notice() {
		if ( ! isset( $_GET['aopy_connected'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only presence check.
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render; picks between two fixed strings, nothing is written.
		$connected = sanitize_key( wp_unslash( $_GET['aopy_connected'] ) );

		if ( '1' === $connected ) {
			$org = (string) get_option( 'aopy_connected_org', '' );
			return array(
				'status'  => 'success',
				'message' => '' !== $org
					/* translators: %s: the Aopy workspace name. */
					? sprintf( __( 'Connected to %s. Aopy starts receiving data from this site within a minute.', 'aopy-for-woocommerce' ), $org )
					: __( 'Connected. Aopy starts receiving data from this site within a minute.', 'aopy-for-woocommerce' ),
			);
		}

		return array(
			'status'  => 'error',
			'message' => __( "Connecting didn't finish. Press Connect to Aopy again.", 'aopy-for-woocommerce' ),
		);
	}

	/**
	 * The diagnostics panel.
	 *
	 * WHY IT EXISTS: 1.2.2 told every merchant "REST key configured. Tracking is
	 * active." on the strength of a string starting with rk_ being present in
	 * wp_options. It said that to stores whose key had been revoked, whose
	 * server could not reach Aopy, and -- because consent was fail-closed --
	 * to every store with no consent plugin, which sent nothing at all and never
	 * would. A status line that cannot be false is not a status line.
	 *
	 * Everything below is a fact read at render time or a timestamp written by
	 * a real send.
	 *
	 * @param bool $configured
	 */
	public static function render_panel( $configured ) {
		$last_ok    = Aopy_Api_Client::last_send_ok_at();
		$last_error = Aopy_Api_Client::last_send_error();
		$public_key = Aopy_Heartbeat::public_key();
		$heartbeat  = Aopy_Heartbeat::last_at();
		$mode       = Aopy_Heartbeat::consent_mode();
		$unknown    = __( 'Never', 'aopy-for-woocommerce' );
		?>
		<h2><?php esc_html_e( 'Status', 'aopy-for-woocommerce' ); ?></h2>
		<table class="widefat striped aopy-table">
			<tbody>
			<?php
			self::status_row( __( 'Last successful send', 'aopy-for-woocommerce' ), $last_ok ? $last_ok : $unknown );
			self::status_row( __( 'Last send error', 'aopy-for-woocommerce' ), $last_error ? $last_error : __( 'None', 'aopy-for-woocommerce' ) );
			$rejected = Aopy_Order_Tracker::rejected_orders( 200 );
			self::status_row(
				__( 'Orders Aopy rejected', 'aopy-for-woocommerce' ),
				count( $rejected ) > 0
					? sprintf(
						/* translators: 1: count, 2: most recent rejection reason */
						__( '%1$d waiting for a resend. Most recent reason: %2$s', 'aopy-for-woocommerce' ),
						count( $rejected ),
						(string) $rejected[0]->get_meta( Aopy_Order_Tracker::REJECTED_ERROR_META_KEY, true )
					)
					: __( 'None', 'aopy-for-woocommerce' )
			);
			// 1.11.0 (R1-531): refunds rejected on a delivered order, and consent
			// withdrawals still waiting for Aopy to answer.
			$rejected_refunds = Aopy_Refund_Tracker::rejected_refund_orders( 200 );
			self::status_row(
				__( 'Orders with a refund Aopy rejected', 'aopy-for-woocommerce' ),
				count( $rejected_refunds ) > 0
					? sprintf(
						/* translators: %d: number of orders */
						__( '%d waiting for a resend', 'aopy-for-woocommerce' ),
						count( $rejected_refunds )
					)
					: __( 'None', 'aopy-for-woocommerce' )
			);
			$rejected_statuses = Aopy_Status_Tracker::rejected_status_orders( 200 );
			self::status_row(
				__( 'Order status changes Aopy rejected', 'aopy-for-woocommerce' ),
				count( $rejected_statuses ) > 0
					? sprintf(
						/* translators: %d: number of orders */
						__( '%d waiting for a resend', 'aopy-for-woocommerce' ),
						count( $rejected_statuses )
					)
					: __( 'None', 'aopy-for-woocommerce' )
			);
			// Review S1: a checkout opt-in Aopy did not record (its final answer,
			// or the retry ladder running out) is resent by the same button.
			$rejected_optins = Aopy_Optin::rejected_optin_orders( 200 );
			self::status_row(
				__( 'Checkout opt-ins Aopy did not record', 'aopy-for-woocommerce' ),
				count( $rejected_optins ) > 0
					? sprintf(
						/* translators: %d: number of orders */
						__( '%d waiting for a resend', 'aopy-for-woocommerce' ),
						count( $rejected_optins )
					)
					: __( 'None', 'aopy-for-woocommerce' )
			);
			$withdrawals = Aopy_Send_Queue::consent_waiting();
			self::status_row(
				__( 'Consent withdrawals waiting to reach Aopy', 'aopy-for-woocommerce' ),
				$withdrawals > 0
					? sprintf(
						/* translators: %d: number of withdrawals */
						__( '%d, sent again until Aopy answers, for up to 30 days', 'aopy-for-woocommerce' ),
						$withdrawals
					)
					: __( 'None', 'aopy-for-woocommerce' )
			);
			self::status_row(
				__( 'Connected to an Aopy store', 'aopy-for-woocommerce' ),
				Aopy_Heartbeat::is_linked()
					? __( 'Yes', 'aopy-for-woocommerce' )
					: __( 'Not yet -- connect this WooCommerce store in your Aopy dashboard first. Orders are still sent; on-site tracking stays off until it is linked.', 'aopy-for-woocommerce' )
			);
			self::status_row(
				__( 'On-site tracker', 'aopy-for-woocommerce' ),
				$public_key
					? __( 'Loading on your storefront', 'aopy-for-woocommerce' )
					: __( 'Not loading -- it starts automatically once this store is connected in Aopy.', 'aopy-for-woocommerce' )
			);
			self::status_row( __( 'Aopy consent mode', 'aopy-for-woocommerce' ), $mode ? $mode : __( 'Unknown', 'aopy-for-woocommerce' ) );
			self::status_row( __( 'Last reported to Aopy', 'aopy-for-woocommerce' ), $heartbeat ? $heartbeat : $unknown );
			self::status_row(
				__( 'Consent plugin (WP Consent API)', 'aopy-for-woocommerce' ),
				Aopy_Consent::is_consent_api_present() ? __( 'Detected', 'aopy-for-woocommerce' ) : __( 'Not detected', 'aopy-for-woocommerce' )
			);
			self::status_row(
				__( 'Checkout opt-in', 'aopy-for-woocommerce' ),
				Aopy_Optin::is_enabled() ? __( 'Shown at checkout', 'aopy-for-woocommerce' ) : __( 'Hidden', 'aopy-for-woocommerce' )
			);
			self::status_row(
				__( 'High-Performance Order Storage', 'aopy-for-woocommerce' ),
				Aopy_Heartbeat::hpos_enabled() ? __( 'Enabled', 'aopy-for-woocommerce' ) : __( 'Disabled (legacy post storage)', 'aopy-for-woocommerce' )
			);
			self::status_row( __( 'Plugin version', 'aopy-for-woocommerce' ), AOPY_WOOCOMMERCE_VERSION );
			self::status_row( __( 'WooCommerce version', 'aopy-for-woocommerce' ), defined( 'WC_VERSION' ) ? WC_VERSION : __( 'Unknown', 'aopy-for-woocommerce' ) );
			self::status_row( __( 'WordPress version', 'aopy-for-woocommerce' ), (string) get_bloginfo( 'version' ) );
			self::status_row( __( 'PHP version', 'aopy-for-woocommerce' ), PHP_VERSION );
			?>
			</tbody>
		</table>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="aopy-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( Aopy_Settings::TEST_ACTION ); ?>" />
			<?php wp_nonce_field( Aopy_Settings::TEST_NONCE ); ?>
			<?php
			submit_button(
				__( 'Send test event', 'aopy-for-woocommerce' ),
				'secondary',
				'submit',
				false,
				$configured ? array() : array( 'disabled' => 'disabled' )
			);
			?>
		</form>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="aopy-form-tight">
			<input type="hidden" name="action" value="<?php echo esc_attr( Aopy_Settings::RESEND_ACTION ); ?>" />
			<?php wp_nonce_field( Aopy_Settings::RESEND_NONCE ); ?>
			<?php
			$resend_result = get_transient( 'aopy_resend_result_' . get_current_user_id() );
			if ( is_array( $resend_result ) ) {
				delete_transient( 'aopy_resend_result_' . get_current_user_id() );
				printf(
					'<p>%s</p>',
					esc_html(
						sprintf(
							/* translators: 1: orders re-queued, 2: refunds re-queued, 3: checkout opt-ins re-queued */
							__( 'Re-queued %1$d order(s), %2$d refund(s) and %3$d checkout opt-in(s). They send in the background within a few minutes.', 'aopy-for-woocommerce' ),
							(int) $resend_result['orders'],
							(int) $resend_result['refunds'],
							isset( $resend_result['optins'] ) ? (int) $resend_result['optins'] : 0
						)
					)
				);
				if ( ! empty( $resend_result['statuses'] ) ) {
					printf(
						'<p>%s</p>',
						esc_html(
							sprintf(
								/* translators: %d: order status changes re-queued */
								__( 'Re-queued %d order status change(s).', 'aopy-for-woocommerce' ),
								(int) $resend_result['statuses']
							)
						)
					);
				}
			}
			submit_button(
				__( 'Resend rejected orders', 'aopy-for-woocommerce' ),
				'secondary',
				'submit',
				false,
				( $configured && count( $rejected ) + count( $rejected_refunds ) + count( $rejected_statuses ) + count( $rejected_optins ) > 0 ) ? array() : array( 'disabled' => 'disabled' )
			);
			?>
			<p class="description">
				<?php esc_html_e( 'Sends one real event to Aopy using your saved key and reports exactly what came back. This is the fastest way to tell a wrong key apart from a blocked outbound connection.', 'aopy-for-woocommerce' ); ?>
			</p>
		</form>
		<?php
	}

	/**
	 * @param string $label
	 * @param string $value
	 */
	private static function status_row( $label, $value ) {
		?>
		<tr>
			<td class="aopy-row-label"><strong><?php echo esc_html( $label ); ?></strong></td>
			<td><?php echo esc_html( $value ); ?></td>
		</tr>
		<?php
	}
}
