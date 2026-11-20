<?php
/**
 * class-cdm-settings-parts.php
 *
 * The small pieces the settings screen is built from: the one notice piece,
 * the (i) hint, and the two admin-post buttons. Every string is escaped here,
 * so a caller passes plain text and never HTML.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Settings_Parts {

	const ICON_INFO  = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg>';
	const ICON_ALERT = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>';
	const ICON_CHEV  = '<svg class="aopy-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m9 18 6-6-6-6"/></svg>';

	/**
	 * Fixed markup, no user data: the only reason the output is not escaped
	 * per call.
	 *
	 * @param string $svg One of the ICON_* constants.
	 */
	public static function icon( $svg ) {
		echo $svg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a constant of this class.
	}

	/**
	 * The one notice piece. Red only when the merchant must act ('error'),
	 * green for a result they asked for ('good'), grey otherwise ('info').
	 *
	 * @param string        $tone    error|good|info
	 * @param string        $title
	 * @param string        $message Optional, plain text.
	 * @param callable|null $action  Prints the button beside the warning.
	 */
	public static function notice( $tone, $title, $message = '', $action = null ) {
		$tone = in_array( $tone, array( 'error', 'good', 'info' ), true ) ? $tone : 'info';
		?>
		<div class="aopy-notice aopy-notice-<?php echo esc_attr( $tone ); ?>" role="<?php echo 'error' === $tone ? 'alert' : 'status'; ?>">
			<?php self::icon( 'good' === $tone ? self::ICON_INFO : self::ICON_ALERT ); ?>
			<b><?php echo esc_html( $title ); ?></b>
			<span><?php echo esc_html( $message ); ?></span>
			<?php if ( is_callable( $action ) ) : ?>
				<div class="aopy-notice-action"><?php call_user_func( $action ); ?></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The (i): a short explanation, or a raw technical text, behind a hint. Not a
	 * `title`: a browser shows that only to a mouse held still, so on a phone or
	 * from the keyboard the (i) did nothing. The text opens on hover, tap and
	 * focus, in CSS.
	 *
	 * @param string $label Accessible name.
	 * @param string $text  Shown on hover, tap and focus.
	 */
	public static function info( $label, $text ) {
		static $n = 0;
		$n++;
		$id = 'aopy-tip-' . $n;
		?>
		<button type="button" class="aopy-i" aria-label="<?php echo esc_attr( $label ); ?>" aria-describedby="<?php echo esc_attr( $id ); ?>"><?php self::icon( self::ICON_INFO ); ?></button>
		<span class="aopy-tip" role="tooltip" id="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $text ); ?></span>
		<?php
	}

	/**
	 * @param string $url
	 * @param string $label
	 * @param bool   $primary
	 * @param bool   $small   The compact button used inside a notice.
	 */
	public static function connect_button( $url, $label, $primary = false, $small = false ) {
		?>
		<a href="<?php echo esc_url( $url ); ?>" class="aopy-btn<?php echo $primary ? ' aopy-btn-primary' : ''; ?><?php echo $small ? ' aopy-btn-small' : ''; ?>"><?php echo esc_html( $label ); ?></a>
		<?php
	}

	/**
	 * The "Send test event" admin-post form, same action and nonce as before.
	 */
	public static function test_form() {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="aopy-inline-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( Aopy_Settings::TEST_ACTION ); ?>" />
			<?php wp_nonce_field( Aopy_Settings::TEST_NONCE ); ?>
			<button type="submit" class="aopy-btn"><?php esc_html_e( 'Send test event', 'aopy-for-woocommerce' ); ?></button>
		</form>
		<?php
	}

	/**
	 * The "Resend rejected orders" admin-post form, same action and nonce as
	 * before.
	 *
	 * @param bool $enabled False draws it disabled (nothing is waiting).
	 * @param bool $small   The compact button used inside the notice.
	 */
	public static function resend_form( $enabled, $small = false ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="aopy-inline-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( Aopy_Settings::RESEND_ACTION ); ?>" />
			<?php wp_nonce_field( Aopy_Settings::RESEND_NONCE ); ?>
			<button type="submit" class="aopy-btn<?php echo $small ? ' aopy-btn-small' : ''; ?>" title="<?php echo esc_attr( self::resend_hint() ); ?>"<?php disabled( ! $enabled ); ?>><?php esc_html_e( 'Resend rejected orders', 'aopy-for-woocommerce' ); ?></button>
		</form>
		<?php
	}

	/** The sentence the (i) beside "Resend rejected orders" carries. */
	public static function resend_hint() {
		return __( 'Clears the rejections and sends them again in the background, within a few minutes.', 'aopy-for-woocommerce' );
	}

	/**
	 * R1-884: the ad-sharing checkout box, a card after the settings form. Read-only here: the merchant
	 * switches it on in Aopy, where the shop name and privacy page are set; this row can only switch it off.
	 */
	public static function ad_share_row() {
		if ( ! class_exists( 'Aopy_Ad_Share' ) ) {
			return;
		}
		$on = Aopy_Ad_Share::is_enabled();
		?>
		<div class="aopy-card aopy-rows"><div class="aopy-row">
			<div class="aopy-grow">
				<div class="aopy-row-t aopy-with-i"><?php esc_html_e( 'Order sharing box', 'aopy-for-woocommerce' ); ?><?php self::info( __( 'About the order sharing box', 'aopy-for-woocommerce' ), __( 'An unticked box at checkout. A shopper who ticks it agrees that this shop shares their orders with Meta, Google and TikTok.', 'aopy-for-woocommerce' ) ); ?></div>
				<?php if ( ! $on ) : ?>
					<p class="aopy-detail"><?php esc_html_e( 'Switch it on in Aopy.', 'aopy-for-woocommerce' ); ?></p>
				<?php endif; ?>
			</div>
			<div class="aopy-row-v<?php echo $on ? '' : ' aopy-grey'; ?>"><?php echo esc_html( $on ? __( 'On', 'aopy-for-woocommerce' ) : __( 'Off', 'aopy-for-woocommerce' ) ); ?></div>
			<?php if ( $on ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="aopy-inline-form">
					<input type="hidden" name="action" value="<?php echo esc_attr( Aopy_Ad_Share_Remote::OFF_ACTION ); ?>" />
					<?php wp_nonce_field( Aopy_Ad_Share_Remote::OFF_NONCE ); ?>
					<button type="submit" class="aopy-btn aopy-btn-small"><?php esc_html_e( 'Switch off', 'aopy-for-woocommerce' ); ?></button>
				</form>
			<?php endif; ?>
		</div></div>
		<?php
	}
}
