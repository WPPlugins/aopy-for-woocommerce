<?php
/**
 * class-cdm-settings-status.php
 *
 * The read-only half of Settings > Aopy: the notices above the cards, the
 * connection card and the "Waiting to reach Aopy" card. class-cdm-settings.php
 * keeps the stored settings, their sanitizers and the admin-post handlers;
 * class-cdm-settings-form.php keeps the form. Nothing here writes a setting.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Settings_Status {

	/** Set while the notices render: one of them printed a Reconnect button. */
	public static $reconnect_in_notice = false;

	/**
	 * What is waiting to reach Aopy, read once per screen render.
	 *
	 * @return array{orders:array,refunds:array,statuses:array,optins:array,withdrawals:int}
	 */
	public static function waiting() {
		return array(
			'orders'      => Aopy_Order_Tracker::rejected_orders( 200 ),
			'refunds'     => Aopy_Refund_Tracker::rejected_refund_orders( 200 ),
			'statuses'    => Aopy_Status_Tracker::rejected_status_orders( 200 ),
			'optins'      => Aopy_Optin::rejected_optin_orders( 200 ),
			'withdrawals' => (int) Aopy_Send_Queue::consent_waiting(),
		);
	}

	/**
	 * Items Aopy rejected: what "Resend rejected orders" resends.
	 *
	 * @param array $waiting
	 * @return int
	 */
	private static function rejected_total( $waiting ) {
		return count( $waiting['orders'] ) + count( $waiting['refunds'] ) + count( $waiting['statuses'] ) + count( $waiting['optins'] );
	}

	/**
	 * Every notice shown above the cards, in screen order. Each one is the same
	 * piece, with its action beside it.
	 *
	 * @param bool        $configured  Whether a REST key is saved.
	 * @param array|false $test_result The connection test outcome for this user, if any.
	 * @param array|null  $waiting     The result of waiting(); read here when null.
	 * @param string|null $connect_url The Connect URL; read here when null.
	 */
	public static function render_notices( $configured, $test_result, $waiting = null, $connect_url = null ) {
		$waiting     = null === $waiting ? self::waiting() : $waiting;
		// Not connected: the Connect card right below holds the one Connect button.
		// Read only when a notice carries the button: connect_url() can write a nonce.
		self::$reconnect_in_notice = false;
		$connect                   = ! $configured ? null : static function () use ( $connect_url ) {
			// One Reconnect on the whole screen: the first notice that needs it carries it,
			// and the connection card drops its own.
			if ( Aopy_Settings_Status::$reconnect_in_notice ) {
				return;
			}
			Aopy_Settings_Status::$reconnect_in_notice = true;
			$connect_url = null === $connect_url ? Aopy_Connect::connect_url() : $connect_url;
			Aopy_Settings_Parts::connect_button( $connect_url, __( 'Reconnect', 'aopy-for-woocommerce' ), false, true );
		};

		$connect_result = self::connect_result_notice();
		if ( null !== $connect_result ) {
			Aopy_Settings_Parts::notice(
				'success' === $connect_result['status'] ? 'good' : 'error',
				$connect_result['title'],
				$connect_result['message'],
				'success' === $connect_result['status'] ? null : $connect
			);
		}

		if ( is_array( $test_result ) ) {
			$ok      = ! empty( $test_result['ok'] );
			$status  = isset( $test_result['status'] ) ? (int) $test_result['status'] : 0;
			$message = isset( $test_result['message'] ) ? (string) $test_result['message'] : '';
			// A code only when it looks like one (a_b_c): "Forbidden" or a stray word is no code.
			$code    = ( isset( $test_result['code'] ) && 1 === preg_match( '/^[a-z_]+$/', (string) $test_result['code'] ) ) ? (string) $test_result['code'] : '';
			if ( ! $ok && 0 === $status && $configured ) {
				// No answer at all: the transport error, in words. Reconnecting cannot fix it.
				$message = Aopy_Settings_Text::reason( $message );
			} elseif ( ! $ok && $status > 0 ) {
				// Plain words from the answer's error code, never the raw JSON Aopy sent.
				$message = Aopy_Settings_Text::reason( 'HTTP ' . $status . ': ' . ( '' !== $code ? '{"error":"' . $code . '"}' : '' ) );
			}
			Aopy_Settings_Parts::notice(
				$ok ? 'good' : 'error',
				$ok ? __( 'Test event sent.', 'aopy-for-woocommerce' ) : __( 'Test event failed.', 'aopy-for-woocommerce' ),
				$message,
				// Only a code that a new connection fixes gets the button: a bodyless WAF 403 or a clock error does not.
				( ! $ok && Aopy_Settings_Text::needs_reconnect( $code ) ) ? $connect : null
			);
		}

		self::render_resend_result();

		if ( Aopy_Heartbeat::has_site_url_mismatch() ) {
			Aopy_Settings_Parts::notice(
				'error',
				__( 'Store address mismatch.', 'aopy-for-woocommerce' ),
				__( 'Aopy has a different website address on file for this store than this site, so orders may be filed under the wrong store or rejected. Reconnect the correct store.', 'aopy-for-woocommerce' ),
				$connect
			);
		}

		$refused = Aopy_Heartbeat::connect_refused_message();
		if ( null !== $refused ) {
			$code = Aopy_Heartbeat::connect_refused();
			// Each message names its own fix (update the plugin, set a currency, disconnect
			// the other store); a new key fixes only a wrong store address.
			Aopy_Settings_Parts::notice(
				'lookup_failed' === $code ? 'info' : 'error',
				__( 'Aopy could not connect this store yet.', 'aopy-for-woocommerce' ),
				$refused,
				'host_mismatch' === $code ? $connect : null
			);
		}

		$rejected = self::rejected_total( $waiting );
		if ( $rejected > 0 ) {
			$reason = sprintf(
				/* translators: %s: a plain sentence saying why Aopy rejected the most recent item. */
				__( 'Most recent reason: %s', 'aopy-for-woocommerce' ),
				Aopy_Settings_Text::reason( self::latest_rejection( $waiting ) )
			);
			Aopy_Settings_Parts::notice(
				'error',
				sprintf(
					/* translators: %d: number of items Aopy rejected. */
					_n( 'Aopy rejected %d item', 'Aopy rejected %d items', $rejected, 'aopy-for-woocommerce' ),
					$rejected
				),
				$configured ? $reason : __( 'Connect this store to send them again.', 'aopy-for-woocommerce' ),
				$configured
					? static function () {
						Aopy_Settings_Parts::resend_form( true, true );
					}
					: $connect
			);
		}
	}

	/**
	 * What Aopy answered for the most recent rejected item of the first kind
	 * that has one, in the order the cards list them.
	 *
	 * @param array $waiting
	 * @return string The stored text; '' when none can be read.
	 */
	private static function latest_rejection( $waiting ) {
		if ( count( $waiting['orders'] ) > 0 ) {
			return (string) $waiting['orders'][0]->get_meta( Aopy_Order_Tracker::REJECTED_ERROR_META_KEY, true );
		}
		if ( count( $waiting['refunds'] ) > 0 ) {
			foreach ( $waiting['refunds'][0]->get_meta_data() as $meta ) {
				if ( 0 === strpos( (string) $meta->key, Aopy_Refund_Tracker::REFUND_REJECTED_META_PREFIX ) ) {
					return (string) $meta->value;
				}
			}
		}
		if ( count( $waiting['statuses'] ) > 0 ) {
			foreach ( $waiting['statuses'][0]->get_meta_data() as $meta ) {
				if ( 0 === strpos( (string) $meta->key, Aopy_Status_Tracker::REJECTED_META_PREFIX ) ) {
					$parts = explode( '|', (string) $meta->value, 2 ); // Stored as "<ms>|<detail>".
					return isset( $parts[1] ) ? $parts[1] : '';
				}
			}
		}
		if ( count( $waiting['optins'] ) > 0 ) {
			return (string) $waiting['optins'][0]->get_meta( Aopy_Optin::ORDER_META_REJECTED, true );
		}
		return '';
	}

	/** The outcome of the Resend button, shown once to the user who pressed it. */
	private static function render_resend_result() {
		$key    = 'aopy_resend_result_' . get_current_user_id();
		$result = get_transient( $key );
		if ( ! is_array( $result ) ) {
			return;
		}
		delete_transient( $key );

		$message = sprintf(
			/* translators: 1: orders re-queued, 2: refunds re-queued, 3: checkout opt-ins re-queued */
			__( 'Re-queued %1$d order(s), %2$d refund(s) and %3$d checkout opt-in(s). They send in the background within a few minutes.', 'aopy-for-woocommerce' ),
			(int) $result['orders'],
			(int) $result['refunds'],
			isset( $result['optins'] ) ? (int) $result['optins'] : 0
		);
		if ( ! empty( $result['statuses'] ) ) {
			$message .= ' ' . sprintf(
				/* translators: %d: order status changes re-queued */
				__( 'Re-queued %d order status change(s).', 'aopy-for-woocommerce' ),
				(int) $result['statuses']
			);
		}
		Aopy_Settings_Parts::notice( 'good', __( 'Sent again.', 'aopy-for-woocommerce' ), $message );
	}

	/**
	 * Reads the one-click connect outcome from the query string
	 * Aopy_Connect::maybe_claim_code() redirects back with, and returns a
	 * single plain notice -- never the raw `aopy_reason` code, which is
	 * URL plumbing, not something a merchant should have to parse.
	 *
	 * @return array{status:string,title:string,message:string}|null
	 */
	private static function connect_result_notice() {
		if ( ! isset( $_GET['aopy_connected'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only presence check.
			return null;
		}
		// Only the redirect that Aopy_Connect sends back sets this, so a typed or crafted link shows nothing.
		$result_key = Aopy_Connect::RESULT_TRANSIENT_PREFIX . get_current_user_id();
		if ( ! is_array( get_transient( $result_key ) ) ) {
			return null;
		}
		delete_transient( $result_key );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render; picks between two fixed strings, nothing is written.
		$connected = sanitize_key( wp_unslash( $_GET['aopy_connected'] ) );

		if ( '1' === $connected ) {
			$org = (string) get_option( 'aopy_connected_org', '' );
			return array(
				'status'  => 'success',
				'title'   => '' !== $org
					// No full stop after the name: a workspace called "Lumen Candle Co." read "Co..".
					/* translators: %s: the Aopy workspace name. */
					? sprintf( __( 'Connected to %s', 'aopy-for-woocommerce' ), $org )
					: __( 'Connected.', 'aopy-for-woocommerce' ),
				'message' => __( 'Aopy starts receiving data from this site within a minute.', 'aopy-for-woocommerce' ),
			);
		}

		return array(
			'status'  => 'error',
			'title'   => __( 'Connecting did not finish.', 'aopy-for-woocommerce' ),
			'message' => __( 'Please try again.', 'aopy-for-woocommerce' ),
		);
	}

	/**
	 * The connection card and the "Waiting to reach Aopy" card.
	 *
	 * WHY IT SHOWS FACTS: 1.2.2 told every merchant "REST key configured.
	 * Tracking is active." on the strength of a string starting with rk_ being
	 * present in wp_options. It said that to stores whose key had been revoked,
	 * whose server could not reach Aopy, and to every store with no consent
	 * plugin. A status line that cannot be false is not a status line, so each
	 * value below is read at render time or is a timestamp a real send wrote.
	 *
	 * @param bool        $configured
	 * @param array|null  $waiting     The result of waiting(); read here when null.
	 * @param string|null $connect_url The Connect URL; read here when null.
	 */
	public static function render_panel( $configured, $waiting = null, $connect_url = null ) {
		$waiting     = null === $waiting ? self::waiting() : $waiting;
		$connect_url = null === $connect_url ? Aopy_Connect::connect_url() : $connect_url;
		if ( $configured ) {
			self::render_connected_card( $connect_url );
			self::$reconnect_in_notice = false; // Consumed: belongs to this render only.
		} else {
			self::render_connect_card( $connect_url );
		}
		if ( $configured || self::rejected_total( $waiting ) > 0 || $waiting['withdrawals'] > 0 ) {
			self::render_waiting( $configured, $waiting );
		}
	}

	/** @param string $connect_url */
	private static function render_connect_card( $connect_url ) {
		?>
		<section class="aopy-card" aria-label="<?php esc_attr_e( 'Connection', 'aopy-for-woocommerce' ); ?>">
			<div class="aopy-card-head">
				<div class="aopy-grow">
					<div class="aopy-title-line"><span class="aopy-dot aopy-dot-off" aria-hidden="true"></span><h2 class="aopy-h2"><?php esc_html_e( 'Connect this store to Aopy', 'aopy-for-woocommerce' ); ?></h2></div>
					<p class="aopy-detail aopy-card-line"><?php esc_html_e( 'We open Aopy, you approve this store, and the key is delivered automatically. Nothing to copy. Nothing is sent until then.', 'aopy-for-woocommerce' ); ?></p>
				</div>
				<div class="aopy-actions"><?php Aopy_Settings_Parts::connect_button( $connect_url, __( 'Connect to Aopy', 'aopy-for-woocommerce' ), true ); ?></div>
			</div>
		</section>
		<?php
	}

	/** @param string $connect_url */
	private static function render_connected_card( $connect_url ) {
		$linked     = Aopy_Heartbeat::is_linked();
		$org        = (string) get_option( 'aopy_connected_org', '' );
		$never      = __( 'Never', 'aopy-for-woocommerce' );
		$last_error = Aopy_Api_Client::last_send_error();
		$error      = null === $last_error ? null : Aopy_Settings_Text::send_error( $last_error );

		$key_refused  = Aopy_Settings_Text::key_refused( $last_error );
		$bad_plugin   = Aopy_Settings_Text::signature_refused( $last_error );
		// The merchant must act: no key Aopy accepts, a plugin Aopy cannot confirm, no linked store, or a wrong address.
		$needs_action = ! $linked || $key_refused || $bad_plugin || Aopy_Heartbeat::has_site_url_mismatch();

		if ( $key_refused ) {
			$title = __( 'Aopy no longer accepts this key', 'aopy-for-woocommerce' );
		} elseif ( $bad_plugin ) {
			$title = __( 'Aopy could not confirm this plugin', 'aopy-for-woocommerce' );
		} elseif ( $linked ) {
			$title = '' !== $org
				/* translators: %s: the Aopy workspace name. */
				? sprintf( __( 'Connected to %s', 'aopy-for-woocommerce' ), $org )
				: __( 'Connected to Aopy', 'aopy-for-woocommerce' );
		} else {
			$title = __( 'Key saved, store not linked yet', 'aopy-for-woocommerce' );
		}
		?>
		<section class="aopy-card" aria-label="<?php esc_attr_e( 'Connection', 'aopy-for-woocommerce' ); ?>">
			<div class="aopy-card-head">
				<div class="aopy-grow">
					<div class="aopy-title-line"><span class="aopy-dot <?php echo $needs_action ? 'aopy-dot-warn' : 'aopy-dot-live'; ?>" aria-hidden="true"></span><h2 class="aopy-h2"><?php echo esc_html( $title ); ?></h2></div>
					<?php if ( ! $linked ) : ?>
						<p class="aopy-detail aopy-card-line aopy-measure"><?php esc_html_e( 'Connect this WooCommerce store in your Aopy dashboard to finish. Orders are still sent; on-site tracking stays off until it is linked.', 'aopy-for-woocommerce' ); ?></p>
					<?php endif; ?>
				</div>
				<div class="aopy-actions">
					<span class="aopy-with-i">
						<?php Aopy_Settings_Parts::info( __( 'About Send test event', 'aopy-for-woocommerce' ), __( 'Sends one real event to Aopy using your saved key and reports exactly what came back. This is the fastest way to tell a wrong key apart from a blocked outbound connection.', 'aopy-for-woocommerce' ) ); ?>
						<?php Aopy_Settings_Parts::test_form(); ?>
					</span>
					<?php
						if ( $bad_plugin ) {
							// A new key signs the same way: the plugin is what needs updating.
							Aopy_Settings_Parts::connect_button( admin_url( 'plugins.php' ), __( 'Update the plugin', 'aopy-for-woocommerce' ), true );
						} elseif ( ! self::$reconnect_in_notice ) {
							Aopy_Settings_Parts::connect_button( $connect_url, __( 'Reconnect', 'aopy-for-woocommerce' ), $needs_action );
						}
						?>
				</div>
			</div>
			<dl class="aopy-facts">
				<?php
				self::fact( __( 'Last successful send', 'aopy-for-woocommerce' ), Aopy_Settings_Text::when( Aopy_Api_Client::last_send_ok_at(), $never ) );
				if ( null === $error ) {
					self::fact( __( 'Last send error', 'aopy-for-woocommerce' ), __( 'None', 'aopy-for-woocommerce' ) );
				} else {
					self::fact(
						__( 'Last send error', 'aopy-for-woocommerce' ),
						'' !== $error['when'] ? $error['plain'] . ' (' . $error['when'] . ')' : $error['plain'],
						true,
						$error['raw']
					);
				}
				self::fact( __( 'Last reported to Aopy', 'aopy-for-woocommerce' ), Aopy_Settings_Text::when( Aopy_Heartbeat::last_at(), $never ) );
				self::fact(
					__( 'On-site tracker', 'aopy-for-woocommerce' ),
					Aopy_Heartbeat::public_key()
						? __( 'Loading on your storefront', 'aopy-for-woocommerce' )
						: __( 'Not loading. It starts once this store is connected in Aopy.', 'aopy-for-woocommerce' )
				);
				?>
			</dl>
		</section>
		<?php
	}

	/**
	 * @param string      $label
	 * @param string      $value
	 * @param bool        $act   True when the merchant must act (red).
	 * @param string|null $raw   Stored technical text, kept behind an (i).
	 */
	private static function fact( $label, $value, $act = false, $raw = null ) {
		?>
		<div>
			<dt class="aopy-fact-l"><?php echo esc_html( $label ); ?><?php
			if ( null !== $raw ) {
				Aopy_Settings_Parts::info( __( 'Technical details', 'aopy-for-woocommerce' ), $raw );
			}
			?></dt>
			<dd class="aopy-fact-v<?php echo $act ? ' aopy-act' : ''; ?>"><?php echo esc_html( $value ); ?></dd>
		</div>
		<?php
	}

	/**
	 * @param bool  $configured
	 * @param array $waiting
	 */
	private static function render_waiting( $configured, $waiting ) {
		$orders   = count( $waiting['orders'] );
		$refunds  = count( $waiting['refunds'] );
		$statuses = count( $waiting['statuses'] );
		$optins   = count( $waiting['optins'] );
		$none     = __( 'None', 'aopy-for-woocommerce' );
		$raw      = $orders > 0 ? (string) $waiting['orders'][0]->get_meta( Aopy_Order_Tracker::REJECTED_ERROR_META_KEY, true ) : null;
		$any      = self::rejected_total( $waiting ) > 0;
		?>
		<section class="aopy-sec" aria-labelledby="aopy-waiting-title">
			<div class="aopy-sec-head">
				<div>
					<h2 class="aopy-h2" id="aopy-waiting-title"><?php esc_html_e( 'Waiting to reach Aopy', 'aopy-for-woocommerce' ); ?></h2>
					<p class="aopy-detail"><?php esc_html_e( 'Anything Aopy rejects waits here until you resend it.', 'aopy-for-woocommerce' ); ?></p>
				</div>
				<?php if ( $configured && ! $any ) : ?>
					<div class="aopy-actions">
						<span class="aopy-with-i">
							<?php Aopy_Settings_Parts::info( __( 'About Resend rejected orders', 'aopy-for-woocommerce' ), Aopy_Settings_Parts::resend_hint() ); ?>
							<?php Aopy_Settings_Parts::resend_form( false ); ?>
						</span>
					</div>
				<?php endif; ?>
			</div>
			<div class="aopy-card">
				<div class="aopy-facts">
					<?php
					/* translators: %d: number of orders waiting. */
					$waiting_format = __( '%d waiting for a resend', 'aopy-for-woocommerce' );
					self::tile( __( 'Orders', 'aopy-for-woocommerce' ), self::count_text( $orders, $waiting_format, $none ), $orders > 0, $raw );
					self::tile(
						__( 'Refunds', 'aopy-for-woocommerce' ),
						/* translators: %d: number of orders with a refund waiting. */
						self::count_text( $refunds, _n( '%d order waiting for a resend', '%d orders waiting for a resend', $refunds, 'aopy-for-woocommerce' ), $none ),
						$refunds > 0
					);
					self::tile( __( 'Order status changes', 'aopy-for-woocommerce' ), self::count_text( $statuses, $waiting_format, $none ), $statuses > 0 );
					self::tile( __( 'Checkout opt-ins', 'aopy-for-woocommerce' ), self::count_text( $optins, $waiting_format, $none ), $optins > 0 );
					self::tile(
						__( 'Consent withdrawals', 'aopy-for-woocommerce' ),
						/* translators: %d: number of consent withdrawals still being delivered. */
						self::count_text( $waiting['withdrawals'], __( '%d being sent again', 'aopy-for-woocommerce' ), $none ),
						false,
						__( 'Sent again until Aopy answers, for up to 30 days. These need no resend.', 'aopy-for-woocommerce' )
					);
					?>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * @param int    $n
	 * @param string $format A sprintf format with one %d.
	 * @param string $none
	 * @return string
	 */
	private static function count_text( $n, $format, $none ) {
		return $n > 0 ? sprintf( $format, $n ) : $none;
	}

	/**
	 * @param string      $label
	 * @param string      $value
	 * @param bool        $act   Red: the merchant must resend.
	 * @param string|null $hint  Raw reason or explanation, behind an (i).
	 */
	private static function tile( $label, $value, $act, $hint = null ) {
		?>
		<div>
			<div class="aopy-fact-l"><?php echo esc_html( $label ); ?><?php
			if ( null !== $hint ) {
				/* translators: %s: the tile's label, e.g. "Orders". */
				Aopy_Settings_Parts::info( sprintf( __( 'About %s', 'aopy-for-woocommerce' ), $label ), $hint );
			}
			?></div>
			<div class="aopy-fact-v<?php echo $act ? ' aopy-act' : ''; ?>"><?php echo esc_html( $value ); ?></div>
		</div>
		<?php
	}
}
