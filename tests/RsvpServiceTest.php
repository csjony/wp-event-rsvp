<?php
/**
 * RSVP rules.
 *
 * @package EventRsvp
 */

use EventRsvp\Rsvp_Service;

require_once __DIR__ . '/class-rsvp-test-case.php';

/**
 * Capacity, waiting list, cancellation.
 */
class RsvpServiceTest extends Rsvp_Test_Case {

	public function test_confirms_until_full_then_waitlists(): void {
		$event = $this->event( 3 );

		$this->assertSame( 'confirmed', Rsvp_Service::respond( $event, 'Ana', 'ana@example.com', 1 )['status'] );
		$this->assertSame( 'confirmed', Rsvp_Service::respond( $event, 'Ben', 'ben@example.com' )['status'] );
		$this->assertSame( 'waitlisted', Rsvp_Service::respond( $event, 'Cy', 'cy@example.com' )['status'] );

		$this->assertSame(
			array(
				'capacity'   => 3,
				'taken'      => 3,
				'remaining'  => 0,
				'waitlisted' => 1,
				'checked_in' => 0,
				'cancelled'  => 0,
			),
			Rsvp_Service::summary( $event )
		);
	}

	public function test_cancelling_moves_the_waiting_list_up(): void {
		$event = $this->event( 1 );
		$ana   = Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );
		Rsvp_Service::respond( $event, 'Ben', 'ben@example.com' );

		$this->assertTrue( Rsvp_Service::cancel( $event, $ana['token'] ) );

		$statuses = wp_list_pluck( Rsvp_Service::responses( $event ), 'status', 'email' );
		$this->assertSame( 'cancelled', $statuses['ana@example.com'] );
		$this->assertSame( 'confirmed', $statuses['ben@example.com'] );
	}

	public function test_a_smaller_party_further_down_can_take_the_freed_seat(): void {
		$event = $this->event( 2 );
		$ana   = Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );
		Rsvp_Service::respond( $event, 'Ben', 'ben@example.com' );
		Rsvp_Service::respond( $event, 'Big group', 'group@example.com', 4 );
		Rsvp_Service::respond( $event, 'Cy', 'cy@example.com' );

		Rsvp_Service::cancel( $event, $ana['token'] );

		$statuses = wp_list_pluck( Rsvp_Service::responses( $event ), 'status', 'email' );
		$this->assertSame( 'waitlisted', $statuses['group@example.com'] );
		$this->assertSame( 'confirmed', $statuses['cy@example.com'] );
	}

	public function test_rejects_duplicates_bad_input_and_closed_events(): void {
		$event = $this->event();
		Rsvp_Service::respond( $event, 'Ana', 'Ana@Example.com' );

		$this->assertSame( 'rsvp_duplicate', Rsvp_Service::respond( $event, 'Ana again', 'ana@example.com' )->get_error_code() );
		$this->assertSame( 'rsvp_invalid', Rsvp_Service::respond( $event, 'X', 'not-an-email' )->get_error_code() );
		$this->assertSame( 'rsvp_invalid', Rsvp_Service::respond( $event, 'X', 'x@example.com', 9 )->get_error_code() );

		$past = $this->event( 0, gmdate( 'Y-m-d H:i', time() - HOUR_IN_SECONDS ) );
		$this->assertSame( 'rsvp_closed', Rsvp_Service::respond( $past, 'X', 'x@example.com' )->get_error_code() );

		$draft = self::factory()->post->create( array( 'post_type' => 'rsvp_event', 'post_status' => 'draft' ) );
		$this->assertSame( 'rsvp_closed', Rsvp_Service::respond( $draft, 'X', 'x@example.com' )->get_error_code() );
	}

	public function test_someone_who_cancelled_can_respond_again(): void {
		$event = $this->event();
		$ana   = Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );
		Rsvp_Service::cancel( $event, $ana['token'] );

		$this->assertSame( 'confirmed', Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' )['status'] );
	}

	public function test_tokens_are_stored_hashed_and_wrong_tokens_fail(): void {
		global $wpdb;
		$event = $this->event();
		$ana   = Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );

		$stored = $wpdb->get_var( "SELECT token_hash FROM {$wpdb->prefix}event_rsvp_responses" ); // phpcs:ignore WordPress.DB
		$this->assertNotSame( $ana['token'], $stored );
		$this->assertSame( hash( 'sha256', $ana['token'] ), $stored );

		$this->assertWPError( Rsvp_Service::cancel( $event, 'wrong-token' ) );
		$this->assertWPError( Rsvp_Service::cancel( $this->event(), $ana['token'] ) );
	}

	public function test_waiting_list_positions_and_the_note(): void {
		$event = $this->event( 1 );
		Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );
		$ben = Rsvp_Service::respond( $event, 'Ben', 'ben@example.com', 0, "Step-free access, please.\nThanks!" );
		$cy  = Rsvp_Service::respond( $event, 'Cy', 'cy@example.com' );

		$this->assertSame( 1, $ben['position'] );
		$this->assertSame( 2, $cy['position'] );
		$this->assertSame( "Step-free access, please.\nThanks!", Rsvp_Service::find( $event, $ben['id'] )->note );

		$long = Rsvp_Service::respond( $event, 'Di', 'di@example.com', 0, str_repeat( 'x', 900 ) );
		$this->assertSame( Rsvp_Service::NOTE_LENGTH, strlen( Rsvp_Service::find( $event, $long['id'] )->note ) );
	}

	public function test_check_in_counts_the_whole_party_and_only_confirmed_people(): void {
		$event = $this->event( 3 );
		$ana   = Rsvp_Service::respond( $event, 'Ana', 'ana@example.com', 2 );
		$ben   = Rsvp_Service::respond( $event, 'Ben', 'ben@example.com' );

		$this->assertNotNull( Rsvp_Service::check_in( $event, $ana['id'] )->checked_in_at );
		$this->assertSame( 3, Rsvp_Service::summary( $event )['checked_in'] );
		$this->assertSame( 'rsvp_not_confirmed', Rsvp_Service::check_in( $event, $ben['id'] )->get_error_code() );

		$this->assertNull( Rsvp_Service::check_in( $event, $ana['id'], false )->checked_in_at );
		$this->assertSame( 0, Rsvp_Service::summary( $event )['checked_in'] );
		$this->assertSame( 'rsvp_not_found', Rsvp_Service::check_in( $this->event(), $ana['id'] )->get_error_code() );
	}

	public function test_organisers_can_confirm_over_the_limit_or_cancel_and_promote(): void {
		$event    = $this->event( 1 );
		$promoted = array();
		add_action(
			'event_rsvp_promoted',
			static function ( $id ) use ( &$promoted ) {
				$promoted[] = $id;
			}
		);
		$ana = Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );
		$ben = Rsvp_Service::respond( $event, 'Ben', 'ben@example.com' );
		$cy  = Rsvp_Service::respond( $event, 'Cy', 'cy@example.com' );

		$this->assertTrue( Rsvp_Service::confirm( $event, $ben['id'] ) );
		$this->assertSame( 2, Rsvp_Service::summary( $event )['taken'] );
		$this->assertWPError( Rsvp_Service::confirm( $event, $ana['id'] ) );

		$this->assertTrue( Rsvp_Service::cancel_by_organiser( $event, $ana['id'] ) );
		$this->assertTrue( Rsvp_Service::cancel_by_organiser( $event, $ben['id'] ) );
		$statuses = wp_list_pluck( Rsvp_Service::responses( $event ), 'status', 'email' );
		$this->assertSame( 'confirmed', $statuses['cy@example.com'] );
		$this->assertSame( array( $ben['id'], $cy['id'] ), $promoted );
		$this->assertSame( 2, Rsvp_Service::summary( $event )['cancelled'] );
		$this->assertCount( 1, Rsvp_Service::responses( $event, '', 'CY@' ) );
	}
}
