<?php
/**
 * class-cdm-optin-remote.php
 *
 * The checkout opt-in as Aopy changes it: a request in the heartbeat answer
 * ({enabled, rev, age_s} since 1.15.0, plus an optional label and each
 * part's own age, enabled_age_s and label_age_s, since 1.15.1)
 * and the fields the heartbeat reports back so Aopy knows it was handled.
 * Split out of class-cdm-optin.php (the checkbox and the consent it records)
 * and class-cdm-heartbeat.php (the call itself), which both sat at 500 lines.
 *
 * One rule for both fields: a request is applied once per rev, and a change the
 * merchant saved in WordPress after the ask in Aopy wins. Each field keeps its
 * own save time, so a switch flipped here never holds back a wording asked in
 * Aopy, nor the other way round.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Optin_Remote {

	/** 1.15.1: when the merchant last changed the wording on the WordPress settings page (unix seconds). */
	const OPTION_LABEL_SAVED_AT = 'aopy_checkout_optin_label_saved_at';

	/** The longest wording, in UTF-16 units: the unit Aopy counts in. */
	const LABEL_MAX = 200;

	/**
	 * Stamps a WordPress save of the wording. Hooked on the option's own update
	 * and add hooks, which WordPress fires only when the value really changes,
	 * so a settings save that keeps the wording stamps nothing; the first save of
	 * a wording never stored goes through add_option.
	 */
	public static function init() {
		add_action( 'update_option_' . Aopy_Optin::OPTION_LABEL, array( __CLASS__, 'stamp_label_save' ), 10, 0 );
		add_action( 'add_option_' . Aopy_Optin::OPTION_LABEL, array( __CLASS__, 'stamp_label_save' ), 10, 0 );
	}

	/**
	 * @param int|null $now Unix seconds; null = time().
	 */
	public static function stamp_label_save( $now = null ) {
		if ( Aopy_Optin::$applying_remote ) {
			return;
		}
		update_option( self::OPTION_LABEL_SAVED_AT, (string) ( null === $now ? time() : (int) $now ), false );
	}

	/**
	 * See Aopy_Optin::apply_remote_request(). A refused wording (not a string, an
	 * email address, a link, markup, over 200 characters) is never stored, but
	 * the rev is still recorded so Aopy stops resending it and reads the wording
	 * really in use from the next heartbeat.
	 *
	 * @param mixed    $req The response's checkout_optin_request.
	 * @param int|null $now Unix seconds; null = time().
	 * @return string applied | unchanged | stale | local_newer | invalid
	 */
	public static function apply( $req, $now = null ) {
		// Since 1.15.1 Aopy sends the switch, the wording or both; at least one.
		$rev         = is_array( $req ) && isset( $req['rev'], $req['age_s'] ) ? self::rev_digits( $req['rev'] ) : '';
		$has_enabled = is_array( $req ) && array_key_exists( 'enabled', $req );
		$has_label   = is_array( $req ) && array_key_exists( 'label', $req );
		if ( '' === $rev || ! self::is_age( $req['age_s'] ) || ( ! $has_enabled && ! $has_label )
			|| ( $has_enabled && ! is_bool( $req['enabled'] ) ) ) {
			return 'invalid';
		}
		// Since 1.15.1 each part may carry its own age: a part saved earlier in Aopy keeps its own ask time, so a
		// WordPress save made after it still wins. age_s stands in when a part's own age is absent.
		foreach ( array( 'enabled_age_s', 'label_age_s' ) as $key ) {
			if ( array_key_exists( $key, $req ) && ! self::is_age( $req[ $key ] ) ) {
				return 'invalid';
			}
		}
		if ( (float) $rev <= (float) get_option( Aopy_Optin::OPTION_REMOTE_REV, '0' ) ) {
			return 'stale';
		}
		update_option( Aopy_Optin::OPTION_REMOTE_REV, $rev, false );

		$now     = null === $now ? time() : (int) $now;
		$results = $has_enabled ? array( self::apply_enabled( $req['enabled'], $now - ( $req['enabled_age_s'] ?? $req['age_s'] ) ) ) : array();
		if ( $has_label ) {
			$results[] = self::apply_label( $req['label'], $now - ( $req['label_age_s'] ?? $req['age_s'] ) );
		}
		foreach ( array( 'applied', 'local_newer' ) as $outcome ) {
			if ( in_array( $outcome, $results, true ) ) {
				return $outcome;
			}
		}
		return 'unchanged';
	}

	/**
	 * @param bool $enabled
	 * @param int  $asked_at
	 * @return string applied | unchanged | local_newer
	 */
	private static function apply_enabled( $enabled, $asked_at ) {
		if ( (int) get_option( Aopy_Optin::OPTION_LOCAL_SAVED_AT, 0 ) > $asked_at ) {
			return 'local_newer';
		}
		if ( Aopy_Optin::is_enabled() === $enabled ) {
			return 'unchanged';
		}
		self::write_remote( Aopy_Optin::OPTION_ENABLED, $enabled ? '1' : '0' );
		return 'applied';
	}

	/**
	 * @param mixed $label
	 * @param int   $asked_at
	 * @return string applied | unchanged | local_newer | refused
	 */
	private static function apply_label( $label, $asked_at ) {
		$clean = self::clean_label( $label );
		if ( null === $clean ) {
			return 'refused';
		}
		if ( (int) get_option( self::OPTION_LABEL_SAVED_AT, 0 ) > $asked_at ) {
			return 'local_newer';
		}
		$stored = get_option( Aopy_Optin::OPTION_LABEL, '' );
		if ( is_string( $stored ) && trim( $stored ) === $clean ) {
			return 'unchanged';
		}
		self::write_remote( Aopy_Optin::OPTION_LABEL, $clean );
		return 'applied';
	}

	/**
	 * The wording as it may be stored, with the rules of
	 * Aopy_Settings::sanitize_optin_label(), or null when refused. Checked in
	 * full here: in a background request that sanitize callback may not be
	 * registered, and its email notice is admin-only. Markup is refused rather
	 * than stripped, so the store never shows a sentence the merchant did not
	 * write; a link (http://, https://, www.) is refused like an email.
	 *
	 * @param mixed $label
	 * @return string|null '' = the default sentence.
	 */
	public static function clean_label( $label ) {
		if ( ! is_string( $label ) ) {
			return null;
		}
		$label = trim( $label );
		if ( '' === $label ) {
			return '';
		}
		if ( trim( wp_strip_all_tags( $label ) ) !== $label || Aopy_Optin::looks_like_email( $label )
			|| 1 === preg_match( '~(?:https?://|www\.)~i', $label ) ) {
			return null;
		}
		return Aopy_Heartbeat_Store::utf16_truncate( $label, self::LABEL_MAX ) === $label ? $label : null;
	}

	/** Writes an option without the settings page reading it as a WordPress save. */
	private static function write_remote( $option, $value ) {
		Aopy_Optin::$applying_remote = true;
		try {
			update_option( $option, $value );
		} finally {
			Aopy_Optin::$applying_remote = false;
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

	/**
	 * The heartbeat body's opt-in fields. checkout_optin_rev (1.15.0): the last
	 * Aopy rev handled, left out before any, so Aopy stops resending it.
	 * checkout_optin_label (1.15.1): the wording in use, always sent, '' while
	 * the default sentence shows (nothing stored, or a stored email address that
	 * Aopy_Optin::label() never shows).
	 *
	 * @return array
	 */
	public static function body_fields() {
		$fields = array();
		$rev    = (string) get_option( Aopy_Optin::OPTION_REMOTE_REV, '' );
		if ( '' !== $rev ) {
			$fields['checkout_optin_rev'] = $rev;
		}
		$stored = get_option( Aopy_Optin::OPTION_LABEL, '' );
		$stored = is_string( $stored ) && ! Aopy_Optin::looks_like_email( $stored ) ? trim( $stored ) : '';

		$fields['checkout_optin_label'] = '' === $stored ? '' : Aopy_Heartbeat_Store::utf16_truncate( $stored, self::LABEL_MAX );
		return $fields;
	}

	/**
	 * Applies the answer's checkout_optin_request, then queues one report
	 * heartbeat 90 s out: never sooner, Aopy takes one a minute per key. A
	 * request that recorded its rev reports, a refused wording included;
	 * without Action Scheduler the daily heartbeat reports.
	 *
	 * @param array  $parsed Decoded heartbeat answer.
	 * @param string $hook   The heartbeat's Action Scheduler hook.
	 * @param string $group  Its group.
	 */
	public static function on_answer( $parsed, $hook, $group ) {
		$optin = isset( $parsed['checkout_optin_request'] ) ? self::apply( $parsed['checkout_optin_request'] ) : '';
		if ( in_array( $optin, array( 'applied', 'unchanged', 'local_newer' ), true ) && function_exists( 'as_has_scheduled_action' )
			&& ! as_has_scheduled_action( $hook, array( 'optin_applied' ), $group ) ) {
			as_schedule_single_action( time() + 90, $hook, array( 'optin_applied' ), $group );
		}
	}
}
