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
	const CONFIRMED   = 'confirmed';
	const WAITLISTED  = 'waitlisted';
	const CANCELLED   = 'cancelled';
	const MAX_GUESTS  = 5;
	const NOTE_LENGTH = 500;

	const NAME_LENGTH  = 200;
	const EMAIL_LENGTH = 254;

	const PROMOTE_HOOK = 'event_rsvp_promote_waitlist';

	/**
	 * Records a response. Seats are counted under a per-event lock, so two people can't take
	 * the last seat at the same moment. Over capacity, the response goes on the waiting list.
	 *
	 * @param int    $event_id Event post id.
	 * @param string $name     Name.
	 * @param string $email    Email.
	 * @param int    $guests   Extra people coming along.
	 * @param string $note     Optional message for the organisers (access needs, dietary).
	 * @return array{id:int,status:string,token:string,position:int}|\WP_Error The new
	 *         response with its one-time cancel token and, on the waiting list, its place
	 *         in line; or why it was refused.
	 */
	public static function respond( int $event_id, string $name, string $email, int $guests = 0, string $note = '' ) {
		global $wpdb;

		$name  = sanitize_text_field( $name );
		$email = strtolower( sanitize_email( $email ) );
		$note  = mb_substr( sanitize_textarea_field( $note ), 0, self::NOTE_LENGTH );
		// The lengths are the table's: $wpdb refuses a longer value without writing anything.
		if ( '' === $name || mb_strlen( $name ) > self::NAME_LENGTH || ! is_email( $email ) || strlen( $email ) > self::EMAIL_LENGTH ) {
			return new \WP_Error( 'rsvp_invalid', __( 'Please give your name and a valid email address.', 'event-rsvp' ), array( 'status' => 400 ) );
		}
		if ( $guests < 0 || $guests > self::MAX_GUESTS ) {
			/* translators: %d: maximum number of guests. */
			return new \WP_Error( 'rsvp_invalid', sprintf( __( 'You can bring up to %d guests.', 'event-rsvp' ), self::MAX_GUESTS ), array( 'status' => 400 ) );
		}
		if ( ! Event_Post_Type::is_open( $event_id ) ) {
			return new \WP_Error( 'rsvp_closed', __( 'RSVPs for this event are closed.', 'event-rsvp' ), array( 'status' => 409 ) );
		}

		$lock = self::lock_name( $event_id );
		if ( ! self::lock( $lock ) ) {
			return new \WP_Error( 'rsvp_busy', __( 'Lots of people are responding right now. Please try again.', 'event-rsvp' ), array( 'status' => 503 ) );
		}

		try {
			$table    = Schema::table();
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, status FROM {$table} WHERE event_id = %d AND email = %s", $event_id, $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $existing && self::CANCELLED !== $existing->status ) {
				return new \WP_Error(
					'rsvp_duplicate',
					__( 'You have already responded to this event.', 'event-rsvp' ),
					array(
						'status' => 409,
						'id'     => (int) $existing->id,
					)
				);
			}

			$capacity = Event_Post_Type::capacity( $event_id );
			$status   = ( $capacity > 0 && self::seats_taken( $event_id ) + 1 + $guests > $capacity ) ? self::WAITLISTED : self::CONFIRMED;
			$token    = wp_generate_password( 32, false );
			$row      = array(
				'event_id'      => $event_id,
				'name'          => $name,
				'email'         => $email,
				'guests'        => $guests,
				'status'        => $status,
				'token_hash'    => hash( 'sha256', $token ),
				'note'          => $note,
				'created_at'    => current_time( 'mysql', true ),
				'checked_in_at' => null,
			);

			if ( $existing ) {
				$saved = $wpdb->update( $table, $row, array( 'id' => $existing->id ) );
				$id    = (int) $existing->id;
			} else {
				$saved = $wpdb->insert( $table, $row );
				$id    = (int) $wpdb->insert_id;
			}
			if ( false === $saved ) { // Never tell someone they have a seat that isn't written down.
				return new \WP_Error( 'rsvp_not_saved', __( 'Your reply could not be saved. Please try again.', 'event-rsvp' ), array( 'status' => 500 ) );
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
			'id'       => $id,
			'status'   => $status,
			'token'    => $token,
			'position' => self::WAITLISTED === $status ? self::waitlist_position( $event_id, $id ) : 0,
		);
	}

	/**
	 * Place in the waiting list, 1 for the next in line; 0 if not waiting.
	 *
	 * @param int $event_id    Event post id.
	 * @param int $response_id Response id.
	 */
	public static function waitlist_position( int $event_id, int $response_id ): int {
		global $wpdb;
		$table = Schema::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT status, created_at FROM {$table} WHERE id = %d AND event_id = %d", $response_id, $event_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row || self::WAITLISTED !== $row->status ) {
			return 0;
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE event_id = %d AND status = %s AND (created_at < %s OR (created_at = %s AND id <= %d))", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$event_id,
				self::WAITLISTED,
				$row->created_at,
				$row->created_at,
				$response_id
			)
		);
	}

	/**
	 * One response of an event, or null.
	 *
	 * @param int $event_id    Event post id.
	 * @param int $response_id Response id.
	 */
	public static function find( int $event_id, int $response_id ): ?object {
		global $wpdb;
		$table = Schema::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT id, event_id, name, email, guests, status, note, created_at, checked_in_at FROM {$table} WHERE id = %d AND event_id = %d", $response_id, $event_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? $row : null;
	}

	/**
	 * Gives a response a new cancel token, for a guest who lost the first email. The
	 * old link stops working: only a hash is stored, so it can't be sent again.
	 *
	 * @param int $response_id Response id.
	 */
	public static function renew_token( int $response_id ): string {
		global $wpdb;
		$token = wp_generate_password( 32, false );
		$wpdb->update( Schema::table(), array( 'token_hash' => hash( 'sha256', $token ) ), array( 'id' => $response_id ) );
		return $token;
	}

	/**
	 * Marks a confirmed guest as arrived, or takes the mark off. A second check-in
	 * keeps the first time.
	 *
	 * @param int  $event_id    Event post id.
	 * @param int  $response_id Response id.
	 * @param bool $arrived     True to check in, false to undo.
	 * @return object|\WP_Error The updated response.
	 */
	public static function check_in( int $event_id, int $response_id, bool $arrived = true ) {
		global $wpdb;
		$row = self::find( $event_id, $response_id );
		if ( ! $row ) {
			return new \WP_Error( 'rsvp_not_found', __( 'That response was not found.', 'event-rsvp' ), array( 'status' => 404 ) );
		}
		if ( self::CONFIRMED !== $row->status ) {
			return new \WP_Error( 'rsvp_not_confirmed', __( 'Only confirmed guests can be checked in.', 'event-rsvp' ), array( 'status' => 409 ) );
		}
		if ( ( null === $row->checked_in_at ) === $arrived ) {
			$wpdb->update(
				Schema::table(),
				array( 'checked_in_at' => $arrived ? current_time( 'mysql', true ) : null ),
				array(
					'id'     => $response_id,
					'status' => self::CONFIRMED,
				)
			);
		}
		return self::find( $event_id, $response_id );
	}

	/**
	 * An organiser confirms someone from the waiting list, even if that goes over the
	 * seat limit (a bigger room, a no-show they expect).
	 *
	 * @param int $event_id    Event post id.
	 * @param int $response_id Response id.
	 * @return true|\WP_Error
	 */
	public static function confirm( int $event_id, int $response_id ) {
		global $wpdb;
		// The status is part of the update, so a guest who cancels at this moment stays cancelled.
		$confirmed = $wpdb->update(
			Schema::table(),
			array( 'status' => self::CONFIRMED ),
			array(
				'id'       => $response_id,
				'event_id' => $event_id,
				'status'   => self::WAITLISTED,
			)
		);
		if ( ! $confirmed ) {
			return new \WP_Error( 'rsvp_not_waiting', __( 'That response is not on the waiting list.', 'event-rsvp' ), array( 'status' => 409 ) );
		}
		do_action( 'event_rsvp_promoted', $response_id, $event_id );
		return true;
	}

	/**
	 * An organiser cancels a response; the freed seats go to the waiting list.
	 *
	 * @param int $event_id    Event post id.
	 * @param int $response_id Response id.
	 * @return true|\WP_Error
	 */
	public static function cancel_by_organiser( int $event_id, int $response_id ) {
		global $wpdb;
		$row = self::find( $event_id, $response_id );
		if ( ! $row || self::CANCELLED === $row->status ) {
			return new \WP_Error( 'rsvp_not_found', __( 'That response was not found.', 'event-rsvp' ), array( 'status' => 404 ) );
		}
		$wpdb->update(
			Schema::table(),
			array(
				'status'        => self::CANCELLED,
				'checked_in_at' => null,
			),
			array( 'id' => $response_id )
		);

		/**
		 * Fires after an organiser cancels someone's response.
		 *
		 * @param int $response_id Response id.
		 * @param int $event_id    Event post id.
		 */
		do_action( 'event_rsvp_cancelled_by_organiser', $response_id, $event_id );
		self::promote_waitlist( $event_id );
		return true;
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
				"UPDATE {$table} SET status = %s, checked_in_at = NULL WHERE event_id = %d AND token_hash = %s AND status <> %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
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
	 * Whether a token opens a response that can still be cancelled.
	 *
	 * @param int    $event_id Event post id.
	 * @param string $token    Token from the email.
	 */
	public static function can_cancel( int $event_id, string $token ): bool {
		global $wpdb;
		$table = Schema::table();
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE event_id = %d AND token_hash = %s AND status <> %s", $event_id, hash( 'sha256', $token ), self::CANCELLED ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Confirms waiting-list responses, oldest first, while seats remain. Once the event
	 * has started or is no longer published nobody is moved up, so nobody is told to come
	 * to something that is over; an organiser can still confirm people by hand.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function promote_waitlist( int $event_id ): void {
		global $wpdb;
		if ( ! Event_Post_Type::is_open( $event_id ) ) {
			return;
		}
		$capacity = Event_Post_Type::capacity( $event_id );
		$table    = Schema::table();
		$lock     = self::lock_name( $event_id );
		$promoted = array();
		if ( ! self::lock( $lock ) ) {
			// The freed seat must not be forgotten: WP-Cron tries again in a minute.
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::PROMOTE_HOOK, array( $event_id ) );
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
				$moved = $wpdb->update(
					$table,
					array( 'status' => self::CONFIRMED ),
					array(
						'id'     => $row->id,
						'status' => self::WAITLISTED, // Not if they cancelled since the list was read.
					)
				);
				if ( $moved ) {
					$taken     += $seats;
					$promoted[] = (int) $row->id;
				}
			}
		} finally {
			self::unlock( $lock );
		}
		// Emails go out after the lock is released: a slow mail server must not keep guests from replying.
		foreach ( $promoted as $id ) {
			do_action( 'event_rsvp_promoted', $id, $event_id );
		}
	}

	/**
	 * Deletes an event's responses, when the event itself is deleted for good.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function forget_event( int $event_id ): void {
		global $wpdb;
		$wpdb->delete( Schema::table(), array( 'event_id' => $event_id ) );
	}

	/**
	 * The lock for one event. MySQL's named locks are shared by the whole server, so the
	 * name carries the database and table too: another site there has an event 12 as well.
	 *
	 * @param int $event_id Event post id.
	 */
	private static function lock_name( int $event_id ): string {
		return 'event_rsvp_' . substr( md5( DB_NAME . '.' . Schema::table() ), 0, 16 ) . '_' . $event_id;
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
	 * Counts for display. Seats count guests; waitlisted and cancelled count responses.
	 *
	 * @param int $event_id Event post id.
	 * @return array{capacity:int,taken:int,remaining:int|null,waitlisted:int,checked_in:int,cancelled:int}
	 */
	public static function summary( int $event_id ): array {
		global $wpdb;
		$table    = Schema::table();
		$capacity = Event_Post_Type::capacity( $event_id );
		$taken    = self::seats_taken( $event_id );
		$counts   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT SUM(status = %s) AS waitlisted, SUM(status = %s) AS cancelled, COALESCE(SUM(CASE WHEN status = %s AND checked_in_at IS NOT NULL THEN 1 + guests ELSE 0 END), 0) AS checked_in FROM {$table} WHERE event_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::WAITLISTED,
				self::CANCELLED,
				self::CONFIRMED,
				$event_id
			)
		);
		return array(
			'capacity'   => $capacity,
			'taken'      => $taken,
			'remaining'  => $capacity > 0 ? max( 0, $capacity - $taken ) : null,
			'waitlisted' => (int) ( $counts->waitlisted ?? 0 ),
			'checked_in' => (int) ( $counts->checked_in ?? 0 ),
			'cancelled'  => (int) ( $counts->cancelled ?? 0 ),
		);
	}

	/**
	 * Responses for an event, for organisers, oldest first.
	 *
	 * @param int    $event_id Event post id.
	 * @param string $status   Only this status ('' for all).
	 * @param string $search   Only names or emails containing this.
	 * @return array<int, object>
	 */
	public static function responses( int $event_id, string $status = '', string $search = '' ): array {
		global $wpdb;
		$table = Schema::table();
		$where = $wpdb->prepare( 'event_id = %d', $event_id );
		if ( '' !== $status ) {
			$where .= $wpdb->prepare( ' AND status = %s', $status );
		}
		if ( '' !== $search ) {
			$like   = '%' . $wpdb->esc_like( $search ) . '%';
			$where .= $wpdb->prepare( ' AND (name LIKE %s OR email LIKE %s)', $like, $like );
		}
		return $wpdb->get_results( "SELECT id, name, email, guests, status, note, created_at, checked_in_at FROM {$table} WHERE {$where} ORDER BY created_at, id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- every part above is prepared.
	}
}
