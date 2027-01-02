<?php
/**
 * Emails to the people who respond.
 *
 * @package EventRsvp
 */

namespace EventRsvp;

defined( 'ABSPATH' ) || exit;

/**
 * Confirmation, waiting-list and "a seat opened" emails.
 */
class Notifications {

	/**
	 * Sends an email when someone moves up from the waiting list, or an organiser cancels them.
	 */
	public static function register(): void {
		add_action( 'event_rsvp_promoted', array( self::class, 'promoted' ), 10, 2 );
		add_action( 'event_rsvp_cancelled_by_organiser', array( self::class, 'cancelled' ), 10, 2 );
	}

	/**
	 * Emails the person their status, the event details and a cancel link.
	 *
	 * @param int   $event_id Event post id.
	 * @param array $response Result from Rsvp_Service::respond().
	 * @param bool  $again    Whether they had replied before.
	 * @return bool Whether WordPress could hand the email over.
	 */
	public static function confirmation( int $event_id, array $response, bool $again = false ): bool {
		$row = Rsvp_Service::find( $event_id, (int) $response['id'] );
		if ( ! $row ) {
			return false;
		}
		$title = Event_Post_Type::plain_title( $event_id );
		$link  = add_query_arg(
			array(
				'action'   => Form::CANCEL,
				'event_id' => $event_id,
				'token'    => $response['token'],
			),
			admin_url( 'admin-post.php' )
		);

		if ( Rsvp_Service::CONFIRMED === $response['status'] ) {
			/* translators: 1: first name, 2: event title. */
			$intro = sprintf( __( "Hi %1\$s, you're confirmed for %2\$s.", 'event-rsvp' ), self::first_name( $row->name ), $title );
		} else {
			/* translators: 1: first name, 2: event title, 3: place in the waiting list. */
			$intro = sprintf( __( "Hi %1\$s, %2\$s is full, so you're number %3\$d on the waiting list. We'll email you as soon as a seat opens.", 'event-rsvp' ), self::first_name( $row->name ), $title, (int) $response['position'] );
		}

		if ( $again ) {
			$intro .= "\n\n" . __( 'You had already replied, so this is that reply and nothing has changed. To change it, cancel with the link below and reply again. The link in the earlier email no longer works.', 'event-rsvp' );
		}

		$body = $intro . "\n\n" . self::details( $event_id, (int) $row->guests );
		/* translators: %s: cancel link. */
		$body .= "\n\n" . sprintf( __( 'Can no longer come? Cancel here, and your seat goes to the next person waiting: %s', 'event-rsvp' ), $link );
		/* translators: %s: event title. */
		return wp_mail( $row->email, sprintf( __( 'Your RSVP: %s', 'event-rsvp' ), $title ), $body );
	}

	/**
	 * Emails someone who just moved up from the waiting list.
	 *
	 * @param int $response_id Response id.
	 * @param int $event_id    Event post id.
	 */
	public static function promoted( int $response_id, int $event_id ): void {
		$row = Rsvp_Service::find( $event_id, $response_id );
		if ( ! $row ) {
			return;
		}
		$title = Event_Post_Type::plain_title( $event_id );
		/* translators: 1: first name, 2: event title. */
		$body  = sprintf( __( 'Good news, %1$s: a seat opened up and you are now confirmed for %2$s.', 'event-rsvp' ), self::first_name( $row->name ), $title );
		$body .= "\n\n" . self::details( $event_id, (int) $row->guests );
		$body .= "\n\n" . __( 'If your plans have changed, the cancel link in our last email to you still works.', 'event-rsvp' );
		/* translators: %s: event title. */
		wp_mail( $row->email, sprintf( __( "You're in: %s", 'event-rsvp' ), $title ), $body );
	}

	/**
	 * Tells someone that an organiser cancelled their response, unless the event is over.
	 *
	 * @param int $response_id Response id.
	 * @param int $event_id    Event post id.
	 */
	public static function cancelled( int $response_id, int $event_id ): void {
		$row = Rsvp_Service::find( $event_id, $response_id );
		if ( ! $row || ! Event_Post_Type::is_open( $event_id ) ) {
			return;
		}
		$title = Event_Post_Type::plain_title( $event_id );
		/* translators: 1: first name, 2: event title. */
		$body = sprintf( __( 'Hi %1$s, the organisers have cancelled your RSVP for %2$s, so there is no seat held for you.', 'event-rsvp' ), self::first_name( $row->name ), $title );
		/* translators: %s: event page. */
		$body .= "\n\n" . sprintf( __( 'Event page: %s', 'event-rsvp' ), get_permalink( $event_id ) );
		/* translators: %s: event title. */
		wp_mail( $row->email, sprintf( __( 'RSVP cancelled: %s', 'event-rsvp' ), $title ), $body );
	}

	/**
	 * When, where, party size and calendar link, one per line.
	 *
	 * @param int $event_id Event post id.
	 * @param int $guests   Guests on the response.
	 */
	private static function details( int $event_id, int $guests ): string {
		$lines = array();
		$start = Event_Post_Type::starts_at( $event_id );
		if ( $start ) {
			/* translators: %s: date and time. */
			$lines[] = sprintf( __( 'When: %s', 'event-rsvp' ), Form::when( $event_id ) );
		}
		$where = Event_Post_Type::location( $event_id );
		if ( '' !== $where ) {
			/* translators: %s: location. */
			$lines[] = sprintf( __( 'Where: %s', 'event-rsvp' ), $where );
		}
		/* translators: %d: people in the party. */
		$lines[] = sprintf( _n( 'Party: %d person', 'Party: %d people', 1 + $guests, 'event-rsvp' ), 1 + $guests );
		/* translators: %s: event page. */
		$lines[] = sprintf( __( 'Event page: %s', 'event-rsvp' ), get_permalink( $event_id ) );
		if ( $start && '' === (string) get_post_field( 'post_password', $event_id ) ) { // Behind a password the file needs the page's cookie.
			/* translators: %s: link to an .ics file. */
			$lines[] = sprintf( __( 'Add to your calendar: %s', 'event-rsvp' ), Calendar::ics_url( $event_id ) );
		}
		return implode( "\n", $lines );
	}

	/**
	 * The first word of a name, for a friendly greeting. Anyone can type an address that
	 * isn't theirs, so a "name" that looks like a link doesn't get into the email.
	 *
	 * @param string $name Full name.
	 */
	private static function first_name( string $name ): string {
		$parts = preg_split( '/\s+/', trim( $name ) );
		$first = $parts && '' !== $parts[0] ? $parts[0] : $name;
		return preg_match( '~[/:@]|\.\w~u', $first ) ? __( 'there', 'event-rsvp' ) : $first;
	}
}
