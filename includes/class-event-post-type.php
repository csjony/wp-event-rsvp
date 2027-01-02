<?php
/**
 * The event post type and its fields.
 *
 * @package EventRsvp
 */

namespace EventRsvp;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the rsvp_event post type and its meta.
 */
class Event_Post_Type {
	const POST_TYPE = 'rsvp_event';

	/**
	 * Registers the post type and meta fields (shown in REST so the block editor can edit them).
	 */
	public static function register(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'       => array(
					'name'          => __( 'Events', 'event-rsvp' ),
					'singular_name' => __( 'Event', 'event-rsvp' ),
					'add_new_item'  => __( 'Add event', 'event-rsvp' ),
				),
				'public'       => true,
				'has_archive'  => true,
				'show_in_rest' => true,
				'menu_icon'    => 'dashicons-calendar-alt',
				'supports'     => array( 'title', 'editor', 'thumbnail', 'custom-fields' ),
				'rewrite'      => array( 'slug' => 'events' ),
			)
		);

		add_filter( 'rest_prepare_' . self::POST_TYPE, array( self::class, 'hide_protected_meta' ), 10, 2 );
		// Seats can also be added through the REST API or by another plugin's editor.
		add_action( 'rest_after_insert_' . self::POST_TYPE, static fn( \WP_Post $post ) => Rsvp_Service::promote_waitlist( $post->ID ) );
		// The guest list goes with the event when it's deleted for good, not when it's in the bin.
		add_action( 'deleted_post_' . self::POST_TYPE, array( Rsvp_Service::class, 'forget_event' ) );

		$meta = array(
			'_rsvp_starts_at' => array(
				'type'              => 'string',
				'sanitize_callback' => array( self::class, 'sanitize_datetime' ),
			),
			'_rsvp_capacity'  => array(
				'type'              => 'integer',
				'sanitize_callback' => 'absint',
			),
			'_rsvp_location'  => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'_rsvp_duration'  => array(
				'type'              => 'integer',
				'sanitize_callback' => array( self::class, 'sanitize_duration' ),
			),
		);
		foreach ( $meta as $key => $args ) {
			register_post_meta(
				self::POST_TYPE,
				$key,
				$args + array(
					'single'        => true,
					'show_in_rest'  => true,
					'auth_callback' => static fn( $allowed, $meta_key, $post_id ) => current_user_can( 'edit_post', $post_id ),
				)
			);
		}
	}

	/**
	 * Whether anyone may see the event: published, and its password given if it has one.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function is_public( int $event_id ): bool {
		$post = get_post( $event_id );
		return $post && self::POST_TYPE === $post->post_type && 'publish' === $post->post_status && ! post_password_required( $post );
	}

	/**
	 * The title as plain text, for emails and calendars: get_the_title() gives HTML, in
	 * which an apostrophe is "&#8217;".
	 *
	 * @param int $event_id Event post id.
	 */
	public static function plain_title( int $event_id ): string {
		return html_entity_decode( wp_strip_all_tags( get_the_title( $event_id ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Leaves the place and time out of the REST API for an event behind a password. Core
	 * hides the content of such a post, but not its meta.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @param \WP_Post          $post     Event.
	 */
	public static function hide_protected_meta( \WP_REST_Response $response, \WP_Post $post ): \WP_REST_Response {
		if ( '' !== $post->post_password && ! current_user_can( 'edit_post', $post->ID ) ) {
			$data = $response->get_data();
			unset( $data['meta'] );
			$response->set_data( $data );
		}
		return $response;
	}

	/**
	 * Keeps only a valid date and time, in UTC, stored as "Y-m-d H:i". Takes that
	 * format, the "Y-m-d\TH:i" a datetime-local input sends, and seconds on either.
	 *
	 * @param mixed $value Submitted value.
	 */
	public static function sanitize_datetime( $value ): string {
		$value = is_string( $value ) ? str_replace( 'T', ' ', trim( $value ) ) : '';
		$utc   = new \DateTimeZone( 'UTC' );
		foreach ( array( 'Y-m-d H:i', 'Y-m-d H:i:s' ) as $format ) {
			$date = \DateTimeImmutable::createFromFormat( '!' . $format, $value, $utc );
			if ( $date && $date->format( $format ) === $value ) { // PHP would turn 31 February into 3 March.
				return $date->format( 'Y-m-d H:i' );
			}
		}
		return '';
	}

	/**
	 * A date and time on the site's clock, as the editor's picker sends it, in UTC.
	 *
	 * @param string $value "Y-m-d\TH:i" in the site's time zone.
	 */
	public static function local_to_utc( string $value ): string {
		$clean = self::sanitize_datetime( $value );
		if ( '' === $clean ) {
			return '';
		}
		return ( new \DateTimeImmutable( $clean, wp_timezone() ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i' );
	}

	/**
	 * Length in minutes, from 15 minutes to two days.
	 *
	 * @param mixed $value Submitted value.
	 */
	public static function sanitize_duration( $value ): int {
		$minutes = absint( $value );
		return $minutes ? min( max( $minutes, 15 ), 2 * DAY_IN_SECONDS / MINUTE_IN_SECONDS ) : 0;
	}

	/**
	 * When the event starts, or null if no time is set.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function starts_at( int $event_id ): ?\DateTimeImmutable {
		$value = (string) get_post_meta( $event_id, '_rsvp_starts_at', true );
		if ( '' === $value ) {
			return null;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $value, new \DateTimeZone( 'UTC' ) );
		return $date ? $date : null;
	}

	/**
	 * How long the event lasts in minutes; two hours unless set.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function duration( int $event_id ): int {
		$minutes = (int) get_post_meta( $event_id, '_rsvp_duration', true );
		return $minutes > 0 ? $minutes : 120;
	}

	/**
	 * When the event ends, or null if no start time is set.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function ends_at( int $event_id ): ?\DateTimeImmutable {
		$start = self::starts_at( $event_id );
		return $start ? $start->modify( '+' . self::duration( $event_id ) . ' minutes' ) : null;
	}

	/**
	 * Location text.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function location( int $event_id ): string {
		return (string) get_post_meta( $event_id, '_rsvp_location', true );
	}

	/**
	 * Capacity for an event; 0 means no limit.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function capacity( int $event_id ): int {
		return (int) get_post_meta( $event_id, '_rsvp_capacity', true );
	}

	/**
	 * Whether RSVPs are still open: the event is published and hasn't started.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function is_open( int $event_id ): bool {
		$post = get_post( $event_id );
		if ( ! $post || self::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return false;
		}
		$starts = self::starts_at( $event_id );
		return null === $starts || $starts->getTimestamp() > time();
	}
}
