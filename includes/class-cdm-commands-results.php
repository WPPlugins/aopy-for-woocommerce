<?php
/**
 * class-cdm-commands-results.php
 *
 * The verdict side of the coupon commands: the ledger of recent verdicts (so a
 * command id seen before is answered with its stored verdict, never run again)
 * and the signed POST that hands a verdict back to Aopy, retried at 60/180/540 s
 * through Action Scheduler. Split out of class-cdm-commands.php (the facade,
 * Aopy_Commands) with no behaviour change.
 *
 * @internal Reached through Aopy_Commands and Aopy_Commands_Runner only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Commands_Results {

	/**
	 * Posts a stored verdict; a transport error, 5xx or 429 is retried at
	 * 60/180/540 s (+-20 %), well inside the command's 45-minute life. A 4xx is
	 * Aopy's final word (unknown command, foreign codes) and is not repeated.
	 *
	 * @param string $id
	 * @param int    $attempt 0 for the first send.
	 */
	public static function post_result( $id, $attempt ) {
		$done = self::done_ledger();
		if ( ! isset( $done[ $id ] ) ) {
			return;
		}
		$entry  = $done[ $id ];
		$result = Aopy_Api_Client::post_command_result(
			array(
				'id'       => $id,
				'accepted' => array_values( $entry['accepted'] ),
				'rejected' => array_values( $entry['rejected'] ),
				'skipped'  => array_values( $entry['skipped'] ),
			)
		);
		$code = is_wp_error( $result ) ? 0 : (int) wp_remote_retrieve_response_code( $result );
		if ( $code >= 200 && $code < 300 ) {
			if ( empty( $entry['posted'] ) ) {
				$done[ $id ]['posted'] = true;
				update_option( Aopy_Commands::OPTION_DONE, $done, false );
			}
			return;
		}
		$retries = Aopy_Commands::RESULT_RETRY_SECONDS;
		// R1-531: a 402/408/bodyless answer is retried like a 5xx; the route's own
		// "unknown_command" 404 is a decided answer and is not repeated.
		if ( Aopy_Api_Client::send_failed( $result ) && 'unknown_command' !== Aopy_Send_Result::error_code( $result ) && $attempt < count( $retries ) && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + Aopy_Commands_Poller::jitter( $retries[ $attempt ], Aopy_Commands::RESULT_JITTER ), Aopy_Commands::RESULT_HOOK, array( $id, $attempt + 1 ), Aopy_Commands::GROUP );
			return;
		}
		Aopy_Api_Client::log_failure( '/api/track/plugin-commands/result', 'verdict for ' . $id . ' not delivered: ' . Aopy_Send_Result::rejection_detail( $result ) );
	}

	/**
	 * Action Scheduler retry of a verdict.
	 *
	 * @param string $id
	 * @param int    $attempt
	 */
	public static function retry_result( $id, $attempt ) {
		if ( is_string( $id ) ) {
			self::post_result( $id, (int) $attempt );
		}
	}

	/** @return array The verdict ledger, pruned of entries older than DONE_TTL_SECONDS. */
	public static function done_ledger() {
		$done = get_option( Aopy_Commands::OPTION_DONE, array() );
		if ( ! is_array( $done ) ) {
			return array();
		}
		$cutoff = time() - Aopy_Commands::DONE_TTL_SECONDS;
		foreach ( $done as $id => $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['at'], $entry['accepted'], $entry['rejected'], $entry['skipped'] ) || (int) $entry['at'] < $cutoff ) {
				unset( $done[ $id ] );
			}
		}
		return $done;
	}

	/**
	 * @param string $id
	 * @param array  $verdict
	 */
	public static function remember( $id, $verdict ) {
		$done        = self::done_ledger();
		$done[ $id ] = array(
			'at'       => time(),
			'posted'   => false,
			'accepted' => $verdict['accepted'],
			'rejected' => $verdict['rejected'],
			'skipped'  => $verdict['skipped'],
		);
		if ( count( $done ) > Aopy_Commands::DONE_MAX ) {
			$done = array_slice( $done, -Aopy_Commands::DONE_MAX, null, true );
		}
		update_option( Aopy_Commands::OPTION_DONE, $done, false );
	}
}
