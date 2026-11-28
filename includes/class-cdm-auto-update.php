<?php
/**
 * class-cdm-auto-update.php
 *
 * R3-2: the "Automatic updates" row of Settings > Aopy. WordPress 5.5+ keeps plugin
 * auto-updates off and lets the site owner turn them on per plugin; this row is the
 * same choice WordPress's own Plugins screen offers (the site option
 * `auto_update_plugins`, a list of plugin basenames), put where the merchant is
 * already looking. WordPress.org guideline 8: nothing here ever turns it on by
 * itself. The only writer is the merchant's own click (admin-post, POST), checked
 * for the `update_plugins` capability and a nonce; rendering the page never writes.
 *
 * Left out (row hidden): multisite, where the list is a network option only a super
 * admin owns, and WordPress older than 5.5, which has no such list.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Auto_Update {

	const ACTION = 'aopy_auto_update';
	const NONCE  = 'aopy_auto_update_nonce';

	/** The submitted button's name; its value is "on" or "off", never a flip. */
	const FIELD = 'aopy_auto_update';

	/** The WordPress site option: a list of plugin basenames. */
	const OPTION = 'auto_update_plugins';

	/** The query argument that carries the result back to the page. */
	const NOTICE_PARAM = 'aopy_au';

	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	/** @return string This plugin's basename, e.g. aopy-for-woocommerce/cdm-woocommerce.php. */
	public static function basename() {
		return plugin_basename( AOPY_WOOCOMMERCE_PLUGIN_FILE );
	}

	/** @return bool Whether this site has a per-plugin auto-update list this row can edit. */
	public static function supported() {
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			return false;
		}
		return function_exists( 'wp_is_auto_update_enabled_for_type' );
	}

	/**
	 * The item WordPress's own `auto_update_plugin` filter is called with.
	 *
	 * @return object
	 */
	private static function item() {
		$basename = self::basename();
		return (object) array(
			'plugin' => $basename,
			'slug'   => dirname( $basename ),
		);
	}

	/**
	 * Why the merchant cannot change it here, or '' when they can.
	 *
	 * @return string permission|site_off|forced|''
	 */
	public static function lock_reason() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return 'permission';
		}
		if ( ! wp_is_auto_update_enabled_for_type( 'plugin' ) || ( defined( 'AUTOMATIC_UPDATER_DISABLED' ) && AUTOMATIC_UPDATER_DISABLED ) ) {
			return 'site_off';
		}
		if ( null !== apply_filters( 'auto_update_plugin', null, self::item() ) ) {
			return 'forced';
		}
		return '';
	}

	/** @return bool Whether this plugin is in the site's auto-update list. */
	public static function is_listed() {
		$list = get_option( self::OPTION, array() );
		return is_array( $list ) && in_array( self::basename(), $list, true );
	}

	/** @return bool The state as WordPress will act on it: a site-wide off beats everything, then a forcing filter, then the list. */
	public static function is_on() {
		if ( ! wp_is_auto_update_enabled_for_type( 'plugin' ) || ( defined( 'AUTOMATIC_UPDATER_DISABLED' ) && AUTOMATIC_UPDATER_DISABLED ) ) {
			return false;
		}
		$forced = apply_filters( 'auto_update_plugin', null, self::item() );
		return null !== $forced ? (bool) $forced : self::is_listed();
	}

	/**
	 * What the heartbeat reports (1.15.6, R1-1044): is_on() as a bool, or null when this site has no
	 * switch to read. Core defines wp_is_auto_update_enabled_for_type only in wp-admin/includes/update.php,
	 * which the storefront's wp-cron and after-order sends never load, so it is loaded here the way core's
	 * own wp_maybe_auto_update does (that file holds function definitions only). A third-party
	 * `auto_update_plugin` filter that throws leaves the key out; it never breaks the heartbeat. A read only.
	 *
	 * @return bool|null
	 */
	public static function reported_state() {
		try {
			if ( ! function_exists( 'wp_is_auto_update_enabled_for_type' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/update.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/update.php';
			}
			return self::supported() ? (bool) self::is_on() : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/** Adds or removes this plugin's basename; every other entry is kept as it was. */
	public static function write( $on ) {
		$list = get_option( self::OPTION, array() );
		$list = is_array( $list ) ? array_values( array_filter( $list, 'is_string' ) ) : array();
		$list = array_values( array_diff( $list, array( self::basename() ) ) );
		if ( $on ) {
			$list[] = self::basename();
		}
		update_option( self::OPTION, $list );
	}

	/**
	 * The whole click, without the redirect: capability, then nonce, then the lock,
	 * then the one word asked for.
	 *
	 * @param array $post Unslashed $_POST.
	 * @return string forbidden|bad_nonce|locked|invalid|on|off
	 */
	public static function run( $post ) {
		if ( ! self::supported() || ! current_user_can( 'update_plugins' ) ) {
			return 'forbidden';
		}
		$nonce = isset( $post['_wpnonce'] ) && is_string( $post['_wpnonce'] ) ? $post['_wpnonce'] : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			return 'bad_nonce';
		}
		if ( '' !== self::lock_reason() ) {
			return 'locked';
		}
		$want = isset( $post[ self::FIELD ] ) && is_string( $post[ self::FIELD ] ) ? sanitize_key( $post[ self::FIELD ] ) : '';
		if ( 'on' !== $want && 'off' !== $want ) {
			return 'invalid';
		}
		self::write( 'on' === $want );
		return $want;
	}

	/** The admin-post handler: POST only in effect, because a GET carries no nonce. */
	public static function handle() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- run() verifies the nonce.
		$code = self::run( wp_unslash( $_POST ) );
		if ( 'forbidden' === $code || 'bad_nonce' === $code ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'aopy-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		$page = add_query_arg( 'page', Aopy_Settings::PAGE_SLUG, admin_url( 'options-general.php' ) );
		wp_safe_redirect( add_query_arg( self::NOTICE_PARAM, $code, $page ) );
		exit;
	}

	/** @return string on|off|locked|invalid|'' The result the redirect carries, from a fixed list. */
	private static function notice_code() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a fixed message.
		$code = isset( $_GET[ self::NOTICE_PARAM ] ) && is_string( $_GET[ self::NOTICE_PARAM ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE_PARAM ] ) ) : '';
		return in_array( $code, array( 'on', 'off', 'locked', 'invalid' ), true ) ? $code : '';
	}

	/** @return string The sentence under the title: the help, or why it is read-only. */
	private static function detail( $reason ) {
		switch ( $reason ) {
			case 'permission':
				return __( 'Only users who can update plugins can change this.', 'aopy-for-woocommerce' );
			case 'site_off':
				return __( 'Automatic plugin updates are turned off for this whole site.', 'aopy-for-woocommerce' );
			case 'forced':
				return __( 'Your site or host sets this, so it cannot be changed here.', 'aopy-for-woocommerce' );
			default:
				return __( 'WordPress installs new Aopy versions for you when they come out.', 'aopy-for-woocommerce' );
		}
	}

	/** The row, drawn after the settings form so its button is a form of its own. Writes nothing. */
	public static function render_row() {
		if ( ! self::supported() ) {
			return;
		}
		$reason = self::lock_reason();
		$on     = self::is_on();
		$result = self::notice_code();
		$titles = array(
			'on'      => __( 'Automatic updates are on.', 'aopy-for-woocommerce' ),
			'off'     => __( 'Automatic updates are off.', 'aopy-for-woocommerce' ),
			'locked'  => __( 'Automatic updates cannot be changed here.', 'aopy-for-woocommerce' ),
			'invalid' => __( 'Nothing was changed.', 'aopy-for-woocommerce' ),
		);
		if ( '' !== $result ) {
			Aopy_Settings_Parts::notice( in_array( $result, array( 'on', 'off' ), true ) ? 'good' : 'info', $titles[ $result ] );
		}
		?>
		<div class="aopy-card aopy-rows"><div class="aopy-row">
			<div class="aopy-grow">
				<div class="aopy-row-t"><?php esc_html_e( 'Automatic updates', 'aopy-for-woocommerce' ); ?></div>
				<p class="aopy-detail"><?php echo esc_html( self::detail( $reason ) ); ?></p>
			</div>
			<div class="aopy-row-v<?php echo $on ? '' : ' aopy-grey'; ?>"><?php echo esc_html( $on ? __( 'On', 'aopy-for-woocommerce' ) : __( 'Off', 'aopy-for-woocommerce' ) ); ?></div>
			<?php if ( '' === $reason ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="aopy-inline-form">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
					<?php wp_nonce_field( self::NONCE ); ?>
					<button type="submit" name="<?php echo esc_attr( self::FIELD ); ?>" value="<?php echo $on ? 'off' : 'on'; ?>" class="aopy-btn aopy-btn-small"><?php echo esc_html( $on ? __( 'Turn off', 'aopy-for-woocommerce' ) : __( 'Turn on', 'aopy-for-woocommerce' ) ); ?></button>
				</form>
			<?php endif; ?>
		</div></div>
		<?php
	}
}
