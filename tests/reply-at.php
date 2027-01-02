<?php
/**
 * One guest's reply at an exact moment, in a process of its own. Started by ConcurrencyTest.
 * Usage: php reply-at.php <event id> <email> <unix time>
 *
 * @package EventRsvp
 */

list( , $event, $email, $at ) = $argv;
$_SERVER['HTTP_HOST']         = 'example.org';
define( 'WP_INSTALLING', true ); // No cron, no update checks.
require __DIR__ . '/wp-tests-config.php';
require ABSPATH . 'wp-settings.php';
require_once dirname( __DIR__ ) . '/wp-event-rsvp.php';
EventRsvp\Event_Post_Type::register();

if ( microtime( true ) > (float) $at ) {
	exit( 'started too late' );
}
time_sleep_until( (float) $at );
$result = EventRsvp\Rsvp_Service::respond( (int) $event, 'Guest', $email );
echo is_wp_error( $result ) ? $result->get_error_code() : $result['status']; // phpcs:ignore WordPress.Security.EscapeOutput
