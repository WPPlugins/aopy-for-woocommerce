<?php
/**
 * class-cdm-ad-share-remote.php
 *
 * The ad-sharing box's switch (R1-884): the ask Aopy puts in the heartbeat answer
 * ({enabled, shop_name, privacy_url, rev, age_s}), the fields the heartbeat reports back, and the
 * merchant's "off" on the WordPress settings page. Same rules as Aopy_Optin_Remote: an ask is applied
 * once per rev, and an "off" saved in WordPress after an Aopy "on" wins. WordPress can switch the box
 * off, never on: it is offered only once the merchant agreed to it in Aopy.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Ad_Share_Remote {

	const OFF_ACTION = 'aopy_ad_share_off';
	const OFF_NONCE  = 'aopy_ad_share_off_nonce';

	/** The opt-in's report args: one report heartbeat serves both asks, as Aopy takes one a minute per key. */
	const REPORT_ARGS = array( 'optin_applied' );

	public static function init() {
		add_action( 'admin_post_' . self::OFF_ACTION, array( __CLASS__, 'handle_local_off' ) );
	}

	/**
	 * @param mixed    $req The answer's ad_share_request.
	 * @param int|null $now Unix seconds; null = time().
	 * @return string applied | unchanged | stale | local_newer | refused | invalid
	 */
	public static function apply( $req, $now = null ) {
		$rev = is_array( $req ) && isset( $req['rev'], $req['age_s'] ) ? self::rev_digits( $req['rev'] ) : '';
		if ( '' === $rev || ! self::is_age( $req['age_s'] ) || ! array_key_exists( 'enabled', $req ) || ! is_bool( $req['enabled'] ) ) {
			return 'invalid';
		}
		if ( (float) $rev <= (float) get_option( Aopy_Ad_Share::OPTION_REMOTE_REV, '0' ) ) {
			return 'stale';
		}
		// Recorded before anything can be refused, so Aopy stops resending and reads the real state next.
		update_option( Aopy_Ad_Share::OPTION_REMOTE_REV, $rev );

		if ( ! $req['enabled'] ) {
			if ( ! Aopy_Ad_Share::is_enabled() ) {
				return 'unchanged';
			}
			update_option( Aopy_Ad_Share::OPTION_ENABLED, '0' );
			return 'applied';
		}
		$shop = Aopy_Ad_Share::clean_shop( $req['shop_name'] ?? null );
		$url  = Aopy_Ad_Share::clean_privacy_url( $req['privacy_url'] ?? null );
		if ( null === $shop || null === $url ) {
			return 'refused';
		}
		$now = null === $now ? time() : (int) $now;
		if ( (int) get_option( Aopy_Ad_Share::OPTION_LOCAL_OFF_AT, 0 ) > $now - $req['age_s'] ) {
			return 'local_newer';
		}
		$changed = false;
		// The switch last, so a request that reads it on finds the shop and address in place.
		foreach ( array( Aopy_Ad_Share::OPTION_SHOP => $shop, Aopy_Ad_Share::OPTION_PRIVACY_URL => $url, Aopy_Ad_Share::OPTION_ENABLED => '1' ) as $option => $value ) {
			if ( get_option( $option, '' ) !== $value ) {
				update_option( $option, $value );
				$changed = true;
			}
		}
		return $changed ? 'applied' : 'unchanged';
	}

	/**
	 * The merchant's "off" on the WordPress settings page, stamped so an earlier Aopy "on" never undoes it.
	 *
	 * @param int|null $now Unix seconds; null = time().
	 */
	public static function switch_off_locally( $now = null ) {
		update_option( Aopy_Ad_Share::OPTION_LOCAL_OFF_AT, (string) ( null === $now ? time() : (int) $now ), false );
		update_option( Aopy_Ad_Share::OPTION_ENABLED, '0' );
	}

	/** The settings page's off button: nonce and capability, then one heartbeat so Aopy sees it off. */
	public static function handle_local_off() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'aopy-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::OFF_NONCE );
		self::switch_off_locally();
		Aopy_Heartbeat::send();
		wp_safe_redirect( add_query_arg( 'page', Aopy_Settings::PAGE_SLUG, admin_url( 'options-general.php' ) ) );
		exit;
	}

	/**
	 * The heartbeat body's fields: the switch, the last Aopy rev handled and WordPress's privacy page.
	 * All left out until an ask was handled: only an Aopy that sends one accepts them (its schema is
	 * strict, an unknown key refuses the whole heartbeat).
	 *
	 * @return array
	 */
	public static function body_fields() {
		$rev = (string) get_option( Aopy_Ad_Share::OPTION_REMOTE_REV, '' );
		if ( '' === $rev ) {
			return array();
		}
		return array(
			'ad_share_enabled' => Aopy_Ad_Share::is_enabled(),
			'ad_share_rev'     => $rev,
			'privacy_url'      => self::wp_privacy_url(),
		);
	}

	/** @return string|null WordPress's privacy page, or null when none is set or it is not a URL Aopy takes. */
	private static function wp_privacy_url() {
		$url = function_exists( 'get_privacy_policy_url' ) ? get_privacy_policy_url() : '';
		if ( ! is_string( $url ) || '' === $url || strlen( $url ) > Aopy_Ad_Share::URL_MAX || 1 !== preg_match( '~^https?://~i', $url ) ) {
			return null;
		}
		return false === filter_var( $url, FILTER_VALIDATE_URL ) ? null : $url;
	}

	/**
	 * Applies the answer's ad_share_request, then makes sure one report heartbeat is queued 90 s out.
	 *
	 * @param array  $parsed Decoded heartbeat answer.
	 * @param string $hook   The heartbeat's Action Scheduler hook.
	 * @param string $group  Its group.
	 */
	public static function on_answer( $parsed, $hook, $group ) {
		$result = isset( $parsed['ad_share_request'] ) ? self::apply( $parsed['ad_share_request'] ) : '';
		if ( in_array( $result, array( 'applied', 'unchanged', 'local_newer', 'refused' ), true ) && function_exists( 'as_has_scheduled_action' )
			&& ! as_has_scheduled_action( $hook, self::REPORT_ARGS, $group ) ) {
			as_schedule_single_action( time() + 90, $hook, self::REPORT_ARGS, $group );
		}
	}

	/** An age in whole non-negative seconds. */
	private static function is_age( $age ) {
		return is_int( $age ) && $age >= 0;
	}

	/** A positive whole rev (int, whole float or digit string) as plain digits, or ''. */
	private static function rev_digits( $rev ) {
		$rev = is_int( $rev ) || ( is_float( $rev ) && floor( $rev ) === $rev && $rev < 1e15 ) ? sprintf( '%.0f', $rev ) : $rev;
		return is_string( $rev ) && preg_match( '/^[1-9][0-9]{0,14}$/', $rev ) ? $rev : '';
	}
}
