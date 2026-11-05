<?php
/**
 * class-cdm-reviews-pass.php (1.10.2)
 *
 * One slice of the review push, in one Action Scheduler action: first the changed
 * reviews (`kind: changes`, class-cdm-reviews-changes.php), then the full pass
 * (`kind: full`, keyset on comment_ID). Each keeps its own state: a pass held by
 * Aopy's daily cap never holds a hide back. Before each request: room for its 8 s timeout inside the
 * 20 s budget, else the next action resumes there. A throw retries that step.
 *
 * Answers (contract header): 2xx next batch; 409 the push is off: the changed
 * set is KEPT, the full pass dropped, nothing queued until a heartbeat says
 * review_push again, which starts a new full pass; 429 waits Retry-After (at
 * most a day) at the cursor without spending an attempt; 413 halves the batch;
 * 400 (or a 413 on one review) is a contract error: logged, the ids and the
 * cursor kept, one retry a day, never cleared (Aopy reports it to Sentry once
 * per org per day). 5xx, transport
 * and other errors retry at 60/300/900/3600 s +-20 % (never sooner than a
 * Retry-After), then hourly, never dropped.
 *
 * @internal Reached through Aopy_Reviews_Push only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Reviews_Pass {

	const OFF = 'off';

	/**
	 * @param float $deadline Clock value the slice must end by.
	 * @return int|null Unix time the next slice is due, or null when nothing is left (or the push went off).
	 */
	public static function slice( $deadline ) {
		$next = array();
		foreach ( array( 'changes', 'full' ) as $kind ) {
			try {
				$due = 'changes' === $kind ? Aopy_Reviews_Changes::step( $deadline ) : self::full( $deadline );
			} catch ( Throwable $e ) {
				$due = self::failed( $kind, $e->getMessage() );
			}
			if ( self::OFF === $due ) {
				return null;
			}
			if ( null !== $due ) {
				$next[] = (int) $due;
			}
		}
		return array() === $next ? null : min( $next );
	}

	/** @return int|string|null Next due time, OFF, or null when no pass is due or it just completed. */
	private static function full( $deadline ) {
		$run = get_option( Aopy_Reviews_Push::OPTION_RUN, false );
		if ( ! is_array( $run ) ) {
			if ( ! Aopy_Reviews_Queue::full_due() ) {
				return null;
			}
			$run = self::state( false );
			update_option( Aopy_Reviews_Push::OPTION_RUN, $run, false );
			Aopy_Reviews_Queue::clear_full_due();
		}
		$run = self::state( $run );
		if ( $run['wait_until'] > time() ) {
			return $run['wait_until'];
		}
		while ( self::has_budget( $deadline ) ) {
			$limit = $run['limit'];
			$ids   = Aopy_Reviews_Payload::next_ids( $run['after_id'], $limit );
			if ( null === $ids ) {
				return self::retry( Aopy_Reviews_Push::OPTION_RUN, $run, 'the review list could not be read', null );
			}
			if ( array() === $ids ) {
				return self::complete( $run );
			}
			$read = Aopy_Reviews_Payload::items( $ids );
			if ( null === $read ) {
				return self::retry( Aopy_Reviews_Push::OPTION_RUN, $run, 'the reviews could not be read', null );
			}
			$outcome = array() === $read['items'] ? 'none' : self::send( 'full', $run, Aopy_Reviews_Push::OPTION_RUN, $read['items'], $deadline );
			if ( 'shrunk' === $outcome ) {
				continue;
			}
			if ( 'refused' === $outcome ) {
				$run['wait_until'] = time() + Aopy_Reviews_Push::REFUSED_WAIT_SECONDS;
				update_option( Aopy_Reviews_Push::OPTION_RUN, $run, false );
				return $run['wait_until'];
			}
			if ( 'ok' !== $outcome && 'none' !== $outcome ) {
				return 'budget' === $outcome ? time() : $outcome;
			}
			$run['after_id'] = max( $ids );
			$run['sent']    += 'ok' === $outcome ? count( $read['items'] ) : 0;
			if ( count( $ids ) < $limit ) {
				return self::complete( $run );
			}
			update_option( Aopy_Reviews_Push::OPTION_RUN, $run, false );
		}
		update_option( Aopy_Reviews_Push::OPTION_RUN, $run, false );
		return time();
	}

	/**
	 * Sends one batch and applies Aopy's answer to $state (saved under $option),
	 * on the stream $field names: wait_until, or live_wait_until.
	 *
	 * @return int|string 'ok', 'refused' (logged; the caller keeps the ids and waits), 'shrunk', 'budget', OFF, or the Unix time to try again.
	 */
	public static function send( $kind, &$state, $option, $items, $deadline, $field = 'wait_until' ) {
		if ( ! self::has_budget( $deadline ) ) {
			update_option( $option, $state, false );
			return 'budget';
		}
		if ( $state['seq'] >= Aopy_Reviews_Push::SEQ_MAX ) {
			$state['run_id'] = wp_generate_uuid4();
			$state['seq']    = 0;
		}
		$result = Aopy_Api_Client::deliver( Aopy_Reviews_Push::PATH, self::body( $kind, $state, $items ) );
		$code   = is_wp_error( $result ) ? 0 : (int) wp_remote_retrieve_response_code( $result );
		if ( $code >= 200 && $code < 300 ) {
			$state['seq']++;
			$state[ self::attempts_key( $field ) ] = 0;
			$state[ $field ]                       = 0;
			update_option( $option, $state, false );
			return 'ok';
		}
		if ( 409 === $code ) {
			self::off();
			return self::OFF;
		}
		if ( 429 === $code ) {
			$wait            = self::retry_after( $result );
			$state[ $field ] = time() + ( null === $wait ? Aopy_Reviews_Push::RETRY_AFTER_DEFAULT : $wait );
			update_option( $option, $state, false );
			return $state[ $field ];
		}
		if ( 413 === $code && count( $items ) > 1 ) {
			$state['limit'] = max( 1, (int) floor( count( $items ) / 2 ) );
			update_option( $option, $state, false );
			return 'shrunk';
		}
		if ( 413 === $code || 400 === $code ) {
			Aopy_Api_Client::log_failure( Aopy_Reviews_Push::PATH, 'Aopy refused a ' . $kind . ' batch of ' . count( $items ) . ' reviews; they are kept and tried again in a day: ' . Aopy_Send_Result::rejection_detail( $result ) );
			return 'refused';
		}
		return self::retry( $option, $state, Aopy_Send_Result::rejection_detail( $result ), self::retry_after( $result ), $field );
	}

	/** @return array The wire body (contract v1): exactly v, run_id, seq, kind, items. */
	public static function body( $kind, $state, $items ) {
		return array(
			'v'      => Aopy_Reviews_Push::version(),
			'run_id' => (string) $state['run_id'],
			'seq'    => (int) $state['seq'] + 1,
			'kind'   => $kind,
			'items'  => array_values( $items ),
		);
	}

	/** Every approved review walked (a store with none ends here too): nothing queued, unless the queue overflowed behind the cursor. */
	private static function complete( $run ) {
		delete_option( Aopy_Reviews_Push::OPTION_RUN );
		update_option(
			Aopy_Reviews_Push::OPTION_LAST_FULL,
			array(
				'at'      => gmdate( 'c' ),
				'reviews' => (int) $run['sent'],
				'run_id'  => (string) $run['run_id'],
			),
			false
		);
		return Aopy_Reviews_Queue::full_due() ? time() : null;
	}

	/**
	 * The same batch later, on the ladder, then hourly; never dropped.
	 *
	 * @param int|null $retry_after Seconds Aopy asked for, a floor for the wait.
	 * @return int The Unix time to try again.
	 */
	public static function retry( $option, &$state, $why, $retry_after, $field = 'wait_until' ) {
		$key = self::attempts_key( $field );
		$state[ $key ]++;
		$ladder = Aopy_Reviews_Push::RETRY_SECONDS;
		$delay  = Aopy_Commands_Poller::jitter( $ladder[ min( $state[ $key ], count( $ladder ) ) - 1 ], Aopy_Reviews_Push::RETRY_JITTER );
		if ( null !== $retry_after ) {
			$delay = max( $delay, $retry_after );
		}
		$state[ $field ] = time() + $delay;
		update_option( $option, $state, false );
		if ( Aopy_Reviews_Push::MAX_ATTEMPTS === $state[ $key ] ) {
			Aopy_Api_Client::log_failure( Aopy_Reviews_Push::PATH, 'review push still failing after ' . Aopy_Reviews_Push::MAX_ATTEMPTS . ' attempts, now retried hourly: ' . $why );
		}
		return $state[ $field ];
	}

	/** @return string The attempts counter of a stream. */
	private static function attempts_key( $field ) {
		return 'live_wait_until' === $field ? 'live_attempts' : 'attempts';
	}

	/** A step threw: logged, and retried on its stream's ladder. */
	private static function failed( $kind, $message ) {
		Aopy_Api_Client::log_failure( Aopy_Reviews_Push::PATH, 'review push ' . $kind . ' step failed: ' . $message );
		$option = 'changes' === $kind ? Aopy_Reviews_Push::OPTION_CHANGES : Aopy_Reviews_Push::OPTION_RUN;
		$state  = get_option( $option, false );
		if ( ! is_array( $state ) ) {
			return time() + Aopy_Reviews_Push::RETRY_SECONDS[0];
		}
		$state = self::state( $state );
		return self::retry( $option, $state, $message, null );
	}

	/** 409: Aopy turned the push off. The changed set stays; the next on starts a new full pass. */
	private static function off() {
		delete_option( Aopy_Reviews_Push::OPTION_PUSH );
		delete_option( Aopy_Reviews_Push::OPTION_RUN );
		Aopy_Reviews_Queue::set_full_due();
		Aopy_Reviews_Push::stop_chain();
		Aopy_Api_Client::log_failure( Aopy_Reviews_Push::PATH, 'Aopy turned the review push off; changed reviews are kept and sent when it is back on' );
	}

	/** @return array A stream state with every key set (a fresh one for anything but an array). */
	public static function state( $state ) {
		$state = is_array( $state ) ? $state : array();
		return array(
			'run_id'     => isset( $state['run_id'] ) ? (string) $state['run_id'] : wp_generate_uuid4(),
			'seq'        => isset( $state['seq'] ) ? (int) $state['seq'] : 0,
			'after_id'   => isset( $state['after_id'] ) ? (int) $state['after_id'] : 0,
			'sent'       => isset( $state['sent'] ) ? (int) $state['sent'] : 0,
			'attempts'   => isset( $state['attempts'] ) ? (int) $state['attempts'] : 0,
			'limit'      => isset( $state['limit'] ) ? max( 1, min( Aopy_Reviews_Push::ITEMS_MAX, (int) $state['limit'] ) ) : Aopy_Reviews_Push::ITEMS_MAX,
			'wait_until' => isset( $state['wait_until'] ) ? (int) $state['wait_until'] : 0,
			// Changes only: the live stream's own back-off; hides still flow.
			'live_wait_until' => isset( $state['live_wait_until'] ) ? (int) $state['live_wait_until'] : 0,
			'live_attempts'   => isset( $state['live_attempts'] ) ? (int) $state['live_attempts'] : 0,
		);
	}

	/** @return bool Whether one more request (its full timeout) fits before $deadline. */
	public static function has_budget( $deadline ) {
		return Aopy_Reviews_Push::clock() + Aopy_Api_Client::TIMEOUT_SECONDS <= $deadline;
	}

	/** @return int|null The Retry-After header in seconds (at most a day), or null when absent. */
	private static function retry_after( $result ) {
		$value = ( ! is_wp_error( $result ) && function_exists( 'wp_remote_retrieve_header' ) ) ? wp_remote_retrieve_header( $result, 'retry-after' ) : '';
		if ( ! is_string( $value ) || ! ctype_digit( $value ) ) {
			return null;
		}
		return max( 1, min( (int) $value, Aopy_Reviews_Push::RETRY_AFTER_MAX ) );
	}
}
