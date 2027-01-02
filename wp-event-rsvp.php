<?php
/**
 * Plugin Name:       Event RSVP
 * Description:       RSVPs for events: seat limits, a waiting list that moves up by itself, add-to-calendar links, an attendee list with check-in, a block, a shortcode and a REST API.
 * Version:           1.1.0
 * Requires at least: 6.6
 * Requires PHP:      8.1
 * Author:            Md. Jamshedul Hoque
 * License:           GPL-2.0-or-later
 * Text Domain:       event-rsvp
 *
 * @package EventRsvp
 */

defined( 'ABSPATH' ) || exit;

define( 'EVENT_RSVP_VERSION', '1.1.0' );
define( 'EVENT_RSVP_FILE', __FILE__ );
define( 'EVENT_RSVP_DIR', plugin_dir_path( __FILE__ ) );

require_once EVENT_RSVP_DIR . 'includes/class-schema.php';
require_once EVENT_RSVP_DIR . 'includes/class-event-post-type.php';
require_once EVENT_RSVP_DIR . 'includes/class-rsvp-service.php';
require_once EVENT_RSVP_DIR . 'includes/class-form.php';
require_once EVENT_RSVP_DIR . 'includes/class-calendar.php';
require_once EVENT_RSVP_DIR . 'includes/class-notifications.php';
require_once EVENT_RSVP_DIR . 'includes/class-reply.php';
require_once EVENT_RSVP_DIR . 'includes/class-privacy.php';
require_once EVENT_RSVP_DIR . 'includes/class-rest-controller.php';
require_once EVENT_RSVP_DIR . 'includes/class-admin.php';
require_once EVENT_RSVP_DIR . 'includes/class-attendees-page.php';

register_activation_hook( __FILE__, array( 'EventRsvp\Schema', 'install' ) );

add_action( 'plugins_loaded', array( 'EventRsvp\Schema', 'maybe_upgrade' ) );
add_action( 'init', array( 'EventRsvp\Event_Post_Type', 'register' ) );
add_action( 'init', array( 'EventRsvp\Form', 'register' ) );
add_action( 'init', array( 'EventRsvp\Calendar', 'register' ) );
add_action( 'init', array( 'EventRsvp\Notifications', 'register' ) );
add_action( 'init', array( 'EventRsvp\Attendees_Page', 'register' ) );
add_action( 'init', array( 'EventRsvp\Privacy', 'register' ) );
add_action( EventRsvp\Rsvp_Service::PROMOTE_HOOK, array( 'EventRsvp\Rsvp_Service', 'promote_waitlist' ) );
add_action( 'rest_api_init', array( 'EventRsvp\Rest_Controller', 'register_routes' ) );
add_action( 'admin_init', array( 'EventRsvp\Admin', 'register' ) );
