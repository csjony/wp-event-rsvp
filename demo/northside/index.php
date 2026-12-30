<?php
/**
 * The programme.
 *
 * @package EventRsvpDemo
 */

use EventRsvp\Event_Post_Type;
use EventRsvp\Rsvp_Service;

get_header();
?>
<div class="programme">
	<h1>What's on</h1>
	<?php
	while ( have_posts() ) :
		the_post();
		$northside_id    = get_the_ID();
		$northside_start = Event_Post_Type::starts_at( $northside_id );
		$northside_seats = Rsvp_Service::summary( $northside_id );
		$northside_at    = $northside_start ? $northside_start->getTimestamp() : 0;
		?>
		<div class="programme__day">
			<p><b><?php echo esc_html( wp_date( 'j F', $northside_at ) ); ?></b><?php echo esc_html( wp_date( 'Y-m-d' ) === wp_date( 'Y-m-d', $northside_at ) ? 'Tonight' : wp_date( 'l', $northside_at ) ); ?></p>
			<a class="programme__card" href="<?php the_permalink(); ?>">
				<div>
					<h2><?php the_title(); ?></h2>
					<p><?php echo esc_html( wp_date( 'g:i a', $northside_at ) . ' · ' . Event_Post_Type::location( $northside_id ) ); ?></p>
					<p class="seats"><?php echo esc_html( $northside_seats['remaining'] ? sprintf( '%d of %d seats left', $northside_seats['remaining'], $northside_seats['capacity'] ) : sprintf( 'Full, %d on the waiting list', $northside_seats['waitlisted'] ) ); ?></p>
				</div>
				<img src="<?php echo esc_url( northside_look( (string) get_post_field( 'post_name' ) )['cover'] ); ?>" width="600" height="600" alt="">
			</a>
		</div>
	<?php endwhile; ?>
</div>
<?php
get_footer();
