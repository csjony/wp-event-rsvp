<?php
/**
 * Loads WordPress with the plugin active, on a real MySQL database.
 *
 * @package EventRsvp
 */

require dirname( __DIR__ ) . '/vendor/autoload.php';

putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' );
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );

$_tests_dir = getenv( 'WP_PHPUNIT__DIR' );
require_once $_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__ ) . '/wp-event-rsvp.php';
	}
);
tests_add_filter( 'setup_theme', array( 'EventRsvp\Schema', 'install' ) );

require $_tests_dir . '/includes/bootstrap.php';
