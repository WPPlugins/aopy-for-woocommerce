<?php
/**
 * class-cdm-commands-runner.php
 *
 * Runs one coupon command and records its verdict. Split out of
 * class-cdm-commands.php (the facade, Aopy_Commands) with no behaviour change.
 *
 * - Bounded: one command per poll, at most 250 codes, 20 seconds. Codes not
 *   reached are reported `skipped` and are never created later.
 * - Idempotent: a command id seen before is answered with the stored verdict,
 *   never run again; a code that already exists with this command's
 *   `aopy_owner` counts as created; one that exists otherwise is refused.
 * - Expiry: a command past its `expires_at` (Aopy's clock, from the poll
 *   answer) creates nothing, so a batch Aopy already wrote off never becomes
 *   live coupons later.
 * - One runner at a time: a lock option, so two runners never create the same
 *   code twice.
 *
 * @internal Reached through Aopy_Commands_Poller only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Commands_Runner {

	/**
	 * Runs one command and posts its verdict.
	 *
	 * @param array $command
	 * @param int   $server_now
	 */
	public static function execute( $command, $server_now ) {
		$id = ( isset( $command['id'] ) && is_string( $command['id'] ) ) ? $command['id'] : '';
		if ( ! preg_match( '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $id ) ) {
			return; // No id Aopy would accept a verdict for.
		}
		if ( ! isset( $command['kind'] ) || 'create_coupons' !== $command['kind'] ) {
			return; // A kind this version cannot run: Aopy ages it out.
		}

		$done = Aopy_Commands_Results::done_ledger();
		if ( isset( $done[ $id ] ) ) {
			// Redelivered: Aopy did not get the verdict. Send the same one again.
			Aopy_Commands_Results::post_result( $id, 0 );
			return;
		}

		$expires = ( isset( $command['expires_at'] ) && is_string( $command['expires_at'] ) ) ? strtotime( $command['expires_at'] ) : false;
		if ( ! $expires || $expires <= $server_now ) {
			return; // Refused: Aopy has written this batch off, or is about to.
		}

		$codes = array();
		foreach ( ( isset( $command['codes'] ) && is_array( $command['codes'] ) ) ? $command['codes'] : array() as $code ) {
			if ( is_string( $code ) && '' !== $code && strlen( $code ) <= 64 ) {
				$codes[] = $code;
			}
		}
		if ( array() === $codes ) {
			return;
		}

		if ( ! self::acquire_lock() ) {
			return; // Another runner holds this store's commands; Aopy redelivers.
		}
		try {
			$done = Aopy_Commands_Results::done_ledger();
			if ( isset( $done[ $id ] ) ) {
				Aopy_Commands_Results::post_result( $id, 0 );
				return;
			}
			$verdict = self::create_coupons( $id, isset( $command['spec'] ) ? $command['spec'] : null, $codes );
			Aopy_Commands_Results::remember( $id, $verdict );
		} finally {
			delete_option( Aopy_Commands::OPTION_LOCK );
		}
		Aopy_Commands_Results::post_result( $id, 0 );
	}

	/**
	 * @param string $id
	 * @param mixed  $spec
	 * @param array  $codes
	 * @return array { accepted[], rejected[], skipped[] }, codes as Aopy sent them.
	 */
	private static function create_coupons( $id, $spec, $codes ) {
		$verdict = array(
			'accepted' => array(),
			'rejected' => array(),
			'skipped'  => array(),
		);

		$plan = Aopy_Commands_Plan::coupon_plan( $spec );
		if ( null === $plan ) {
			// A field this version cannot honour, or no owner to make reruns
			// safe: create nothing rather than a coupon with fewer limits.
			$verdict['rejected'] = $codes;
			return $verdict;
		}

		$started = self::clock();
		foreach ( $codes as $index => $code ) {
			if ( $index >= Aopy_Commands::MAX_CODES || ( self::clock() - $started ) >= Aopy_Commands::BUDGET_SECONDS ) {
				$verdict['skipped'] = array_slice( $codes, $index );
				break;
			}
			$verdict[ self::create_one( $id, $code, $plan ) ? 'accepted' : 'rejected' ][] = $code;
		}
		return $verdict;
	}

	/**
	 * @param string $id
	 * @param string $code
	 * @param array  $plan
	 * @return bool Whether the code now exists as this owner's coupon.
	 */
	private static function create_one( $id, $code, $plan ) {
		try {
			$existing = (int) wc_get_coupon_id_by_code( $code );
			if ( $existing > 0 ) {
				$coupon = new WC_Coupon( $existing );
				return (string) $coupon->get_meta( Aopy_Commands::OWNER_META, true ) === $plan['owner'];
			}
			$coupon = new WC_Coupon();
			$coupon->set_code( $code );
			foreach ( $plan['setters'] as $setter => $value ) {
				$coupon->{$setter}( $value );
			}
			foreach ( $plan['meta'] as $key => $value ) {
				$coupon->update_meta_data( $key, $value );
			}
			$coupon->update_meta_data( Aopy_Commands::COMMAND_META, $id );
			return (int) $coupon->save() > 0;
		} catch ( Throwable $e ) {
			Aopy_Api_Client::log_failure( '/api/track/plugin-commands', 'coupon create failed: ' . $e->getMessage() );
			return false;
		}
	}

	/** @return bool Whether this runner now holds the command lock. */
	private static function acquire_lock() {
		if ( add_option( Aopy_Commands::OPTION_LOCK, time(), '', 'no' ) ) {
			return true;
		}
		$held_since = (int) get_option( Aopy_Commands::OPTION_LOCK, 0 );
		if ( time() - $held_since > Aopy_Commands::LOCK_TTL_SECONDS ) {
			update_option( Aopy_Commands::OPTION_LOCK, time(), false ); // A runner that died holding it.
			return true;
		}
		return false;
	}

	/** @return float */
	private static function clock() {
		return null !== Aopy_Commands::$clock ? (float) call_user_func( Aopy_Commands::$clock ) : microtime( true );
	}
}
