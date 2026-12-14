<?php
/**
 * Floating back-to-top, WhatsApp chat button, and toast notification box.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wa_url = archon_medika_get_whatsapp_url();
?>
<div class="am-floating-actions">
	<a href="#page" id="am-back-to-top" class="am-back-to-top" aria-label="<?php esc_attr_e( 'Kembali ke atas', 'archon-medika' ); ?>" hidden>
		<?php archon_medika_icon( 'arrow_up', 20 ); ?>
	</a>
	<a href="<?php echo esc_url( $wa_url ); ?>" class="am-floating-chat">
		<?php archon_medika_icon( 'chat', 20 ); ?>
		<span><?php esc_html_e( 'Chat Apotek', 'archon-medika' ); ?></span>
	</a>
</div>

<div id="am-toast-box" class="am-toast" role="status" aria-live="polite" hidden>
	<span class="am-toast-icon"><?php archon_medika_icon( 'check', 18 ); ?></span>
	<span id="am-toast-message" class="am-body-sm"></span>
</div>
