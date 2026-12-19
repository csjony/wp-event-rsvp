<?php
/**
 * Removes the plugin's table and option when it's deleted (not when it's deactivated).
 *
 * @package EventRsvp
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}event_rsvp_responses" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
delete_option( 'event_rsvp_db_version' );
