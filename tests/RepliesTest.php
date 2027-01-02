<?php
/**
 * What can go wrong around a reply: repeats, floods, failed writes and mail, and links
 * that mail scanners open.
 *
 * @package EventRsvp
 */

use EventRsvp\Form;
use EventRsvp\Reply;
use EventRsvp\Rsvp_Service;

require_once __DIR__ . '/class-rsvp-test-case.php';

/**
 * The public side of a reply.
 */
class RepliesTest extends Rsvp_Test_Case {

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
		$_POST = $_GET = $_REQUEST = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		parent::tear_down();
	}

	private function mails(): array {
		return tests_retrieve_phpmailer_instance()->mock_sent;
	}

	private function status_of( int $event, string $email ): string {
		return wp_list_pluck( Rsvp_Service::responses( $event ), 'status', 'email' )[ $email ];
	}

	/** Opens the cancel link (GET) or presses its button (POST) and returns the page. */
	private function cancel_page( int $event, string $token, string $method ): string {
		$_REQUEST                  = array( 'event_id' => $event, 'token' => $token );
		$_SERVER['REQUEST_METHOD'] = $method;
		try {
			Form::handle_cancel();
		} catch ( WPDieException $e ) {
			return $e->getMessage();
		}
		return '';
	}

	public function test_opening_the_cancel_link_changes_nothing_until_the_button_is_pressed(): void {
		$event = $this->event( 1 );
		$ana   = Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );

		$page = $this->cancel_page( $event, $ana['token'], 'GET' );
		$this->assertStringContainsString( 'Yes, cancel my RSVP', $page );
		$this->assertSame( 'confirmed', $this->status_of( $event, 'ana@example.com' ) );

		$this->assertStringContainsString( 'is cancelled', $this->cancel_page( $event, $ana['token'], 'POST' ) );
		$this->assertSame( 'cancelled', $this->status_of( $event, 'ana@example.com' ) );

		$this->assertStringContainsString( 'not valid', $this->cancel_page( $event, $ana['token'], 'GET' ) );
		$this->assertStringContainsString( 'not valid', $this->cancel_page( $event, 'guess', 'POST' ) );
	}

	public function test_a_repeat_reply_gets_the_first_answer_and_at_most_one_new_email_an_hour(): void {
		$event = $this->event( 2 );
		$first = Reply::from_visitor( $event, 'Ana', 'ana@example.com', 0, '' );
		$again = Reply::from_visitor( $event, 'Somebody', 'Ana@example.com', 3, '' );
		$this->assertSame( $first, $again );
		$this->assertCount( 1, $this->mails(), 'a double click sends one email' );

		$id = (int) Rsvp_Service::responses( $event )[0]->id;
		delete_transient( 'event_rsvp_mailed_' . $id );
		Reply::from_visitor( $event, 'Ana', 'ana@example.com', 0, '' );
		Reply::from_visitor( $event, 'Ana', 'ana@example.com', 0, '' );
		$this->assertCount( 2, $this->mails() );
		$body = $this->mails()[1]['body'];
		$this->assertStringContainsString( 'nothing has changed', $body );
		$this->assertSame( '0', Rsvp_Service::find( $event, $id )->guests );

		preg_match( '/token=(\w+)/', $body, $m );
		$this->assertTrue( Rsvp_Service::can_cancel( $event, $m[1] ), 'the new link works' );
	}

	public function test_one_address_cannot_fill_an_event(): void {
		$event = $this->event( 100 );
		add_filter( 'event_rsvp_replies_per_address', static fn() => 2 );
		$this->assertIsArray( Reply::from_visitor( $event, 'A', 'a@example.com', 0, '' ) );
		$this->assertIsArray( Reply::from_visitor( $event, 'B', 'b@example.com', 0, '' ) );
		$this->assertSame( 'rsvp_too_many', Reply::from_visitor( $event, 'C', 'c@example.com', 0, '' )->get_error_code() );

		add_filter( 'event_rsvp_visitor_address', static fn() => '203.0.113.9' );
		$this->assertIsArray( Reply::from_visitor( $event, 'C', 'c@example.com', 0, '' ) );
	}

	public function test_nobody_is_told_they_have_a_seat_that_was_not_saved(): void {
		global $wpdb;
		$event = $this->event( 5 );
		$this->assertSame( 'rsvp_invalid', Rsvp_Service::respond( $event, str_repeat( 'x', 201 ), 'x@example.com' )->get_error_code() );

		$break = static fn( $q ) => str_starts_with( $q, 'INSERT INTO `' . EventRsvp\Schema::table() ) ? 'INSERT INTO no_such_table VALUES (1)' : $q;
		add_filter( 'query', $break );
		$quiet  = $wpdb->suppress_errors();
		$result = Reply::from_visitor( $event, 'Ana', 'ana@example.com', 0, '' );
		$wpdb->suppress_errors( $quiet );
		remove_filter( 'query', $break );

		$this->assertSame( 'rsvp_not_saved', $result->get_error_code() );
		$this->assertSame( array(), $this->mails() );
	}

	public function test_the_page_says_so_when_the_email_could_not_be_sent(): void {
		$event = $this->event( 5 );
		add_filter( 'pre_wp_mail', '__return_false' );
		$_POST = array(
			'event_id'    => $event,
			'_rsvp_nonce' => wp_create_nonce( Form::ACTION . '_' . $event ),
			'rsvp_name'   => 'Ana',
			'rsvp_email'  => 'ana@example.com',
		);
		Form::handle_submit();
		$this->assertStringContainsString( 'mail=0', $this->redirect );
		$this->assertStringContainsString( "couldn't send the email", Form::message( 'confirmed', 0, true ) );
	}

	public function test_the_visitor_returns_to_the_page_the_form_was_on(): void {
		$event = $this->event( 5 );
		$other = $this->event( 5 );
		$_POST = $_REQUEST = array(
			'event_id'         => $event,
			'_rsvp_nonce'      => wp_create_nonce( Form::ACTION . '_' . $event ),
			'_wp_http_referer' => '/?rsvp_event=meetup&rsvp=rsvp_invalid&pos=2',
			'rsvp_name'        => 'Ana',
			'rsvp_email'       => 'ana@example.com',
		);
		Form::handle_submit();
		$this->assertStringStartsWith( '/?rsvp_event=meetup&rsvp=confirmed', $this->redirect );
		$this->assertStringNotContainsString( 'pos=', $this->redirect );

		// Two forms on that page: only the one they used shows the answer.
		$_GET = array( 'rsvp' => 'confirmed', 'rsvp_for' => (string) $event );
		$this->assertStringContainsString( "You&#039;re in!", Form::render( $event ) );
		$this->assertStringNotContainsString( "You&#039;re in!", Form::render( $other ) );
	}

	public function test_nobody_is_moved_up_once_the_event_has_started(): void {
		$event = $this->event( 1 );
		$ana   = Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );
		Rsvp_Service::respond( $event, 'Ben', 'ben@example.com' );
		update_post_meta( $event, '_rsvp_starts_at', gmdate( 'Y-m-d H:i', time() - HOUR_IN_SECONDS ) );

		Rsvp_Service::cancel_by_organiser( $event, $ana['id'] );
		$this->assertSame( 'waitlisted', $this->status_of( $event, 'ben@example.com' ) );
		$this->assertSame( array(), $this->mails() );
	}

	public function test_a_guest_hears_that_an_organiser_cancelled_them(): void {
		$event = $this->event( 5 );
		wp_update_post( array( 'ID' => $event, 'post_title' => "Ben's talk & pizza" ) );
		$ana = Rsvp_Service::respond( $event, 'http://spam.example Ana', 'ana@example.com' );
		Rsvp_Service::cancel_by_organiser( $event, $ana['id'] );

		$mail = $this->mails()[0];
		$this->assertSame( 'ana@example.com', $mail['to'][0][0] );
		$this->assertStringNotContainsString( '&#', $mail['subject'] . $mail['body'] );
		$this->assertStringContainsString( 'talk & pizza', $mail['body'] );
		$this->assertStringNotContainsString( 'spam', $mail['body'] );
		$this->assertStringContainsString( 'Hi there,', $mail['body'] );
	}

	public function test_emails_are_sent_after_the_lock_is_released(): void {
		global $wpdb;
		$event = $this->event( 1 );
		$ana   = Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );
		Rsvp_Service::respond( $event, 'Ben', 'ben@example.com' );

		$held = array();
		add_action(
			'event_rsvp_promoted',
			static function () use ( $wpdb, &$held ) {
				$held[] = (int) $wpdb->get_var( 'SELECT RELEASE_ALL_LOCKS()' );
			}
		);
		Rsvp_Service::cancel( $event, $ana['token'] );
		$this->assertSame( array( 0 ), $held );
	}
}
