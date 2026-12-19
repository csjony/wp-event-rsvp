<?php
/**
 * Admin screens: the event fields and a CSV export of responses.
 *
 * @package EventRsvp
 */

namespace EventRsvp;

defined( 'ABSPATH' ) || exit;

/**
 * Meta box, list column and export.
 */
class Admin {
	const EXPORT = 'event_rsvp_export';

	/**
	 * Hooks the admin parts.
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes_' . Event_Post_Type::POST_TYPE, array( self::class, 'add_meta_box' ) );
		add_action( 'save_post_' . Event_Post_Type::POST_TYPE, array( self::class, 'save' ) );
		add_filter( 'manage_' . Event_Post_Type::POST_TYPE . '_posts_columns', array( self::class, 'columns' ) );
		add_action( 'manage_' . Event_Post_Type::POST_TYPE . '_posts_custom_column', array( self::class, 'column' ), 10, 2 );
		add_action( 'admin_post_' . self::EXPORT, array( self::class, 'export' ) );
	}

	/**
	 * Adds the details box to the event editor.
	 */
	public static function add_meta_box(): void {
		add_meta_box( 'event-rsvp-details', __( 'Event details', 'event-rsvp' ), array( self::class, 'meta_box' ), null, 'side' );
	}

	/**
	 * Prints the details box.
	 *
	 * @param \WP_Post $post Event.
	 */
	public static function meta_box( \WP_Post $post ): void {
		wp_nonce_field( 'event_rsvp_save_' . $post->ID, '_rsvp_meta_nonce' );
		$fields = array(
			'_rsvp_starts_at' => __( 'Starts (UTC, YYYY-MM-DD HH:MM)', 'event-rsvp' ),
			'_rsvp_capacity'  => __( 'Seats (0 for no limit)', 'event-rsvp' ),
			'_rsvp_location'  => __( 'Location', 'event-rsvp' ),
		);
		foreach ( $fields as $key => $label ) {
			printf(
				'<p><label>%s<br><input class="widefat" name="%s" value="%s"></label></p>',
				esc_html( $label ),
				esc_attr( $key ),
				esc_attr( (string) get_post_meta( $post->ID, $key, true ) )
			);
		}
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::EXPORT . '&event_id=' . $post->ID ), self::EXPORT . '_' . $post->ID );
		printf( '<p><a href="%s">%s</a></p>', esc_url( $url ), esc_html__( 'Download responses (CSV)', 'event-rsvp' ) );
	}

	/**
	 * Saves the details box.
	 *
	 * @param int $post_id Event id.
	 */
	public static function save( int $post_id ): void {
		$nonce = isset( $_POST['_rsvp_meta_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_rsvp_meta_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'event_rsvp_save_' . $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		foreach ( array( '_rsvp_starts_at', '_rsvp_capacity', '_rsvp_location' ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				// Sanitised by the callbacks given to register_post_meta().
				update_post_meta( $post_id, $key, wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				if ( '_rsvp_capacity' === $key ) {
					Rsvp_Service::promote_waitlist( $post_id ); // More seats may let people in.
				}
			}
		}
	}

	/**
	 * Adds an RSVPs column to the events list.
	 *
	 * @param array $columns Columns.
	 */
	public static function columns( array $columns ): array {
		$columns['rsvps'] = __( 'RSVPs', 'event-rsvp' );
		return $columns;
	}

	/**
	 * Prints the RSVPs column.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Event id.
	 */
	public static function column( string $column, int $post_id ): void {
		if ( 'rsvps' !== $column ) {
			return;
		}
		$s = Rsvp_Service::summary( $post_id );
		/* translators: 1: seats taken, 2: capacity or ∞, 3: people waiting. */
		echo esc_html( sprintf( __( '%1$d / %2$s, %3$d waiting', 'event-rsvp' ), $s['taken'], $s['capacity'] ? (string) $s['capacity'] : '∞', $s['waitlisted'] ) );
	}

	/**
	 * Streams responses as CSV for organisers.
	 */
	public static function export(): void {
		$event_id = isset( $_GET['event_id'] ) ? absint( $_GET['event_id'] ) : 0;
		check_admin_referer( self::EXPORT . '_' . $event_id );
		if ( ! current_user_can( 'edit_post', $event_id ) ) {
			wp_die( esc_html__( 'You can’t export responses for this event.', 'event-rsvp' ), '', array( 'response' => 403 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="rsvps-' . $event_id . '.csv"' );
		echo self::to_csv( Rsvp_Service::responses( $event_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV, cells escaped in to_csv().
		exit;
	}

	/**
	 * Builds the CSV. Cells starting with = + - @ are prefixed with a quote, so a
	 * spreadsheet doesn't run a name someone typed as a formula.
	 *
	 * @param array<int, object> $rows Responses.
	 */
	public static function to_csv( array $rows ): string {
		$out = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- in-memory stream, not a file.
		fputcsv( $out, array( 'Name', 'Email', 'Guests', 'Status', 'Responded (UTC)' ), ',', '"', '' );
		foreach ( $rows as $r ) {
			$cells = array( $r->name, $r->email, (string) $r->guests, $r->status, $r->created_at );
			$cells = array_map( static fn( $c ) => preg_match( '/^[=+\-@\t\r]/', (string) $c ) ? "'" . $c : (string) $c, $cells );
			fputcsv( $out, $cells, ',', '"', '' );
		}
		rewind( $out );
		$csv = (string) stream_get_contents( $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $csv;
	}
}
