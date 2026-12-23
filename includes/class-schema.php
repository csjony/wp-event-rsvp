<?php
/**
 * Database table for responses.
 *
 * @package EventRsvp
 */

namespace EventRsvp;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades the responses table.
 */
class Schema {
	const DB_VERSION = '2';
	const OPTION     = 'event_rsvp_db_version';

	/**
	 * The responses table name, with the site's prefix.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'event_rsvp_responses';
	}

	/**
	 * Creates or updates the table. dbDelta makes this safe to run more than once.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		// One response per email per event; the token is stored hashed. Version 2 added
		// the note and the check-in time; dbDelta adds the columns to an existing table.
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				event_id bigint(20) unsigned NOT NULL,
				name varchar(200) NOT NULL,
				email varchar(254) NOT NULL,
				guests tinyint(3) unsigned NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL,
				token_hash char(64) NOT NULL,
				note varchar(500) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				checked_in_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY event_email (event_id,email),
				KEY event_status (event_id,status)
			) {$charset};"
		);
		update_option( self::OPTION, self::DB_VERSION, false );
	}

	/**
	 * Runs install() after an update that changed the schema.
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( self::OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
	}
}
