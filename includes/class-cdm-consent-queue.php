<?php
/**
 * class-cdm-consent-queue.php
 *
 * The bounds on queued consent withdrawals (1.11.0 review M1), split out of
 * Aopy_Send_Queue, which still stores, sends and retries them.
 *
 * WHY: a logged-out visitor can cycle consent cookies and WooCommerce sessions,
 * and a withdrawal is exempt from the storefront queue's 500-job cap because
 * honouring it is a legal duty. So withdrawals are bounded here, on their own:
 * none on an install with no key (there is no Aopy to tell), one pending per
 * visitor, and at most MAX_JOBS stored, with one log line per request past
 * that.
 *
 * THE CEILING COUNTS THE TABLE, NEVER THE INDEX: a withdrawal's job id starts
 * with JOB_MARK, so one indexed prefix COUNT on wp_options (option_name is the
 * unique key) tells how many are really stored. A dead index entry (S3 in
 * Aopy_Send_Queue's header) therefore never refuses a real withdrawal, and a
 * lost one (N1) still counts. When the index and the table disagree, or at
 * the ceiling, dead and 30-day-old withdrawal entries are pruned, once per
 * request.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Consent_Queue {

	/**
	 * Hard ceiling on stored consent withdrawals (distinct visitors). About 30x
	 * a large store's withdrawals in a 31 h outage; worst case about 1.4 MB of
	 * options and scheduled actions.
	 */
	const MAX_JOBS = 2000;

	/** A withdrawal's job id starts with this, so one prefix query counts them. */
	const JOB_MARK = 'w';

	/** @var bool Whether this request already logged the ceiling. */
	private static $ceiling_logged = false;

	/** @var bool Whether this request already pruned the withdrawal index. */
	private static $pruned = false;

	/**
	 * Review S4: when the last prune ran (Unix time). A flood at a full queue
	 * prunes at most once per PRUNE_SECONDS across all requests, not once per
	 * request. Only the index's tidiness waits on it: admission reads stored().
	 */
	const PRUNE_OPTION  = 'aopy_consent_prune_at';
	const PRUNE_SECONDS = 300;

	/**
	 * Decides whether a withdrawal for $aid is queued now.
	 *
	 * @param string $aid
	 * @return string|null md5 of the aid, the dedup key to store it under; null when nothing is to be queued.
	 */
	public static function admit( $aid ) {
		if ( ! Aopy_Api_Client::is_configured() ) {
			return null;
		}
		$index   = self::index();
		$aid_key = md5( (string) $aid );
		$waiting = 0;
		foreach ( $index as $job => $entry ) {
			if ( empty( $entry['c'] ) ) {
				continue;
			}
			if ( isset( $entry['a'] ) && $aid_key === $entry['a'] ) {
				if ( null !== get_option( Aopy_Send_Queue::OPTION_PREFIX . $job, null ) ) {
					return null; // This visitor's withdrawal is still pending.
				}
				// A stale index entry (S3): the job is gone.
				self::index_remove( $job );
				continue;
			}
			$waiting++;
		}
		$stored = self::stored();
		if ( null !== $stored && ( $waiting > $stored || $stored >= self::MAX_JOBS ) && self::prune_due() ) {
			self::prune();
			$stored = self::stored();
		}
		if ( null === $stored ) {
			$stored = $waiting; // No $wpdb to ask: the index is all there is.
		}
		if ( $stored >= self::MAX_JOBS ) {
			if ( ! self::$ceiling_logged ) {
				self::$ceiling_logged = true;
				Aopy_Api_Client::log_failure( '/api/track', sprintf( 'consent withdrawal queue full (%d waiting for Aopy); new withdrawals are not queued until it answers', $stored ) );
			}
			return null;
		}
		return $aid_key;
	}

	/**
	 * One indexed query (option_name is the unique key, so the prefix LIKE is a
	 * range scan): the withdrawal jobs really stored.
	 *
	 * @return int|null Null when there is no $wpdb to ask.
	 */
	private static function stored() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || empty( $wpdb->options ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", self::like( $wpdb ) ) );
		return null === $n ? null : (int) $n;
	}

	/**
	 * Drops withdrawal index entries whose job is gone (S3) or 30 days old, and
	 * deletes stored withdrawals past 30 days that the index lost (N1). Live
	 * jobs and storefront entries are never touched.
	 */
	private static function prune() {
		global $wpdb;
		$limit = self::MAX_JOBS * 2;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name LIMIT %d", self::like( $wpdb ), $limit ) );
		if ( ! is_array( $names ) || count( $names ) >= $limit ) {
			return; // Unreadable or incomplete: a live job could look dead.
		}
		$live  = array_flip( $names );
		$index = self::index();
		$now   = time();
		foreach ( $index as $job => $entry ) {
			if ( empty( $entry['c'] ) ) {
				continue;
			}
			$name    = Aopy_Send_Queue::OPTION_PREFIX . $job;
			$expired = isset( $entry['t'] ) && $now - (int) $entry['t'] > Aopy_Send_Queue::CONSENT_KEEP_SECONDS;
			$exists  = 0 === strpos( (string) $job, self::JOB_MARK ) ? isset( $live[ $name ] ) : null !== get_option( $name, null );
			if ( $exists && ! $expired ) {
				continue;
			}
			if ( $exists ) {
				delete_option( $name );
			}
			unset( $index[ $job ], $live[ $name ] );
		}
		foreach ( array_keys( $live ) as $name ) {
			if ( isset( $index[ substr( (string) $name, strlen( Aopy_Send_Queue::OPTION_PREFIX ) ) ] ) ) {
				continue;
			}
			$item = get_option( $name, null );
			if ( ! is_array( $item ) || ( isset( $item['created'] ) && $now - (int) $item['created'] > Aopy_Send_Queue::CONSENT_KEEP_SECONDS ) ) {
				delete_option( $name );
			}
		}
		update_option( Aopy_Send_Queue::INDEX_OPTION, $index, false );
	}

	/** @return bool Whether a prune may run now; claims the slot when it may. */
	private static function prune_due() {
		if ( self::$pruned ) {
			return false;
		}
		$last = (int) get_option( self::PRUNE_OPTION, 0 );
		if ( time() - $last < self::PRUNE_SECONDS ) {
			return false;
		}
		self::$pruned = true;
		update_option( self::PRUNE_OPTION, time(), false );
		return true;
	}

	/** @return string The LIKE pattern of every withdrawal job option. */
	private static function like( $wpdb ) {
		return $wpdb->esc_like( Aopy_Send_Queue::OPTION_PREFIX . self::JOB_MARK ) . '%';
	}

	/** @return array The send queue's index, oldest job first. */
	private static function index() {
		$index = get_option( Aopy_Send_Queue::INDEX_OPTION, array() );
		return is_array( $index ) ? $index : array();
	}

	/** @param string $job */
	private static function index_remove( $job ) {
		$index = self::index();
		if ( isset( $index[ $job ] ) ) {
			unset( $index[ $job ] );
			update_option( Aopy_Send_Queue::INDEX_OPTION, $index, false );
		}
	}

	/** Test seam: forgets this request's flags. */
	public static function reset_for_tests() {
		self::$ceiling_logged = false;
		self::$pruned         = false;
	}
}
