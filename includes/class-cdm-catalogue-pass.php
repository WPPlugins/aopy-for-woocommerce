<?php
/**
 * class-cdm-catalogue-pass.php (1.10.0)
 *
 * One slice of a full catalogue pass, inside one Action Scheduler action.
 * - Keyset on post ID, never page numbers (a mid-pass delete would shift pages
 *   and skip a real product). Status rule = WooCommerce REST GET /products
 *   (status `any`): every status but those WordPress hides from search.
 * - The cursor moves only after a 2xx, so a retry is the same ids and `seq`.
 * - The last batch carries `batch_count`, `total_products` (a separate COUNT,
 *   so a keyset that stopped early never looks complete) and `kept_ids`.
 * Answers: 2xx next; 409 push off until a heartbeat turns it on; 429 wait
 * Retry-After at the cursor; 413 halve the batch, one product is then kept;
 * transport/5xx/clock skew retry at 60/300/900/3600 s +-20 %, after 5 attempts
 * drop the pass (no last batch: Aopy removes nothing), new one in a day; any
 * other 4xx drops the pass and logs it.
 *
 * @internal Reached through Aopy_Catalogue only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Catalogue_Pass {

	/** @return array A fresh pass state. */
	public static function new_run() {
		return array(
			'run_id'     => wp_generate_uuid4(),
			'started_at' => gmdate( 'c' ),
			'after_id'   => 0,
			'seq'        => 0,
			'attempts'   => 0,
			'items'      => 0,
			'kept_ids'   => array(),
			'limit'      => Aopy_Catalogue::ITEMS_MAX,
		);
	}

	/**
	 * Sends batches until the pass ends, an answer asks to wait, or the budget is spent.
	 *
	 * @param array $run
	 */
	public static function step( $run ) {
		$currency = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
		if ( ! preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			self::drop( 'the shop has no valid currency (WooCommerce > Settings > General)' );
			return;
		}
		$started = Aopy_Catalogue::clock();
		while ( Aopy_Catalogue::clock() - $started < Aopy_Catalogue::BUDGET_SECONDS ) {
			$limit = max( 1, min( Aopy_Catalogue::ITEMS_MAX, (int) $run['limit'] ) );
			$ids   = self::next_ids( (int) $run['after_id'], $limit + 1 );
			if ( null === $ids ) {
				self::retry( $run, 'the product list could not be read' );
				return;
			}
			if ( array() === $ids && 0 === (int) $run['seq'] && array() === $run['kept_ids'] ) {
				self::complete(); // No products: nothing to send.
				return;
			}
			$batch = Aopy_Catalogue_Payload::build_batch( $ids, $limit );
			$last  = count( $batch['consumed'] ) === count( $ids ) && count( $ids ) <= $limit;
			$kept  = array_slice( array_merge( $run['kept_ids'], $batch['kept'] ), 0, Aopy_Catalogue::KEPT_MAX + 1 );
			if ( array() === $batch['items'] && ! $last ) {
				$run = self::advance( $run, $batch, $kept, false );
				continue;
			}

			$total = $last ? self::count_products() : null;
			if ( $last && null === $total ) {
				self::retry( $run, 'the product count could not be read' );
				return;
			}
			$result = Aopy_Api_Client::deliver( Aopy_Catalogue::PATH, self::body( $run, $batch['items'], $total, $kept, $currency ) );
			$code   = is_wp_error( $result ) ? 0 : (int) wp_remote_retrieve_response_code( $result );

			if ( $code >= 200 && $code < 300 ) {
				if ( $last ) {
					self::complete();
					return;
				}
				$run = self::advance( $run, $batch, $kept, true );
				continue;
			}
			if ( 409 === $code ) {
				delete_option( Aopy_Catalogue::OPTION_PUSH );
				delete_option( Aopy_Catalogue::OPTION_RUN );
				Aopy_Api_Client::log_failure( Aopy_Catalogue::PATH, 'Aopy turned the catalogue push off; it resumes when Aopy turns it on' );
				return;
			}
			if ( 429 === $code ) {
				update_option( Aopy_Catalogue::OPTION_RUN, $run, false );
				Aopy_Catalogue::schedule_at( time() + self::retry_after( $result ) );
				return;
			}
			if ( 413 === $code ) {
				if ( $limit > 1 ) {
					$run['limit'] = (int) floor( $limit / 2 );
					update_option( Aopy_Catalogue::OPTION_RUN, $run, false );
					continue;
				}
				$batch['kept'] = $batch['consumed']; // One product Aopy cannot take: never sent, never removed.
				$kept          = array_slice( array_merge( $run['kept_ids'], $batch['kept'] ), 0, Aopy_Catalogue::KEPT_MAX + 1 );
				$run           = self::advance( $run, $batch, $kept, false );
				continue;
			}
			if ( Aopy_Api_Client::send_failed( $result ) ) {
				self::retry( $run, Aopy_Send_Result::rejection_detail( $result ) );
				return;
			}
			self::drop( Aopy_Send_Result::rejection_detail( $result ) );
			return;
		}
		update_option( Aopy_Catalogue::OPTION_RUN, $run, false );
		Aopy_Catalogue::schedule_at( time() ); // Budget spent: the next slice resumes at the cursor.
	}

	/**
	 * The wire body (contract v1 kind full, src/features/integrations/lib/
	 * woo-plugin-catalogue-contract.ts). No `deleted_ids` (changes batches only).
	 *
	 * @param array    $run
	 * @param array    $items
	 * @param int|null $total Products counted apart from the keyset; non-null = the last batch.
	 * @param int[]    $kept  Every id kept this pass; sent on the last batch only.
	 * @param string   $currency
	 * @return array
	 */
	public static function body( $run, $items, $total, $kept, $currency ) {
		$seq  = (int) $run['seq'] + 1;
		$last = null !== $total;
		return array(
			'v'              => Aopy_Catalogue::version(),
			'run_id'         => (string) $run['run_id'],
			'seq'            => $seq,
			'kind'           => 'full',
			'last'           => $last,
			'batch_count'    => $last ? $seq : null,
			'total_products' => $last ? (int) $total : null,
			'store'          => array( 'currency' => $currency ),
			'items'          => array_values( $items ),
			'kept_ids'       => $last ? array_map( 'strval', array_slice( $kept, 0, Aopy_Catalogue::KEPT_MAX ) ) : array(),
		);
	}

	/**
	 * @param int $after_id
	 * @param int $limit
	 * @return int[]|null Product ids after the cursor, ascending; null on a database error.
	 */
	public static function next_ids( $after_id, $limit ) {
		global $wpdb;
		list( $where, $args ) = self::where();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- keyset over post IDs; $where holds only placeholders, filled by prepare().
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE {$where} AND ID > %d ORDER BY ID ASC LIMIT %d", array_merge( $args, array( (int) $after_id, (int) $limit ) ) ) );
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		return array_map( 'intval', (array) $ids );
	}

	/** @return int|null Products the keyset walks, counted apart from it; null on a database error. */
	public static function count_products() {
		global $wpdb;
		list( $where, $args ) = self::where();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- same rule as next_ids(); $where holds only placeholders, filled by prepare().
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE {$where}", $args ) );
		if ( '' !== (string) $wpdb->last_error || null === $count ) {
			return null;
		}
		return (int) $count;
	}

	/** @return array { where SQL with placeholders, args }: products in any status WP_Query's `any` returns. */
	private static function where() {
		$hidden = function_exists( 'get_post_stati' ) ? array_values( (array) get_post_stati( array( 'exclude_from_search' => true ) ) ) : array();
		if ( array() === $hidden ) {
			$hidden = array( 'trash', 'auto-draft' );
		}
		$marks = implode( ', ', array_fill( 0, count( $hidden ), '%s' ) );
		return array( "post_type = %s AND post_status NOT IN ({$marks})", array_merge( array( 'product' ), $hidden ) );
	}

	/** Moves the cursor past $batch; $sent = Aopy accepted it, so its seq is used. */
	private static function advance( $run, $batch, $kept, $sent ) {
		if ( array() !== $batch['consumed'] ) {
			$run['after_id'] = max( (int) $run['after_id'], (int) max( $batch['consumed'] ) );
		}
		if ( $sent ) {
			$run['seq']   = (int) $run['seq'] + 1;
			$run['items'] = (int) $run['items'] + count( $batch['items'] );
		}
		$run['kept_ids'] = $kept;
		$run['attempts'] = 0;
		update_option( Aopy_Catalogue::OPTION_RUN, $run, false );
		return $run;
	}

	/** The pass reached its last batch and Aopy took it. */
	private static function complete() {
		delete_option( Aopy_Catalogue::OPTION_RUN );
		update_option( Aopy_Catalogue::OPTION_LAST_FULL, gmdate( 'c' ), false );
		self::next_pass_in_a_day();
	}

	/** The same batch again later, on the ladder; the pass is dropped after MAX_ATTEMPTS. */
	private static function retry( $run, $why ) {
		$run['attempts'] = (int) $run['attempts'] + 1;
		if ( $run['attempts'] >= Aopy_Catalogue::MAX_ATTEMPTS ) {
			self::drop( 'gave up after ' . Aopy_Catalogue::MAX_ATTEMPTS . ' attempts: ' . $why );
			return;
		}
		update_option( Aopy_Catalogue::OPTION_RUN, $run, false );
		$ladder = Aopy_Catalogue::RETRY_SECONDS;
		$delay  = $ladder[ min( $run['attempts'], count( $ladder ) ) - 1 ];
		Aopy_Catalogue::schedule_at( time() + Aopy_Commands_Poller::jitter( $delay, Aopy_Catalogue::RETRY_JITTER ) );
	}

	/**
	 * Abandons the pass without a last batch, so Aopy removes nothing.
	 *
	 * @param string $why
	 */
	private static function drop( $why ) {
		delete_option( Aopy_Catalogue::OPTION_RUN );
		Aopy_Api_Client::log_failure( Aopy_Catalogue::PATH, 'catalogue pass dropped: ' . $why );
		self::next_pass_in_a_day();
	}

	private static function next_pass_in_a_day() {
		$next_at = time() + Aopy_Catalogue::FULL_INTERVAL_SECONDS;
		update_option( Aopy_Catalogue::OPTION_NEXT_AT, $next_at, false );
		Aopy_Catalogue::schedule_at( $next_at );
	}

	/**
	 * @param array|WP_Error $result
	 * @return int Seconds to wait: the Retry-After header, else 60; at most a day.
	 */
	private static function retry_after( $result ) {
		$value = function_exists( 'wp_remote_retrieve_header' ) ? wp_remote_retrieve_header( $result, 'retry-after' ) : '';
		$secs  = ( is_string( $value ) && ctype_digit( $value ) ) ? (int) $value : Aopy_Catalogue::RETRY_AFTER_DEFAULT;
		return max( 1, min( $secs, Aopy_Catalogue::FULL_INTERVAL_SECONDS ) );
	}
}
