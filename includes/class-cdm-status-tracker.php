<?php
/**
 * class-cdm-status-tracker.php
 *
 * Reports an order's status change (cancelled, failed, refunded, completed, a
 * shop's own status) to Aopy's POST /api/track/order-status (1.12.0, R1-612).
 *
 * WHY: on a store Aopy reads through this plugin (its firewall blocks Aopy), the
 * order-confirm send was the only order call, so a cancelled or failed order
 * stayed a live sale in Aopy's revenue, ROAS and automations forever.
 *
 * ONLY FOR AN ORDER AOPY ALREADY HAS (`_aopy_tracking_sent`), so an unpaid order
 * WooCommerce auto-cancels never goes out, and only when Aopy said it reads this
 * store through the plugin: on a REST-path store Aopy reads statuses itself.
 *
 * The transition time is taken when the hook fires and travels in the Action
 * Scheduler args, so every retry sends the same time and Aopy's newest-wins
 * write keeps the right order. Only the sha256 of the order key is sent.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Status_Tracker {

	const PATH = '/api/track/order-status';

	/** Args ( order_id, status, occurred_ms, attempt ); the retry ladder reuses it. */
	const SEND_HOOK = 'aopy_status_send';
	/** The one-time heal pass, args (). */
	const HEAL_HOOK = 'aopy_status_heal';
	const GROUP     = 'aopy';

	/** `<prefix><status>` => the newest delivered transition time to that status, in ms. */
	const SENT_META_PREFIX = '_aopy_status_sent_';
	/** `<prefix><status>` => "<ms>|<reason>". */
	const REJECTED_META_PREFIX = '_aopy_status_rejected_';
	/** 'yes' while any status of the order is rejected, so the Resend list can query it. */
	const REJECTED_MARKER = '_aopy_status_rejected';

	const IGNORED_STATUSES = array( 'checkout-draft', 'auto-draft', 'draft', 'trash' );
	const DEAD_STATUSES    = array( 'cancelled', 'failed', 'refunded' );
	/** Statuses an order normally has when its confirm goes out; any other one is posted after it. */
	const CONFIRM_STATUSES = array( 'processing', 'completed' );

	const HEAL_DONE_OPTION  = 'aopy_status_heal_done';
	const HEAL_IDS_OPTION   = 'aopy_status_heal_ids';
	const HEAL_WAITS_OPTION = 'aopy_status_heal_waits';
	const HEAL_WINDOW       = 7776000; // 90 days.
	const HEAL_BATCH        = 50;
	const HEAL_MAX_ORDERS   = 1000;
	const HEAL_GAP_SECONDS  = 60;
	/** Daily re-checks while Aopy has not yet said how it reads this store. */
	const HEAL_MAX_WAITS = 7;

	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'handle_status_changed' ), 20, 4 );
		add_action( self::SEND_HOOK, array( __CLASS__, 'run_send' ), 10, 4 );
		add_action( self::HEAL_HOOK, array( __CLASS__, 'run_heal' ), 10, 0 );
	}

	/** @return bool Tracking on, a key saved, and Aopy reads this store through the plugin. */
	public static function enabled() {
		return get_option( 'aopy_tracking_enabled', true )
			&& Aopy_Api_Client::is_configured()
			&& 'plugin' === Aopy_Heartbeat::data_path();
	}

	/** @return int Now, in ms since the epoch. */
	public static function now_ms() {
		return (int) floor( microtime( true ) * 1000 );
	}

	/**
	 * @param int                 $order_id
	 * @param string              $from
	 * @param string              $to
	 * @param WC_Order|false|null $order
	 */
	public static function handle_status_changed( $order_id, $from = '', $to = '', $order = null ) {
		if ( ! self::enabled() ) {
			return;
		}
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		self::queue( $order, (string) $to, self::now_ms() );
	}

	/**
	 * Queues one status post, or sends it inline when Action Scheduler is missing
	 * (as the order send does: no scheduler means no retry either).
	 *
	 * @param WC_Order|false|null $order
	 * @param string              $status Woo status slug, with or without `wc-`.
	 * @param int                 $ms     When the order entered that status.
	 * @return bool Whether a post was queued or sent.
	 */
	public static function queue( $order, $status, $ms ) {
		$status = self::slug( $status );
		if ( '' === $status || ! $order instanceof WC_Order || ! self::enabled() || ! self::sendable( $order, $status, $ms ) ) {
			return false;
		}
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			self::send( $order, $status, $ms, 0 );
			return true;
		}
		$args = array( (int) $order->get_id(), $status, (int) $ms, 0 );
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::SEND_HOOK, $args, self::GROUP ) ) {
			return true;
		}
		as_enqueue_async_action( self::SEND_HOOK, $args, self::GROUP );
		return true;
	}

	/**
	 * Action Scheduler callback, first attempt and every retry.
	 *
	 * @param int    $order_id
	 * @param string $status
	 * @param int    $ms
	 * @param int    $attempt
	 */
	public static function run_send( $order_id = 0, $status = '', $ms = 0, $attempt = 0 ) {
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof WC_Order ) {
			self::send( $order, self::slug( (string) $status ), (int) $ms, (int) $attempt );
		}
	}

	/**
	 * @param WC_Order $order
	 * @param string   $status
	 * @param int      $ms
	 * @param int      $attempt
	 */
	private static function send( $order, $status, $ms, $attempt ) {
		if ( '' === $status || ! self::enabled() || ! self::sendable( $order, $status, $ms ) ) {
			return;
		}
		$result = Aopy_Api_Client::deliver( self::PATH, self::body( $order, $status, $ms ) );

		if ( Aopy_Api_Client::send_rejected( $result ) ) {
			self::mark_rejected( $order, $status, $ms, Aopy_Send_Result::rejection_detail( $result ) );
			return;
		}
		if ( Aopy_Api_Client::send_failed( $result ) ) {
			// order_not_found (the confirm is still on its way) and an old server's
			// HTML 404 are not final, so they climb the ladder like a 5xx.
			Aopy_Retry::schedule_status_retry( $order->get_id(), $status, $ms, $attempt, $result );
			return;
		}

		$order->update_meta_data( self::SENT_META_PREFIX . $status, (string) $ms );
		$rejected = self::rejected_ms( $order, $status );
		if ( null !== $rejected && $rejected <= $ms ) {
			$order->delete_meta_data( self::REJECTED_META_PREFIX . $status );
		}
		if ( ! self::has_rejected_status( $order ) ) {
			$order->delete_meta_data( self::REJECTED_MARKER );
		}
		$order->save();
	}

	/**
	 * @param WC_Order $order
	 * @param string   $status
	 * @param int      $ms
	 * @return bool Aopy has the order, the status is reportable, and no newer move to it was delivered.
	 */
	private static function sendable( $order, $status, $ms ) {
		if ( in_array( $status, self::IGNORED_STATUSES, true ) ) {
			return false;
		}
		if ( 'yes' !== $order->get_meta( Aopy_Order_Tracker::TRACKED_META_KEY, true ) ) {
			return false;
		}
		$sent = (string) $order->get_meta( self::SENT_META_PREFIX . $status, true );
		return '' === $sent || (int) $sent < (int) $ms;
	}

	/**
	 * The POST /api/track/order-status body; must match its `.strict()` schema.
	 *
	 * @param WC_Order $order
	 * @param string   $status
	 * @param int      $ms
	 * @return array
	 */
	private static function body( $order, $status, $ms ) {
		$body = array(
			'orderId'       => (string) $order->get_id(),
			'storeUrl'      => home_url(),
			'status'        => $status,
			'occurredAt'    => self::iso_ms( $ms ),
			'datePaid'      => self::iso( $order->get_date_paid() ),
			'dateCompleted' => self::iso( $order->get_date_completed() ),
		);
		$hash = self::order_key_sha256( $order );
		if ( null !== $hash ) {
			$body['orderKeySha256'] = $hash;
		}
		return $body;
	}

	/**
	 * @param WC_Order $order
	 * @return string|null sha256 hex of the order key; the raw key never leaves the shop.
	 */
	public static function order_key_sha256( $order ) {
		$key = method_exists( $order, 'get_order_key' ) ? (string) $order->get_order_key() : '';
		return '' === $key ? null : hash( 'sha256', $key );
	}

	/** @return string '' when not a status slug Aopy accepts. */
	private static function slug( $status ) {
		$status = strtolower( (string) $status );
		if ( 0 === strpos( $status, 'wc-' ) ) {
			$status = substr( $status, 3 );
		}
		return 1 === preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/', $status ) ? $status : '';
	}

	private static function iso_ms( $ms ) {
		$ms = (int) $ms;
		return gmdate( 'Y-m-d\TH:i:s', intdiv( $ms, 1000 ) ) . sprintf( '.%03dZ', $ms % 1000 );
	}

	/** @param DateTimeInterface|null $date */
	private static function iso( $date ) {
		return $date instanceof DateTimeInterface ? gmdate( 'Y-m-d\TH:i:s\Z', $date->getTimestamp() ) : null;
	}

	// =====================================================================
	// Rejected status posts: same shape as refunds since 1.11.0.
	// =====================================================================

	/**
	 * @param WC_Order $order
	 * @param string   $status
	 * @param int      $ms
	 * @param string   $detail
	 */
	public static function mark_rejected( $order, $status, $ms, $detail ) {
		$order->update_meta_data( self::REJECTED_META_PREFIX . $status, substr( (int) $ms . '|' . $detail, 0, 520 ) );
		$order->update_meta_data( self::REJECTED_MARKER, 'yes' );
		$order->save();
	}

	/** @return int|null The transition time stored with a rejection. */
	private static function rejected_ms( $order, $status ) {
		$value = (string) $order->get_meta( self::REJECTED_META_PREFIX . $status, true );
		return 1 === preg_match( '/^(\d+)\|/', $value, $m ) ? (int) $m[1] : null;
	}

	private static function has_rejected_status( $order ) {
		foreach ( $order->get_meta_data() as $meta ) {
			if ( 0 === strpos( (string) $meta->key, self::REJECTED_META_PREFIX ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Orders holding a rejected status post, newest first. Bounded like the other Resend lists.
	 *
	 * @param int $limit
	 * @return WC_Order[]
	 */
	public static function rejected_status_orders( $limit = 200 ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$orders = wc_get_orders(
			array(
				'limit'      => (int) $limit,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_key'   => self::REJECTED_MARKER, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => 'yes', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return is_array( $orders ) ? $orders : array();
	}

	/**
	 * Puts every rejected status post of the order back on its retry chain.
	 *
	 * @param WC_Order $order
	 * @return int Posts re-queued.
	 */
	public static function resend_rejected_for_order( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return 0;
		}
		$queue = array();
		foreach ( $order->get_meta_data() as $meta ) {
			$key = (string) $meta->key;
			if ( 0 !== strpos( $key, self::REJECTED_META_PREFIX ) ) {
				continue;
			}
			$status = self::slug( substr( $key, strlen( self::REJECTED_META_PREFIX ) ) );
			$ms     = self::rejected_ms( $order, $status );
			$order->delete_meta_data( $key );
			if ( '' !== $status && null !== $ms ) {
				$queue[ $status ] = $ms;
			}
		}
		$order->delete_meta_data( self::REJECTED_MARKER );
		$order->save();
		foreach ( $queue as $status => $ms ) {
			Aopy_Retry::schedule_status_retry( $order->get_id(), $status, $ms, 0 );
		}
		return count( $queue );
	}

	// =====================================================================
	// One-time heal pass (after the 1.12.0 update)
	// =====================================================================

	/**
	 * Orders cancelled, failed or refunded before this version existed stayed
	 * live in Aopy, and a plugin-path store is one Aopy cannot read. Called by
	 * Aopy_Retry::on_version_change(); a pass that finished never runs again.
	 */
	public static function schedule_heal() {
		if ( '1' === (string) get_option( self::HEAL_DONE_OPTION, '' ) ) {
			return;
		}
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		if ( as_has_scheduled_action( self::HEAL_HOOK, array(), self::GROUP ) ) {
			return;
		}
		as_enqueue_async_action( self::HEAL_HOOK, array(), self::GROUP );
	}

	/**
	 * One slice: queues at most HEAL_BATCH posts (each its own retry chain, so
	 * this action makes no HTTP call), then the next slice a minute later.
	 */
	public static function run_heal() {
		if ( '1' === (string) get_option( self::HEAL_DONE_OPTION, '' ) ) {
			return;
		}
		if ( ! get_option( 'aopy_tracking_enabled', true ) || ! Aopy_Api_Client::is_configured() || 'rest' === Aopy_Heartbeat::data_path() ) {
			// Nothing to send now. Not marked done: a later update looks again.
			self::reset_heal();
			return;
		}
		if ( null === Aopy_Heartbeat::data_path() ) {
			$waits = (int) get_option( self::HEAL_WAITS_OPTION, 0 ) + 1;
			if ( $waits > self::HEAL_MAX_WAITS ) {
				self::reset_heal();
				return;
			}
			update_option( self::HEAL_WAITS_OPTION, $waits, false );
			as_schedule_single_action( time() + DAY_IN_SECONDS, self::HEAL_HOOK, array(), self::GROUP );
			return;
		}

		$ids = get_option( self::HEAL_IDS_OPTION, null );
		if ( ! is_array( $ids ) ) {
			$ids = self::heal_candidates();
		}
		$batch = array_splice( $ids, 0, self::HEAL_BATCH );
		foreach ( $batch as $id ) {
			$order = wc_get_order( (int) $id );
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			// The status now, never the one the list was built from.
			$status = self::slug( (string) $order->get_status() );
			if ( in_array( $status, self::DEAD_STATUSES, true ) ) {
				self::queue( $order, $status, self::last_change_ms( $order ) );
			}
		}
		if ( array() === $ids ) {
			update_option( self::HEAL_DONE_OPTION, '1', false );
			self::reset_heal();
			return;
		}
		update_option( self::HEAL_IDS_OPTION, array_values( $ids ), false );
		as_schedule_single_action( time() + self::HEAL_GAP_SECONDS, self::HEAL_HOOK, array(), self::GROUP );
	}

	private static function reset_heal() {
		delete_option( self::HEAL_IDS_OPTION );
		delete_option( self::HEAL_WAITS_OPTION );
	}

	/**
	 * Ids only, one bounded query, read once and kept: paging by offset would
	 * skip orders as their status changes under it.
	 *
	 * @return int[]
	 */
	private static function heal_candidates() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$ids = wc_get_orders(
			array(
				'limit'         => self::HEAL_MAX_ORDERS,
				'return'        => 'ids',
				'orderby'       => 'date',
				'order'         => 'DESC',
				'status'        => array( 'wc-cancelled', 'wc-failed', 'wc-refunded' ),
				'date_modified' => '>' . ( time() - self::HEAL_WINDOW ),
				'meta_key'      => Aopy_Order_Tracker::TRACKED_META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'    => 'yes', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/** @return int The order's last change, in ms: the best known time of a status it took before 1.12.0. */
	private static function last_change_ms( $order ) {
		foreach ( array( $order->get_date_modified(), $order->get_date_created() ) as $date ) {
			if ( $date instanceof DateTimeInterface ) {
				return (int) $date->getTimestamp() * 1000;
			}
		}
		return self::now_ms();
	}
}
