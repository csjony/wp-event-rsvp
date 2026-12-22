<?php
/**
 * RSVP rules: capacity, waiting list, cancellation.
 *
 * @package EventRsvp
 */

namespace EventRsvp;

defined( 'ABSPATH' ) || exit;

/**
 * Records and cancels responses.
 */
class Rsvp_Service {
	const CONFIRMED  = 'confirmed';
	const WAITLISTED = 'waitlisted';
	const CANCELLED  = 'cancelled';
	const MAX_GUESTS = 5;

	/**
	 * Records a response. Seats are counted under a per-event lock, so two people can't take
	 * the last seat at the same moment. Over capacity, the response goes on the waiting list.
	 *
	 * @param int    $event_id Event post id.
	 * @param string $name     Name.
	 * @param string $email    Email.
	 * @param int    $guests   Extra people coming along.
	 * @return array{id:int,status:string,token:string}|\WP_Error The new response with its
	 *         one-time cancel token, or why it was refused.
	 */
	public static function respond( int $event_id, string $name, string $email, int $guests = 0 ) {
		global $wpdb;

		$name  = sanitize_text_field( $name );
		$email = strtolower( sanitize_email( $email ) );
		if ( '' === $name || ! is_email( $email ) ) {
			return new \WP_Error( 'rsvp_invalid', __( 'Please give your name and a valid email address.', 'event-rsvp' ), array( 'status' => 400 ) );
		}
		if ( $guests < 0 || $guests > self::MAX_GUESTS ) {
			/* translators: %d: maximum number of guests. */
			return new \WP_Error( 'rsvp_invalid', sprintf( __( 'You can bring up to %d guests.', 'event-rsvp' ), self::MAX_GUESTS ), array( 'status' => 400 ) );
		}
		if ( ! Event_Post_Type::is_open( $event_id ) ) {
			return new \WP_Error( 'rsvp_closed', __( 'RSVPs for this event are closed.', 'event-rsvp' ), array( 'status' => 409 ) );
		}

		$lock = 'event_rsvp_' . $event_id;
		if ( ! self::lock( $lock ) ) {
			return new \WP_Error( 'rsvp_busy', __( 'Lots of people are responding right now. Please try again.', 'event-rsvp' ), array( 'status' => 503 ) );
		}

		try {
			$table    = Schema::table();
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, status FROM {$table} WHERE event_id = %d AND email = %s", $event_id, $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $existing && self::CANCELLED !== $existing->status ) {
				return new \WP_Error( 'rsvp_duplicate', __( 'You have already responded to this event.', 'event-rsvp' ), array( 'status' => 409 ) );
			}

			$capacity = Event_Post_Type::capacity( $event_id );
			$status   = ( $capacity > 0 && self::seats_taken( $event_id ) + 1 + $guests > $capacity ) ? self::WAITLISTED : self::CONFIRMED;
			$token    = wp_generate_password( 32, false );
			$row      = array(
				'event_id'   => $event_id,
				'name'       => $name,
				'email'      => $email,
				'guests'     => $guests,
				'status'     => $status,
				'token_hash' => hash( 'sha256', $token ),
				'created_at' => current_time( 'mysql', true ),
			);

			if ( $existing ) {
				$wpdb->update( $table, $row, array( 'id' => $existing->id ) );
				$id = (int) $existing->id;
			} else {
				$wpdb->insert( $table, $row );
				$id = (int) $wpdb->insert_id;
			}
		} finally {
			self::unlock( $lock );
		}

		/**
		 * Fires after a response is recorded, e.g. to send a confirmation email.
		 *
		 * @param int    $id       Response id.
		 * @param string $status   confirmed or waitlisted.
		 * @param int    $event_id Event post id.
		 */
		do_action( 'event_rsvp_recorded', $id, $status, $event_id );

		return array(
			'id'     => $id,
			'status' => $status,
			'token'  => $token,
		);
	}

	/**
	 * Cancels a response with its token, then moves people up from the waiting list.
	 *
	 * @param int    $event_id Event post id.
	 * @param string $token    Token returned when the response was made.
	 * @return true|\WP_Error
	 */
	public static function cancel( int $event_id, string $token ) {
		global $wpdb;
		$table = Schema::table();

		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s WHERE event_id = %d AND token_hash = %s AND status <> %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::CANCELLED,
				$event_id,
				hash( 'sha256', $token ),
				self::CANCELLED
			)
		);
		if ( ! $updated ) {
			return new \WP_Error( 'rsvp_not_found', __( 'That cancellation link is not valid.', 'event-rsvp' ), array( 'status' => 404 ) );
		}
		self::promote_waitlist( $event_id );
		return true;
	}

	/**
	 * Confirms waiting-list responses, oldest first, while seats remain.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function promote_waitlist( int $event_id ): void {
		global $wpdb;
		$capacity = Event_Post_Type::capacity( $event_id );
		$table    = Schema::table();
		$lock     = 'event_rsvp_' . $event_id;
		if ( ! self::lock( $lock ) ) {
			return;
		}
		try {
			$waiting = $wpdb->get_results( $wpdb->prepare( "SELECT id, guests FROM {$table} WHERE event_id = %d AND status = %s ORDER BY created_at, id", $event_id, self::WAITLISTED ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$taken   = self::seats_taken( $event_id );
			foreach ( $waiting as $row ) {
				$seats = 1 + (int) $row->guests;
				if ( $capacity > 0 && $taken + $seats > $capacity ) {
					continue; // A smaller party further down may still fit.
				}
				$wpdb->update( $table, array( 'status' => self::CONFIRMED ), array( 'id' => $row->id ) );
				$taken += $seats;
				do_action( 'event_rsvp_promoted', (int) $row->id, $event_id );
			}
		} finally {
			self::unlock( $lock );
		}
	}

	/**
	 * Takes the per-event lock that keeps two people from taking the last seat.
	 *
	 * On MySQL this is a named lock, not a transaction, so it also works inside
	 * WordPress's own test transactions. On SQLite (the official SQLite
	 * integration, used by WordPress Playground) writes are already serialised,
	 * so there is nothing to take.
	 *
	 * @param string $name Lock name.
	 */
	private static function lock( string $name ): bool {
		global $wpdb;
		if ( self::on_sqlite() ) {
			return true;
		}
		return 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) );
	}

	/**
	 * Releases a lock taken with lock().
	 *
	 * @param string $name Lock name.
	 */
	private static function unlock( string $name ): void {
		global $wpdb;
		if ( ! self::on_sqlite() ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/**
	 * Whether WordPress runs on the SQLite database integration.
	 */
	private static function on_sqlite(): bool {
		return defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE;
	}

	/**
	 * Seats taken by confirmed responses, counting guests.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function seats_taken( int $event_id ): int {
		global $wpdb;
		$table = Schema::table();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(1 + guests), 0) FROM {$table} WHERE event_id = %d AND status = %s", $event_id, self::CONFIRMED ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Counts for display.
	 *
	 * @param int $event_id Event post id.
	 * @return array{capacity:int,taken:int,remaining:int|null,waitlisted:int}
	 */
	public static function summary( int $event_id ): array {
		global $wpdb;
		$table    = Schema::table();
		$capacity = Event_Post_Type::capacity( $event_id );
		$taken    = self::seats_taken( $event_id );
		return array(
			'capacity'   => $capacity,
			'taken'      => $taken,
			'remaining'  => $capacity > 0 ? max( 0, $capacity - $taken ) : null,
			'waitlisted' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE event_id = %d AND status = %s", $event_id, self::WAITLISTED ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * All responses for an event, for organisers.
	 *
	 * @param int $event_id Event post id.
	 * @return array<int, object>
	 */
	public static function responses( int $event_id ): array {
		global $wpdb;
		$table = Schema::table();
		return $wpdb->get_results( $wpdb->prepare( "SELECT id, name, email, guests, status, created_at FROM {$table} WHERE event_id = %d ORDER BY created_at, id", $event_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
