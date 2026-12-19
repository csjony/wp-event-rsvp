<?php
/**
 * Form, block and CSV export.
 *
 * @package EventRsvp
 */

use EventRsvp\Admin;
use EventRsvp\Form;

require_once __DIR__ . '/class-rsvp-test-case.php';

/**
 * The public form and organiser tools.
 */
class FormAndAdminTest extends Rsvp_Test_Case {

	public function set_up(): void {
		parent::set_up();
		add_filter( 'event_rsvp_exit_after_redirect', '__return_false' );
		add_filter( 'wp_redirect', array( $this, 'capture_redirect' ) );
		reset_phpmailer_instance();
	}

	public function tear_down(): void {
		$_POST = array();
		parent::tear_down();
	}

	/** @var string */
	private $redirect = '';

	public function capture_redirect( $location ) {
		$this->redirect = $location;
		return false; // stop the actual redirect
	}

	public function test_form_has_a_nonce_and_escapes_output(): void {
		$event = $this->event( 5 );
		$html  = do_shortcode( "[event_rsvp event=\"{$event}\"]" );

		$this->assertStringContainsString( 'name="_rsvp_nonce"', $html );
		$this->assertStringContainsString( '5 of 5 seats left', $html );

		$_GET['rsvp'] = '<script>alert(1)</script>';
		$this->assertStringNotContainsString( '<script>', Form::render( $event ) );
		unset( $_GET['rsvp'] );
	}

	public function test_block_renders_the_same_form(): void {
		$event = $this->event();
		$html  = do_blocks( '<!-- wp:event-rsvp/form {"eventId":' . $event . '} /-->' );
		$this->assertStringContainsString( 'event_rsvp_submit', $html );
	}

	public function test_submission_needs_a_valid_nonce(): void {
		$event = $this->event();
		$_POST = array(
			'event_id'    => $event,
			'_rsvp_nonce' => 'forged',
			'rsvp_name'   => 'Ana',
			'rsvp_email'  => 'ana@example.com',
		);
		$this->expectException( WPDieException::class );
		Form::handle_submit();
	}

	public function test_valid_submission_records_and_emails_a_cancel_link(): void {
		$event = $this->event();
		$_POST = array(
			'event_id'    => $event,
			'_rsvp_nonce' => wp_create_nonce( Form::ACTION . '_' . $event ),
			'rsvp_name'   => 'Ana',
			'rsvp_email'  => 'ana@example.com',
			'rsvp_guests' => '1',
		);
		Form::handle_submit();

		$this->assertStringContainsString( 'rsvp=confirmed', $this->redirect );
		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertSame( 'ana@example.com', $mail->to[0][0] );
		$this->assertStringContainsString( 'action=event_rsvp_cancel', $mail->body );
	}

	public function test_honeypot_submissions_are_dropped_quietly(): void {
		$event = $this->event();
		$_POST = array(
			'event_id'     => $event,
			'_rsvp_nonce'  => wp_create_nonce( Form::ACTION . '_' . $event ),
			'rsvp_name'    => 'Bot',
			'rsvp_email'   => 'bot@example.com',
			'rsvp_website' => 'http://spam.example',
		);
		Form::handle_submit();

		$this->assertStringContainsString( 'rsvp=thanks', $this->redirect );
		$this->assertSame( array(), EventRsvp\Rsvp_Service::responses( $event ) );
	}

	public function test_csv_export_neutralises_formulas(): void {
		$csv = Admin::to_csv(
			array(
				(object) array(
					'name'       => '=HYPERLINK("http://evil.example","x")',
					'email'      => 'a@example.com',
					'guests'     => 0,
					'status'     => 'confirmed',
					'created_at' => '2026-12-19 10:00:00',
				),
			)
		);
		$this->assertStringContainsString( "\"'=HYPERLINK(", $csv );
		$this->assertStringStartsWith( 'Name,Email,Guests,Status', $csv );
	}
}
