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
 * WHILE AOPY IS UNREACHABLE (1.11.0, R1-531): every answer that is not a 2xx
 * and not a 4xx Aopy marked `final` keeps the job on the retry ladder,
 * honouring Retry-After. A consent withdrawal is never given up after the
 * ladder: it is retried once a day for 30 days, because honouring it is a legal
 * duty. The queue holds at most 500 jobs and 5 MB; past that the oldest job
 * that is not a withdrawal is dropped. Withdrawals are bounded on their own
 * and never count toward those 500 (review M1, Aopy_Consent_Queue): none on an
 * install with no key, one pending per visitor, and at most MAX_CONSENT_JOBS
 * stored, with one log line per request past that. The ceiling counts the
 * withdrawal options really stored (job ids start with `w`, one indexed prefix
 * COUNT), never the index. One index option (job => size, withdrawal, visitor hash, created)
 * knows the order and the size without a database scan.
 *
 * Accepted races, by name (1.11.0 review), no lock on purpose:
 * - N1: two shoppers' requests writing the index at the same moment can lose
 *   one entry. A lost storefront job is not counted (a flood weakens the 500
 *   cap a little); it is still sent and deleted as usual. A lost withdrawal
 *   still counts toward the ceiling, because the ceiling reads the table.
 * - S3: a shopper's request can write back a stale index right after run()
 *   removed a delivered job, leaving a dead entry. When the index holds more
 *   withdrawals than the table, or at the ceiling, consent_denied() prunes
 *   dead and 30-day-old withdrawal entries once per request, so a dead entry
 *   never refuses a real withdrawal; until then it only inflates
 *   consent_waiting() on the settings screen.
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

	/** 1.11.0: job => array( 'b' => body bytes, 'c' => 1 for a consent withdrawal ), oldest first. */
	const INDEX_OPTION = 'aopy_send_queue_index';
	const MAX_JOBS     = 500;
	const MAX_BYTES    = 5242880; // 5 MB.

	/** How long a consent withdrawal is kept trying after the ladder, and how often. */
	const CONSENT_KEEP_SECONDS  = 2592000; // 30 days.
	const CONSENT_RETRY_SECONDS = 86400;

	/** Stored consent withdrawals at most, which cap() never evicts (Aopy_Consent_Queue). */
	const MAX_CONSENT_JOBS = Aopy_Consent_Queue::MAX_JOBS;

	/** 1.15.0: WoodMart price-tracker sign-ups (Aopy_Theme_Price_Tracker). */
	const PRICE_ALERT_PATH = '/api/track/plugin-price-alert';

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
	 * 1.15.0: queues a WoodMart price-tracker sign-up (Aopy_Theme_Price_Tracker)
	 * for /api/track/plugin-price-alert, built in the shopper's request.
	 *
	 * @param array $body
	 */
	public static function price_alert( $body ) {
		if ( ! self::available() ) {
			self::log_unavailable( self::PRICE_ALERT_PATH );
			return;
		}
		self::enqueue( self::PRICE_ALERT_PATH, $body );
	}

	/**
	 * Queues events for /api/track. Same arguments as the inline track() of
	 * 1.6.0; the body is built now, in the shopper's request.
	 *
	 * @param string $aid     Visitor id.
	 * @param array  $events  { event, properties[, eid, timestamp] } wire events.
	 * @param string $consent granted|denied|unknown.
	 * @param string|null $order_id The order whose checkout sends them (R1-875 N1), else null.
	 */
	public static function track( $aid, $events, $consent, $order_id = null ) {
		if ( ! self::available() ) {
			self::log_unavailable( '/api/track' );
			return;
		}
		Aopy_Consent_Withdrawal::note_sent( $aid, $consent );

		$now_ms = self::now_ms();
		foreach ( $events as $i => $event ) {
			if ( ! isset( $event['timestamp'] ) ) {
				$events[ $i ]['timestamp'] = $now_ms;
			}
			if ( ! isset( $event['eid'] ) ) {
				$events[ $i ]['eid'] = self::new_event_id();
			}
		}

		$envelope = Aopy_Api_Bodies::track_body( $aid, array(), $consent, $order_id );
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
	 * @param string|null $order_id The order whose checkout sends it (R1-875 N1), else null.
	 */
	public static function identify( $aid, $email, $extra, $consent, $order_id = null ) {
		if ( ! self::available() ) {
			self::log_unavailable( '/api/track/identify' );
			return;
		}
		Aopy_Consent_Withdrawal::note_sent( $aid, $consent );
		self::enqueue( '/api/track/identify', Aopy_Api_Bodies::identify_body( $aid, $email, $extra, $consent, $order_id ) );
	}

	/**
	 * Queues a consent withdrawal, built now. Queued at once rather than
	 * buffered: it has its own envelope (c = denied) and must never be merged
	 * into a batch that states anything else.
	 *
	 * @param string $aid
	 * @return bool Whether it was queued (false: no Action Scheduler, no key, or the ceiling).
	 */
	public static function consent_denied( $aid ) {
		if ( ! self::available() ) {
			self::log_unavailable( '/api/track' );
			return false;
		}
		// Security review 3: an older waiting withdrawal is restated, never folded into.
		if ( Aopy_Consent_Queue::restate( $aid ) ) {
			return true;
		}
		// Bounded (review M1): no key, or the ceiling (logged there).
		$aid_key = Aopy_Consent_Queue::admit( $aid );
		if ( null === $aid_key ) {
			return false;
		}
		$body = Aopy_Api_Bodies::consent_denied_body( $aid );
		foreach ( $body['events'] as $i => $event ) {
			$body['events'][ $i ]['eid'] = self::new_event_id();
		}
		return self::enqueue( '/api/track', $body, $aid_key );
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
	 * (anything but a 2xx or a `final` 4xx) it schedules itself again on the
	 * Aopy_Retry::BACKOFF_SECONDS ladder with the SAME stored body, waiting at
	 * least the answer's Retry-After; on success or a final rejection it deletes
	 * the body. After the ladder a storefront event is given up, a consent
	 * withdrawal is retried daily for 30 days.
	 *
	 * @param string $job Job id.
	 */
	public static function run( $job = '' ) {
		$job  = preg_replace( '/[^a-f0-9w]/', '', (string) $job );
		$name = self::OPTION_PREFIX . $job;
		$item = get_option( $name, null );
		if ( '' === $job || ! is_array( $item ) || empty( $item['path'] ) || ! isset( $item['body'] ) || ! is_array( $item['body'] ) ) {
			self::index_remove( $job );
			return;
		}
		$consent = self::holds_consent( $item );
		if ( ! isset( $item['created'] ) ) {
			$item['created'] = time(); // Queued by 1.10.x or older.
		}

		// Tracking switched off, or the key removed, since the event was
		// queued: the merchant's current choice wins over the queue -- except
		// for a withdrawal, which is kept (and still expires after 30 days).
		if ( ! get_option( 'aopy_tracking_enabled', true ) || ! Aopy_Api_Client::is_configured() ) {
			if ( $consent && ! self::consent_expired( $item ) ) {
				self::reschedule( $job, $name, $item, self::CONSENT_RETRY_SECONDS );
				return;
			}
			// A dropped price-tracker sign-up is a shopper's own request: its loss is logged, never silent.
			if ( self::PRICE_ALERT_PATH === $item['path'] ) {
				Aopy_Api_Client::log_failure( self::PRICE_ALERT_PATH, 'price tracker sign-up ' . $job . ' not sent: Aopy tracking is off or the plugin is not connected' );
			}
			self::drop( $job, $name );
			return;
		}

		// Security review 1: consent is re-checked when the job is sent, not only
		// when it was queued (a refused mode or a newer withdrawal drops it).
		if ( ! $consent && ! Aopy_Send_Gate::still_allowed( (string) $item['path'], $item['body'], (int) $item['created'] ) ) {
			self::drop( $job, $name );
			return;
		}

		$result = Aopy_Api_Client::deliver( (string) $item['path'], $item['body'] );

		// WITHDRAWAL RETRY BOUND (R1-869): the first send, then the 5 ladder
		// retries of Aopy_Retry::BACKOFF_SECONDS (5 min, 15 min, 1 h, 6 h, 24 h),
		// then one try a day (CONSENT_RETRY_SECONDS) until CONSENT_KEEP_SECONDS
		// (30 days) after it was queued: 35 tries, the last about 30 d 7 h after
		// it was queued (6 by 31 h, then 29 daily), longer gaps
		// only when Aopy asks (Retry-After). Dropped only after a 2xx or that
		// bound: a `final` 4xx keeps a withdrawal on the ladder too.
		if ( Aopy_Api_Client::send_failed( $result ) || ( $consent && Aopy_Api_Client::send_rejected( $result ) ) ) {
			$attempt = ( isset( $item['attempt'] ) ? (int) $item['attempt'] : 0 ) + 1;
			if ( $attempt <= count( Aopy_Retry::BACKOFF_SECONDS ) ) {
				$delay = Aopy_Retry::BACKOFF_SECONDS[ $attempt - 1 ];
			} elseif ( $consent && ! self::consent_expired( $item ) ) {
				$delay = self::CONSENT_RETRY_SECONDS;
			} else {
				Aopy_Api_Client::log_failure( (string) $item['path'], ( $consent ? 'consent withdrawal ' : 'queued send ' ) . $job . ': giving up after ' . $attempt . ' attempts' );
				self::drop( $job, $name );
				return;
			}
			$asked           = Aopy_Send_Result::retry_after( $result );
			$item['attempt'] = $attempt;
			self::reschedule( $job, $name, $item, null === $asked ? $delay : max( $delay, $asked ) );
			return;
		}

		// Delivered, or rejected with Aopy's `final` (post() already recorded
		// the rejection on the settings screen). Neither is retried.
		Aopy_Send_Gate::observe_answer( (string) $item['path'], $item['body'], $result );
		self::drop( $job, $name );
	}

	/** @return int Consent withdrawals still waiting for Aopy, for the settings screen. */
	public static function consent_waiting() {
		$count = 0;
		foreach ( self::index() as $entry ) {
			$count += empty( $entry['c'] ) ? 0 : 1;
		}
		return $count;
	}

	/**
	 * @param string $path
	 * @param array  $body
	 * @param string $consent_aid For a consent withdrawal, md5 of its aid (the dedup key); '' otherwise.
	 * @return bool Whether the job is stored and scheduled.
	 */
	private static function enqueue( $path, $body, $consent_aid = '' ) {
		$consent = '' !== $consent_aid;
		$job     = ( $consent ? Aopy_Consent_Queue::JOB_MARK : '' ) . str_replace( '-', '', wp_generate_uuid4() );
		$item    = array(
			'path'    => $path,
			'body'    => $body,
			'attempt' => 0,
			'created' => time(),
			'consent' => $consent,
		);
		if ( ! add_option( self::OPTION_PREFIX . $job, $item, '', 'no' ) ) {
			Aopy_Api_Client::log_failure( $path, 'could not store a queued send' );
			return false;
		}
		$index         = self::index();
		$index[ $job ] = array(
			'b' => strlen( (string) wp_json_encode( $body ) ),
			'c' => $consent ? 1 : 0,
		);
		if ( $consent ) {
			$index[ $job ]['a'] = $consent_aid;
			$index[ $job ]['t'] = $item['created'];
		} elseif ( in_array( $path, Aopy_Send_Gate::VISITOR_PATHS, true ) && isset( $body['aid'] ) && is_string( $body['aid'] ) ) {
			$index[ $job ]['v'] = md5( $body['aid'] ); // The visitor, so a deny can purge it.
		}
		$index = self::cap( $index );
		update_option( self::INDEX_OPTION, $index, false );
		if ( ! isset( $index[ $job ] ) ) {
			return false; // The cap dropped this job itself: nothing left to send.
		}
		// POSITIONAL args, matching run( $job ) -- see Aopy_Retry (I12).
		as_enqueue_async_action( self::HOOK, array( $job ), self::GROUP );
		return true;
	}

	/**
	 * Drops the oldest jobs that are not a consent withdrawal until the queue
	 * holds at most MAX_JOBS jobs and MAX_BYTES bytes. Only reached when Aopy
	 * has been unreachable for a while: a healthy queue is a few jobs.
	 *
	 * @param array $index
	 * @return array The index without the dropped jobs.
	 */
	private static function cap( $index ) {
		// Withdrawals have their own ceiling (MAX_CONSENT_JOBS), so they never
		// count here: a flood of them cannot starve storefront sends.
		$rows  = 0;
		$bytes = 0;
		foreach ( $index as $entry ) {
			if ( empty( $entry['c'] ) ) {
				$rows++;
				$bytes += isset( $entry['b'] ) ? (int) $entry['b'] : 0;
			}
		}
		$dropped = 0;
		foreach ( $index as $job => $entry ) {
			if ( $rows <= self::MAX_JOBS && $bytes <= self::MAX_BYTES ) {
				break;
			}
			if ( ! empty( $entry['c'] ) ) {
				continue;
			}
			delete_option( self::OPTION_PREFIX . $job );
			unset( $index[ $job ] );
			$rows--;
			$bytes -= isset( $entry['b'] ) ? (int) $entry['b'] : 0;
			$dropped++;
		}
		if ( $dropped > 0 ) {
			Aopy_Api_Client::log_failure( '/api/track', sprintf( 'Aopy unreachable and the send queue full: dropped the %d oldest storefront sends', $dropped ) );
		}
		return $index;
	}

	/** @return array The queue index, oldest job first. */
	private static function index() {
		$index = get_option( self::INDEX_OPTION, array() );
		return is_array( $index ) ? $index : array();
	}

	/** @param string $job */
	private static function index_remove( $job ) {
		$index = self::index();
		if ( isset( $index[ $job ] ) ) {
			unset( $index[ $job ] );
			update_option( self::INDEX_OPTION, $index, false );
		}
	}

	/**
	 * @param array $item
	 * @return bool A consent withdrawal: flagged since 1.11.0, or queued earlier with a body of only
	 *              consent_update events. A 1.14 cart job stating c=denied is NOT one (TRACKING A F1).
	 */
	private static function holds_consent( $item ) {
		if ( ! empty( $item['consent'] ) ) {
			return true;
		}
		if ( '/api/track' !== $item['path'] || ! isset( $item['body']['c'] ) || 'denied' !== $item['body']['c'] || empty( $item['body']['events'] ) || ! is_array( $item['body']['events'] ) ) {
			return false;
		}
		foreach ( $item['body']['events'] as $event ) {
			if ( ! is_array( $event ) || ! isset( $event['event'] ) || 'consent_update' !== $event['event'] ) {
				return false;
			}
		}
		return true;
	}

	/** @param array $item */
	private static function consent_expired( $item ) {
		return time() - (int) $item['created'] > self::CONSENT_KEEP_SECONDS;
	}

	/**
	 * @param string $job
	 * @param string $name
	 * @param array  $item
	 * @param int    $delay
	 */
	private static function reschedule( $job, $name, $item, $delay ) {
		update_option( $name, $item, false );
		as_schedule_single_action( time() + $delay, self::HOOK, array( $job ), self::GROUP );
	}

	/**
	 * @param string $job
	 * @param string $name
	 */
	private static function drop( $job, $name ) {
		delete_option( $name );
		self::index_remove( $job );
	}

	/** @return string An eid in the server's shape, [A-Za-z0-9:_.-]{8,64}. */
	public static function new_event_id() {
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
	/**
	 * Drops what this request buffered for these visitors (Aopy_Consent_Queue::purge_visitors).
	 *
	 * @param string[] $aids
	 */
	public static function forget_buffered( $aids ) {
		foreach ( self::$buffer as $key => $group ) {
			if ( isset( $group['body']['aid'] ) && in_array( $group['body']['aid'], $aids, true ) ) {
				unset( self::$buffer[ $key ] );
			}
		}
	}

	public static function reset_for_tests() {
		self::$buffer = array();
		Aopy_Consent_Queue::reset_for_tests();
	}
}
