<?php
/**
 * Who can see what, and what is left when data should be gone.
 *
 * @package EventRsvp
 */

use EventRsvp\Admin;
use EventRsvp\Attendees_Page;
use EventRsvp\Calendar;
use EventRsvp\Event_Post_Type;
use EventRsvp\Form;
use EventRsvp\Privacy;
use EventRsvp\Rsvp_Service;

require_once __DIR__ . '/class-rsvp-test-case.php';

/**
 * Hidden events, personal data requests, deletion.
 */
class PrivacyTest extends Rsvp_Test_Case {

	public function tear_down(): void {
		$_POST = array();
		parent::tear_down();
	}

	public function test_hidden_events_stay_hidden_everywhere(): void {
		$event = $this->event( 5 );
		update_post_meta( $event, '_rsvp_location', 'Secret cellar' );

		foreach ( array( array( 'post_status' => 'draft' ), array( 'post_status' => 'publish', 'post_password' => 'pw' ) ) as $change ) {
			wp_update_post( array( 'ID' => $event ) + $change );
			$this->assertSame( '', do_shortcode( "[event_rsvp event=\"{$event}\"]" ) );
			$this->assertSame( '', Calendar::ics( $event ) );
			$summary = rest_get_server()->dispatch( new WP_REST_Request( 'GET', "/event-rsvp/v1/events/{$event}/summary" ) );
			$this->assertSame( 404, $summary->get_status() );
			$post = rest_get_server()->dispatch( new WP_REST_Request( 'GET', "/wp/v2/rsvp_event/{$event}" ) );
			$this->assertStringNotContainsString( 'cellar', wp_json_encode( $post->get_data() ) );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertStringContainsString( 'Secret cellar', Form::render( $event ), 'the editor preview still works' );
	}

	public function test_contributors_do_not_see_other_peoples_events(): void {
		$this->event( 5 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$this->assertSame( array(), Attendees_Page::events() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertCount( 1, Attendees_Page::events() );
	}

	public function test_wordpress_can_export_and_erase_a_person(): void {
		$event = $this->event( 1 );
		Rsvp_Service::respond( $event, 'Ana', 'ana@example.com', 0, 'Nut allergy' );
		Rsvp_Service::respond( $event, 'Ben', 'ben@example.com' );

		$exporter = apply_filters( 'wp_privacy_personal_data_exporters', array() )['event-rsvp']['callback'];
		$export   = $exporter( 'Ana@example.com', 1 );
		$this->assertTrue( $export['done'] );
		$this->assertContains( array( 'name' => 'Note', 'value' => 'Nut allergy' ), $export['data'][0]['data'] );

		$eraser = apply_filters( 'wp_privacy_personal_data_erasers', array() )['event-rsvp']['callback'];
		$this->assertTrue( $eraser( 'ana@example.com', 1 )['items_removed'] );
		$left = Rsvp_Service::responses( $event );
		$this->assertCount( 1, $left );
		$this->assertSame( 'confirmed', $left[0]->status, 'the seat went to the next person' );
		$this->assertSame( array(), Privacy::export( 'ana@example.com' )['data'] );
	}

	public function test_the_guest_list_goes_with_the_event(): void {
		$event = $this->event( 5 );
		$keep  = $this->event( 5 );
		Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );
		Rsvp_Service::respond( $keep, 'Ana', 'ana@example.com' );

		wp_trash_post( $event );
		$this->assertCount( 1, Rsvp_Service::responses( $event ), 'the bin can be undone' );
		wp_delete_post( $event, true );
		$this->assertCount( 0, Rsvp_Service::responses( $event ) );
		$this->assertCount( 1, Rsvp_Service::responses( $keep ) );
	}

	public function test_the_editor_uses_the_sites_clock_and_the_email_has_the_new_place(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$event = $this->event( 1 );
		Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );
		Rsvp_Service::respond( $event, 'Ben', 'ben@example.com' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		reset_phpmailer_instance();

		$year  = (int) gmdate( 'Y' ) + 1;
		$_POST = array(
			'_rsvp_meta_nonce' => wp_create_nonce( 'event_rsvp_save_' . $event ),
			'_rsvp_starts_at'  => "{$year}-07-01T19:00",
			'_rsvp_capacity'   => '2',
			'_rsvp_location'   => 'The new room',
		);
		Admin::save( $event );

		$this->assertSame( "{$year}-07-01 17:00", get_post_meta( $event, '_rsvp_starts_at', true ) );
		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertSame( 'ben@example.com', $mail->to[0][0] );
		$this->assertStringContainsString( 'The new room', $mail->body );
		$this->assertStringContainsString( '7:00 pm', $mail->body );

		ob_start();
		Admin::meta_box( get_post( $event ) );
		$box = (string) ob_get_clean();
		$this->assertStringContainsString( "value=\"{$year}-07-01T19:00\"", $box );
		$this->assertStringContainsString( 'Starts (CEST)', $box );
		$this->assertSame( '', Event_Post_Type::sanitize_datetime( '2027-02-31 18:00' ) );
	}

	public function test_seats_added_through_the_rest_api_let_people_in(): void {
		$event = $this->event( 1 );
		Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );
		Rsvp_Service::respond( $event, 'Ben', 'ben@example.com' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$request = new WP_REST_Request( 'POST', "/wp/v2/rsvp_event/{$event}" );
		$request->set_param( 'meta', array( '_rsvp_capacity' => 2 ) );
		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );
		$this->assertSame( 2, Rsvp_Service::summary( $event )['taken'] );
	}
}
