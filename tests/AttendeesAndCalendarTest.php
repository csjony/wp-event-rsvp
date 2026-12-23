<?php
/**
 * Calendar files, emails, the attendee actions and the REST check-in.
 *
 * @package EventRsvp
 */

use EventRsvp\Attendees_Page;
use EventRsvp\Calendar;
use EventRsvp\Form;
use EventRsvp\Rsvp_Service;

require_once __DIR__ . '/class-rsvp-test-case.php';

/**
 * Features added in 1.0.
 */
class AttendeesAndCalendarTest extends Rsvp_Test_Case {

	/** @var string */
	private $redirect = '';

	public function set_up(): void {
		parent::set_up();
		add_filter( 'event_rsvp_exit_after_redirect', '__return_false' );
		add_filter(
			'wp_redirect',
			function ( $location ) {
				$this->redirect = $location;
				return false;
			}
		);
		reset_phpmailer_instance();
	}

	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	public function test_ics_has_the_times_and_escapes_text(): void {
		$event = $this->event( 10, '2027-01-03 18:00' );
		wp_update_post(
			array(
				'ID'         => $event,
				'post_title' => 'Talks; pizza, and more',
			)
		);
		update_post_meta( $event, '_rsvp_duration', 90 );
		update_post_meta( $event, '_rsvp_location', 'The Workshop, Manchester' );

		$ics = Calendar::ics( $event );
		$this->assertStringContainsString( "DTSTART:20270103T180000Z\r\n", $ics );
		$this->assertStringContainsString( "DTEND:20270103T193000Z\r\n", $ics );
		$this->assertStringContainsString( 'SUMMARY:Talks\; pizza\, and more', $ics );
		$this->assertStringContainsString( 'LOCATION:The Workshop\, Manchester', $ics );
		foreach ( explode( "\r\n", $ics ) as $line ) {
			$this->assertLessThanOrEqual( 75, strlen( $line ) );
		}
		$this->assertStringContainsString( 'dates=20270103T180000Z/20270103T193000Z', Calendar::google_url( $event ) );

		$draft = self::factory()->post->create( array( 'post_type' => 'rsvp_event', 'post_status' => 'draft' ) );
		$this->assertSame( '', Calendar::ics( $draft ) );
	}

	public function test_the_card_shows_the_waiting_list_when_full(): void {
		$event = $this->event( 1 );
		Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );
		Rsvp_Service::respond( $event, 'Ben', 'ben@example.com' );

		$html = Form::render( $event );
		$this->assertStringContainsString( 'Join the waiting list', $html );
		$this->assertStringContainsString( 'Full, with 1 person on the waiting list', $html );
		$this->assertStringContainsString( 'action=event_rsvp_ics', $html );
		$this->assertMatchesRegularExpression( '/ to [^<]+ UTC</', $html );

		$_GET['rsvp'] = 'waitlisted';
		$_GET['pos']  = '3';
		$this->assertStringContainsString( 'number 3 on the waiting list', Form::render( $event ) );
		unset( $_GET['rsvp'], $_GET['pos'] );
	}

	public function test_waitlisted_submission_redirects_with_the_place_in_line_and_emails_it(): void {
		$event = $this->event( 1 );
		Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );
		$_POST = array(
			'event_id'    => $event,
			'_rsvp_nonce' => wp_create_nonce( Form::ACTION . '_' . $event ),
			'rsvp_name'   => 'Ben Hughes',
			'rsvp_email'  => 'ben@example.com',
			'rsvp_note'   => 'Vegetarian',
		);
		Form::handle_submit();

		$this->assertStringContainsString( 'rsvp=waitlisted', $this->redirect );
		$this->assertStringContainsString( 'pos=1', $this->redirect );
		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertStringContainsString( "Hi Ben, Community meetup is full, so you're number 1", $mail->body );
	}

	public function test_a_freed_seat_emails_the_person_who_moves_up(): void {
		$event = $this->event( 1 );
		$ana   = Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );
		Rsvp_Service::respond( $event, 'Ben', 'ben@example.com' );
		reset_phpmailer_instance();

		Rsvp_Service::cancel( $event, $ana['token'] );

		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertSame( 'ben@example.com', $mail->to[0][0] );
		$this->assertStringContainsString( 'a seat opened up', $mail->body );
	}

	public function test_attendee_actions_need_the_nonce_and_permission(): void {
		$event = $this->event( 5 );
		$ana   = Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$_POST = $_REQUEST = array(
			'event_id'    => $event,
			'response_id' => $ana['id'],
			'op'          => 'check_in',
			'_wpnonce'    => wp_create_nonce( Attendees_Page::ACTION . '_' . $event ),
		);
		try {
			Attendees_Page::handle();
			$this->fail( 'A subscriber should not be able to check people in.' );
		} catch ( WPDieException $e ) {
			$this->assertNull( Rsvp_Service::find( $event, $ana['id'] )->checked_in_at );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_POST['_wpnonce'] = $_REQUEST['_wpnonce'] = wp_create_nonce( Attendees_Page::ACTION . '_' . $event );
		Attendees_Page::handle();
		$this->assertNotNull( Rsvp_Service::find( $event, $ana['id'] )->checked_in_at );
		$this->assertStringContainsString( 'done=check_in', $this->redirect );
	}

	public function test_attendee_screen_lists_people_with_their_status(): void {
		$event = $this->event( 1 );
		Rsvp_Service::respond( $event, 'Ana Ortiz', 'ana@example.com' );
		Rsvp_Service::respond( $event, 'Ben <b>Hughes</b>', 'ben@example.com', 0, 'Wheelchair user' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_GET['event_id'] = (string) $event;

		ob_start();
		Attendees_Page::render();
		$html = (string) ob_get_clean();
		unset( $_GET['event_id'] );

		$this->assertStringContainsString( 'Ana Ortiz', $html );
		$this->assertStringContainsString( 'Waiting · #1', $html );
		$this->assertStringContainsString( 'Wheelchair user', $html );
		$this->assertStringNotContainsString( '<b>Hughes', $html );
	}

	public function test_rest_check_in_is_for_organisers(): void {
		$event = $this->event();
		$ana   = Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );
		$path  = "/event-rsvp/v1/events/{$event}/responses/{$ana['id']}/check-in";

		$this->assertSame( 401, rest_get_server()->dispatch( new WP_REST_Request( 'POST', $path ) )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$res = rest_get_server()->dispatch( new WP_REST_Request( 'POST', $path ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertNotNull( $res->get_data()['checked_in_at'] );
	}

	public function test_datetime_local_values_are_accepted(): void {
		$this->assertSame( '2027-01-03 18:00', EventRsvp\Event_Post_Type::sanitize_datetime( '2027-01-03T18:00' ) );
		$this->assertSame( '2027-01-03 18:00', EventRsvp\Event_Post_Type::sanitize_datetime( '2027-01-03 18:00:00' ) );
		$this->assertSame( '', EventRsvp\Event_Post_Type::sanitize_datetime( 'next friday' ) );
	}
}
