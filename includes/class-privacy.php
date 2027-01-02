<?php
/**
 * Personal data: WordPress's own export and erase requests, and the privacy policy.
 *
 * @package EventRsvp
 */

namespace EventRsvp;

defined( 'ABSPATH' ) || exit;

/**
 * Puts responses in Tools → Export and Erase Personal Data.
 */
class Privacy {
	const PER_PAGE = 100;

	/**
	 * Adds the exporter, the eraser and the suggested policy text.
	 */
	public static function register(): void {
		add_filter(
			'wp_privacy_personal_data_exporters',
			static fn( array $all ) => $all + array(
				'event-rsvp' => array(
					'exporter_friendly_name' => __( 'Event RSVPs', 'event-rsvp' ),
					'callback'               => array( self::class, 'export' ),
				),
			)
		);
		add_filter(
			'wp_privacy_personal_data_erasers',
			static fn( array $all ) => $all + array(
				'event-rsvp' => array(
					'eraser_friendly_name' => __( 'Event RSVPs', 'event-rsvp' ),
					'callback'             => array( self::class, 'erase' ),
				),
			)
		);
		add_action(
			'admin_init',
			static fn() => wp_add_privacy_policy_content(
				'Event RSVP',
				'<p>' . esc_html__( 'When you reply to an event we keep your name, email address, how many people you bring, any note you write, and when you replied and arrived. The organisers can see them. They are deleted with the event, or when you ask us to erase your data.', 'event-rsvp' ) . '</p>'
			)
		);
	}

	/**
	 * One page of a person's responses, in the shape WordPress asks for.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page, from 1.
	 */
	public static function export( string $email, int $page = 1 ): array {
		global $wpdb;
		$table = Schema::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE email = %s ORDER BY id LIMIT %d OFFSET %d", strtolower( $email ), self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$data  = array();
		foreach ( $rows as $r ) {
			$facts = array(
				__( 'Event', 'event-rsvp' )            => Event_Post_Type::plain_title( (int) $r->event_id ),
				__( 'Name', 'event-rsvp' )             => $r->name,
				__( 'Email', 'event-rsvp' )            => $r->email,
				__( 'Guests', 'event-rsvp' )           => $r->guests,
				__( 'Status', 'event-rsvp' )           => $r->status,
				__( 'Note', 'event-rsvp' )             => $r->note,
				__( 'Responded (UTC)', 'event-rsvp' )  => $r->created_at,
				__( 'Checked in (UTC)', 'event-rsvp' ) => (string) $r->checked_in_at,
			);
			$item  = array(
				'group_id'    => 'event-rsvp',
				'group_label' => __( 'Event RSVPs', 'event-rsvp' ),
				'item_id'     => 'event-rsvp-' . $r->id,
				'data'        => array(),
			);
			foreach ( array_filter( $facts, static fn( $v ) => '' !== $v ) as $name => $value ) {
				$item['data'][] = compact( 'name', 'value' );
			}
			$data[] = $item;
		}
		return array(
			'data' => $data,
			'done' => count( $rows ) < self::PER_PAGE,
		);
	}

	/**
	 * Deletes a person's responses. Seats they held go to the waiting list.
	 *
	 * @param string $email Email.
	 */
	public static function erase( string $email ): array {
		global $wpdb;
		$table   = Schema::table();
		$email   = strtolower( $email );
		$events  = $wpdb->get_col( $wpdb->prepare( "SELECT event_id FROM {$table} WHERE email = %s AND status = %s", $email, Rsvp_Service::CONFIRMED ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $wpdb->delete( $table, array( 'email' => $email ) );
		foreach ( $events as $event_id ) {
			Rsvp_Service::promote_waitlist( (int) $event_id );
		}
		return array(
			'items_removed'  => (bool) $deleted,
			'items_retained' => false === $deleted,
			'messages'       => false === $deleted ? array( __( 'The event replies could not be deleted.', 'event-rsvp' ) ) : array(),
			'done'           => true,
		);
	}
}
