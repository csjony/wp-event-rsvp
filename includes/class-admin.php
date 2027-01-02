<?php
/**
 * Admin screens: the event fields, the events list, the dashboard widget and the CSV export.
 *
 * @package EventRsvp
 */

namespace EventRsvp;

defined( 'ABSPATH' ) || exit;

/**
 * Meta box, list columns, dashboard widget and export.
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
		add_action( 'wp_dashboard_setup', array( self::class, 'dashboard_widget' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'styles' ) );
	}

	/**
	 * Loads the admin styles on the event screens and the dashboard.
	 *
	 * @param string $hook Current admin page.
	 */
	public static function styles( string $hook ): void {
		$screen = get_current_screen();
		if ( 'index.php' === $hook || ( $screen && Event_Post_Type::POST_TYPE === $screen->post_type ) ) {
			wp_enqueue_style( 'event-rsvp-admin', plugins_url( 'assets/admin.css', EVENT_RSVP_FILE ), array(), EVENT_RSVP_VERSION );
		}
	}

	/**
	 * Link to the attendee screen of an event.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function attendees_url( int $event_id ): string {
		return add_query_arg(
			array(
				'post_type' => Event_Post_Type::POST_TYPE,
				'page'      => Attendees_Page::SLUG,
				'event_id'  => $event_id,
			),
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Link that downloads an event's responses as CSV.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function export_url( int $event_id ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::EXPORT . '&event_id=' . $event_id ), self::EXPORT . '_' . $event_id );
	}

	/**
	 * A seats bar with "taken / capacity" and the waiting count, for list screens.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function meter( int $event_id ): string {
		$s     = Rsvp_Service::summary( $event_id );
		$pct   = $s['capacity'] ? min( 100, (int) round( 100 * $s['taken'] / $s['capacity'] ) ) : 0;
		$class = $s['capacity'] && $s['taken'] >= $s['capacity'] ? ' is-full' : '';
		$label = $s['capacity']
			/* translators: 1: seats taken, 2: capacity. */
			? sprintf( __( '%1$d / %2$d seats', 'event-rsvp' ), $s['taken'], $s['capacity'] )
			/* translators: %d: seats taken. */
			: sprintf( __( '%d going, no limit', 'event-rsvp' ), $s['taken'] );
		$html  = '<div class="rsvp-meter' . $class . '"><span class="rsvp-meter__bar"><i style="width:' . esc_attr( (string) $pct ) . '%"></i></span>';
		$html .= '<span class="rsvp-meter__label">' . esc_html( $label );
		if ( $s['waitlisted'] ) {
			/* translators: %d: people waiting. */
			$html .= ' <span class="rsvp-pill is-waiting">' . esc_html( sprintf( __( '%d waiting', 'event-rsvp' ), $s['waitlisted'] ) ) . '</span>';
		}
		return $html . '</span></div>';
	}

	/**
	 * Adds "Upcoming events" to the dashboard for people who can edit events.
	 */
	public static function dashboard_widget(): void {
		if ( current_user_can( 'edit_posts' ) ) {
			wp_add_dashboard_widget( 'event_rsvp_upcoming', __( 'Upcoming events', 'event-rsvp' ), array( self::class, 'render_dashboard_widget' ) );
		}
	}

	/**
	 * The next five events with their seats and a link to the attendee list.
	 */
	public static function render_dashboard_widget(): void {
		$events = Attendees_Page::events( 5, true );
		if ( ! $events ) {
			echo '<p>' . esc_html__( 'No upcoming events.', 'event-rsvp' ) . ' <a href="' . esc_url( admin_url( 'post-new.php?post_type=' . Event_Post_Type::POST_TYPE ) ) . '">' . esc_html__( 'Add one', 'event-rsvp' ) . '</a></p>';
			return;
		}
		echo '<ul class="rsvp-upcoming">';
		foreach ( $events as $event ) {
			$start = Event_Post_Type::starts_at( $event->ID );
			echo '<li><div class="rsvp-upcoming__head"><a href="' . esc_url( self::attendees_url( $event->ID ) ) . '">' . esc_html( get_the_title( $event ) ) . '</a>';
			echo '<span>' . esc_html( $start ? wp_date( 'D j M, ' . get_option( 'time_format' ), $start->getTimestamp() ) : '' ) . '</span></div>';
			echo self::meter( $event->ID ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in meter().
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Adds the details box to the event editor.
	 */
	public static function add_meta_box(): void {
		add_meta_box( 'event-rsvp-details', __( 'Event details', 'event-rsvp' ), array( self::class, 'meta_box' ), null, 'side' );
	}

	/**
	 * Prints the details box. The start is entered on the site's clock and stored in UTC.
	 *
	 * @param \WP_Post $post Event.
	 */
	public static function meta_box( \WP_Post $post ): void {
		wp_nonce_field( 'event_rsvp_save_' . $post->ID, '_rsvp_meta_nonce' );
		$start    = Event_Post_Type::starts_at( $post->ID );
		$duration = (int) get_post_meta( $post->ID, '_rsvp_duration', true );
		?>
		<div class="rsvp-details">
			<p>
				<label for="rsvp-starts"><?php /* translators: %s: the site's time zone. */ echo esc_html( sprintf( __( 'Starts (%s)', 'event-rsvp' ), Form::zone( $start ? $start : new \DateTimeImmutable() ) ) ); ?></label>
				<input id="rsvp-starts" type="datetime-local" class="widefat" name="_rsvp_starts_at" value="<?php echo esc_attr( $start ? $start->setTimezone( wp_timezone() )->format( 'Y-m-d\TH:i' ) : '' ); ?>">
			</p>
			<p>
				<label for="rsvp-duration"><?php esc_html_e( 'Length', 'event-rsvp' ); ?></label>
				<select id="rsvp-duration" class="widefat" name="_rsvp_duration">
					<?php foreach ( array( 30, 60, 90, 120, 180, 240, 480 ) as $minutes ) : ?>
						<option value="<?php echo esc_attr( (string) $minutes ); ?>" <?php selected( $duration ? $duration : 120, $minutes ); ?>>
							<?php echo esc_html( $minutes < 60 ? sprintf( /* translators: %d: minutes. */ __( '%d minutes', 'event-rsvp' ), $minutes ) : sprintf( /* translators: %s: hours. */ _n( '%s hour', '%s hours', (int) ceil( $minutes / 60 ), 'event-rsvp' ), number_format_i18n( $minutes / 60, 0 === $minutes % 60 ? 0 : 1 ) ) ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</p>
			<p>
				<label for="rsvp-capacity"><?php esc_html_e( 'Seats', 'event-rsvp' ); ?></label>
				<input id="rsvp-capacity" type="number" min="0" class="widefat" name="_rsvp_capacity" value="<?php echo esc_attr( (string) Event_Post_Type::capacity( $post->ID ) ); ?>">
				<span class="description"><?php esc_html_e( '0 for no limit. Adding seats confirms people from the waiting list.', 'event-rsvp' ); ?></span>
			</p>
			<p>
				<label for="rsvp-location"><?php esc_html_e( 'Location', 'event-rsvp' ); ?></label>
				<input id="rsvp-location" class="widefat" name="_rsvp_location" value="<?php echo esc_attr( Event_Post_Type::location( $post->ID ) ); ?>">
			</p>
			<?php if ( 'auto-draft' !== $post->post_status ) : ?>
				<?php echo self::meter( $post->ID ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in meter(). ?>
				<p class="rsvp-details__links">
					<a class="button" href="<?php echo esc_url( self::attendees_url( $post->ID ) ); ?>"><?php esc_html_e( 'Attendees', 'event-rsvp' ); ?></a>
					<a href="<?php echo esc_url( self::export_url( $post->ID ) ); ?>"><?php esc_html_e( 'Download CSV', 'event-rsvp' ); ?></a>
				</p>
			<?php endif; ?>
		</div>
		<?php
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
		if ( isset( $_POST['_rsvp_starts_at'] ) ) {
			update_post_meta( $post_id, '_rsvp_starts_at', Event_Post_Type::local_to_utc( sanitize_text_field( wp_unslash( $_POST['_rsvp_starts_at'] ) ) ) );
		}
		foreach ( array( '_rsvp_duration', '_rsvp_capacity', '_rsvp_location' ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				// Sanitised by the callbacks given to register_post_meta().
				update_post_meta( $post_id, $key, $_POST[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- update_post_meta() unslashes.
			}
		}
		// More seats may let people in. Last, so the emails carry the place and time just saved.
		Rsvp_Service::promote_waitlist( $post_id );
	}

	/**
	 * Puts "Starts" and "RSVPs" in the events list, in place of the publish date.
	 *
	 * @param array $columns Columns.
	 */
	public static function columns( array $columns ): array {
		unset( $columns['date'] );
		$columns['starts'] = __( 'Starts', 'event-rsvp' );
		$columns['rsvps']  = __( 'RSVPs', 'event-rsvp' );
		return $columns;
	}

	/**
	 * Prints the extra columns.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Event id.
	 */
	public static function column( string $column, int $post_id ): void {
		if ( 'starts' === $column ) {
			$start = Event_Post_Type::starts_at( $post_id );
			if ( ! $start ) {
				echo '&mdash;';
				return;
			}
			$past = $start->getTimestamp() < time();
			echo '<span class="rsvp-when' . ( $past ? ' is-past' : '' ) . '">' . esc_html( wp_date( 'D j M Y, ' . get_option( 'time_format' ), $start->getTimestamp() ) ) . '</span>';
			echo '<br><small>' . esc_html(
				$past
					/* translators: %s: time since, e.g. "3 days". */
					? sprintf( __( '%s ago', 'event-rsvp' ), human_time_diff( $start->getTimestamp() ) )
					/* translators: %s: time until, e.g. "3 days". */
					: sprintf( __( 'in %s', 'event-rsvp' ), human_time_diff( $start->getTimestamp() ) )
			) . '</small>';
		} elseif ( 'rsvps' === $column ) {
			echo self::meter( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in meter().
			echo '<a href="' . esc_url( self::attendees_url( $post_id ) ) . '">' . esc_html__( 'Attendees', 'event-rsvp' ) . '</a>';
		}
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
		echo "\xEF\xBB\xBF"; // Without this mark Excel reads the file as Latin-1 and breaks accented names.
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
		fputcsv( $out, array( 'Name', 'Email', 'Guests', 'Status', 'Responded (UTC)', 'Checked in (UTC)', 'Note' ), ',', '"', '' );
		foreach ( $rows as $r ) {
			$cells = array( $r->name, $r->email, (string) $r->guests, $r->status, $r->created_at, (string) ( $r->checked_in_at ?? '' ), (string) ( $r->note ?? '' ) );
			$cells = array_map( static fn( $c ) => preg_match( '/^[=+\-@\t\r\n]/', (string) $c ) ? "'" . $c : (string) $c, $cells );
			fputcsv( $out, $cells, ',', '"', '' );
		}
		rewind( $out );
		$csv = (string) stream_get_contents( $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $csv;
	}
}
