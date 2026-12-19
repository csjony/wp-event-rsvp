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
	 * Keeps only a valid "Y-m-d H:i" date and time, in UTC.
	 *
	 * @param mixed $value Submitted value.
	 */
	public static function sanitize_datetime( $value ): string {
		$value = is_string( $value ) ? trim( $value ) : '';
		$date  = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $value, new \DateTimeZone( 'UTC' ) );
		return $date ? $date->format( 'Y-m-d H:i' ) : '';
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
		$starts = (string) get_post_meta( $event_id, '_rsvp_starts_at', true );
		return '' === $starts || strtotime( $starts . ' UTC' ) > time();
	}
}
