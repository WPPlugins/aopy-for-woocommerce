<?php
/**
 * class-cdm-reviews-changes.php (1.10.2)
 *
 * The changed reviews of one slice, as two streams that back off apart, because a
 * merchant's takedown must never wait behind visitors' reviews:
 * - hides (state wait_until, attempts): reviews taken down, id + status only, first.
 * - live (state live_wait_until, live_attempts): published reviews, in full.
 * A 429, a 5xx or a refused batch closes only its own stream; the other goes on.
 * A review re-approved while its hide row waited moves to the live queue here, so a
 * hide batch can only be refused for a real contract skew.
 *
 * @internal Reached through Aopy_Reviews_Pass only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Reviews_Changes {

	/**
	 * @param float $deadline Clock value the slice must end by.
	 * @return int|string|null Next due time, Aopy_Reviews_Pass::OFF, or null when nothing waits.
	 */
	public static function step( $deadline ) {
		$option = Aopy_Reviews_Push::OPTION_CHANGES;
		$state  = Aopy_Reviews_Pass::state( get_option( $option, false ) );
		if ( ! Aopy_Reviews_Queue::pending() ) {
			delete_option( $option );
			return null;
		}
		while ( Aopy_Reviews_Pass::has_budget( $deadline ) ) {
			$hides_open = $state['wait_until'] <= time();
			$live_open  = $state['live_wait_until'] <= time();
			if ( ! $hides_open && ! $live_open ) {
				return min( $state['wait_until'], $state['live_wait_until'] );
			}
			$taken = Aopy_Reviews_Queue::take( $state['limit'], $hides_open, $live_open );
			if ( null === $taken ) {
				return Aopy_Reviews_Pass::retry( $option, $state, 'the changed reviews could not be read', null );
			}
			if ( array() === $taken ) {
				if ( ( $hides_open && $live_open ) || ! Aopy_Reviews_Queue::pending() ) {
					delete_option( $option );
					return null;
				}
				return $hides_open ? $state['live_wait_until'] : $state['wait_until'];
			}
			$field = Aopy_Reviews_Queue::is_hide_batch( $taken ) ? 'wait_until' : 'live_wait_until';
			$read  = Aopy_Reviews_Payload::items( Aopy_Reviews_Queue::ids_of( $taken ) );
			if ( null === $read ) {
				return Aopy_Reviews_Pass::retry( $option, $state, 'the changed reviews could not be read', null );
			}
			$items = $read['items'];
			if ( 'wait_until' === $field ) {
				$items = self::move_reapproved( $taken, $items );
			}
			if ( array() === $items ) {
				Aopy_Reviews_Queue::settle( $taken ); // None is a product review (any more), or all moved: nothing to send.
				continue;
			}
			$outcome = Aopy_Reviews_Pass::send( 'changes', $state, $option, $items, $deadline, $field );
			if ( 'ok' === $outcome ) {
				Aopy_Reviews_Queue::settle( $taken );
			} elseif ( 'refused' === $outcome ) {
				$state[ $field ] = time() + Aopy_Reviews_Push::REFUSED_WAIT_SECONDS;
				update_option( $option, $state, false );
			} elseif ( Aopy_Reviews_Pass::OFF === $outcome ) {
				return $outcome;
			} elseif ( 'budget' === $outcome ) {
				return time();
			}
			// 'shrunk', or the Unix time this stream may try again: the loop goes on with what is still open.
		}
		update_option( $option, $state, false );
		return time();
	}

	/**
	 * A hide row whose review is approved again: its live row first, then the hide
	 * row goes (by its stamp, so a newer hide stays). A crash between costs a resend.
	 *
	 * @param array $taken option name => stamp; moved rows are removed from it.
	 * @param array $items id => item.
	 * @return array The items left: only hides.
	 */
	private static function move_reapproved( &$taken, $items ) {
		$moved = array();
		foreach ( $items as $id => $item ) {
			if ( 'approved' === $item['status'] ) {
				$moved[] = (int) $id;
				unset( $items[ $id ] );
			}
		}
		if ( array() !== $moved ) {
			Aopy_Reviews_Queue::mark_live( $moved );
			$rows = array();
			foreach ( $moved as $id ) {
				$name          = Aopy_Reviews_Queue::HIDE_PREFIX . $id;
				$rows[ $name ] = $taken[ $name ];
				unset( $taken[ $name ] );
			}
			Aopy_Reviews_Queue::settle( $rows );
		}
		return $items;
	}
}
