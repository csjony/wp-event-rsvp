<?php
/**
 * Removes the plugin's tables and options when it's deleted (not when it's deactivated),
 * on every site of a network. The events stay: they are the site's own content.
 *
 * @package EventRsvp
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Cleans up the current site.
 */
function event_rsvp_uninstall_site(): void {
	global $wpdb;
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}event_rsvp_responses" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	delete_option( 'event_rsvp_db_version' );
	wp_unschedule_hook( 'event_rsvp_promote_waitlist' );
}

if ( is_multisite() ) {
	$event_rsvp_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $event_rsvp_sites as $event_rsvp_site ) {
		switch_to_blog( $event_rsvp_site );
		event_rsvp_uninstall_site();
		restore_current_blog();
	}
} else {
	event_rsvp_uninstall_site();
}
