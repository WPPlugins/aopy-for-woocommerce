<?php
/**
 * class-cdm-settings-form.php
 *
 * The settings form of Settings > Aopy: the Tracking card, the Checkout opt-in
 * card, the collapsed Advanced block and the Save row. The option names, the
 * option group and every sanitizer are unchanged (class-cdm-settings.php); this
 * file only draws them.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Settings_Form {

	public static function render() {
		?>
		<form method="post" action="options.php" class="aopy-settings-form" aria-label="<?php esc_attr_e( 'Settings', 'aopy-for-woocommerce' ); ?>">
			<?php settings_fields( Aopy_Settings::OPTION_GROUP ); ?>
			<div class="aopy-two">
				<?php self::render_tracking(); ?>
				<?php self::render_optin(); ?>
			</div>
			<?php self::render_advanced(); ?>
			<div class="aopy-foot">
				<p class="aopy-detail"><?php echo esc_html( self::about_line() ); ?></p>
				<button type="submit" class="aopy-btn aopy-btn-primary"><?php esc_html_e( 'Save changes', 'aopy-for-woocommerce' ); ?></button>
			</div>
		</form>
		<?php Aopy_Settings_Parts::ad_share_row(); // R1-884: after the options form, so its off button is a form of its own. ?>
		<?php
		if ( class_exists( 'Aopy_Auto_Update' ) ) {
			Aopy_Auto_Update::render_row(); // R3-2: the merchant's own switch; rendering writes nothing.
		}
		?>
		<?php
	}

	private static function render_tracking() {
		$source  = Aopy_Consent::consent_source();
		$consent = 'none' !== $source;
		$direct  = array(
			'complianz' => 'Complianz',
			'cookieyes' => 'CookieYes',
			'cookiebot' => 'Cookiebot',
		);
		$mode    = Aopy_Heartbeat::consent_mode();
		?>
		<section class="aopy-sec" aria-labelledby="aopy-tracking-title">
			<div class="aopy-sec-head"><div>
				<h2 class="aopy-h2" id="aopy-tracking-title"><?php esc_html_e( 'Tracking', 'aopy-for-woocommerce' ); ?></h2>
				<p class="aopy-detail"><?php esc_html_e( 'What this store sends to Aopy, and under which consent.', 'aopy-for-woocommerce' ); ?></p>
			</div></div>
			<div class="aopy-card aopy-rows">
				<div class="aopy-row">
					<div class="aopy-grow"><div class="aopy-row-t"><label for="aopy_tracking_enabled"><?php esc_html_e( 'Track orders, carts and refunds', 'aopy-for-woocommerce' ); ?></label></div></div>
					<input type="checkbox" role="switch" class="aopy-switch" id="aopy_tracking_enabled" name="aopy_tracking_enabled" value="1" <?php checked( get_option( 'aopy_tracking_enabled', true ) ); ?> />
				</div>
				<div class="aopy-row">
					<div class="aopy-grow">
						<div class="aopy-row-t"><?php esc_html_e( 'Consent plugin', 'aopy-for-woocommerce' ); ?></div>
						<?php if ( ! $consent ) : ?>
							<p class="aopy-detail aopy-measure"><?php esc_html_e( 'Orders, refunds and carts are still tracked: an order is a contract, not a cookie. Ad click identifiers and on-site behaviour wait until you install a consent plugin. Complianz, CookieYes and Cookiebot are read directly; any other needs the WP Consent API.', 'aopy-for-woocommerce' ); ?></p>
						<?php elseif ( isset( $direct[ $source ] ) ) : ?>
							<?php /* translators: %s: the consent plugin's name, e.g. Complianz. */ ?>
							<p class="aopy-detail"><?php echo esc_html( sprintf( __( 'Read directly from %s.', 'aopy-for-woocommerce' ), $direct[ $source ] ) ); ?></p>
						<?php endif; ?>
					</div>
					<div class="aopy-row-v<?php echo $consent ? '' : ' aopy-grey'; ?>"><?php echo esc_html( $consent ? __( 'Detected', 'aopy-for-woocommerce' ) : __( 'Not detected', 'aopy-for-woocommerce' ) ); ?></div>
				</div>
				<div class="aopy-row">
					<div class="aopy-grow"><div class="aopy-row-t"><?php esc_html_e( 'Aopy consent mode', 'aopy-for-woocommerce' ); ?></div></div>
					<div class="aopy-row-v<?php echo $mode ? '' : ' aopy-grey'; ?>"><?php echo esc_html( $mode ? ucfirst( str_replace( '_', ' ', $mode ) ) : __( 'Unknown', 'aopy-for-woocommerce' ) ); ?></div>
				</div>
			</div>
		</section>
		<?php
	}

	/** Both consent sentences stay visible in full: the merchant reads them before agreeing. */
	private static function render_optin() {
		$label_option = Aopy_Optin::OPTION_LABEL;
		$label_value  = (string) get_option( $label_option, '' );
		if ( Aopy_Optin::looks_like_email( $label_value ) ) {
			// Never shown, so a save of another setting cannot post it back.
			$label_value = '';
		}
		?>
		<section class="aopy-sec" aria-labelledby="aopy-optin-title">
			<div class="aopy-sec-head"><div>
				<h2 class="aopy-h2" id="aopy-optin-title"><?php esc_html_e( 'Checkout opt-in', 'aopy-for-woocommerce' ); ?></h2>
				<p class="aopy-detail"><?php esc_html_e( 'A marketing checkbox at checkout, never pre-ticked.', 'aopy-for-woocommerce' ); ?></p>
			</div></div>
			<div class="aopy-card">
				<div class="aopy-cols">
					<div class="aopy-optin-switch">
						<div class="aopy-row-t aopy-spread">
							<label for="<?php echo esc_attr( Aopy_Optin::OPTION_ENABLED ); ?>"><?php esc_html_e( 'Show a marketing opt-in at checkout', 'aopy-for-woocommerce' ); ?></label>
							<input type="checkbox" role="switch" class="aopy-switch" id="<?php echo esc_attr( Aopy_Optin::OPTION_ENABLED ); ?>" name="<?php echo esc_attr( Aopy_Optin::OPTION_ENABLED ); ?>" value="1" <?php checked( Aopy_Optin::is_enabled() ); ?> />
						</div>
						<p class="aopy-detail aopy-measure"><?php esc_html_e( 'Appears on both the classic checkout and the Checkout Block, never pre-ticked. Only a shopper who ticks it becomes a mailable contact in Aopy; placing an order alone never does.', 'aopy-for-woocommerce' ); ?></p>
					</div>
					<div class="aopy-field">
						<label for="<?php echo esc_attr( $label_option ); ?>"><?php esc_html_e( 'Opt-in wording', 'aopy-for-woocommerce' ); ?></label>
						<input type="text" class="aopy-input" id="<?php echo esc_attr( $label_option ); ?>" name="<?php echo esc_attr( $label_option ); ?>" maxlength="200" value="<?php echo esc_attr( $label_value ); ?>" placeholder="<?php echo esc_attr( Aopy_Optin::label() ); ?>" autocomplete="off" data-lpignore="true" data-1p-ignore data-form-type="other" />
						<p class="aopy-detail aopy-measure"><?php esc_html_e( 'Shown next to the checkbox, in your own words and your shoppers\' language. This sentence is what the consent record refers to, so say plainly what they are agreeing to receive.', 'aopy-for-woocommerce' ); ?></p>
					</div>
				</div>
			</div>
		</section>
		<?php
	}

	private static function render_advanced() {
		/*
		 * The stored key is NEVER echoed back into the page. type="password"
		 * only masks it visually; the value would still sit in the HTML, readable
		 * from view-source (proven on a real WordPress 2026-08-12). The field is
		 * rendered empty with a masked hint, and Aopy_Settings::sanitize_rest_key()
		 * treats an empty submit as "keep the saved key", so saving another
		 * setting cannot wipe it.
		 */
		$stored = (string) get_option( 'aopy_rest_key', '' );
		$hint   = '' === $stored
			? __( 'rk_...', 'aopy-for-woocommerce' )
			/* translators: %s: last 4 characters of the saved key. */
			: sprintf( __( 'Saved key ending %s -- leave blank to keep it', 'aopy-for-woocommerce' ), substr( $stored, -4 ) );
		?>
		<details class="aopy-card">
			<summary>
				<?php Aopy_Settings_Parts::icon( Aopy_Settings_Parts::ICON_CHEV ); ?>
				<span class="aopy-row-t"><?php esc_html_e( 'Advanced', 'aopy-for-woocommerce' ); ?></span>
				<span class="aopy-detail"><?php esc_html_e( 'Connect manually with a REST key, or change the API URL.', 'aopy-for-woocommerce' ); ?></span>
			</summary>
			<div class="aopy-adv-body">
				<div class="aopy-cols">
					<div class="aopy-field">
						<label for="aopy_rest_key"><?php esc_html_e( 'Aopy REST Key', 'aopy-for-woocommerce' ); ?></label>
						<input type="password" class="aopy-input" id="aopy_rest_key" name="aopy_rest_key" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( $hint ); ?>" />
						<p class="aopy-detail aopy-measure"><?php esc_html_e( 'Only needed when this site cannot reach Aopy over HTTPS, or the plugin was installed with no Aopy session open. Find it in your Aopy dashboard under Integrations > WooCommerce, on the same card you downloaded this plugin from.', 'aopy-for-woocommerce' ); ?></p>
					</div>
					<div class="aopy-field">
						<label for="aopy_api_base_url"><?php esc_html_e( 'Aopy API URL', 'aopy-for-woocommerce' ); ?></label>
						<input type="url" class="aopy-input" id="aopy_api_base_url" name="aopy_api_base_url" value="<?php echo esc_attr( get_option( 'aopy_api_base_url', Aopy_Api_Client::DEFAULT_BASE_URL ) ); ?>" />
						<p class="aopy-detail aopy-measure"><?php esc_html_e( 'Only change this if Aopy support asks you to (e.g. for staging).', 'aopy-for-woocommerce' ); ?></p>
					</div>
				</div>
			</div>
		</details>
		<?php
	}

	/** @return string Versions and storage mode, one grey line. */
	private static function about_line() {
		return implode(
			' · ',
			array(
				/* translators: %s: plugin version. */
				sprintf( __( 'Plugin %s', 'aopy-for-woocommerce' ), AOPY_WOOCOMMERCE_VERSION ),
				/* translators: %s: WooCommerce version. */
				sprintf( __( 'WooCommerce %s', 'aopy-for-woocommerce' ), defined( 'WC_VERSION' ) ? WC_VERSION : __( 'unknown', 'aopy-for-woocommerce' ) ),
				/* translators: %s: WordPress version. */
				sprintf( __( 'WordPress %s', 'aopy-for-woocommerce' ), (string) get_bloginfo( 'version' ) ),
				/* translators: %s: PHP version. */
				sprintf( __( 'PHP %s', 'aopy-for-woocommerce' ), PHP_VERSION ),
				Aopy_Heartbeat::hpos_enabled()
					? __( 'High-Performance Order Storage enabled', 'aopy-for-woocommerce' )
					: __( 'High-Performance Order Storage disabled (legacy post storage)', 'aopy-for-woocommerce' ),
			)
		);
	}
}
