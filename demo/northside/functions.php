<?php
/**
 * Northside: the small classic theme the demo site wears. The plugin works
 * with any theme; this one only gives the made-up meetup group a face.
 *
 * @package EventRsvpDemo
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'after_setup_theme',
	static function (): void {
		add_theme_support( 'title-tag' );
		add_theme_support( 'html5', array( 'style', 'script' ) );
	}
);

add_action(
	'wp_enqueue_scripts',
	static function (): void {
		wp_enqueue_style( 'northside', get_stylesheet_uri(), array(), '1.0' );
	}
);

// The home page is the programme, soonest event first.
add_action(
	'pre_get_posts',
	static function ( \WP_Query $query ): void {
		if ( ! is_admin() && $query->is_main_query() && ( $query->is_home() || $query->is_post_type_archive( 'rsvp_event' ) ) ) {
			$query->set( 'post_type', 'rsvp_event' );
			$query->set( 'meta_key', '_rsvp_starts_at' );
			$query->set( 'orderby', 'meta_value' );
			$query->set( 'order', 'ASC' );
		}
	}
);

/**
 * The page's own details for an event: its cover, background tint and accent colour.
 *
 * @param string $slug Event slug.
 * @return array{cover: string, tint: string, accent: string}
 */
function northside_look( string $slug ): array {
	static $looks = null;
	if ( null === $looks ) {
		$looks = array_column( (array) wp_json_file_decode( __DIR__ . '/events.json', array( 'associative' => true ) ), null, 'slug' );
	}
	$known = isset( $looks[ $slug ] );
	return array(
		'cover'  => get_theme_file_uri( 'covers/' . ( $known ? $slug : 'community-code-night' ) . '.svg' ),
		'tint'   => $known ? $looks[ $slug ]['tint'] : '#e6e6fb',
		'accent' => $known ? $looks[ $slug ]['accent'] : '#4338ca',
	);
}
