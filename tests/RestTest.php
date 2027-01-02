<?php
/**
 * REST API.
 *
 * @package EventRsvp
 */

use EventRsvp\Rsvp_Service;

require_once __DIR__ . '/class-rsvp-test-case.php';

/**
 * Routes and permissions.
 */
class RestTest extends Rsvp_Test_Case {

	private function request( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/event-rsvp/v1' . $path );
		foreach ( $params as $k => $v ) {
			$request->set_param( $k, $v );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_summary_is_public_for_published_events_only(): void {
		$event = $this->event( 10 );
		Rsvp_Service::respond( $event, 'Ana', 'ana@example.com', 2 );

		$res = $this->request( 'GET', "/events/{$event}/summary" );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 7, $res->get_data()['remaining'] );

		$draft = self::factory()->post->create( array( 'post_type' => 'rsvp_event', 'post_status' => 'draft' ) );
		$this->assertSame( 404, $this->request( 'GET', "/events/{$draft}/summary" )->get_status() );
	}

	public function test_responses_need_permission_to_edit_the_event(): void {
		$event = $this->event();
		Rsvp_Service::respond( $event, 'Ana', 'ana@example.com' );

		$this->assertSame( 401, $this->request( 'GET', "/events/{$event}/responses" )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->request( 'GET', "/events/{$event}/responses" )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$res = $this->request( 'GET', "/events/{$event}/responses" );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'ana@example.com', $res->get_data()[0]['email'] );
	}

	public function test_create_validates_and_never_returns_the_token(): void {
		$event = $this->event( 1 );

		$res = $this->request( 'POST', "/events/{$event}/responses", array( 'name' => 'Ana', 'email' => 'ana@example.com' ) );
		$this->assertSame( 201, $res->get_status() );
		$this->assertSame( array( 'status' => 'confirmed', 'emailed' => true ), $res->get_data() );

		$bad = $this->request( 'POST', "/events/{$event}/responses", array( 'name' => 'Ben', 'email' => 'nope' ) );
		$this->assertSame( 400, $bad->get_status() );

		$too_many = $this->request( 'POST', "/events/{$event}/responses", array( 'name' => 'Cy', 'email' => 'cy@example.com', 'guests' => 50 ) );
		$this->assertSame( 400, $too_many->get_status() );
	}
}
