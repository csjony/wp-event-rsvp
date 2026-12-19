<?php
/**
 * Shared helpers.
 *
 * @package EventRsvp
 */

/**
 * Base test case with an event factory.
 */
abstract class Rsvp_Test_Case extends WP_UnitTestCase {

	/**
	 * Creates a published event.
	 *
	 * @param int    $capacity Seats; 0 for no limit.
	 * @param string $starts   Start time, "Y-m-d H:i" UTC.
	 */
	protected function event( int $capacity = 0, string $starts = '' ): int {
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'rsvp_event',
				'post_status' => 'publish',
				'post_title'  => 'Community meetup',
			)
		);
		update_post_meta( $id, '_rsvp_capacity', $capacity );
		update_post_meta( $id, '_rsvp_starts_at', $starts ? $starts : gmdate( 'Y-m-d H:i', time() + WEEK_IN_SECONDS ) );
		return $id;
	}
}
