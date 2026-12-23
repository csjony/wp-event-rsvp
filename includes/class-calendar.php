<?php
/**
 * "Add to calendar": an .ics download and a Google Calendar link.
 *
 * @package EventRsvp
 */

namespace EventRsvp;

defined( 'ABSPATH' ) || exit;

/**
 * Calendar files and links for an event.
 */
class Calendar {
	const ACTION = 'event_rsvp_ics';

	/**
	 * Serves the .ics file to anyone, signed in or not.
	 */
	public static function register(): void {
		add_action( 'admin_post_nopriv_' . self::ACTION, array( self::class, 'download' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'download' ) );
	}

	/**
	 * Link to the .ics file for an event.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function ics_url( int $event_id ): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'event_id' => $event_id,
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * A Google Calendar "add event" link, or '' when the event has no start time.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function google_url( int $event_id ): string {
		$start = Event_Post_Type::starts_at( $event_id );
		$end   = Event_Post_Type::ends_at( $event_id );
		if ( ! $start || ! $end ) {
			return '';
		}
		return add_query_arg(
			array(
				'action'   => 'TEMPLATE',
				'text'     => rawurlencode( wp_strip_all_tags( get_the_title( $event_id ) ) ),
				'dates'    => $start->format( 'Ymd\THis\Z' ) . '/' . $end->format( 'Ymd\THis\Z' ),
				'location' => rawurlencode( Event_Post_Type::location( $event_id ) ),
				'details'  => rawurlencode( (string) get_permalink( $event_id ) ),
			),
			'https://calendar.google.com/calendar/render'
		);
	}

	/**
	 * Sends the .ics file for a published event.
	 */
	public static function download(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public, read-only download.
		$event_id = isset( $_GET['event_id'] ) ? absint( $_GET['event_id'] ) : 0;
		$ics      = self::ics( $event_id );
		if ( '' === $ics ) {
			wp_die( esc_html__( 'Event not found.', 'event-rsvp' ), '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( get_post_field( 'post_name', $event_id ) . '.ics' ) . '"' );
		echo $ics; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- iCalendar text, escaped in ics().
		if ( apply_filters( 'event_rsvp_exit_after_redirect', true ) ) {
			exit;
		}
	}

	/**
	 * The iCalendar (RFC 5545) text for a published event with a start time, or ''.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function ics( int $event_id ): string {
		$post  = get_post( $event_id );
		$start = Event_Post_Type::starts_at( $event_id );
		$end   = Event_Post_Type::ends_at( $event_id );
		if ( ! $post || Event_Post_Type::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status || ! $start || ! $end ) {
			return '';
		}
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Event RSVP//WordPress//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'BEGIN:VEVENT',
			'UID:event-' . $event_id . '@' . $host,
			'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
			'DTSTART:' . $start->format( 'Ymd\THis\Z' ),
			'DTEND:' . $end->format( 'Ymd\THis\Z' ),
			'SUMMARY:' . self::text( get_the_title( $event_id ) ),
			'LOCATION:' . self::text( Event_Post_Type::location( $event_id ) ),
			'DESCRIPTION:' . self::text( wp_trim_words( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ), 60 ) . "\n\n" . get_permalink( $event_id ) ),
			'URL:' . self::text( (string) get_permalink( $event_id ) ),
			'END:VEVENT',
			'END:VCALENDAR',
		);
		return implode( "\r\n", array_map( array( self::class, 'fold' ), $lines ) ) . "\r\n";
	}

	/**
	 * Escapes a TEXT value: backslash, semicolon, comma and newlines.
	 *
	 * @param string $value Plain text.
	 */
	public static function text( string $value ): string {
		$value = html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES, 'UTF-8' );
		return str_replace( array( '\\', ';', ',', "\r\n", "\n" ), array( '\\\\', '\;', '\,', '\n', '\n' ), $value );
	}

	/**
	 * Folds a line at 75 octets without splitting a UTF-8 character.
	 *
	 * @param string $line One content line.
	 */
	public static function fold( string $line ): string {
		$out    = '';
		$limit  = 75; // Continuation lines start with a space, so they hold one octet less.
		$length = strlen( $line );
		while ( $length > $limit ) {
			$cut = $limit;
			while ( $cut > 0 && ( ord( $line[ $cut ] ) & 0xC0 ) === 0x80 ) {
				--$cut;
			}
			$out   .= substr( $line, 0, $cut ) . "\r\n ";
			$line   = substr( $line, $cut );
			$limit  = 74;
			$length = strlen( $line );
		}
		return $out . $line;
	}
}
