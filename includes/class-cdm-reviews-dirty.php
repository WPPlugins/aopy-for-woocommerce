<?php
/**
 * class-cdm-reviews-dirty.php (1.10.2)
 *
 * The hooks that notice a changed product review. A hook only records the id
 * (Aopy_Reviews_Queue) and wakes one Action Scheduler action 60 s out, so nothing
 * reaches Aopy inside a shopper's or a merchant's request. Each one is filtered
 * to product reviews, on a store Aopy reads through the plugin.
 *
 * A review, published: comment_post, edit_comment, transition_comment_status to
 * approved. Taken down: transition_comment_status away from approved (it covers
 * wp_set_comment_status, trash, spam and an edit that moves the status; it
 * carries the old status, so a review never public costs nothing) and
 * delete_comment (fires before the row goes).
 * Its product: trashing sets every review `post-trashed` by SQL with no comment
 * hook, so trashed_post_comments marks those that were approved (core hands over
 * their old statuses, no query); untrashed_post_comments marks them back. Deleting
 * a product fires delete_comment per review, `post-trashed` ones included.
 * Its author: a personal-data eraser updates the row with no hook. Ours runs first,
 * while the email still matches, and marks the published reviews, read again 60 s
 * later, once anonymised. A hidden one sends nothing more to Aopy. (WooCommerce 11.2
 * hides reviews from general comment queries, core's eraser included, so what is
 * sent is anonymised only if something else anonymised the review.)
 *
 * @internal Reached through Aopy_Reviews_Push only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Reviews_Dirty {

	public static function init() {
		add_action( 'comment_post', array( __CLASS__, 'on_comment_post' ), 10, 3 );
		add_action( 'edit_comment', array( __CLASS__, 'on_edit_comment' ), 10, 2 );
		add_action( 'transition_comment_status', array( __CLASS__, 'on_transition' ), 10, 3 );
		add_action( 'delete_comment', array( __CLASS__, 'on_delete_comment' ), 10, 2 );
		add_action( 'trashed_post_comments', array( __CLASS__, 'on_product_trashed' ), 10, 2 );
		add_action( 'untrashed_post_comments', array( __CLASS__, 'on_product_untrashed' ), 10, 1 );
		// Before core's comment eraser (priority 10): it blanks the email this one looks up.
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ), 5 );
	}

	/**
	 * @param int        $id
	 * @param int|string $approved 1, 0 or 'spam'.
	 * @param array      $data
	 */
	public static function on_comment_post( $id, $approved = 0, $data = array() ) {
		if ( 1 === (int) $approved && self::may_be_review( $data ) ) {
			self::guarded(
				function () use ( $id ) {
					self::mark_review( (int) $id, false );
				}
			);
		}
	}

	/**
	 * A hidden review edited sends nothing new: a hide carries no text.
	 *
	 * @param int   $id
	 * @param array $data
	 */
	public static function on_edit_comment( $id, $data = array() ) {
		if ( self::may_be_review( $data ) ) {
			self::guarded(
				function () use ( $id ) {
					$row = self::review_row( (int) $id );
					if ( null !== $row && '1' === (string) $row['comment_approved'] ) {
						self::record( array( (int) $id ), false );
					}
				}
			);
		}
	}

	/**
	 * @param string $new_status approved, unapproved, spam, trash, delete.
	 * @param string $old_status
	 * @param object $comment
	 */
	public static function on_transition( $new_status, $old_status, $comment = null ) {
		if ( 'delete' === $new_status || ! is_object( $comment ) || ! isset( $comment->comment_ID ) || ! self::may_be_review( $comment ) ) {
			return; // A delete is captured in delete_comment, before the row goes.
		}
		if ( 'approved' !== $new_status && 'approved' !== $old_status ) {
			return;
		}
		self::guarded(
			function () use ( $comment, $new_status ) {
				self::mark_review( (int) $comment->comment_ID, 'approved' !== $new_status );
			}
		);
	}

	/**
	 * @param int    $id
	 * @param object $comment
	 */
	public static function on_delete_comment( $id, $comment = null ) {
		if ( is_object( $comment ) && ! self::may_be_review( $comment ) ) {
			return;
		}
		self::guarded(
			function () use ( $id ) {
				$row = self::review_row( (int) $id );
				if ( null !== $row && self::was_public( $row ) ) {
					self::record( array( (int) $id ), true );
				}
			}
		);
	}

	/** A `post-trashed` row hides what it was: core keeps that in its product's meta until the product is gone. */
	private static function was_public( $row ) {
		if ( 'post-trashed' !== (string) $row['comment_approved'] ) {
			return '1' === (string) $row['comment_approved'];
		}
		$statuses = get_post_meta( (int) $row['comment_post_ID'], '_wp_trash_meta_comments_status', true );
		$id       = (int) $row['comment_ID'];
		return ! is_array( $statuses ) || ! isset( $statuses[ $id ] ) || '1' === (string) $statuses[ $id ];
	}

	/**
	 * @param int   $post_id
	 * @param array $statuses comment id => comment_approved before the trash.
	 */
	public static function on_product_trashed( $post_id, $statuses = array() ) {
		self::guarded(
			function () use ( $post_id, $statuses ) {
				if ( ! Aopy_Reviews_Push::collecting() || 'product' !== get_post_type( $post_id ) ) {
					return;
				}
				$ids = array_keys(
					array_filter(
						(array) $statuses,
						function ( $status ) {
							return '1' === (string) $status;
						}
					)
				);
				if ( array() !== $ids ) {
					self::record( $ids, true );
				}
			}
		);
	}

	/** @param int $post_id */
	public static function on_product_untrashed( $post_id ) {
		self::guarded(
			function () use ( $post_id ) {
				if ( Aopy_Reviews_Push::collecting() && 'product' === get_post_type( $post_id ) ) {
					self::record_bounded( Aopy_Reviews_Payload::approved_ids_of_product( (int) $post_id, Aopy_Reviews_Queue::LIVE_MAX + 1 ) );
				}
			}
		);
	}

	/**
	 * @param array $erasers
	 * @return array Ours first: core's blanks the email.
	 */
	public static function register_eraser( $erasers ) {
		return array(
			'aopy-reviews' => array(
				'eraser_friendly_name' => __( 'Aopy product reviews', 'aopy-for-woocommerce' ),
				'callback'             => array( __CLASS__, 'erase_personal_data' ),
			),
		) + (array) $erasers;
	}

	/**
	 * Erases nothing itself: it queues the published reviews, so Aopy receives them
	 * anonymised if something anonymises them, and it tells the admin what stays,
	 * so WordPress never reports clean while Aopy holds the name and the text. What
	 * the message says is what Aopy does: reviews_erase_contacts replaces the name
	 * only on reviews linked to the contact and keeps the text; there is no delete.
	 *
	 * @param string $email
	 * @return array The eraser answer WordPress expects.
	 */
	public static function erase_personal_data( $email ) {
		$retained = false;
		self::guarded(
			function () use ( $email, &$retained ) {
				if ( Aopy_Api_Client::is_configured() ) {
					$retained = Aopy_Reviews_Payload::has_review_by_email( (string) $email );
				}
				if ( Aopy_Reviews_Push::collecting() ) {
					self::record_bounded( Aopy_Reviews_Payload::approved_ids_of_email( (string) $email, Aopy_Reviews_Queue::LIVE_MAX + 1 ) );
				}
			}
		);
		return array(
			'items_removed'  => false,
			'items_retained' => $retained,
			'messages'       => $retained ? array( __( 'Aopy: this person has product reviews. They stay in this store, because WooCommerce keeps product reviews out of this eraser. Any copy in your Aopy account stays too, with the name shown and the review text. Erasing the contact in Aopy replaces the name only on reviews linked to that contact and keeps the text. To have a review removed from Aopy, contact Aopy support.', 'aopy-for-woocommerce' ) ) : array(),
			'done'           => true,
		);
	}

	/** A hook's bounded list of published reviews: more than the queue holds is a full pass. Null is a read error, logged. */
	private static function record_bounded( $ids ) {
		if ( null === $ids ) {
			Aopy_Api_Client::log_failure( Aopy_Reviews_Push::PATH, 'the reviews to send again could not be read' );
			return;
		}
		if ( count( $ids ) > Aopy_Reviews_Queue::LIVE_MAX ) {
			Aopy_Reviews_Queue::overflow();
			Aopy_Reviews_Push::wake();
			return;
		}
		if ( array() !== $ids ) {
			self::record( $ids, false );
		}
	}

	private static function mark_review( $id, $hide ) {
		if ( null !== self::review_row( $id ) ) {
			self::record( array( $id ), $hide );
		}
	}

	private static function record( $ids, $hide ) {
		if ( $hide ) {
			Aopy_Reviews_Queue::mark_hides( $ids );
		} else {
			Aopy_Reviews_Queue::mark_live( $ids );
		}
		Aopy_Reviews_Push::wake( $hide );
	}

	/** @return array|null The row, when this is a product review on a store that records changes. */
	private static function review_row( $id ) {
		if ( ! Aopy_Reviews_Push::collecting() ) {
			return null;
		}
		$rows = Aopy_Reviews_Payload::rows( array( $id ) );
		$row  = ( is_array( $rows ) && isset( $rows[ $id ] ) ) ? $rows[ $id ] : null;
		return Aopy_Reviews_Payload::is_review( $row ) ? $row : null;
	}

	/**
	 * Cheap pre-filter on what a hook hands over: a comment that says it is not
	 * a review is never read from the database.
	 *
	 * @param array|object $data
	 * @return bool
	 */
	private static function may_be_review( $data ) {
		$type = null;
		if ( is_array( $data ) && isset( $data['comment_type'] ) ) {
			$type = $data['comment_type'];
		} elseif ( is_object( $data ) && isset( $data->comment_type ) ) {
			$type = $data->comment_type;
		}
		return null === $type || 'review' === (string) $type;
	}

	/** A hook never breaks the merchant's save. */
	private static function guarded( $fn ) {
		try {
			$fn();
		} catch ( Throwable $e ) {
			Aopy_Api_Client::log_failure( Aopy_Reviews_Push::PATH, 'a review change could not be recorded: ' . $e->getMessage() );
		}
	}
}
