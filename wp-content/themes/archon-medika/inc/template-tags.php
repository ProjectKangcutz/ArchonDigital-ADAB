<?php
/**
 * Custom template tags for Archon Medika.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Output the Archon Medika brand emblem SVG.
 *
 * @param int $size Icon dimensions in px.
 */
function archon_medika_brand_mark( $size = 24 ) {
	$size = absint( $size );
	?>
	<svg width="<?php echo esc_attr( $size ); ?>" height="<?php echo esc_attr( $size ); ?>" viewBox="0 0 24 24" fill="none" aria-hidden="true">
		<path d="M9.5 4H14.5V9.5H20V14.5H14.5V20H9.5V14.5H4V9.5H9.5V4Z" fill="currentColor" />
		<path d="M15.5 5.5C17.5 5.5 19 7 19 9C17 9 15.5 7.5 15.5 5.5Z" fill="#34B77A" />
	</svg>
	<?php
}

/**
 * Output a clean inline SVG icon from a curated pharmacy set.
 *
 * @param string $name Icon identifier.
 * @param int    $size Pixel dimensions.
 */
function archon_medika_icon( $name, $size = 20 ) {
	$size = absint( $size );
	$svg  = '';

	switch ( $name ) {
		case 'search':
			$svg = '<circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="2"/><path d="M20 20L16.5 16.5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>';
			break;
		case 'bag':
			$svg = '<path d="M6 7H18L19 20H5L6 7Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M9 7V5C9 3.34315 10.3431 2 12 2C13.6569 2 15 3.34315 15 5V7" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>';
			break;
		case 'chat':
			$svg = '<path d="M21 11.5C21 16.1944 16.9706 20 12 20C10.506 20 9.097 19.655 7.857 19.044L3 20.5L4.236 16.342C3.448 14.94 3 13.279 3 11.5C3 6.80558 7.02944 3 12 3C16.9706 3 21 6.80558 21 11.5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/>';
			break;
		case 'arrow_right':
			$svg = '<path d="M5 12H19M19 12L13 6M19 12L13 18" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>';
			break;
		case 'arrow_up':
			$svg = '<path d="M12 19V5M12 5L6 11M12 5L18 11" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>';
			break;
		case 'chevron_left':
			$svg = '<path d="M15 18L9 12L15 6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>';
			break;
		case 'chevron_right':
			$svg = '<path d="M9 18L15 12L9 6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>';
			break;
		case 'plus':
			$svg = '<path d="M12 5V19M5 12H19" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>';
			break;
		case 'location':
			$svg = '<path d="M12 21C16 17 19 13.5 19 10C19 6.13401 15.866 3 12 3C8.13401 3 5 6.13401 5 10C5 13.5 8 17 12 21Z" stroke="currentColor" stroke-width="2"/><circle cx="12" cy="10" r="2.5" stroke="currentColor" stroke-width="2"/>';
			break;
		case 'info':
			$svg = '<circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 11V16M12 8H12.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>';
			break;
		case 'check':
			$svg = '<circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M8.5 12.5L10.8 14.8L15.5 9.8" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>';
			break;
		case 'shield':
			$svg = '<path d="M12 3L19 6V12C19 16.5 16 19.7 12 21C8 19.7 5 16.5 5 12V6L12 3Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M9.5 12.2L11.2 13.9L14.8 10.3" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>';
			break;
		case 'menu':
			$svg = '<path d="M4 7H20M4 12H20M4 17H20" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>';
			break;
		case 'close':
			$svg = '<path d="M6 6L18 18M18 6L6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>';
			break;
		default:
			$svg = '<rect x="5" y="5" width="14" height="14" rx="3" stroke="currentColor" stroke-width="2"/><path d="M12 8.5V15.5M8.5 12H15.5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>';
			break;
	}

	printf(
		'<svg width="%1$d" height="%1$d" viewBox="0 0 24 24" fill="none" aria-hidden="true">%2$s</svg>',
		$size,
		$svg // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static trusted SVG geometry.
	);
}

/**
 * Display post publication date safely.
 */
function archon_medika_posted_on() {
	$time_string = '<time class="entry-date published" datetime="%1$s">%2$s</time>';
	$time_string = sprintf(
		$time_string,
		esc_attr( get_the_date( DATE_W3C ) ),
		esc_html( get_the_date() )
	);

	echo '<span class="am-posted-on">' . $time_string . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}

/**
 * Estimate reading time in minutes for articles.
 *
 * @param int|null $post_id Optional post ID.
 * @return string
 */
function archon_medika_reading_time( $post_id = null ) {
	$content    = get_post_field( 'post_content', $post_id ? $post_id : get_the_ID() );
	$word_count = str_word_count( wp_strip_all_tags( (string) $content ) );
	$minutes    = max( 1, (int) ceil( $word_count / 200 ) );

	return sprintf(
		/* translators: %d: reading minutes */
		esc_html__( '%d mnt baca', 'archon-medika' ),
		$minutes
	);
}
