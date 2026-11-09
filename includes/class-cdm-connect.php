<?php
/**
 * class-cdm-connect.php
 *
 * One-click "Connect to Aopy" -- kills the credential the merchant used to be
 * asked to carry. Mirror of wc-auth (src/app/api/integrations/woocommerce/
 * authorize/route.ts) pointing the other way: instead of WooCommerce sending
 * the merchant to Aopy and Aopy posting a key back, THIS plugin sends the
 * merchant to Aopy's /connect/plugin page, and THIS plugin -- never Aopy's
 * server -- calls back out to claim the key.
 *
 * Full wire contract: .claude/handoffs/2026-09-19_albert-tracking-events/
 * PLUGIN-CONNECT-CONTRACT.md, section "v2 -- PULL" (supersedes the earlier
 * push design this file used to implement). Read that section before touching
 * this one -- it is authoritative over this comment.
 *
 * WHY PULL, NOT PUSH (two Opus reviewers, 2026-09-23): the v1 design had
 * Aopy's server POST a minted key to a callback URL that arrived in this
 * plugin's own query string -- which made Aopy's server an outbound-request
 * primitive (SSRF: it would fetch wherever a `callback` param pointed), made
 * key delivery depend on a 10s round trip succeeding INTO this site (a
 * timeout meant the key Aopy had already minted was silently revoked, with
 * nothing here to retry it), and let that same inbound request hand this
 * plugin an `app_base_url` to trust with no way to verify who sent it. v2
 * flips the direction: Aopy never calls this site. This site calls Aopy, at
 * the origin this plugin already trusts (Aopy_Api_Client::base_url()), the
 * same way every order and heartbeat call in this plugin already does.
 *
 * THE NONCE IS STILL THE CREDENTIAL, but it now proves something different: a
 * claim `code` that arrives in `$_GET['aopy_code']` is worthless on its own
 * (the app-side claim record is single-use, deleted on first read) -- it must
 * be presented together with the SAME 64-char nonce this exact plugin install
 * minted and handed to the merchant's own browser in connect_url(). That
 * pairing is what stops "login-CSRF": an attacker who lures an admin into
 * opening `?page=...&aopy_code=<a code minted for the attacker's own org>`
 * cannot make this site claim it, because this site's stored nonce will never
 * match the one the attacker's own approval was hashed against.
 *
 * NO UNAUTHENTICATED SURFACE. v1 registered a REST route with
 * `permission_callback => '__return_true'` because Aopy's server, not a
 * logged-in admin, was the caller. v2 has no such caller: the claim only ever
 * runs from inside a `manage_woocommerce` admin's own page load
 * (maybe_claim_code(), hooked to this settings page only), so there is
 * nothing left on this site for an unauthenticated request to reach.
 *
 * ONE STATE OPTION, ONE PENDING REQUEST AT A TIME. A second "Connect" click
 * before the nonce is more than half-expired reuses it rather than minting a
 * fresh one (see current_or_new_nonce()) -- deliberately, so a merchant who
 * opens the settings page on two tabs, or an admin-notice render on every
 * wp-admin page load while unconfigured, does not write wp_options on every
 * single page view.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Connect {

	/** Per-user transient set by the redirect back to the settings screen; the screen shows a result only while it exists. */
	const RESULT_TRANSIENT_PREFIX = 'aopy_connect_result_';

	/** Holds { nonce, created_at } for the one pending connect request. */
	const OPTION_STATE = 'aopy_connect_state';

	/** Contract v2: a nonce older than this can no longer be claimed. */
	const NONCE_TTL_SECONDS = 3600; // 60 minutes.

	/** Contract v2: a pending nonce is reused only while more than this many
	 *  seconds remain before NONCE_TTL_SECONDS -- i.e. only in its first half. */
	const NONCE_REUSE_THRESHOLD_SECONDS = 1800; // 30 minutes.

	/** The claim code's own shape, mirrored from the app's minted-code format. */
	const CODE_PATTERN = '/^[A-Za-z0-9]{32,128}$/';

	/** Dismissible admin-notice state, per user -- see render_admin_notice(). */
	const DISMISS_ACTION   = 'aopy_dismiss_connect_notice';
	const DISMISS_META_KEY = 'aopy_connect_notice_dismissed';

	const STYLE_HANDLE = 'aopy-connect-notice';

	public static function init() {
		// Restricted to this plugin's OWN settings screen, not admin_init --
		// the claim only ever has meaning on the page the merchant lands back
		// on, and `load-{page_hook}` runs before the page renders any output,
		// so the redirect below never has to fight "headers already sent".
		add_action( 'load-settings_page_' . Aopy_Settings::PAGE_SLUG, array( __CLASS__, 'maybe_claim_code' ) );

		add_action( 'admin_notices', array( __CLASS__, 'render_admin_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'maybe_enqueue_notice_style' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( __CLASS__, 'handle_dismiss_notice' ) );
	}

	/**
	 * Mints (or reuses a still-fresh) nonce and returns the full
	 * `{app_base_url}/connect/plugin?...` URL, per contract v2 paragraph 1.
	 *
	 * @return string
	 */
	public static function connect_url() {
		$nonce = self::current_or_new_nonce();

		/*
		 * add_query_arg() does NOT url-encode its values (a well-known WP
		 * quirk) -- so `site` and `return` are rawurlencode()'d by hand
		 * before it sees them. Without this, a `return` URL built under the
		 * "plain" permalink structure, or one carrying more than one of its
		 * own query args, would inject an unescaped `&`/`=` into the outer
		 * query string.
		 */
		$args = array(
			'site'    => rawurlencode( self::site_url() ),
			'return'  => rawurlencode( admin_url( 'options-general.php?page=' . Aopy_Settings::PAGE_SLUG ) ),
			'nonce'   => $nonce,
			'plugin'  => 'woocommerce',
			'version' => AOPY_WOOCOMMERCE_VERSION,
		);

		return add_query_arg( $args, trailingslashit( Aopy_Api_Client::base_url() ) . 'connect/plugin' );
	}

	/**
	 * @return string A fresh 64-char alnum nonce, or the still-fresh one from
	 *                 an in-flight request -- never a wp_options write per
	 *                 page view for a merchant who has not clicked yet.
	 */
	private static function current_or_new_nonce() {
		$state = get_option( self::OPTION_STATE, null );

		if (
			is_array( $state )
			&& ! empty( $state['nonce'] )
			&& ! empty( $state['created_at'] )
			&& ( time() - (int) $state['created_at'] ) < ( self::NONCE_TTL_SECONDS - self::NONCE_REUSE_THRESHOLD_SECONDS )
		) {
			return (string) $state['nonce'];
		}

		$nonce = wp_generate_password( 64, false, false );
		update_option(
			self::OPTION_STATE,
			array(
				'nonce'      => $nonce,
				'created_at' => time(),
			),
			false
		);

		return $nonce;
	}

	/**
	 * @return string home_url() WITH its path -- contract v2 paragraph 1
	 *                 ("site=<home_url(), path kept>"), unlike v1's
	 *                 origin-only value. A site living at a subdirectory
	 *                 (example.com/shop) must identify itself by that whole
	 *                 path, not just the host.
	 */
	private static function site_url() {
		return untrailingslashit( home_url() );
	}

	/**
	 * Runs on every load of this plugin's settings page, BEFORE it renders
	 * anything. If `aopy_code` is present and the current user is allowed to
	 * manage this integration, claims it against Aopy's server -- contract v2
	 * paragraphs 3-4. Does nothing at all otherwise (no code in the URL is the
	 * overwhelmingly common case: every normal page view of Settings > Aopy).
	 */
	public static function maybe_claim_code() {
		if ( ! isset( $_GET['aopy_code'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check; the code is verified below.
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			// No redirect: a user who cannot manage this integration gets the
			// same page render_page() already gives them (nothing), and the
			// code they are not allowed to act on stays inert in the URL.
			return;
		}

		// This IS the credential check: the code is worthless without the nonce
		// this exact install stored, verified server-side below.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$code = sanitize_text_field( wp_unslash( $_GET['aopy_code'] ) );
		if ( ! preg_match( self::CODE_PATTERN, $code ) ) {
			self::redirect_with_result( false, 'claim_failed' );
		}

		$state      = get_option( self::OPTION_STATE, null );
		$nonce      = ( is_array( $state ) && ! empty( $state['nonce'] ) ) ? (string) $state['nonce'] : '';
		$created_at = ( is_array( $state ) && ! empty( $state['created_at'] ) ) ? (int) $state['created_at'] : 0;

		if ( '' === $nonce || $created_at <= 0 || ( time() - $created_at ) > self::NONCE_TTL_SECONDS ) {
			self::redirect_with_result( false, 'expired' );
		}

		// Burned before the call, whatever its outcome: a nonce is the one
		// secret behind the login-CSRF defence, and a failed attempt must not
		// leave it valid for the rest of its hour (security re-review R8, N4).
		// A merchant whose claim fails presses Connect again for a fresh one.
		delete_option( self::OPTION_STATE );

		$response = wp_remote_post(
			trailingslashit( Aopy_Api_Client::base_url() ) . 'api/track/plugin-claim',
			array(
				'timeout' => 10,
				'headers' => array( 'Content-Type' => 'application/json' ),
				// NO Authorization header -- there is no rk_ key yet; the
				// nonce pairing IS the authentication for this one call.
				'body'    => wp_json_encode(
					array(
						'code'           => $code,
						'nonce'          => $nonce,
						'plugin_version' => AOPY_WOOCOMMERCE_VERSION,
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			self::redirect_with_result( false, 'network' );
		}

		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			self::redirect_with_result( false, 'claim_failed' );
		}

		$parsed   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$rest_key = ( is_array( $parsed ) && isset( $parsed['rest_key'] ) ) ? trim( (string) $parsed['rest_key'] ) : '';

		if ( ! Aopy_Settings::is_valid_rest_key_format( $rest_key ) ) {
			self::redirect_with_result( false, 'claim_failed' );
		}

		// Success. Store exactly as the settings form would.
		update_option( 'aopy_rest_key', $rest_key, false );

		// The response's `public_key` is trusted ONLY when it carries the
		// tk_ prefix every Aopy public key uses, and only because this whole
		// response came back from Aopy_Api_Client::base_url() -- never from a
		// value an inbound request supplied (that was v1's mistake).
		$public_key = ( is_array( $parsed ) && isset( $parsed['public_key'] ) ) ? $parsed['public_key'] : null;
		if ( is_string( $public_key ) && 0 === strpos( $public_key, 'tk_' ) ) {
			update_option( Aopy_Heartbeat::OPTION_PUBLIC_KEY, sanitize_text_field( $public_key ), false );
		}

		// Which Aopy workspace this site now reports to, shown on the settings
		// screen: a merchant in several workspaces must be able to see that
		// the site went to the one they meant (security re-review R8, N3).
		$org_name = ( is_array( $parsed ) && isset( $parsed['organization_name'] ) && is_string( $parsed['organization_name'] ) )
			? sanitize_text_field( $parsed['organization_name'] )
			: '';
		update_option( 'aopy_connected_org', $org_name, false );

		self::after_key_claimed();

		self::redirect_with_result( true, '' );
	}

	/**
	 * After a claimed key is stored.
	 *
	 * The heartbeat is marked due rather than sent here: this request already
	 * made one outbound call, and the redirect below lands on this plugin's
	 * settings page, whose admin_init drains the flag at once. That signed
	 * heartbeat (1.9.0, with the `store` block) is the connect event for a shop
	 * Aopy cannot reach; the claim itself carries no signature and never
	 * connects anything.
	 *
	 * What Aopy said about the previous key (a refused connect, the command
	 * poll's backoff) is forgotten: the new key may belong to another workspace.
	 */
	public static function after_key_claimed() {
		Aopy_Heartbeat::reset_connection_state();
		if ( class_exists( 'Aopy_Commands' ) ) {
			Aopy_Commands::reset_state();
		}
		Aopy_Heartbeat::mark_due();
	}

	/**
	 * @param bool   $connected
	 * @param string $reason claim_failed|expired|network, or '' on success.
	 */
	private static function redirect_with_result( $connected, $reason ) {
		// The settings screen shows a connect result only when this is set, so a typed link shows nothing.
		set_transient( self::RESULT_TRANSIENT_PREFIX . get_current_user_id(), array( 'connected' => $connected ), MINUTE_IN_SECONDS );
		$args = array( 'aopy_connected' => $connected ? '1' : '0' );
		if ( '' !== $reason ) {
			$args['aopy_reason'] = $reason;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'options-general.php?page=' . Aopy_Settings::PAGE_SLUG ) ) );
		exit;
	}

	/**
	 * @return bool Whether the "Connect to Aopy" admin notice should render
	 *              for the current user on the current request.
	 */
	private static function should_show_notice() {
		// The settings screen carries its own Connect button; a second one in
		// a notice above it reads as two different steps.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'settings_page_' . Aopy_Settings::PAGE_SLUG === $screen->id ) {
			return false;
		}

		return ! Aopy_Api_Client::is_configured()
			&& current_user_can( 'manage_woocommerce' )
			&& ! get_user_meta( get_current_user_id(), self::DISMISS_META_KEY, true );
	}

	/**
	 * On any admin screen, not only Settings > Aopy -- a merchant who never
	 * opens the settings page must still see a way to connect.
	 */
	public static function render_admin_notice() {
		if ( ! self::should_show_notice() ) {
			return;
		}

		$dismiss_url = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_ACTION ), self::DISMISS_ACTION );
		?>
		<div class="notice notice-info is-dismissible">
			<p><?php esc_html_e( 'Connect this store to Aopy in one click. We open Aopy, you approve this site, and the key is delivered automatically. Nothing to copy.', 'aopy-for-woocommerce' ); ?></p>
			<p class="aopy-connect-notice-actions">
				<a href="<?php echo esc_url( self::connect_url() ); ?>" class="button button-primary"><?php esc_html_e( 'Connect to Aopy', 'aopy-for-woocommerce' ); ?></a>
				<a href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Dismiss', 'aopy-for-woocommerce' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Scoped inline CSS for the notice's action row -- registered only when
	 * the notice will actually render, and via wp_add_inline_style() rather
	 * than a style= attribute (see class-cdm-settings.php's identical
	 * enqueue_admin_style() for why: a bare style attribute is what the
	 * WordPress.org directory's automated check rejects).
	 */
	public static function maybe_enqueue_notice_style() {
		if ( ! self::should_show_notice() ) {
			return;
		}
		wp_register_style( self::STYLE_HANDLE, false, array(), AOPY_WOOCOMMERCE_VERSION );
		wp_enqueue_style( self::STYLE_HANDLE );
		wp_add_inline_style(
			self::STYLE_HANDLE,
			'.aopy-connect-notice-actions{margin-top:8px}' .
			'.aopy-connect-notice-actions .button{margin-right:8px}'
		);
	}

	public static function handle_dismiss_notice() {
		check_admin_referer( self::DISMISS_ACTION );
		update_user_meta( get_current_user_id(), self::DISMISS_META_KEY, '1' );
		$referer = wp_get_referer();
		wp_safe_redirect( $referer ? $referer : admin_url() );
		exit;
	}
}
