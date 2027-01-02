<?php
/**
 * The attendee screen: who is coming, who is waiting, and check-in at the door.
 *
 * @package EventRsvp
 */

namespace EventRsvp;

defined( 'ABSPATH' ) || exit;

/**
 * Events → Attendees, and the organiser actions it posts.
 */
class Attendees_Page {
	const SLUG   = 'event-rsvp-attendees';
	const ACTION = 'event_rsvp_attendee';
	const OPS    = array( 'check_in', 'undo_check_in', 'confirm', 'cancel' );

	/**
	 * Adds the screen under Events and hooks its action handler.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * Registers the submenu page.
	 */
	public static function menu(): void {
		add_submenu_page(
			'edit.php?post_type=' . Event_Post_Type::POST_TYPE,
			__( 'Attendees', 'event-rsvp' ),
			__( 'Attendees', 'event-rsvp' ),
			'edit_posts',
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	/**
	 * Events with a start time: upcoming soonest first, or every event latest first.
	 *
	 * @param int  $limit    How many.
	 * @param bool $upcoming Only events that have not started.
	 * @return array<int, \WP_Post>
	 */
	public static function events( int $limit = 50, bool $upcoming = false ): array {
		$args = array(
			'post_type'      => Event_Post_Type::POST_TYPE,
			'post_status'    => array( 'publish', 'future', 'draft', 'private' ),
			'posts_per_page' => $limit,
			'meta_key'       => '_rsvp_starts_at', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a handful of events.
			'orderby'        => 'meta_value',
			'order'          => $upcoming ? 'ASC' : 'DESC',
			'no_found_rows'  => true,
		);
		if ( $upcoming ) {
			$args['post_status'] = 'publish';
			$args['meta_query']  = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'     => '_rsvp_starts_at',
					'value'   => gmdate( 'Y-m-d H:i' ),
					'compare' => '>=',
					'type'    => 'CHAR',
				),
			);
		}
		// Someone who can only write their own events doesn't see the others, drafts included.
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			$args['author'] = get_current_user_id();
		}
		return array_values( array_filter( get_posts( $args ), static fn( $event ) => current_user_can( 'edit_post', $event->ID ) ) );
	}

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters in the URL.
		$event_id = isset( $_GET['event_id'] ) ? absint( $_GET['event_id'] ) : 0;
		$status   = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$search   = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$done     = isset( $_GET['done'] ) ? sanitize_key( wp_unslash( $_GET['done'] ) ) : '';
		// phpcs:enable
		if ( ! in_array( $status, array( '', Rsvp_Service::CONFIRMED, Rsvp_Service::WAITLISTED, Rsvp_Service::CANCELLED, 'checked_in' ), true ) ) {
			$status = '';
		}

		$events = self::events();
		if ( ! $event_id || Event_Post_Type::POST_TYPE !== get_post_type( $event_id ) ) {
			$next     = self::events( 1, true );
			$event_id = $next ? $next[0]->ID : ( $events ? $events[0]->ID : 0 );
		}

		echo '<div class="wrap rsvp-attendees">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Attendees', 'event-rsvp' ) . '</h1>';

		if ( ! $event_id ) {
			echo '<p>' . esc_html__( 'There are no events with a start time yet.', 'event-rsvp' ) . '</p></div>';
			return;
		}
		if ( ! current_user_can( 'edit_post', $event_id ) ) {
			echo '<p>' . esc_html__( 'You can’t see the attendees of this event.', 'event-rsvp' ) . '</p></div>';
			return;
		}

		self::picker( $events, $event_id );
		echo '<hr class="wp-header-end">';
		if ( $done ) {
			echo '<div class="notice ' . ( in_array( $done, self::OPS, true ) ? 'notice-success' : 'notice-warning' ) . ' is-dismissible"><p>' . esc_html( self::done_message( $done ) ) . '</p></div>';
		}

		$summary = Rsvp_Service::summary( $event_id );
		$start   = Event_Post_Type::starts_at( $event_id );
		echo '<div class="rsvp-event-head"><div><h2>' . esc_html( get_the_title( $event_id ) ) . '</h2>';
		echo '<p>' . esc_html( trim( Form::when( $event_id ) . ( Event_Post_Type::location( $event_id ) ? ' · ' . Event_Post_Type::location( $event_id ) : '' ) ) ) . '</p></div>';
		echo '<p class="rsvp-event-head__links"><a class="button" href="' . esc_url( (string) get_permalink( $event_id ) ) . '">' . esc_html__( 'View event', 'event-rsvp' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( (string) get_edit_post_link( $event_id ) ) . '">' . esc_html__( 'Edit', 'event-rsvp' ) . '</a> ';
		echo '<a class="button button-primary" href="' . esc_url( Admin::export_url( $event_id ) ) . '">' . esc_html__( 'Download CSV', 'event-rsvp' ) . '</a></p></div>';

		self::cards( $summary, $start );

		$all     = Rsvp_Service::responses( $event_id );
		$counts  = array_count_values( wp_list_pluck( $all, 'status' ) );
		$arrived = count( array_filter( $all, static fn( $r ) => null !== $r->checked_in_at && Rsvp_Service::CONFIRMED === $r->status ) );
		$tabs    = array(
			''                       => array( __( 'All', 'event-rsvp' ), count( $all ) ),
			Rsvp_Service::CONFIRMED  => array( __( 'Going', 'event-rsvp' ), $counts[ Rsvp_Service::CONFIRMED ] ?? 0 ),
			'checked_in'             => array( __( 'Checked in', 'event-rsvp' ), $arrived ),
			Rsvp_Service::WAITLISTED => array( __( 'Waiting list', 'event-rsvp' ), $counts[ Rsvp_Service::WAITLISTED ] ?? 0 ),
			Rsvp_Service::CANCELLED  => array( __( 'Cancelled', 'event-rsvp' ), $counts[ Rsvp_Service::CANCELLED ] ?? 0 ),
		);
		echo '<div class="rsvp-toolbar"><ul class="subsubsub">';
		$links = array();
		foreach ( $tabs as $key => list( $label, $n ) ) {
			$url     = add_query_arg( 'status', $key, Admin::attendees_url( $event_id ) );
			$links[] = '<li><a href="' . esc_url( $url ) . '"' . ( $key === $status ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . ' <span class="count">(' . esc_html( (string) $n ) . ')</span></a>';
		}
		echo implode( ' |</li>', $links ) . '</li></ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		echo '<form method="get" class="search-box"><input type="hidden" name="post_type" value="' . esc_attr( Event_Post_Type::POST_TYPE ) . '"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="event_id" value="' . esc_attr( (string) $event_id ) . '"><input type="hidden" name="status" value="' . esc_attr( $status ) . '">';
		echo '<label class="screen-reader-text" for="rsvp-search">' . esc_html__( 'Search attendees', 'event-rsvp' ) . '</label><input type="search" id="rsvp-search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Name or email', 'event-rsvp' ) . '"> <button class="button">' . esc_html__( 'Search', 'event-rsvp' ) . '</button></form></div>';

		$rows = Rsvp_Service::responses( $event_id, 'checked_in' === $status ? Rsvp_Service::CONFIRMED : $status, $search );
		if ( 'checked_in' === $status ) {
			$rows = array_values( array_filter( $rows, static fn( $r ) => null !== $r->checked_in_at ) );
		}
		$waiting = array_values( wp_list_pluck( wp_list_filter( $all, array( 'status' => Rsvp_Service::WAITLISTED ) ), 'id' ) );
		self::table( $event_id, $rows, array_flip( $waiting ) );
		echo '</div>';
	}

	/**
	 * The event drop-down.
	 *
	 * @param array<int, \WP_Post> $events   Events.
	 * @param int                  $selected Current event.
	 */
	private static function picker( array $events, int $selected ): void {
		echo '<form method="get" class="rsvp-picker"><input type="hidden" name="post_type" value="' . esc_attr( Event_Post_Type::POST_TYPE ) . '"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		echo '<label class="screen-reader-text" for="rsvp-event">' . esc_html__( 'Event', 'event-rsvp' ) . '</label><select id="rsvp-event" name="event_id" onchange="this.form.submit()">';
		foreach ( $events as $event ) {
			$start = Event_Post_Type::starts_at( $event->ID );
			$label = ( $start ? wp_date( 'j M Y', $start->getTimestamp() ) . ' · ' : '' ) . get_the_title( $event );
			echo '<option value="' . esc_attr( (string) $event->ID ) . '"' . selected( $selected, $event->ID, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> <noscript><button class="button">' . esc_html__( 'Show', 'event-rsvp' ) . '</button></noscript></form>';
	}

	/**
	 * Seats, waiting, checked in, cancelled.
	 *
	 * @param array                   $s     Summary.
	 * @param \DateTimeImmutable|null $start Event start.
	 */
	private static function cards( array $s, ?\DateTimeImmutable $start ): void {
		$pct = $s['capacity'] ? min( 100, (int) round( 100 * $s['taken'] / $s['capacity'] ) ) : 0;
		echo '<div class="rsvp-cards">';
		echo '<div class="rsvp-card"><span>' . esc_html__( 'Seats taken', 'event-rsvp' ) . '</span><b>' . esc_html( $s['taken'] . ( $s['capacity'] ? ' / ' . $s['capacity'] : '' ) ) . '</b>';
		if ( $s['capacity'] ) {
			echo '<span class="rsvp-meter__bar' . ( $pct >= 100 ? ' is-full' : '' ) . '"><i style="width:' . esc_attr( (string) $pct ) . '%"></i></span>';
		} else {
			echo '<small>' . esc_html__( 'No seat limit', 'event-rsvp' ) . '</small>';
		}
		echo '</div>';
		echo '<div class="rsvp-card' . ( $s['waitlisted'] ? ' is-waiting' : '' ) . '"><span>' . esc_html__( 'Waiting list', 'event-rsvp' ) . '</span><b>' . esc_html( (string) $s['waitlisted'] ) . '</b><small>' . esc_html__( 'Moved up in order when seats free', 'event-rsvp' ) . '</small></div>';
		echo '<div class="rsvp-card is-arrived"><span>' . esc_html__( 'Checked in', 'event-rsvp' ) . '</span><b>' . esc_html( $s['checked_in'] . ' / ' . $s['taken'] ) . '</b><small>' . esc_html(
			$start && $start->getTimestamp() > time()
				/* translators: %s: time until the event. */
				? sprintf( __( 'Starts in %s', 'event-rsvp' ), human_time_diff( $start->getTimestamp() ) )
				: __( 'People, counting guests', 'event-rsvp' )
		) . '</small></div>';
		echo '<div class="rsvp-card"><span>' . esc_html__( 'Cancelled', 'event-rsvp' ) . '</span><b>' . esc_html( (string) $s['cancelled'] ) . '</b><small>' . esc_html__( 'Seats went back to the list', 'event-rsvp' ) . '</small></div>';
		echo '</div>';
	}

	/**
	 * The attendee table.
	 *
	 * @param int                $event_id Event id.
	 * @param array<int, object> $rows     Responses.
	 * @param array<int, int>    $line     Waiting response ids, each with its place from 0.
	 */
	private static function table( int $event_id, array $rows, array $line ): void {
		echo '<table class="wp-list-table widefat fixed striped rsvp-table"><thead><tr>';
		foreach ( array( __( 'Name', 'event-rsvp' ), __( 'Party', 'event-rsvp' ), __( 'Status', 'event-rsvp' ), __( 'Note', 'event-rsvp' ), __( 'Responded', 'event-rsvp' ), __( 'Door', 'event-rsvp' ) ) as $i => $heading ) {
			echo '<th scope="col" class="col-' . esc_attr( (string) $i ) . '">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="6">' . esc_html__( 'Nobody here yet.', 'event-rsvp' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			$initials = strtoupper( implode( '', array_map( static fn( $w ) => mb_substr( $w, 0, 1 ), array_slice( preg_split( '/\s+/', trim( $r->name ) ), 0, 2 ) ) ) );
			echo '<tr class="is-' . esc_attr( $r->status ) . ( $r->checked_in_at ? ' is-arrived' : '' ) . '">';
			echo '<td><div class="rsvp-person"><span class="rsvp-avatar" aria-hidden="true">' . esc_html( $initials ) . '</span><div><strong>' . esc_html( $r->name ) . '</strong><br><a href="mailto:' . esc_attr( $r->email ) . '">' . esc_html( $r->email ) . '</a></div></div>';
			echo '<div class="row-actions">' . self::actions( $event_id, $r ) . '</div></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in actions().
			/* translators: %d: people in the party. */
			echo '<td>' . esc_html( (int) $r->guests ? sprintf( __( '%d people', 'event-rsvp' ), 1 + (int) $r->guests ) : __( 'Just them', 'event-rsvp' ) ) . '</td>';
			$label = array(
				Rsvp_Service::CONFIRMED  => __( 'Going', 'event-rsvp' ),
				Rsvp_Service::WAITLISTED => __( 'Waiting', 'event-rsvp' ),
				Rsvp_Service::CANCELLED  => __( 'Cancelled', 'event-rsvp' ),
			)[ $r->status ] ?? $r->status;
			if ( Rsvp_Service::WAITLISTED === $r->status ) {
				/* translators: 1: "Waiting", 2: place in line. */
				$label = sprintf( __( '%1$s · #%2$d', 'event-rsvp' ), $label, ( $line[ (int) $r->id ] ?? 0 ) + 1 );
			}
			echo '<td><span class="rsvp-pill is-' . esc_attr( $r->status ) . '">' . esc_html( $label ) . '</span></td>';
			echo '<td class="rsvp-note">' . ( '' !== (string) $r->note ? esc_html( $r->note ) : '<span aria-hidden="true">&mdash;</span>' ) . '</td>';
			$when = strtotime( $r->created_at . ' UTC' );
			/* translators: %s: time since, e.g. "2 hours". */
			echo '<td><span title="' . esc_attr( wp_date( 'j M Y, ' . get_option( 'time_format' ), $when ) ) . '">' . esc_html( sprintf( __( '%s ago', 'event-rsvp' ), human_time_diff( $when ) ) ) . '</span></td>';
			echo '<td>' . self::door( $event_id, $r ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in door().
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * The check-in button or the time someone arrived.
	 *
	 * @param int    $event_id Event id.
	 * @param object $r        Response.
	 */
	private static function door( int $event_id, object $r ): string {
		if ( Rsvp_Service::CONFIRMED !== $r->status ) {
			return '<span aria-hidden="true">&mdash;</span>';
		}
		if ( $r->checked_in_at ) {
			$at = strtotime( $r->checked_in_at . ' UTC' );
			/* translators: %s: time of arrival. */
			return '<span class="rsvp-arrived">' . esc_html( sprintf( __( 'In at %s', 'event-rsvp' ), wp_date( get_option( 'time_format' ), $at ) ) ) . '</span> ' . self::button( $event_id, (int) $r->id, 'undo_check_in', __( 'Undo', 'event-rsvp' ), 'button-link' );
		}
		return self::button( $event_id, (int) $r->id, 'check_in', __( 'Check in', 'event-rsvp' ), 'button' );
	}

	/**
	 * Row actions: confirm from the waiting list, or cancel.
	 *
	 * @param int    $event_id Event id.
	 * @param object $r        Response.
	 */
	private static function actions( int $event_id, object $r ): string {
		$out = array();
		if ( Rsvp_Service::WAITLISTED === $r->status ) {
			$out[] = self::button( $event_id, (int) $r->id, 'confirm', __( 'Confirm now', 'event-rsvp' ), 'button-link' );
		}
		if ( Rsvp_Service::CANCELLED !== $r->status ) {
			$out[] = self::button( $event_id, (int) $r->id, 'cancel', __( 'Cancel RSVP', 'event-rsvp' ), 'button-link is-destructive' );
		}
		return implode( ' | ', $out );
	}

	/**
	 * A small POST form with one button, so every change needs a nonce.
	 *
	 * @param int    $event_id    Event id.
	 * @param int    $response_id Response id.
	 * @param string $op          One of OPS.
	 * @param string $label       Button text.
	 * @param string $classes     Button classes.
	 */
	private static function button( int $event_id, int $response_id, string $op, string $label, string $classes ): string {
		$confirm = 'cancel' === $op ? ' onsubmit="return confirm(' . esc_attr( wp_json_encode( __( 'Cancel this RSVP? They get an email, and the seats go to the waiting list.', 'event-rsvp' ) ) ) . ')"' : '';
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rsvp-inline"' . $confirm . '>'
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">'
			. '<input type="hidden" name="event_id" value="' . esc_attr( (string) $event_id ) . '">'
			. '<input type="hidden" name="response_id" value="' . esc_attr( (string) $response_id ) . '">'
			. '<input type="hidden" name="op" value="' . esc_attr( $op ) . '">'
			. wp_nonce_field( self::ACTION . '_' . $event_id, '_wpnonce', true, false )
			. '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Handles the row buttons: nonce, capability, then the service.
	 */
	public static function handle(): void {
		$event_id    = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;
		$response_id = isset( $_POST['response_id'] ) ? absint( $_POST['response_id'] ) : 0;
		$op          = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		check_admin_referer( self::ACTION . '_' . $event_id );
		if ( ! current_user_can( 'edit_post', $event_id ) || ! in_array( $op, self::OPS, true ) ) {
			wp_die( esc_html__( 'You can’t change the attendees of this event.', 'event-rsvp' ), '', array( 'response' => 403 ) );
		}

		switch ( $op ) {
			case 'check_in':
			case 'undo_check_in':
				$result = Rsvp_Service::check_in( $event_id, $response_id, 'check_in' === $op );
				break;
			case 'confirm':
				$result = Rsvp_Service::confirm( $event_id, $response_id );
				break;
			default:
				$result = Rsvp_Service::cancel_by_organiser( $event_id, $response_id );
		}

		$back = wp_get_referer();
		$back = $back ? $back : Admin::attendees_url( $event_id );
		wp_safe_redirect( add_query_arg( 'done', is_wp_error( $result ) ? $result->get_error_code() : $op, remove_query_arg( 'done', $back ) ) );
		if ( apply_filters( 'event_rsvp_exit_after_redirect', true ) ) {
			exit;
		}
	}

	/**
	 * Text for the notice after an action.
	 *
	 * @param string $done Operation or error code.
	 */
	private static function done_message( string $done ): string {
		$messages = array(
			'check_in'           => __( 'Checked in.', 'event-rsvp' ),
			'undo_check_in'      => __( 'Check-in undone.', 'event-rsvp' ),
			'confirm'            => __( 'Confirmed from the waiting list, and emailed.', 'event-rsvp' ),
			'cancel'             => __( 'RSVP cancelled, and emailed. Anyone who now fits was moved up from the waiting list.', 'event-rsvp' ),
			'rsvp_not_confirmed' => __( 'Only confirmed guests can be checked in.', 'event-rsvp' ),
			'rsvp_not_waiting'   => __( 'That person is no longer on the waiting list.', 'event-rsvp' ),
		);
		return $messages[ $done ] ?? __( 'That response was not found.', 'event-rsvp' );
	}
}
