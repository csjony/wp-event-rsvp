<?php
/**
 * Demo data for the WordPress Playground demo: three upcoming events (one
 * tonight with people already checking in, one with seats left, one full with
 * a waiting list) and a past one. Loaded as a must-use plugin by the demo
 * blueprint only; it is not part of the plugin zip.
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
	$people = array( 'Amara Okafor', 'Ben Hughes', 'Chen Wei', 'Daniela Ruiz', 'Elif Kaya', 'Farid Haddad', 'Grace Park', 'Hugo Martin', 'Ines Silva', 'Jonas Berg', 'Kofi Mensah', 'Lena Fischer', 'Mateo Rossi', 'Nadia Petrova', 'Omar Siddiqui', 'Priya Nair', 'Quinn Murphy', 'Rosa Lindqvist', 'Sipho Dlamini', 'Tomás Ortega', 'Uma Varga', 'Victor Lam', 'Wren Taylor', 'Yusuf Demir', 'Zoe Adams', 'Aisha Bello', 'Bruno Costa', 'Clara Novak', 'Dev Malhotra', 'Emma Laurent' );
	$notes  = array(
		3  => 'Step-free access, please: I use a wheelchair.',
		7  => 'Vegetarian.',
		11 => 'Happy to help set up chairs.',
		16 => 'Could I bring my laptop for the pairing session?',
		21 => 'Gluten-free if possible.',
	);

	$events = array(
		array(
			'title'   => 'Lightning Talks: December',
			'slug'    => 'lightning-talks-december',
			'hours'   => 2,
			'seats'   => 45,
			'minutes' => 120,
			'where'   => 'Northside Library, Room 2, 4 Mill Lane, Manchester',
			'intro'   => 'Eight five-minute talks from the community, from shipping a first plugin to load-testing on a budget. Doors at 5:30.',
			'replies' => 27,
			'arrived' => 11,
		),
		array(
			'title'   => 'Community Code Night: Building with WordPress',
			'slug'    => 'community-code-night',
			'hours'   => 12 * 24,
			'seats'   => 24,
			'minutes' => 150,
			'where'   => 'The Workshop, 18 Canal Street, Manchester',
			'intro'   => 'An evening of short talks and pairing on real plugins: blocks, the REST API and testing. Pizza from 6 pm, talks from 6:30, then pairing until 8:30.',
			'replies' => 12,
			'arrived' => 0,
		),
		array(
			'title'   => 'Accessibility Clinic (small group)',
			'slug'    => 'accessibility-clinic',
			'hours'   => 20 * 24,
			'seats'   => 6,
			'minutes' => 90,
			'where'   => 'Online, the link comes by email',
			'intro'   => 'Bring a page you built and we review it together with a screen reader and a keyboard. Six seats, so there is a waiting list.',
			'replies' => 9,
			'arrived' => 0,
		),
	);

	$table = $wpdb->prefix . 'event_rsvp_responses';
	foreach ( $events as $n => $e ) {
		// Tonight's talks start in two hours; the others at 6 pm on their day.
		$start = gmdate( $e['hours'] > 24 ? 'Y-m-d 18:00' : 'Y-m-d H:00', time() + $e['hours'] * HOUR_IN_SECONDS );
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
		update_post_meta( $id, '_rsvp_starts_at', $start );
		update_post_meta( $id, '_rsvp_capacity', $e['seats'] );
		update_post_meta( $id, '_rsvp_duration', $e['minutes'] );
		update_post_meta( $id, '_rsvp_location', $e['where'] );

		for ( $i = 0; $i < $e['replies']; $i++ ) {
			$name     = $people[ ( $i + 7 * $n ) % count( $people ) ];
			$email    = strtolower( str_replace( array( ' ', 'á' ), array( '.', 'a' ), $name ) ) . '@example.com';
			$response = \EventRsvp\Rsvp_Service::respond( $id, $name, $email, array( 0, 1, 0, 0, 2, 0 )[ $i % 6 ], $notes[ $i ] ?? '' );
			if ( is_wp_error( $response ) ) {
				continue;
			}
			// Spread the replies over the past two weeks, oldest first.
			$ago = (int) ( ( $e['replies'] - $i ) * 13 * HOUR_IN_SECONDS / 1.7 );
			$wpdb->update( $table, array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $ago ) ), array( 'id' => $response['id'] ) );
			if ( $i < $e['arrived'] && 'confirmed' === $response['status'] ) {
				$wpdb->update( $table, array( 'checked_in_at' => gmdate( 'Y-m-d H:i:s', time() - ( 30 - 2 * $i ) * MINUTE_IN_SECONDS ) ), array( 'id' => $response['id'] ) );
			}
		}
		// Two people who can no longer come: their seats went to the waiting list.
		if ( 2 === $n ) {
			$first = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE event_id = %d ORDER BY id LIMIT 1", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			\EventRsvp\Rsvp_Service::cancel_by_organiser( $id, (int) $first );
		}
	}

	update_option( 'event_rsvp_demo_seeded', 1 );
	flush_rewrite_rules();
}

// Don't send the demo emails anywhere.
add_filter( 'pre_wp_mail', '__return_true' );
