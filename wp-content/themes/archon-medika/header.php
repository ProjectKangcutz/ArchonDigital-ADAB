<?php
/**
 * The header for our theme.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?><!doctype html>
<html <?php language_attributes(); ?> class="scroll-smooth">
<head>
	<!-- Website theme developed by Archon Digital - https://archondigital.web.id/ -->
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<script>document.documentElement.classList.add('js-motion');</script>
	<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<a class="skip-link screen-reader-text" href="#primary">
	<?php esc_html_e( 'Lewati ke konten utama', 'archon-medika' ); ?>
</a>

<div id="page" class="am-site-wrapper">
	<?php
	if ( archon_medika_get_option( 'archon_show_announcement', true ) ) {
		get_template_part( 'template-parts/header/announcement-bar' );
	}
	get_template_part( 'template-parts/header/site-header' );
	?>
