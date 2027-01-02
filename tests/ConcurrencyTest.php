<?php
/**
 * The last seats, asked for by many people at the same moment.
 *
 * @package EventRsvp
 */

use EventRsvp\Rsvp_Service;

require_once __DIR__ . '/class-rsvp-test-case.php';

/**
 * Separate PHP processes, each with its own database connection, as on a web server.
 */
class ConcurrencyTest extends Rsvp_Test_Case {
	const PEOPLE = 12;
	const SEATS  = 3;

	public function test_no_overbooking_when_everyone_replies_at_once(): void {
		$event = $this->event( self::SEATS );
		self::commit_transaction(); // The other processes must see the event.

		$go    = microtime( true ) + 3; // Long enough for all of them to load WordPress.
		$procs = array();
		for ( $i = 0; $i < self::PEOPLE; $i++ ) {
			$pipes   = array();
			$proc    = proc_open( array( PHP_BINARY, __DIR__ . '/reply-at.php', (string) $event, "guest{$i}@example.com", (string) $go ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
			$procs[] = array( $proc, $pipes );
		}
		$answers = array();
		foreach ( $procs as list( $proc, $pipes ) ) {
			$answers[] = trim( stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] ) );
			proc_close( $proc );
		}
		$summary = Rsvp_Service::summary( $event );
		wp_delete_post( $event, true );
		self::commit_transaction();

		$count = array_count_values( $answers );
		ksort( $count );
		$this->assertSame(
			array(
				'confirmed'  => self::SEATS,
				'waitlisted' => self::PEOPLE - self::SEATS,
			),
			$count
		);
		$this->assertSame( self::SEATS, $summary['taken'] );
	}
}
