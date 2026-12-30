<?php
/**
 * Page head and site bar.
 *
 * @package EventRsvpDemo
 */

$northside_look = is_singular( 'rsvp_event' ) ? northside_look( (string) get_post_field( 'post_name', get_queried_object_id() ) ) : null;
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php wp_head(); ?>
</head>
<body <?php body_class(); ?><?php echo $northside_look ? ' style="' . esc_attr( "--tint:{$northside_look['tint']};--accent:{$northside_look['accent']}" ) . '"' : ''; ?>>
<?php wp_body_open(); ?>
<header class="wrap bar">
	<a class="mark" href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php bloginfo( 'name' ); ?></a>
	<a href="<?php echo esc_url( home_url( '/' ) ); ?>">All events</a>
	<?php if ( current_user_can( 'edit_posts' ) ) : ?>
		<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=rsvp_event&page=event-rsvp-attendees' ) ); ?>">Attendees</a>
	<?php endif; ?>
</header>
<main class="wrap">
