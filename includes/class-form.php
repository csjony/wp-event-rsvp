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
	 * The form HTML. Everything printed is escaped.
	 *
	 * @param int $event_id Event post id.
	 */
	public static function render( int $event_id ): string {
		if ( Event_Post_Type::POST_TYPE !== get_post_type( $event_id ) ) {
			return '';
		}
		$summary = Rsvp_Service::summary( $event_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, set by our own redirect.
		$result = isset( $_GET['rsvp'] ) ? sanitize_key( wp_unslash( $_GET['rsvp'] ) ) : '';

		ob_start();
		?>
		<div class="event-rsvp">
			<?php if ( $result ) : ?>
				<p class="event-rsvp__notice" role="status"><?php echo esc_html( self::message( $result ) ); ?></p>
			<?php endif; ?>
			<?php if ( null !== $summary['remaining'] ) : ?>
				<p class="event-rsvp__seats">
					<?php
					/* translators: 1: seats left, 2: total seats. */
					echo esc_html( sprintf( __( '%1$d of %2$d seats left', 'event-rsvp' ), $summary['remaining'], $summary['capacity'] ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( Event_Post_Type::is_open( $event_id ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
					<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
					<?php wp_nonce_field( self::ACTION . '_' . $event_id, '_rsvp_nonce' ); ?>
					<p><label><?php esc_html_e( 'Name', 'event-rsvp' ); ?> <input name="rsvp_name" required maxlength="200"></label></p>
					<p><label><?php esc_html_e( 'Email', 'event-rsvp' ); ?> <input type="email" name="rsvp_email" required maxlength="254"></label></p>
					<p><label><?php esc_html_e( 'Guests', 'event-rsvp' ); ?> <input type="number" name="rsvp_guests" min="0" max="<?php echo esc_attr( (string) Rsvp_Service::MAX_GUESTS ); ?>" value="0"></label></p>
					<?php // A field people don't see; bots that fill every field get ignored. ?>
					<p hidden><label>Website <input name="rsvp_website" tabindex="-1" autocomplete="off"></label></p>
					<p><button type="submit"><?php esc_html_e( 'RSVP', 'event-rsvp' ); ?></button></p>
				</form>
			<?php else : ?>
				<p><?php esc_html_e( 'RSVPs for this event are closed.', 'event-rsvp' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Handles a form post: nonce, honeypot, then the service.
	 */
	public static function handle_submit(): void {
		$event_id = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;
		$nonce    = isset( $_POST['_rsvp_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_rsvp_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::ACTION . '_' . $event_id ) ) {
			wp_die( esc_html__( 'This form has expired. Please go back and try again.', 'event-rsvp' ), '', array( 'response' => 403 ) );
		}

		$result = 'thanks';
		if ( empty( $_POST['rsvp_website'] ) ) {
			$response = Rsvp_Service::respond(
				$event_id,
				isset( $_POST['rsvp_name'] ) ? sanitize_text_field( wp_unslash( $_POST['rsvp_name'] ) ) : '',
				isset( $_POST['rsvp_email'] ) ? sanitize_email( wp_unslash( $_POST['rsvp_email'] ) ) : '',
				isset( $_POST['rsvp_guests'] ) ? (int) $_POST['rsvp_guests'] : 0
			);
			$result   = is_wp_error( $response ) ? $response->get_error_code() : $response['status'];
			if ( ! is_wp_error( $response ) ) {
				self::send_confirmation( $event_id, $response );
			}
		}

		wp_safe_redirect( add_query_arg( 'rsvp', $result, get_permalink( $event_id ) ) );
		self::finish();
	}

	/**
	 * Handles the cancel link from the confirmation email (GET with the token).
	 */
	public static function handle_cancel(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the secret token is the proof here.
		$event_id = isset( $_GET['event_id'] ) ? absint( $_GET['event_id'] ) : 0;
		$token    = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
		// phpcs:enable
		$result = Rsvp_Service::cancel( $event_id, $token );
		wp_safe_redirect( add_query_arg( 'rsvp', is_wp_error( $result ) ? 'rsvp_not_found' : 'cancelled', get_permalink( $event_id ) ) );
		self::finish();
	}

	/**
	 * Emails the person their status and a cancel link.
	 *
	 * @param int   $event_id Event post id.
	 * @param array $response Result from Rsvp_Service::respond().
	 */
	private static function send_confirmation( int $event_id, array $response ): void {
		global $wpdb;
		$table = Schema::table();
		$email = $wpdb->get_var( $wpdb->prepare( "SELECT email FROM {$table} WHERE id = %d", $response['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$link  = add_query_arg(
			array(
				'action'   => self::CANCEL,
				'event_id' => $event_id,
				'token'    => $response['token'],
			),
			admin_url( 'admin-post.php' )
		);
		$title = get_the_title( $event_id );
		$body  = Rsvp_Service::CONFIRMED === $response['status']
			/* translators: %s: event title. */
			? sprintf( __( "You're confirmed for %s.", 'event-rsvp' ), $title )
			/* translators: %s: event title. */
			: sprintf( __( "%s is full, so you're on the waiting list. We'll email you if a seat opens.", 'event-rsvp' ), $title );
		/* translators: %s: cancel link. */
		$body .= "\n\n" . sprintf( __( 'Can no longer come? Cancel here: %s', 'event-rsvp' ), $link );
		/* translators: %s: event title. */
		wp_mail( $email, sprintf( __( 'Your RSVP: %s', 'event-rsvp' ), $title ), $body );
	}

	/**
	 * Text for each result code.
	 *
	 * @param string $code Result code.
	 */
	public static function message( string $code ): string {
		$messages = array(
			'thanks'         => __( 'Thanks!', 'event-rsvp' ),
			'confirmed'      => __( "You're in. Check your email for the details.", 'event-rsvp' ),
			'waitlisted'     => __( "The event is full, so you're on the waiting list. We'll email you if a seat opens.", 'event-rsvp' ),
			'cancelled'      => __( 'Your RSVP is cancelled.', 'event-rsvp' ),
			'rsvp_duplicate' => __( 'You have already responded to this event.', 'event-rsvp' ),
			'rsvp_closed'    => __( 'RSVPs for this event are closed.', 'event-rsvp' ),
			'rsvp_not_found' => __( 'That cancellation link is not valid.', 'event-rsvp' ),
		);
		return $messages[ $code ] ?? __( 'Please check your details and try again.', 'event-rsvp' );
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
