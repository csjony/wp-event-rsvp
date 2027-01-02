<?php
/**
 * The public RSVP form: shortcode, block and the handler for its submissions.
 *
 * @package EventRsvp
 */

namespace EventRsvp;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the form and handles posts to admin-post.php.
 */
class Form {
	const ACTION = 'event_rsvp_submit';
	const CANCEL = 'event_rsvp_cancel';

	/**
	 * Hooks the shortcode, the block and both form handlers.
	 */
	public static function register(): void {
		add_shortcode( 'event_rsvp', array( self::class, 'shortcode' ) );
		register_block_type( EVENT_RSVP_DIR . 'blocks/rsvp-form', array( 'render_callback' => array( self::class, 'render_block' ) ) );

		// Visitors aren't signed in, so both the nopriv and priv hooks are needed.
		foreach ( array( self::ACTION, self::CANCEL ) as $action ) {
			add_action( 'admin_post_nopriv_' . $action, array( self::class, 'handle_' . ( self::ACTION === $action ? 'submit' : 'cancel' ) ) );
			add_action( 'admin_post_' . $action, array( self::class, 'handle_' . ( self::ACTION === $action ? 'submit' : 'cancel' ) ) );
		}
	}

	/**
	 * [event_rsvp event="123"]; without an id it uses the current event.
	 *
	 * @param array|string $atts Shortcode attributes.
	 */
	public static function shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'event' => 0 ), $atts, 'event_rsvp' );
		return self::render( (int) $atts['event'] ? (int) $atts['event'] : (int) get_the_ID() );
	}

	/**
	 * Server-side render for the block.
	 *
	 * @param array $attributes Block attributes.
	 */
	public static function render_block( array $attributes ): string {
		$id = isset( $attributes['eventId'] ) ? (int) $attributes['eventId'] : 0;
		return self::render( $id ? $id : (int) get_the_ID() );
	}

	/**
	 * The event card: date, place, calendar links, seats and the form. Everything
	 * printed is escaped.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function render( int $event_id ): string {
		// Any post can name any event: a draft's time and place are only for its editors.
		if ( Event_Post_Type::POST_TYPE !== get_post_type( $event_id ) || ! ( Event_Post_Type::is_public( $event_id ) || current_user_can( 'edit_post', $event_id ) ) ) {
			return '';
		}
		// Seats and the form's nonce go stale, so page caches are asked to skip this page.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the name cache plugins look for.
		}
		wp_enqueue_style( 'event-rsvp-form-style' ); // The block does this itself; the shortcode needs it.

		$summary = Rsvp_Service::summary( $event_id );
		$open    = Event_Post_Type::is_open( $event_id );
		$full    = null !== $summary['remaining'] && 0 === $summary['remaining'];
		$start   = Event_Post_Type::starts_at( $event_id );
		$where   = Event_Post_Type::location( $event_id );
		$google  = Calendar::google_url( $event_id );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only, set by our own redirect.
		$ours     = ! isset( $_GET['rsvp_for'] ) || absint( $_GET['rsvp_for'] ) === $event_id; // A page can hold several forms.
		$result   = $ours && isset( $_GET['rsvp'] ) ? sanitize_key( wp_unslash( $_GET['rsvp'] ) ) : '';
		$position = isset( $_GET['pos'] ) ? absint( $_GET['pos'] ) : 0;
		$no_mail  = isset( $_GET['mail'] ) && '0' === $_GET['mail'];
		// phpcs:enable
		$uid     = 'event-rsvp-' . $event_id;
		$classes = 'event-rsvp' . ( $full ? ' is-full' : '' ) . ( $open ? '' : ' is-closed' );

		ob_start();
		?>
		<section class="<?php echo esc_attr( $classes ); ?>" aria-labelledby="<?php echo esc_attr( $uid ); ?>-title">
			<div class="event-rsvp__head">
				<?php if ( $start ) : ?>
					<div class="event-rsvp__date" aria-hidden="true">
						<span><?php echo esc_html( wp_date( 'M', $start->getTimestamp() ) ); ?></span>
						<b><?php echo esc_html( wp_date( 'j', $start->getTimestamp() ) ); ?></b>
					</div>
				<?php endif; ?>
				<div class="event-rsvp__facts">
					<h2 class="event-rsvp__title" id="<?php echo esc_attr( $uid ); ?>-title"><?php echo esc_html( $open ? ( $full ? __( 'Join the waiting list', 'event-rsvp' ) : __( 'Reserve your seat', 'event-rsvp' ) ) : __( 'RSVPs are closed', 'event-rsvp' ) ); ?></h2>
					<?php if ( $start ) : ?>
						<p class="event-rsvp__when"><?php echo esc_html( self::when( $event_id ) ); ?></p>
					<?php endif; ?>
					<?php if ( '' !== $where ) : ?>
						<p class="event-rsvp__where"><?php echo esc_html( $where ); ?></p>
					<?php endif; ?>
					<?php if ( $start ) : ?>
						<p class="event-rsvp__cal">
							<a href="<?php echo esc_url( Calendar::ics_url( $event_id ) ); ?>"><?php esc_html_e( 'Add to calendar', 'event-rsvp' ); ?></a>
							<?php if ( $google ) : ?>
								<a href="<?php echo esc_url( $google ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Google Calendar', 'event-rsvp' ); ?></a>
							<?php endif; ?>
						</p>
					<?php endif; ?>
				</div>
			</div>

			<?php if ( $result ) : ?>
				<p class="event-rsvp__notice is-<?php echo esc_attr( self::tone( $result ) ); ?>" role="status"><?php echo esc_html( self::message( $result, $position, $no_mail ) ); ?></p>
			<?php endif; ?>

			<?php if ( $summary['capacity'] > 0 ) : ?>
				<div class="event-rsvp__meter">
					<div class="event-rsvp__bar" role="progressbar" aria-label="<?php esc_attr_e( 'Seats taken', 'event-rsvp' ); ?>" aria-valuemin="0" aria-valuemax="<?php echo esc_attr( (string) $summary['capacity'] ); ?>" aria-valuenow="<?php echo esc_attr( (string) min( $summary['taken'], $summary['capacity'] ) ); ?>">
						<i style="width:<?php echo esc_attr( (string) min( 100, round( 100 * $summary['taken'] / $summary['capacity'] ) ) ); ?>%"></i>
					</div>
					<p class="event-rsvp__seats">
						<?php
						if ( $full ) {
							echo esc_html(
								$summary['waitlisted']
									/* translators: %d: people on the waiting list. */
									? sprintf( _n( 'Full, with %d person on the waiting list', 'Full, with %d people on the waiting list', $summary['waitlisted'], 'event-rsvp' ), $summary['waitlisted'] )
									: __( 'Full: new replies join the waiting list', 'event-rsvp' )
							);
						} else {
							/* translators: 1: seats left, 2: total seats. */
							echo esc_html( sprintf( __( '%1$d of %2$d seats left', 'event-rsvp' ), $summary['remaining'], $summary['capacity'] ) );
						}
						?>
					</p>
				</div>
			<?php elseif ( $summary['taken'] > 0 ) : ?>
				<p class="event-rsvp__seats">
					<?php
					/* translators: %d: people going. */
					echo esc_html( sprintf( _n( '%d person going', '%d people going', $summary['taken'], 'event-rsvp' ), $summary['taken'] ) );
					?>
				</p>
			<?php endif; ?>

			<?php if ( $open ) : ?>
				<?php $replied = in_array( $result, array( Rsvp_Service::CONFIRMED, Rsvp_Service::WAITLISTED ), true ); ?>
				<?php if ( $replied ) : ?>
					<details class="event-rsvp__again"><summary><?php esc_html_e( 'Reply for someone else', 'event-rsvp' ); ?></summary>
				<?php endif; ?>
				<form class="event-rsvp__form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
					<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
					<?php wp_nonce_field( self::ACTION . '_' . $event_id, '_rsvp_nonce' ); ?>
					<div class="event-rsvp__row">
						<p class="event-rsvp__field">
							<label for="<?php echo esc_attr( $uid ); ?>-name"><?php esc_html_e( 'Name', 'event-rsvp' ); ?></label>
							<input id="<?php echo esc_attr( $uid ); ?>-name" name="rsvp_name" required maxlength="200" autocomplete="name">
						</p>
						<p class="event-rsvp__field">
							<label for="<?php echo esc_attr( $uid ); ?>-email"><?php esc_html_e( 'Email', 'event-rsvp' ); ?></label>
							<input id="<?php echo esc_attr( $uid ); ?>-email" type="email" name="rsvp_email" required maxlength="254" autocomplete="email">
						</p>
					</div>
					<p class="event-rsvp__field">
						<label for="<?php echo esc_attr( $uid ); ?>-guests"><?php esc_html_e( 'Coming with', 'event-rsvp' ); ?></label>
						<select id="<?php echo esc_attr( $uid ); ?>-guests" name="rsvp_guests">
							<option value="0"><?php esc_html_e( 'Just me', 'event-rsvp' ); ?></option>
							<?php for ( $i = 1; $i <= Rsvp_Service::MAX_GUESTS; $i++ ) : ?>
								<?php /* translators: %d: number of guests. */ ?>
								<option value="<?php echo esc_attr( (string) $i ); ?>"><?php echo esc_html( sprintf( _n( 'Me and %d guest', 'Me and %d guests', $i, 'event-rsvp' ), $i ) ); ?></option>
							<?php endfor; ?>
						</select>
					</p>
					<p class="event-rsvp__field">
						<label for="<?php echo esc_attr( $uid ); ?>-note"><?php esc_html_e( 'Anything the organisers should know?', 'event-rsvp' ); ?> <small><?php esc_html_e( '(optional)', 'event-rsvp' ); ?></small></label>
						<textarea id="<?php echo esc_attr( $uid ); ?>-note" name="rsvp_note" rows="2" maxlength="<?php echo esc_attr( (string) Rsvp_Service::NOTE_LENGTH ); ?>" placeholder="<?php esc_attr_e( 'Access needs, dietary requirements, a question', 'event-rsvp' ); ?>"></textarea>
					</p>
					<?php // A field people don't see; bots that fill every field get ignored. ?>
					<p hidden><label>Website <input name="rsvp_website" tabindex="-1" autocomplete="off"></label></p>
					<p class="event-rsvp__actions">
						<button type="submit" class="event-rsvp__button"><?php echo esc_html( $full ? __( 'Join the waiting list', 'event-rsvp' ) : __( 'Reserve my seat', 'event-rsvp' ) ); ?></button>
						<small><?php esc_html_e( "We'll email you a confirmation with a link to cancel. If you have already replied, that reply stands.", 'event-rsvp' ); ?></small>
					</p>
				</form>
				<?php if ( $replied ) : ?>
					</details>
				<?php endif; ?>
			<?php else : ?>
				<p class="event-rsvp__closed"><?php esc_html_e( 'This event has started or is no longer taking replies.', 'event-rsvp' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Date and time of an event in the site's time zone, e.g. "Sunday 3 January 2027, 18:00 to 20:00 UTC".
	 *
	 * @param int $event_id Event post id.
	 */
	public static function when( int $event_id ): string {
		$start = Event_Post_Type::starts_at( $event_id );
		$end   = Event_Post_Type::ends_at( $event_id );
		if ( ! $start || ! $end ) {
			return '';
		}
		$time = get_option( 'time_format', 'g:i a' );
		$same = wp_date( 'Y-m-d', $start->getTimestamp() ) === wp_date( 'Y-m-d', $end->getTimestamp() );
		return sprintf(
			/* translators: 1: date, 2: start time, 3: end time (with date if another day), 4: time zone. */
			__( '%1$s, %2$s to %3$s %4$s', 'event-rsvp' ),
			wp_date( 'l j F Y', $start->getTimestamp() ),
			wp_date( $time, $start->getTimestamp() ),
			wp_date( $same ? $time : 'l j F, ' . $time, $end->getTimestamp() ),
			self::zone( $start )
		);
	}

	/**
	 * The site's time zone as people write it: "CET", "UTC" or "UTC+6".
	 *
	 * @param \DateTimeImmutable $at The moment, since abbreviations change with daylight saving.
	 */
	public static function zone( \DateTimeImmutable $at ): string {
		$abbr = wp_date( 'T', $at->getTimestamp() );
		if ( preg_match( '/^[A-Z]{2,5}$/', $abbr ) ) {
			return $abbr;
		}
		$offset = $at->setTimezone( wp_timezone() )->getOffset();
		if ( 0 === $offset ) {
			return 'UTC';
		}
		$minutes = intdiv( abs( $offset ) % HOUR_IN_SECONDS, MINUTE_IN_SECONDS );
		return 'UTC' . ( $offset < 0 ? '-' : '+' ) . intdiv( abs( $offset ), HOUR_IN_SECONDS ) . ( $minutes ? sprintf( ':%02d', $minutes ) : '' );
	}

	/**
	 * Handles a form post: nonce, honeypot, then the service.
	 */
	public static function handle_submit(): void {
		$event_id = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;
		$nonce    = isset( $_POST['_rsvp_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_rsvp_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::ACTION . '_' . $event_id ) ) {
			wp_die(
				esc_html__( 'This form has expired. Please go back, reload the page and try again.', 'event-rsvp' ),
				'',
				array(
					'response'  => 403,
					'back_link' => true,
				)
			);
		}

		$args = array(
			'rsvp'     => 'thanks',
			'rsvp_for' => $event_id,
		);
		if ( empty( $_POST['rsvp_website'] ) ) {
			$response = Reply::from_visitor(
				$event_id,
				isset( $_POST['rsvp_name'] ) ? sanitize_text_field( wp_unslash( $_POST['rsvp_name'] ) ) : '',
				isset( $_POST['rsvp_email'] ) ? sanitize_email( wp_unslash( $_POST['rsvp_email'] ) ) : '',
				isset( $_POST['rsvp_guests'] ) ? (int) $_POST['rsvp_guests'] : 0,
				isset( $_POST['rsvp_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['rsvp_note'] ) ) : ''
			);
			if ( is_wp_error( $response ) ) {
				$args['rsvp'] = $response->get_error_code();
			} else {
				$args['rsvp'] = $response['status'];
				if ( $response['position'] ) {
					$args['pos'] = $response['position'];
				}
				if ( ! $response['emailed'] ) {
					$args['mail'] = '0';
				}
			}
		}

		// Back to the page the form was on, which need not be the event's own.
		$back = wp_get_referer();
		$back = remove_query_arg( array( 'rsvp', 'rsvp_for', 'pos', 'mail' ), $back ? $back : (string) get_permalink( $event_id ) );
		wp_safe_redirect( add_query_arg( $args, $back ) . '#event-rsvp-' . $event_id . '-title' );
		self::finish();
	}

	/**
	 * Handles the cancel link from the confirmation email. Opening it only asks, and the
	 * button cancels: mail scanners open every link in a message, and a link that cancelled
	 * by itself would give away the seats of people who never touched it.
	 */
	public static function handle_cancel(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- the secret token is the proof here.
		$event_id = isset( $_REQUEST['event_id'] ) ? absint( $_REQUEST['event_id'] ) : 0;
		$token    = isset( $_REQUEST['token'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['token'] ) ) : '';
		// phpcs:enable
		$title   = Event_Post_Type::plain_title( $event_id );
		$pressed = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
		if ( $pressed ? is_wp_error( Rsvp_Service::cancel( $event_id, $token ) ) : ! Rsvp_Service::can_cancel( $event_id, $token ) ) {
			wp_die( esc_html__( 'That cancellation link is not valid. It may have been used already, or there is a newer one in your inbox.', 'event-rsvp' ), esc_html__( 'Link not valid', 'event-rsvp' ), array( 'response' => 404 ) );
		}

		if ( $pressed ) {
			$page = '<h1>' . esc_html__( 'Your RSVP is cancelled', 'event-rsvp' ) . '</h1><p>'
				/* translators: %s: event title. */
				. esc_html( sprintf( __( 'You are no longer on the list for %s. Thank you for letting the organisers know.', 'event-rsvp' ), $title ) ) . '</p>'
				. '<p><a href="' . esc_url( (string) get_permalink( $event_id ) ) . '">' . esc_html__( 'Back to the event', 'event-rsvp' ) . '</a></p>';
		} else {
			$page = '<h1>' . esc_html__( 'Cancel your RSVP?', 'event-rsvp' ) . '</h1><p>'
				/* translators: %s: event title. */
				. esc_html( sprintf( __( 'You have a reply for %s. If you can no longer come, cancel it here and your place goes to someone else.', 'event-rsvp' ), $title ) ) . '</p>'
				. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
				. '<input type="hidden" name="action" value="' . esc_attr( self::CANCEL ) . '">'
				. '<input type="hidden" name="event_id" value="' . esc_attr( (string) $event_id ) . '">'
				. '<input type="hidden" name="token" value="' . esc_attr( $token ) . '">'
				. '<p><button type="submit" class="button">' . esc_html__( 'Yes, cancel my RSVP', 'event-rsvp' ) . '</button> '
				. '<a href="' . esc_url( (string) get_permalink( $event_id ) ) . '">' . esc_html__( 'Keep it', 'event-rsvp' ) . '</a></p></form>';
		}
		// wp_die() is WordPress's own small page, so this works whatever the theme.
		wp_die( $page, esc_html( $title ), array( 'response' => 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
	}

	/**
	 * Text for each result code.
	 *
	 * @param string $code     Result code.
	 * @param int    $position Place in the waiting list, when known.
	 * @param bool   $no_mail  Whether the email could not be sent.
	 */
	public static function message( string $code, int $position = 0, bool $no_mail = false ): string {
		if ( $no_mail && 'confirmed' === $code ) {
			return __( "You're in, but we couldn't send the email with the details. Please make a note of the date, and tell the organisers if your plans change.", 'event-rsvp' );
		}
		if ( $no_mail && Rsvp_Service::WAITLISTED === $code ) {
			/* translators: %d: place in the waiting list. */
			return sprintf( __( "You're number %d on the waiting list, but we couldn't send you an email. Please check back with the organisers.", 'event-rsvp' ), $position );
		}
		$messages = array(
			'thanks'         => __( 'Thanks!', 'event-rsvp' ),
			'confirmed'      => __( "You're in! We've emailed you the details and a link to cancel if your plans change.", 'event-rsvp' ),
			'waitlisted'     => $position
				/* translators: %d: place in the waiting list. */
				? sprintf( __( "The event is full, so you're number %d on the waiting list. We'll email you the moment a seat opens.", 'event-rsvp' ), $position )
				: __( "The event is full, so you're on the waiting list. We'll email you if a seat opens.", 'event-rsvp' ),
			'rsvp_closed'    => __( 'RSVPs for this event are closed.', 'event-rsvp' ),
			'rsvp_busy'      => __( 'Lots of people are responding right now. Please try again.', 'event-rsvp' ),
			'rsvp_too_many'  => __( 'Too many replies from your network. Please try again in a few minutes.', 'event-rsvp' ),
			'rsvp_not_saved' => __( 'Your reply could not be saved. Please try again.', 'event-rsvp' ),
		);
		return $messages[ $code ] ?? __( 'Please check your details and try again.', 'event-rsvp' );
	}

	/**
	 * How a result looks: success, warning or error.
	 *
	 * @param string $code Result code.
	 */
	private static function tone( string $code ): string {
		if ( in_array( $code, array( 'confirmed', 'thanks' ), true ) ) {
			return 'success';
		}
		return 'waitlisted' === $code ? 'warning' : 'error';
	}

	/**
	 * Ends the request after a redirect. Tests replace it so they can keep running.
	 */
	private static function finish(): void {
		if ( apply_filters( 'event_rsvp_exit_after_redirect', true ) ) {
			exit;
		}
	}
}
