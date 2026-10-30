<?php
/**
 * class-cdm-settings.php
 *
 * A single settings screen: Settings > Aopy. ONE required field --
 * the rk_ REST key, pasted from the merchant's Aopy dashboard -- mirroring
 * Klaviyo's and Omnisend's shipped WordPress.org plugins exactly (a key
 * generated on the SaaS side, pasted into a WP settings field, stored via
 * update_option). Neither of those two directly comparable plugins encrypts
 * the key at rest either; this plugin matches that real-world bar rather
 * than inventing a WordPress-side encryption scheme with no precedent in
 * this ecosystem. The key itself is never displayed once saved -- only a
 * masked "configured" state -- so it is not re-exposed in the admin HTML on
 * every page load.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Settings {

	const OPTION_GROUP = 'aopy_settings';
	const PAGE_SLUG    = 'aopy-for-woocommerce';

	/** admin-post action name for the connection test. */
	const TEST_ACTION = 'aopy_send_test_event';

	/** Nonce action for the same. */
	const TEST_NONCE = 'aopy_send_test_event_nonce';

	/** admin-post action + nonce for "Resend rejected orders" (1.3.1, audit F23). */
	const RESEND_ACTION = 'aopy_resend_rejected';
	const RESEND_NONCE  = 'aopy_resend_rejected_nonce';

	const STYLE_HANDLE = 'aopy-admin';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_style' ) );
		// admin-post rather than a settings field: this is an ACTION with a
		// side effect on a remote system, not a stored preference, and it must
		// not run as a side effect of saving the form.
		add_action( 'admin_post_' . self::TEST_ACTION, array( __CLASS__, 'handle_test_event' ) );
		add_action( 'admin_post_' . self::RESEND_ACTION, array( __CLASS__, 'handle_resend_rejected' ) );
	}

	/**
	 * "Resend rejected orders": clears every permanent rejection and re-queues
	 * the order (and its rejected refunds) through the normal retry chain.
	 * Same CSRF shape as the test event: an authenticated outbound request on
	 * the merchant's account, so nonce + capability, never a GET.
	 */
	public static function handle_resend_rejected() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'aopy-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::RESEND_NONCE );

		$orders  = Aopy_Order_Tracker::rejected_orders( 200 );
		$refunds = 0;
		foreach ( $orders as $order ) {
			$refunds += Aopy_Refund_Tracker::resend_rejected_for_order( $order );
		}
		$requeued = Aopy_Order_Tracker::resend_rejected( 200 );

		set_transient(
			'aopy_resend_result_' . get_current_user_id(),
			array( 'orders' => $requeued, 'refunds' => $refunds ),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( add_query_arg( 'page', self::PAGE_SLUG, admin_url( 'options-general.php' ) ) );
		exit;
	}

	/**
	 * The settings screen's few layout rules, on our own page only. A src-less
	 * handle is WordPress' way to print inline CSS; a `style=` attribute in the
	 * markup is what the directory rejects.
	 */
	public static function enqueue_admin_style( $hook ) {
		if ( 'settings_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}
		wp_register_style( self::STYLE_HANDLE, false, array(), AOPY_WOOCOMMERCE_VERSION );
		wp_enqueue_style( self::STYLE_HANDLE );
		wp_add_inline_style(
			self::STYLE_HANDLE,
			'.aopy-table{max-width:900px}' .
			'.aopy-form{margin:1em 0 2em}' .
			'.aopy-form-tight{margin:0 0 2em}' .
			'.aopy-row-label{width:30%}' .
			'.aopy-manual-key{margin:1.5em 0}' .
			'.aopy-manual-key summary{cursor:pointer}'
		);
	}

	public static function add_menu() {
		add_options_page(
			__( 'Aopy', 'aopy-for-woocommerce' ),
			__( 'Aopy', 'aopy-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function register_settings() {
		register_setting(
			self::OPTION_GROUP,
			'aopy_rest_key',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_rest_key' ),
				'default'           => '',
			)
		);
		register_setting(
			self::OPTION_GROUP,
			'aopy_api_base_url',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_api_base_url' ),
				'default'           => Aopy_Api_Client::DEFAULT_BASE_URL,
			)
		);
		register_setting(
			self::OPTION_GROUP,
			'aopy_tracking_enabled',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => true,
			)
		);
		register_setting(
			self::OPTION_GROUP,
			Aopy_Optin::OPTION_ENABLED,
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => true,
			)
		);
		register_setting(
			self::OPTION_GROUP,
			Aopy_Optin::OPTION_LABEL,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_optin_label' ),
				'default'           => '',
			)
		);
	}

	/**
	 * The opt-in label is shown to every shopper at checkout AND is the
	 * sentence the consent record refers to, so it is plain text: no markup, no
	 * links, nothing that could turn a consent prompt into something else.
	 *
	 * @param mixed $value
	 * @return string
	 */
	public static function sanitize_optin_label( $value ) {
		$value = is_string( $value ) ? trim( wp_strip_all_tags( $value ) ) : '';
		return substr( $value, 0, 200 );
	}

	/**
	 * HTTPS ONLY (I5, 2026-09-07). This option is the base URL for EVERY call
	 * this plugin makes -- orders, refunds, carts and the checkout opt-in, all
	 * of which carry shopper email addresses, names and phone numbers, plus the
	 * store's own REST key in the Authorization header. esc_url_raw() alone
	 * accepts a plain http:// value, and a plaintext hop would expose all of
	 * that to anyone on the network path. Rejecting here, at the one place
	 * this option is written, means every reader can trust the scheme without
	 * re-checking.
	 *
	 * (It also once guarded a self-updater's download origin. That updater was
	 * removed in 1.4.0 -- WordPress.org guideline 8 forbids plugins updating
	 * from their own servers -- and the rule above stands on its own.)
	 *
	 * @param mixed $value
	 * @return string
	 */
	public static function sanitize_api_base_url( $value ) {
		$value = is_string( $value ) ? trim( $value ) : '';

		if ( '' === $value ) {
			return Aopy_Api_Client::DEFAULT_BASE_URL;
		}

		$sanitized = esc_url_raw( $value );

		if ( 0 !== strpos( $sanitized, 'https://' ) ) {
			add_settings_error(
				'aopy_api_base_url',
				'aopy_api_base_url_invalid',
				__( 'The Aopy API URL must start with https://. Keeping the previous value.', 'aopy-for-woocommerce' )
			);
			return get_option( 'aopy_api_base_url', Aopy_Api_Client::DEFAULT_BASE_URL );
		}

		return $sanitized;
	}

	/**
	 * Runs the connection test and hands the outcome back to the settings page.
	 *
	 * Nonce + capability, in that order, before anything leaves the server: this
	 * endpoint makes an authenticated outbound request on the merchant's
	 * account, so it is exactly the shape a CSRF would want.
	 */
	public static function handle_test_event() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'aopy-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::TEST_NONCE );

		$result = Aopy_Api_Client::test_ping();

		// Per-user and short-lived: the outcome belongs to the person who
		// pressed the button, and a stale result read by someone else an hour
		// later would be reporting a connection state that no longer holds.
		set_transient( 'aopy_test_result_' . get_current_user_id(), $result, MINUTE_IN_SECONDS );

		wp_safe_redirect( add_query_arg( 'page', self::PAGE_SLUG, admin_url( 'options-general.php' ) ) );
		exit;
	}

	/**
	 * A pasted key is trimmed and rejected outright if it does not carry the
	 * rk_ prefix Aopy's REST keys always use -- catching a merchant who
	 * pasted the WRONG credential (e.g. a tk_ browser key, or a stray
	 * WooCommerce API key from a different field) at save time, with a clear
	 * admin notice, rather than a silent 401 on the first real order.
	 */
	public static function sanitize_rest_key( $value ) {
		$value = is_string( $value ) ? trim( $value ) : '';

		/*
		 * EMPTY MEANS "KEEP", NOT "CLEAR". The field is deliberately rendered
		 * blank (the stored secret is never echoed into the HTML -- see
		 * render_page()), so an untouched form submits an empty string. Treating
		 * that as a clear would silently disconnect tracking every time a
		 * merchant saved any OTHER setting on this page. Clearing the key is
		 * done by deactivating the plugin or from the Aopy dashboard, not by
		 * blanking a field whose real value was never shown.
		 */
		if ( '' === $value ) {
			return get_option( 'aopy_rest_key', '' );
		}

		if ( ! self::is_valid_rest_key_format( $value ) ) {
			add_settings_error(
				'aopy_rest_key',
				'aopy_rest_key_invalid',
				__( 'That does not look like an Aopy REST key -- it should start with "rk_". Copy it again from your Aopy dashboard, under Integrations > WooCommerce.', 'aopy-for-woocommerce' )
			);
			return get_option( 'aopy_rest_key', '' );
		}
		return $value;
	}

	/**
	 * THE ONE RULE a pasted-or-delivered REST key must satisfy, shared between
	 * this form's own sanitize_rest_key() and Aopy_Connect's REST handler
	 * (class-cdm-connect.php) -- a key that arrives over the one-click connect
	 * callback is held to exactly the same bar as one a merchant types in by
	 * hand, never a looser one.
	 *
	 * @param mixed $value
	 * @return bool
	 */
	public static function is_valid_rest_key_format( $value ) {
		return is_string( $value ) && strlen( $value ) > 3 && 0 === strpos( $value, 'rk_' );
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$configured = Aopy_Api_Client::is_configured();

		// A save just happened: re-report this installation, so the merchant's
		// Aopy dashboard reflects the change they just made rather than
		// whatever was true up to a day ago.
		//
		// ONE-SHOT, NOT PER PAGE VIEW (I11, 2026-09-07). WordPress keeps
		// `settings-updated=true` in the URL until the merchant navigates away
		// or reloads without it, and render_page() runs on every GET to this
		// screen -- so refreshing that URL a few times fired one heartbeat per
		// load, capability-gated but otherwise indistinguishable from a real
		// save. Aopy_Heartbeat::send() is rate-limited server-side at one per
		// minute; repeated firing just burns that budget and paints the status
		// panel with a 429 instead of the fresh state the save was meant to
		// show. A short transient makes this run once per actual save.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['settings-updated'] ) && $configured ) {
			$reported_key = 'aopy_settings_updated_reported';
			if ( ! get_transient( $reported_key ) ) {
				set_transient( $reported_key, 1, MINUTE_IN_SECONDS );
				Aopy_Heartbeat::send();
			}
		}

		$test_key    = 'aopy_test_result_' . get_current_user_id();
		$test_result = get_transient( $test_key );
		if ( $test_result ) {
			delete_transient( $test_key );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Aopy for WooCommerce', 'aopy-for-woocommerce' ); ?></h1>
			<p>
				<?php esc_html_e( 'Sends order, cart and refund events to your Aopy account directly from your server -- no browser JavaScript required, and nothing an ad blocker can stop.', 'aopy-for-woocommerce' ); ?>
			</p>

			<p>
				<a href="<?php echo esc_url( Aopy_Connect::connect_url() ); ?>" class="button button-primary">
					<?php echo esc_html( $configured ? __( 'Reconnect to Aopy', 'aopy-for-woocommerce' ) : __( 'Connect to Aopy', 'aopy-for-woocommerce' ) ); ?>
				</a>
			</p>
			<p class="description">
				<?php esc_html_e( 'We open Aopy, you approve this store, and the key is delivered automatically. Nothing to copy.', 'aopy-for-woocommerce' ); ?>
			</p>

			<?php Aopy_Settings_Status::render_notices( $configured, $test_result ); ?>

			<?php Aopy_Settings_Status::render_panel( $configured ); ?>

			<form method="post" action="options.php">
				<?php settings_fields( self::OPTION_GROUP ); ?>

				<details class="aopy-manual-key">
					<summary><?php esc_html_e( 'Advanced: connect manually with a REST key (for developers)', 'aopy-for-woocommerce' ); ?></summary>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="aopy_rest_key"><?php esc_html_e( 'Aopy REST Key', 'aopy-for-woocommerce' ); ?></label></th>
							<td>
								<?php
								/*
								 * The stored key is NEVER echoed back into the page.
								 * type="password" only masks it VISUALLY -- the value
								 * still sits in the rendered HTML, readable from
								 * view-source or any browser extension with page
								 * access. Proven on a real WordPress 2026-08-12: the
								 * previous markup put the live rk_ secret in the DOM.
								 * Instead we render an empty field plus a masked hint,
								 * and sanitize_rest_key() treats an empty submit as
								 * "keep the existing key" so saving other settings
								 * cannot wipe it.
								 */
								$cdm_stored_key = (string) get_option( 'aopy_rest_key', '' );
								$cdm_key_hint   = '' === $cdm_stored_key
									? __( 'rk_...', 'aopy-for-woocommerce' )
									/* translators: %s: last 4 characters of the saved key. */
									: sprintf( __( 'Saved key ending %s -- leave blank to keep it', 'aopy-for-woocommerce' ), substr( $cdm_stored_key, -4 ) );
								?>
								<input type="password" id="aopy_rest_key" name="aopy_rest_key" class="regular-text" value="" autocomplete="off" placeholder="<?php echo esc_attr( $cdm_key_hint ); ?>" />
								<p class="description"><?php esc_html_e( 'Only needed when this site cannot reach Aopy over HTTPS, or the plugin was installed with no Aopy session open. Find it in your Aopy dashboard under Integrations > WooCommerce, on the same card you downloaded this plugin from.', 'aopy-for-woocommerce' ); ?></p>
							</td>
						</tr>
					</table>
				</details>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="aopy_api_base_url"><?php esc_html_e( 'Aopy API URL', 'aopy-for-woocommerce' ); ?></label></th>
						<td>
							<input type="url" id="aopy_api_base_url" name="aopy_api_base_url" class="regular-text" value="<?php echo esc_attr( get_option( 'aopy_api_base_url', Aopy_Api_Client::DEFAULT_BASE_URL ) ); ?>" />
							<p class="description"><?php esc_html_e( 'Only change this if Aopy support asks you to (e.g. for staging).', 'aopy-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Tracking', 'aopy-for-woocommerce' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="aopy_tracking_enabled" value="1" <?php checked( get_option( 'aopy_tracking_enabled', true ) ); ?> />
								<?php esc_html_e( 'Enabled', 'aopy-for-woocommerce' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Checkout newsletter opt-in', 'aopy-for-woocommerce' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( Aopy_Optin::OPTION_ENABLED ); ?>" value="1" <?php checked( Aopy_Optin::is_enabled() ); ?> />
								<?php esc_html_e( 'Show a marketing opt-in checkbox at checkout', 'aopy-for-woocommerce' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Appears on both the classic checkout and the Checkout Block, never pre-ticked. Only a shopper who ticks it becomes a mailable contact in Aopy; placing an order alone never does.', 'aopy-for-woocommerce' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( Aopy_Optin::OPTION_LABEL ); ?>"><?php esc_html_e( 'Opt-in wording', 'aopy-for-woocommerce' ); ?></label></th>
						<td>
							<input
								type="text"
								id="<?php echo esc_attr( Aopy_Optin::OPTION_LABEL ); ?>"
								name="<?php echo esc_attr( Aopy_Optin::OPTION_LABEL ); ?>"
								class="regular-text"
								maxlength="200"
								value="<?php echo esc_attr( (string) get_option( Aopy_Optin::OPTION_LABEL, '' ) ); ?>"
								placeholder="<?php echo esc_attr( Aopy_Optin::label() ); ?>"
							/>
							<p class="description">
								<?php esc_html_e( 'Shown next to the checkbox, in your own words and your shoppers\' language. This sentence is what the consent record refers to, so say plainly what they are agreeing to receive.', 'aopy-for-woocommerce' ); ?>
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

}
