<?php
/**
 * Top announcement bar template part.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$announcement_text = archon_medika_get_option(
	'archon_announcement_text',
	__( 'Selamat Datang di Archon Medika | Solusi Kesehatan Keluarga Anda', 'archon-medika' )
);
$announcement_area = archon_medika_get_option(
	'archon_announcement_area',
	__( 'Prototipe Desain • Area Cikokol, Tangerang', 'archon-medika' )
);
?>
<div class="am-announcement-bar">
	<div class="am-container am-announcement-inner">
		<p class="am-label-md"><?php echo esc_html( $announcement_text ); ?></p>
		<span class="am-label-md am-announcement-meta"><?php echo esc_html( $announcement_area ); ?></span>
	</div>
</div>
