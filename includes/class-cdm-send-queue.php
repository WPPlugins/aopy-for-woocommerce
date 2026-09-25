<?php
/**
 * class-cdm-send-queue.php
 *
 * Every send that starts in a SHOPPER'S request -- add-to-cart, checkout
 * started, a consent withdrawal -- is built here in that request and delivered
 * later from Action Scheduler. The shopper's request never waits on Aopy.
 *
 * WHY (R3-9, 1.6.1): until 1.6.0 each of those was a synchronous
 * wp_remote_post() with an 8 s timeout inside the request that added the item
 * or placed the order, so an Aopy slowdown added up to 8 s to every
 * add-to-cart on every store -- and a cart-recovery link restoring 20 items
 * made 20 of them in a row.
 *
 * WHAT IS READ WHEN: the body is BUILT in the shopper's request, because that
 * is the only place the shopper's consent (wp_has_consent reads their cookies)
 * and WooCommerce session exist. The Action Scheduler worker runs with no
 * shopper at all, so it only posts what was stored -- it never re-reads
 * consent. The envelope is therefore exactly what 1.6.0 sent inline.
 *
 * DEDUP ACROSS RETRIES: every event gets an `eid` and its own `timestamp`
 * when it is built. Both are stored with the body and re-sent byte for byte on
 * every retry, so Aopy's `web:<aid>:<eid>` event key collapses a retry that
 * raced a slow success onto one row, and a retry a day later is still filed
 * at the time the shopper acted.
 *
 * BATCHING: /api/track takes one visitor and 1..50 events per request. Events
 * built in one request for the same visitor and the same consent envelope are
 * buffered and queued at `shutdown` as one action per 50 events.
 *
 * STORAGE: the body lives in an autoload=no option, `aopy_sq_<job>`, and the
 * action carries only the job id. Action Scheduler refuses args longer than
 * 8,000 characters of JSON, which a checkout with many line items can exceed;
 * an option has no such limit and survives every retry unchanged. The option
 * is deleted when the send lands, is permanently rejected, or gives up.
 *
 * NO ACTION SCHEDULER (a WooCommerce install broken enough that its own
 * scheduled tasks are dead): storefront events are dropped with a log line,
 * never sent inline -- blocking the shopper is exactly what this class exists
 * to stop. The paid-order conversion has its own inline fallback in
 * Aopy_Retry::enqueue_order_send(), because a lost sale is worse than a slow
 * payment callback.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Send_Queue {

	const HOOK          = 'aopy_send_queued';
	const GROUP         = 'aopy';
	const OPTION_PREFIX = 'aopy_sq_';

	/** /api/track's batchSchema bound: events.max(50). */
	const MAX_EVENTS_PER_BATCH = 50;

	/** @var array envelope hash => { body, events } for this request. */
	private static $buffer = array();

	/** @var bool Whether flush() is hooked on shutdown for this request. */
	private static $flush_hooked = false;

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ), 10, 1 );
	}

	/** @return bool Whether Action Scheduler can take work. */
	public static function available() {
		return function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_schedule_single_action' );
	}

	/**
	 * Queues events for /api/track. Same arguments as the inline track() of
	 * 1.6.0; the body is built now, in the shopper's request.
	 *
	 * @param string $aid     Visitor id.
	 * @param array  $events  { event, properties[, eid, timestamp] } wire events.
	 * @param string $consent granted|denied|unknown.
	 */
	public static function track( $aid, $events, $consent ) {
		if ( ! self::available() ) {
			self::log_unavailable( '/api/track' );
			return;
		}

		$now_ms = self::now_ms();
		foreach ( $events as $i => $event ) {
			if ( ! isset( $event['timestamp'] ) ) {
				$events[ $i ]['timestamp'] = $now_ms;
			}
			if ( ! isset( $event['eid'] ) ) {
				$events[ $i ]['eid'] = self::new_event_id();
			}
		}

		$envelope = Aopy_Api_Client::track_body( $aid, array(), $consent );
		$key      = md5( (string) wp_json_encode( $envelope ) );
		if ( ! isset( self::$buffer[ $key ] ) ) {
			self::$buffer[ $key ] = array(
				'body'   => $envelope,
				'events' => array(),
			);
		}
		foreach ( $events as $event ) {
			self::$buffer[ $key ]['events'][] = $event;
		}

		if ( ! self::$flush_hooked ) {
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 1 );
			self::$flush_hooked = true;
		}
	}

	/**
	 * Queues an /api/track/identify call, built now.
	 *
	 * @param string $aid
	 * @param string $email
	 * @param array  $extra
	 * @param string $consent
	 */
	public static function identify( $aid, $email, $extra, $consent ) {
		if ( ! self::available() ) {
			self::log_unavailable( '/api/track/identify' );
			return;
		}
		self::enqueue( '/api/track/identify', Aopy_Api_Client::identify_body( $aid, $email, $extra, $consent ) );
	}

	/**
	 * Queues a consent withdrawal, built now. Queued at once rather than
	 * buffered: it has its own envelope (c = denied) and must never be merged
	 * into a batch that states anything else.
	 *
	 * @param string $aid
	 */
	public static function consent_denied( $aid ) {
		if ( ! self::available() ) {
			self::log_unavailable( '/api/track' );
			return;
		}
		$body = Aopy_Api_Client::consent_denied_body( $aid );
		foreach ( $body['events'] as $i => $event ) {
			$body['events'][ $i ]['eid'] = self::new_event_id();
		}
		self::enqueue( '/api/track', $body );
	}

	/**
	 * Queues everything track() buffered in this request, one action per 50
	 * events of one envelope. Hooked on `shutdown`, which WordPress fires at
	 * the end of every request, a fatal one included.
	 */
	public static function flush() {
		$buffer       = self::$buffer;
		self::$buffer = array();
		foreach ( $buffer as $group ) {
			foreach ( array_chunk( $group['events'], self::MAX_EVENTS_PER_BATCH ) as $chunk ) {
				$body           = $group['body'];
				$body['events'] = $chunk;
				self::enqueue( '/api/track', $body );
			}
		}
	}

	/**
	 * Action Scheduler callback: posts one stored body. On a retryable failure
	 * (transport error, 429, 5xx) it schedules itself again on the
	 * Aopy_Retry::BACKOFF_SECONDS ladder with the SAME stored body; on success,
	 * a permanent 4xx rejection or exhaustion it deletes the body.
	 *
	 * @param string $job Job id.
	 */
	public static function run( $job = '' ) {
		$job  = preg_replace( '/[^a-f0-9]/', '', (string) $job );
		$name = self::OPTION_PREFIX . $job;
		$item = get_option( $name, null );
		if ( '' === $job || ! is_array( $item ) || empty( $item['path'] ) || ! isset( $item['body'] ) || ! is_array( $item['body'] ) ) {
			return;
		}

		// Tracking switched off, or the key removed, since the event was
		// queued: the merchant's current choice wins over the queue.
		if ( ! get_option( 'aopy_tracking_enabled', true ) || ! Aopy_Api_Client::is_configured() ) {
			delete_option( $name );
			return;
		}

		$result = Aopy_Api_Client::deliver( (string) $item['path'], $item['body'] );

		if ( Aopy_Api_Client::send_failed( $result ) ) {
			$attempt = ( isset( $item['attempt'] ) ? (int) $item['attempt'] : 0 ) + 1;
			if ( $attempt > count( Aopy_Retry::BACKOFF_SECONDS ) ) {
				Aopy_Api_Client::log_failure( (string) $item['path'], 'queued send ' . $job . ': giving up after ' . $attempt . ' attempts' );
				delete_option( $name );
				return;
			}
			$item['attempt'] = $attempt;
			update_option( $name, $item, false );
			as_schedule_single_action( time() + Aopy_Retry::BACKOFF_SECONDS[ $attempt - 1 ], self::HOOK, array( $job ), self::GROUP );
			return;
		}

		// Delivered, or permanently rejected (post() already recorded the
		// rejection on the settings screen). Neither is retried.
		delete_option( $name );
	}

	/**
	 * @param string $path
	 * @param array  $body
	 */
	private static function enqueue( $path, $body ) {
		$job  = str_replace( '-', '', wp_generate_uuid4() );
		$item = array(
			'path'    => $path,
			'body'    => $body,
			'attempt' => 0,
		);
		if ( ! add_option( self::OPTION_PREFIX . $job, $item, '', 'no' ) ) {
			Aopy_Api_Client::log_failure( $path, 'could not store a queued send' );
			return;
		}
		// POSITIONAL args, matching run( $job ) -- see Aopy_Retry (I12).
		as_enqueue_async_action( self::HOOK, array( $job ), self::GROUP );
	}

	/** @return string An eid in the server's shape, [A-Za-z0-9:_.-]{8,64}. */
	private static function new_event_id() {
		return 'wc_' . str_replace( '-', '', wp_generate_uuid4() );
	}

	/** @return int Milliseconds since the epoch. */
	private static function now_ms() {
		return (int) round( microtime( true ) * 1000 );
	}

	/** @param string $path */
	private static function log_unavailable( $path ) {
		Aopy_Api_Client::log_failure( $path, 'Action Scheduler is unavailable; storefront event dropped rather than sent inside the shopper request' );
	}

	/** Test seam: forgets this request's buffer. */
	public static function reset_for_tests() {
		self::$buffer = array();
	}
}
