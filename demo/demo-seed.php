<?php
/**
 * Demo data for the WordPress Playground demo: a talks night starting soon with
 * people already checking in, a code night with seats left and a full clinic
 * with a waiting list, all from the theme's events.json. Loaded as a must-use
 * plugin by the demo blueprint only; it is not part of the plugin zip.
 *
 * @package EventRsvp
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates the demo events and responses once.
 */
function event_rsvp_demo_seed(): void {
	global $wpdb;
	if ( get_option( 'event_rsvp_demo_seeded' ) ) {
		return;
	}

	// WordPress's own sample post and page have no place on the group's site.
	foreach ( get_posts(
		array(
			'post_type'   => array( 'post', 'page' ),
			'post_status' => 'any',
			'numberposts' => -1,
		)
	) as $sample ) {
		wp_delete_post( $sample->ID, true );
	}

	// Whenever the demo opens, it is a little after six in the evening at Northside.
	$offset = 18 - (int) gmdate( 'G' );
	update_option( 'timezone_string', '' );
	update_option( 'gmt_offset', $offset < -11 ? $offset + 24 : $offset );
	update_option( 'date_format', 'j F Y' );

	$events = wp_json_file_decode( get_theme_file_path( 'events.json' ), array( 'associative' => true ) );
	$table  = $wpdb->prefix . 'event_rsvp_responses';
	foreach ( $events as $e ) {
		$day = current_datetime()->modify( "+{$e['day']['after']} days" );
		while ( isset( $e['day']['weekday'] ) && (int) $day->format( 'w' ) !== $e['day']['weekday'] ) {
			$day = $day->modify( '+1 day' );
		}
		$start = $day->modify( $e['starts'] )->setTimezone( new DateTimeZone( 'UTC' ) );
		$id    = wp_insert_post(
			array(
				'post_type'    => 'rsvp_event',
				'post_status'  => 'publish',
				'post_title'   => $e['title'],
				'post_name'    => $e['slug'],
				'post_content' => '<!-- wp:paragraph --><p>' . esc_html( $e['intro'] ) . '</p><!-- /wp:paragraph -->'
					. '<!-- wp:event-rsvp/form /-->',
			)
		);
		update_post_meta( $id, '_rsvp_starts_at', $start->format( 'Y-m-d H:i' ) );
		update_post_meta( $id, '_rsvp_capacity', $e['seats'] );
		update_post_meta( $id, '_rsvp_duration', $e['minutes'] );
		update_post_meta( $id, '_rsvp_location', $e['where'] );

		$first = 0;
		foreach ( $e['replies'] as $i => $reply ) {
			$email    = strtolower( str_replace( ' ', '.', remove_accents( $reply['name'] ) ) ) . '@example.com';
			$response = \EventRsvp\Rsvp_Service::respond( $id, $reply['name'], $email, $reply['guests'], $reply['note'] ?? '' );
			if ( is_wp_error( $response ) ) {
				continue;
			}
			$first = $first ? $first : $response['id'];
			// Spread the replies over the past two weeks, oldest first, and arrivals over the past half hour.
			$ago = (int) ( ( count( $e['replies'] ) - $i ) * 12 * DAY_IN_SECONDS / count( $e['replies'] ) );
			$wpdb->update( $table, array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $ago ) ), array( 'id' => $response['id'] ) );
			if ( $i < $e['arrived'] ) {
				$wpdb->update( $table, array( 'checked_in_at' => gmdate( 'Y-m-d H:i:s', time() - ( 24 - 2 * $i ) * MINUTE_IN_SECONDS ) ), array( 'id' => $response['id'] ) );
			}
		}
		// Someone can no longer come: the seat goes to the first person waiting.
		if ( ! empty( $e['cancelled'] ) ) {
			\EventRsvp\Rsvp_Service::cancel_by_organiser( $id, $first );
		}
	}

	update_option( 'event_rsvp_demo_seeded', 1 );
	flush_rewrite_rules();
}

// Don't send the demo emails anywhere.
add_filter( 'pre_wp_mail', '__return_true' );
