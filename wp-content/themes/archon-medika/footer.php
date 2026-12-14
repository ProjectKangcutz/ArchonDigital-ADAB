<?php
/**
 * The footer for our theme.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_template_part( 'template-parts/footer/site-footer' );
get_template_part( 'template-parts/components/floating-actions' );
?>
</div><!-- #page -->
<?php wp_footer(); ?>
</body>
</html>
