<?php
/**
 * One event. The reply card comes from the plugin's block in the content.
 *
 * @package EventRsvpDemo
 */

get_header();
while ( have_posts() ) :
	the_post();
	?>
	<article class="event">
		<img class="event__cover" src="<?php echo esc_url( northside_look( (string) get_post_field( 'post_name' ) )['cover'] ); ?>" width="600" height="600" alt="">
		<div class="event__body">
			<h1><?php the_title(); ?></h1>
			<?php the_content(); ?>
		</div>
	</article>
	<?php
endwhile;
get_footer();
