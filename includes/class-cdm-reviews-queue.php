<?php
/**
 * class-cdm-reviews-queue.php (1.10.2)
 *
 * The changed reviews waiting to reach Aopy, the "a full pass is due" flag and
 * the runner lock. No interleaving of two requests may lose a change, so each
 * id is its own non-autoloaded row in the options table (as class-cdm-send-queue
 * does), read and written only through $wpdb, never get_option(), so no
 * per-process or object cache ever answers for these rows:
 * - mark: one upsert writes a fresh stamp (MySQL serialises it per row).
 * - settle: a delete only WHERE the value is the stamp that was taken. A mark
 *   before it moves the stamp, so the row stays; a mark after it re-creates it.
 *
 * Two classes. A hide (aopy_rdh_<id>) is a review taken down: only this row can
 * ever unpublish it, so it is never evicted and has no cap; the rows are bounded
 * by the store's own reviews, about 100 bytes each, and drain at Aopy's limit on
 * changes (500 a day, a 429 keeps them). A live row (aopy_rdl_<id>) is a
 * published review a full pass can send again: past LIVE_MAX they are all
 * dropped and a full pass asked for, the flag first, so a crash between the
 * two costs an extra pass and never a change. The row only names the id: what
 * is sent is read when it is sent.
 *
 * @internal Reached through Aopy_Reviews_Dirty, Aopy_Reviews_Pass and Aopy_Reviews_Push only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Reviews_Queue {

	const HIDE_PREFIX  = 'aopy_rdh_';
	const LIVE_PREFIX  = 'aopy_rdl_';
	const ANY_PREFIX   = 'aopy_rd';
	const LIVE_MAX     = 2000;
	const INSERT_CHUNK = 500;

	/** The lock token this request holds. */
	private static $lock_token = null;

	/** @param int[] $ids Reviews taken down. */
	public static function mark_hides( $ids ) {
		self::upsert( self::HIDE_PREFIX, $ids );
	}

	/** @param int[] $ids Published reviews that changed. */
	public static function mark_live( $ids ) {
		self::upsert( self::LIVE_PREFIX, $ids );
		if ( self::count_live() > self::LIVE_MAX ) {
			self::overflow();
		}
	}

	/** More live changes than the queue holds: a full pass sends the published reviews instead. */
	public static function overflow() {
		self::set_full_due();
		self::clear_live();
		Aopy_Api_Client::log_failure( Aopy_Reviews_Push::PATH, 'more than ' . self::LIVE_MAX . ' reviews changed before they could be sent; a full pass sends the published ones instead' );
	}

	/** @return bool Whether any change waits; true on a database error, so the slice finds out and retries. */
	public static function pending() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a cache would hide another request's mark; see the file header.
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1", $wpdb->esc_like( self::ANY_PREFIX ) . '%' ) );
		return null !== $found || '' !== (string) $wpdb->last_error;
	}

	/**
	 * The next batch: hides alone while any wait, so a hide never queues behind
	 * live reviews and a batch Aopy refuses never holds a hide back.
	 *
	 * @param int  $limit
	 * @param bool $with_hides False while the hide stream is backing off.
	 * @param bool $with_live  False while the live stream is backing off.
	 * @return array|null option name => stamp; null on a database error.
	 */
	public static function take( $limit, $with_hides = true, $with_live = true ) {
		$rows = $with_hides ? self::rows_like( self::HIDE_PREFIX, $limit ) : array();
		if ( null === $rows || array() !== $rows || ! $with_live ) {
			return $rows;
		}
		return self::rows_like( self::LIVE_PREFIX, $limit );
	}

	/** @return int[] The review ids of take()'s rows. */
	public static function ids_of( $taken ) {
		$ids = array();
		foreach ( array_keys( $taken ) as $name ) {
			$ids[] = (int) substr( (string) $name, strlen( self::HIDE_PREFIX ) );
		}
		sort( $ids );
		return $ids;
	}

	/** @return bool Whether take()'s rows are hides. */
	public static function is_hide_batch( $taken ) {
		foreach ( array_keys( $taken ) as $name ) {
			return 0 === strpos( (string) $name, self::HIDE_PREFIX );
		}
		return false;
	}

	/**
	 * Removes each taken row whose stamp did not move since take().
	 *
	 * @param array $taken option name => stamp.
	 */
	public static function settle( $taken ) {
		global $wpdb;
		foreach ( array_chunk( $taken, self::INSERT_CHUNK, true ) as $chunk ) {
			$where = array();
			$args  = array();
			foreach ( $chunk as $name => $stamp ) {
				$where[] = '(option_name = %s AND option_value = %s)';
				$args[]  = (string) $name;
				$args[]  = (string) $stamp;
			}
			$sql = implode( ' OR ', $where );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql holds only placeholders, filled by prepare().
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE {$sql}", $args ) );
		}
	}

	/** Drops the live rows (a full pass or a new push sends them again); hides stay. */
	public static function clear_live() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prefix delete; no WordPress API deletes options by prefix.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::LIVE_PREFIX ) . '%' ) );
	}

	/** Asks for a full pass. A direct write: WordPress's update skips a value its cache already holds. */
	public static function set_full_due() {
		self::upsert_row( Aopy_Reviews_Push::OPTION_FULL_DUE, '1' );
	}

	/** @return bool Whether a full pass was asked for (read past any cache). */
	public static function full_due() {
		return '1' === self::read_row( Aopy_Reviews_Push::OPTION_FULL_DUE );
	}

	public static function clear_full_due() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the flag is only ever touched through $wpdb.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", Aopy_Reviews_Push::OPTION_FULL_DUE ) );
	}

	/**
	 * Takes the runner lock, truly exclusive: WordPress's add is an upsert, so two
	 * runners could both "win" it. A plain INSERT has one winner; a lock left by a
	 * dead runner is taken over only by the one UPDATE that still sees its value.
	 *
	 * @return bool
	 */
	public static function acquire_lock() {
		global $wpdb;
		$name  = Aopy_Reviews_Push::OPTION_LOCK;
		$token = time() . '|' . wp_generate_uuid4();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- only the database can tell two runners apart.
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $token ) );
		if ( 1 === (int) $wpdb->rows_affected ) {
			self::$lock_token = $token;
			return true;
		}
		$held = self::read_row( $name );
		if ( null === $held || time() - (int) $held <= Aopy_Reviews_Push::LOCK_TTL_SECONDS ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-set: one runner takes over a dead lock.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $token, $name, $held ) );
		if ( 1 !== (int) $wpdb->rows_affected ) {
			return false;
		}
		self::$lock_token = $token;
		return true;
	}

	/** Releases only this request's own lock: a runner overtaken after the TTL never frees its successor's. */
	public static function release_lock() {
		if ( null === self::$lock_token ) {
			return;
		}
		self::settle( array( Aopy_Reviews_Push::OPTION_LOCK => self::$lock_token ) );
		self::$lock_token = null;
	}

	/** One statement per chunk; a failed write is logged and the hook's caller goes on. */
	private static function upsert( $prefix, $ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
		foreach ( array_chunk( $ids, self::INSERT_CHUNK ) as $chunk ) {
			$values = array();
			$args   = array();
			foreach ( $chunk as $id ) {
				$values[] = "(%s, %s, 'no')";
				$args[]   = $prefix . $id;
				$args[]   = wp_generate_uuid4();
			}
			$sql = implode( ', ', $values );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql holds only placeholders, filled by prepare().
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES {$sql} ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", $args ) );
			if ( '' !== (string) $wpdb->last_error ) {
				Aopy_Api_Client::log_failure( Aopy_Reviews_Push::PATH, 'a review change could not be recorded: ' . $wpdb->last_error );
			}
		}
	}

	private static function upsert_row( $name, $value ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see set_full_due().
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", $name, $value ) );
	}

	/** @return string|null */
	private static function read_row( $name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a cache would answer for another request's write.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		return null === $value ? null : (string) $value;
	}

	/** @return int Live rows waiting (a range on the option_name index). */
	private static function count_live() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must see other requests' marks.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::LIVE_PREFIX ) . '%' ) );
	}

	/** @return array|null option name => stamp, at most $limit rows; null on a database error. */
	private static function rows_like( $prefix, $limit ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must see other requests' marks.
		$found = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name ASC LIMIT %d", $wpdb->esc_like( $prefix ) . '%', max( 1, (int) $limit ) ), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$rows = array();
		foreach ( (array) $found as $row ) {
			$rows[ (string) $row['option_name'] ] = (string) $row['option_value'];
		}
		return $rows;
	}
}
