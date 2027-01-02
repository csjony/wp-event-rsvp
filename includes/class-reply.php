<?php
/**
 * What happens when a visitor replies, from the form or the REST API.
 *
 * @package EventRsvp
 */

namespace EventRsvp;

defined( 'ABSPATH' ) || exit;

/**
 * The public side of a reply: limits, the service, then the email.
 */
class Reply {
	const PER_ADDRESS = 30;
	const WINDOW      = 10 * MINUTE_IN_SECONDS;

	/**
	 * Takes a visitor's reply and emails them. Someone who replied before gets their
	 * existing answer and a fresh email, not an error: it helps the guest who lost the
	 * first one, and doesn't tell a stranger outright that an address is on the list.
	 *
	 * @param int    $event_id Event post id.
	 * @param string $name     Name.
	 * @param string $email    Email.
	 * @param int    $guests   Extra people coming along.
	 * @param string $note     Optional message for the organisers.
	 * @return array{status:string,position:int,emailed:bool}|\WP_Error
	 */
	public static function from_visitor( int $event_id, string $name, string $email, int $guests, string $note ) {
		if ( ! Event_Post_Type::is_public( $event_id ) ) {
			return new \WP_Error( 'rsvp_closed', __( 'RSVPs for this event are closed.', 'event-rsvp' ), array( 'status' => 409 ) );
		}
		if ( ! self::within_limit() ) {
			return new \WP_Error( 'rsvp_too_many', __( 'Too many replies from your network. Please try again in a few minutes.', 'event-rsvp' ), array( 'status' => 429 ) );
		}

		$result = Rsvp_Service::respond( $event_id, $name, $email, $guests, $note );
		if ( ! is_wp_error( $result ) ) {
			set_transient( 'event_rsvp_mailed_' . $result['id'], 1, HOUR_IN_SECONDS );
			return array(
				'status'   => $result['status'],
				'position' => $result['position'],
				'emailed'  => Notifications::confirmation( $event_id, $result ),
			);
		}
		if ( 'rsvp_duplicate' !== $result->get_error_code() ) {
			return $result;
		}

		$id  = (int) $result->get_error_data()['id'];
		$row = Rsvp_Service::find( $event_id, $id );
		if ( ! $row ) {
			return $result;
		}
		$before = array(
			'id'       => $id,
			'status'   => $row->status,
			'position' => Rsvp_Service::waitlist_position( $event_id, $id ),
		);
		$mailed = true;
		// At most one of these an hour, so the form can't be used to fill someone's inbox.
		if ( ! get_transient( 'event_rsvp_mailed_' . $id ) ) {
			set_transient( 'event_rsvp_mailed_' . $id, 1, HOUR_IN_SECONDS );
			$mailed = Notifications::confirmation( $event_id, $before + array( 'token' => Rsvp_Service::renew_token( $id ) ), true );
		}
		return array(
			'status'   => $before['status'],
			'position' => $before['position'],
			'emailed'  => $mailed,
		);
	}

	/**
	 * Counts replies per network address, so a script can't fill every seat or send
	 * mail to thousands of people through the site.
	 */
	private static function within_limit(): bool {
		/**
		 * Replies allowed from one address in ten minutes; 0 for no limit.
		 *
		 * @param int $limit Default 30.
		 */
		$limit = (int) apply_filters( 'event_rsvp_replies_per_address', self::PER_ADDRESS );
		if ( $limit <= 0 ) {
			return true;
		}
		/**
		 * The visitor's address. Behind a proxy or CDN that the web server doesn't
		 * know about, REMOTE_ADDR is the proxy's: return the real one here.
		 *
		 * @param string $address REMOTE_ADDR.
		 */
		$address = (string) apply_filters( 'event_rsvp_visitor_address', isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );
		if ( '' === $address ) {
			return true;
		}
		// Ten-minute slots; the address itself is never stored.
		$key   = 'event_rsvp_n_' . substr( wp_hash( $address . '|' . intdiv( time(), self::WINDOW ) ), 0, 20 );
		$count = (int) get_transient( $key );
		set_transient( $key, $count + 1, self::WINDOW );
		return $count < $limit;
	}
}
