<?php
/**
 * class-cdm-reviews-payload.php (1.10.2)
 *
 * Reads product reviews and shapes them as the review push contract v1 wants
 * (src/features/audience/reviews/lib/sources/woo-plugin-reviews-contract.ts):
 * a published review is a WooCommerce REST v3 review object cut to the fields
 * Aopy reads, each bounded to the contract's length (in UTF-16 units, as Aopy
 * counts them). A review that is held, spam, trashed or gone is a hide: its id
 * and status and nothing else. The contract is strict about both shapes.
 *
 * A product review is a comment of type `review` on a `product` post, the same
 * rule as WooCommerce's REST GET /products/reviews. Reads go straight to the
 * comments tables: a keyset on comment_ID for the full pass, and two queries
 * per batch (rows, then rating/verified meta), never one per review.
 *
 * @internal Reached through Aopy_Reviews_Push, Aopy_Reviews_Pass and Aopy_Reviews_Dirty only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Reviews_Payload {

	const REVIEW_MAX   = 20000;
	const REVIEWER_MAX = 200;
	const EMAIL_MAX    = 320;
	const PRODUCT_MAX  = 400;

	/** comment_approved => hide status; anything but '1' (post-trashed, a plugin's own) is hidden, trash if unnamed. */
	const HIDE_STATUSES = array(
		'0'            => 'hold',
		'spam'         => 'spam',
		'trash'        => 'trash',
		'post-trashed' => 'trash',
	);

	/**
	 * @param int $after_id
	 * @param int $limit
	 * @return int[]|null Approved product-review ids after the cursor, ascending; null on a database error.
	 */
	public static function next_ids( $after_id, $limit ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- keyset over comment IDs, filled by prepare().
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT c.comment_ID FROM {$wpdb->comments} c INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE p.post_type = %s AND c.comment_type = %s AND c.comment_approved = %s AND c.comment_ID > %d ORDER BY c.comment_ID ASC LIMIT %d", 'product', 'review', '1', (int) $after_id, (int) $limit ) );
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * @return int|null Approved product reviews with a rating of 1 to 5: what Aopy
	 *                  can publish (normalize.ts refuses any other), so the count
	 *                  compares with its own (the heartbeat's review_count). Null
	 *                  on a database error.
	 */
	public static function count_approved() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- same rule as next_ids(), filled by prepare().
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT c.comment_ID) FROM {$wpdb->comments} c INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID INNER JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = 'rating' AND m.meta_value IN ('1', '2', '3', '4', '5') WHERE p.post_type = %s AND c.comment_type = %s AND c.comment_approved = %s", 'product', 'review', '1' ) );
		if ( '' !== (string) $wpdb->last_error || null === $count ) {
			return null;
		}
		return (int) $count;
	}

	/**
	 * @param int $product_id
	 * @param int $limit
	 * @return int[]|null Approved reviews of one product, at most $limit; null on a database error.
	 */
	public static function approved_ids_of_product( $product_id, $limit ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded read on the comment_post_ID index, filled by prepare().
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_type = %s AND comment_approved = %s ORDER BY comment_ID ASC LIMIT %d", (int) $product_id, 'review', '1', (int) $limit ) );
		return '' !== (string) $wpdb->last_error ? null : array_map( 'intval', (array) $ids );
	}

	/**
	 * @param string $email
	 * @param int    $limit
	 * @return int[]|null Approved product reviews by this author, at most $limit; null on a database error.
	 */
	public static function approved_ids_of_email( $email, $limit ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded read on the comment_author_email index, filled by prepare().
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT c.comment_ID FROM {$wpdb->comments} c INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE c.comment_author_email = %s AND p.post_type = %s AND c.comment_type = %s AND c.comment_approved = %s ORDER BY c.comment_ID ASC LIMIT %d", $email, 'product', 'review', '1', (int) $limit ) );
		return '' !== (string) $wpdb->last_error ? null : array_map( 'intval', (array) $ids );
	}

	/**
	 * @param string $email
	 * @return bool Whether this author has a product review in any status; true on a database error, so the eraser never reports clean unread.
	 */
	public static function has_review_by_email( $email ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one row on the comment_author_email index, filled by prepare().
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT c.comment_ID FROM {$wpdb->comments} c INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE c.comment_author_email = %s AND p.post_type = %s AND c.comment_type = %s LIMIT 1", $email, 'product', 'review' ) );
		return null !== $found || '' !== (string) $wpdb->last_error;
	}

	/**
	 * @param int[] $ids
	 * @return array|null id => row (comment columns plus post_type, post_title) for the ids that still exist; null on a database error.
	 */
	public static function rows( $ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$marks = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $marks holds only %d placeholders, filled by prepare().
		$found = $wpdb->get_results( $wpdb->prepare( "SELECT c.comment_ID, c.comment_post_ID, c.comment_author, c.comment_author_email, c.comment_content, c.comment_approved, c.comment_date_gmt, c.comment_type, p.post_type, p.post_title FROM {$wpdb->comments} c LEFT JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE c.comment_ID IN ({$marks})", $ids ), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$out = array();
		foreach ( (array) $found as $row ) {
			$out[ (int) $row['comment_ID'] ] = $row;
		}
		return $out;
	}

	/**
	 * @param int[] $ids
	 * @return array|null id => { rating, verified } from comment meta; null on a database error.
	 */
	public static function meta( $ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$marks = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $marks holds only %d placeholders, filled by prepare().
		$found = $wpdb->get_results( $wpdb->prepare( "SELECT comment_id, meta_key, meta_value FROM {$wpdb->commentmeta} WHERE meta_key IN ('rating', 'verified') AND comment_id IN ({$marks})", $ids ), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$out = array();
		foreach ( (array) $found as $row ) {
			$out[ (int) $row['comment_id'] ][ (string) $row['meta_key'] ] = (string) $row['meta_value'];
		}
		return $out;
	}

	/** @return bool Whether a rows() row is a product review. */
	public static function is_review( $row ) {
		return is_array( $row ) && 'review' === (string) $row['comment_type'] && 'product' === (string) $row['post_type'];
	}

	/**
	 * The current state of each id, read as it is sent. An id whose row is gone
	 * was deleted: a trash hide. A row that is not a product review, or that cannot
	 * be read, is `missing` (nothing to send for it).
	 *
	 * @param int[] $ids
	 * @return array|null { items: id => item, missing: int[] }; null on a database error.
	 */
	public static function items( $ids ) {
		$rows = self::rows( $ids );
		if ( null === $rows ) {
			return null;
		}
		$published = array();
		foreach ( $rows as $id => $row ) {
			if ( '1' === (string) $row['comment_approved'] ) {
				$published[] = $id;
			}
		}
		$meta = self::meta( $published );
		if ( null === $meta ) {
			return null;
		}
		$items   = array();
		$missing = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( ! isset( $rows[ $id ] ) ) {
				$items[ $id ] = self::hide( $id, 'trash' );
			} elseif ( ! self::is_review( $rows[ $id ] ) ) {
				$missing[] = $id;
			} elseif ( '1' !== (string) $rows[ $id ]['comment_approved'] ) {
				$approved     = (string) $rows[ $id ]['comment_approved'];
				$items[ $id ] = self::hide( $id, isset( self::HIDE_STATUSES[ $approved ] ) ? self::HIDE_STATUSES[ $approved ] : 'trash' );
			} else {
				try {
					$items[ $id ] = self::item( $rows[ $id ], isset( $meta[ $id ] ) ? $meta[ $id ] : array() );
				} catch ( Throwable $e ) {
					Aopy_Api_Client::log_failure( Aopy_Reviews_Push::PATH, 'review ' . $id . ' could not be read: ' . $e->getMessage() );
					$missing[] = $id;
				}
			}
		}
		return array(
			'items'   => $items,
			'missing' => $missing,
		);
	}

	/** @return array A hide: the id and status, never the text, name or email. */
	private static function hide( $id, $status ) {
		return array(
			'id'     => (int) $id,
			'status' => $status,
		);
	}

	/**
	 * @param array $row
	 * @param array $meta
	 * @return array One published review, keys in contract order.
	 */
	private static function item( $row, $meta ) {
		$rating  = ( isset( $meta['rating'] ) && is_numeric( $meta['rating'] ) ) ? (int) $meta['rating'] : 0;
		$email   = (string) $row['comment_author_email'];
		$content = (string) $row['comment_content'];
		if ( '' !== $content && function_exists( 'wpautop' ) ) {
			$content = wpautop( $content ); // As REST v3 sends it in view context.
		}
		return array(
			'id'               => (int) $row['comment_ID'],
			'product_id'       => max( 0, (int) $row['comment_post_ID'] ),
			'product_name'     => self::text_or_null( (string) $row['post_title'], self::PRODUCT_MAX ),
			'status'           => 'approved',
			'reviewer'         => self::text_or_null( (string) $row['comment_author'], self::REVIEWER_MAX ),
			'reviewer_email'   => ( '' === $email || strlen( $email ) > self::EMAIL_MAX ) ? null : $email,
			'review'           => Aopy_Heartbeat::utf16_truncate( $content, self::REVIEW_MAX ),
			'rating'           => max( 0, min( 5, $rating ) ),
			'verified'         => isset( $meta['verified'] ) && '1' === $meta['verified'],
			'date_created_gmt' => self::gmt( (string) $row['comment_date_gmt'] ),
		);
	}

	/** @return string|null Bounded text; '' (or invalid UTF-8) is null. */
	private static function text_or_null( $value, $max ) {
		$out = Aopy_Heartbeat::utf16_truncate( $value, $max );
		return '' === $out ? null : $out;
	}

	/** @return string|null `Y-m-d\TH:i:s`, the form REST v3 dates take, or null for WordPress's zero date. */
	private static function gmt( $value ) {
		if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})$/', $value, $m ) || '0000-00-00' === $m[1] ) {
			return null;
		}
		return $m[1] . 'T' . $m[2];
	}
}
