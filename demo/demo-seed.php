<?php
/**
 * Demo data for the WordPress Playground demo: two upcoming events, one nearly
 * full and one with a waiting list. Loaded as a must-use plugin by the demo
 * blueprint only; it is not part of the plugin zip.
 *
 * @package EventRsvp
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates the demo events and responses once.
 */
function event_rsvp_demo_seed(): void {
	if ( get_option( 'event_rsvp_demo_seeded' ) ) {
		return;
	}
	$people = array( 'Amara Okafor', 'Ben Hughes', 'Chen Wei', 'Daniela Ruiz', 'Elif Kaya', 'Farid Haddad', 'Grace Park', 'Hugo Martin', 'Ines Silva', 'Jonas Berg', 'Kofi Mensah', 'Lena Fischer', 'Mateo Rossi', 'Nadia Petrova', 'Omar Siddiqui', 'Priya Nair' );

	$events = array(
		array(
			'title'    => 'Community Code Night: Building with WordPress',
			'slug'     => 'community-code-night',
			'days'     => 12,
			'seats'    => 24,
			'where'    => 'The Workshop, 18 Canal Street, Manchester',
			'intro'    => 'An evening of short talks and pairing on real plugins: blocks, the REST API and testing. Pizza from 6 pm, talks from 6:30.',
			'replies'  => 10,
		),
		array(
			'title'    => 'Accessibility Clinic (small group)',
			'slug'     => 'accessibility-clinic',
			'days'     => 20,
			'seats'    => 6,
			'where'    => 'Online, link sent by email',
			'intro'    => 'Bring a page you built and we review it together with a screen reader. Six seats, so there is a waiting list.',
			'replies'  => 8,
		),
	);

	foreach ( $events as $e ) {
		$start = gmdate( 'Y-m-d 18:00:00', time() + $e['days'] * DAY_IN_SECONDS );
		$id    = wp_insert_post(
			array(
				'post_type'    => 'rsvp_event',
				'post_status'  => 'publish',
				'post_title'   => $e['title'],
				'post_name'    => $e['slug'],
				'post_content' => '<!-- wp:paragraph --><p>' . esc_html( $e['intro'] ) . '</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p><strong>When:</strong> ' . esc_html( gmdate( 'l j F Y', strtotime( $start ) ) ) . ', 6 pm (UTC)<br><strong>Where:</strong> ' . esc_html( $e['where'] ) . '</p><!-- /wp:paragraph -->'
					. '<!-- wp:event-rsvp/form /-->',
			)
		);
		update_post_meta( $id, '_rsvp_starts_at', $start );
		update_post_meta( $id, '_rsvp_capacity', $e['seats'] );
		update_post_meta( $id, '_rsvp_location', $e['where'] );

		for ( $i = 0; $i < $e['replies']; $i++ ) {
			$name  = $people[ ( $i + $e['days'] ) % count( $people ) ];
			$email = strtolower( str_replace( ' ', '.', $name ) ) . '@example.com';
			\EventRsvp\Rsvp_Service::respond( $id, $name, $email, $i % 3 );
		}
	}

	update_option( 'event_rsvp_demo_seeded', 1 );
	flush_rewrite_rules();
}

// Don't send the demo confirmations anywhere.
add_filter( 'pre_wp_mail', '__return_true' );
