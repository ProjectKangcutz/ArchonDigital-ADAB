<?php
/**
 * Admin settings screen for Midtrans QRIS and booking expiration configuration.
 *
 * @package ArchonDigital\BookingQris\Admin
 */

namespace ArchonDigital\BookingQris\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages plugin settings stored in wp_options (abq_settings).
 */
final class SettingsPage {

	/**
	 * WordPress option key for plugin settings.
	 *
	 * @var string
	 */
	public const OPTION_KEY = 'abq_settings';

	/**
	 * Transient prefix for admin feedback notices.
	 *
	 * @var string
	 */
	private const NOTICE_TRANSIENT_PREFIX = 'abq_settings_notice_';

	/**
	 * Return plugin settings merged with defaults.
	 *
	 * @return array{
	 *     midtrans_environment: string,
	 *     midtrans_server_key: string,
	 *     midtrans_client_key: string,
	 *     midtrans_merchant_id: string,
	 *     qris_expiry_minutes: int
	 * }
	 */
	public static function get_settings(): array {
		$defaults = array(
			'midtrans_environment' => 'sandbox',
			'midtrans_server_key'  => '',
			'midtrans_client_key'  => '',
			'midtrans_merchant_id' => '',
			'qris_expiry_minutes'  => 15,
		);

		$saved = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		$merged                         = wp_parse_args( $saved, $defaults );
		$merged['midtrans_environment'] = 'production' === $merged['midtrans_environment'] ? 'production' : 'sandbox';
		$merged['midtrans_server_key']  = (string) $merged['midtrans_server_key'];
		$merged['midtrans_client_key']  = (string) $merged['midtrans_client_key'];
		$merged['midtrans_merchant_id'] = (string) $merged['midtrans_merchant_id'];
		$merged['qris_expiry_minutes']  = max( 1, (int) $merged['qris_expiry_minutes'] );

		return $merged;
	}

	/**
	 * Process settings form submission before headers are sent (PRG).
	 *
	 * @return void
	 */
	public function handle_actions(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

		if ( 'POST' !== $request_method || ! isset( $_POST['abq_action'] ) || 'save_settings' !== sanitize_key( wp_unslash( $_POST['abq_action'] ) ) ) {
			return;
		}

		check_admin_referer( 'abq_save_settings', 'abq_settings_nonce' );

		$raw_env      = isset( $_POST['midtrans_environment'] ) ? sanitize_key( wp_unslash( $_POST['midtrans_environment'] ) ) : 'sandbox';
		$server_key   = isset( $_POST['midtrans_server_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['midtrans_server_key'] ) ) ) : '';
		$client_key   = isset( $_POST['midtrans_client_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['midtrans_client_key'] ) ) ) : '';
		$merchant_id  = isset( $_POST['midtrans_merchant_id'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['midtrans_merchant_id'] ) ) ) : '';
		$raw_expiry   = isset( $_POST['qris_expiry_minutes'] ) ? sanitize_text_field( wp_unslash( $_POST['qris_expiry_minutes'] ) ) : '15';

		if ( '' === $raw_expiry || ! is_numeric( $raw_expiry ) || (int) $raw_expiry < 1 || (int) $raw_expiry > 1440 ) {
			$this->set_notice( 'error', __( 'Durasi kedaluwarsa QRIS harus antara 1 hingga 1440 menit.', 'archon-booking-qris' ) );
			wp_safe_redirect( $this->get_page_url() );
			exit;
		}

		$settings = array(
			'midtrans_environment' => 'production' === $raw_env ? 'production' : 'sandbox',
			'midtrans_server_key'  => $server_key,
			'midtrans_client_key'  => $client_key,
			'midtrans_merchant_id' => $merchant_id,
			'qris_expiry_minutes'  => absint( $raw_expiry ),
		);

		update_option( self::OPTION_KEY, $settings, false );
		$this->set_notice( 'success', __( 'Pengaturan Midtrans & QRIS berhasil disimpan.', 'archon-booking-qris' ) );

		wp_safe_redirect( $this->get_page_url() );
		exit;
	}

	/**
	 * Render the Settings admin page.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki izin untuk mengakses halaman ini.', 'archon-booking-qris' ) );
		}

		$settings    = self::get_settings();
		$notice      = $this->consume_notice();
		$webhook_url = rest_url( 'archon-bq/v1/midtrans-webhook' );
		?>
		<div class="wrap abq-admin-wrap">
			<div class="abq-admin-header">
				<div>
					<h1><?php esc_html_e( 'Archon Booking — Pengaturan Midtrans & QRIS', 'archon-booking-qris' ); ?></h1>
					<p class="abq-admin-subtitle"><?php esc_html_e( 'Konfigurasikan kredensial Midtrans Core API untuk pembayaran QRIS dan durasi hold antrean.', 'archon-booking-qris' ); ?></p>
				</div>
			</div>

			<?php if ( null !== $notice ) : ?>
				<div class="notice notice-<?php echo 'error' === $notice['type'] ? 'error' : 'success'; ?> is-dismissible">
					<p><?php echo esc_html( $notice['message'] ); ?></p>
				</div>
			<?php endif; ?>

			<div class="abq-admin-grid">
				<div class="abq-admin-card">
					<h2 class="abq-admin-card-title"><?php esc_html_e( 'Kredensial Midtrans & Kedaluwarsa QRIS', 'archon-booking-qris' ); ?></h2>

					<form method="post" action="<?php echo esc_url( $this->get_page_url() ); ?>" class="abq-admin-form">
						<?php wp_nonce_field( 'abq_save_settings', 'abq_settings_nonce' ); ?>
						<input type="hidden" name="abq_action" value="save_settings" />

						<div class="abq-admin-form-group">
							<label for="abq-midtrans-env"><?php esc_html_e( 'Mode Lingkungan', 'archon-booking-qris' ); ?></label>
							<select id="abq-midtrans-env" name="midtrans_environment">
								<option value="sandbox" <?php selected( 'sandbox', $settings['midtrans_environment'] ); ?>>
									<?php esc_html_e( 'Sandbox (Pengujian)', 'archon-booking-qris' ); ?>
								</option>
								<option value="production" <?php selected( 'production', $settings['midtrans_environment'] ); ?>>
									<?php esc_html_e( 'Production (Live)', 'archon-booking-qris' ); ?>
								</option>
							</select>
						</div>

						<div class="abq-admin-form-group">
							<label for="abq-midtrans-merchant"><?php esc_html_e( 'Merchant ID', 'archon-booking-qris' ); ?></label>
							<input
								type="text"
								id="abq-midtrans-merchant"
								name="midtrans_merchant_id"
								autocomplete="off"
								value="<?php echo esc_attr( $settings['midtrans_merchant_id'] ); ?>"
								placeholder="G123456789"
							/>
						</div>

						<div class="abq-admin-form-group">
							<label for="abq-midtrans-client-key"><?php esc_html_e( 'Client Key', 'archon-booking-qris' ); ?></label>
							<input
								type="text"
								id="abq-midtrans-client-key"
								name="midtrans_client_key"
								autocomplete="off"
								value="<?php echo esc_attr( $settings['midtrans_client_key'] ); ?>"
								placeholder="SB-Mid-client-..."
							/>
						</div>

						<div class="abq-admin-form-group">
							<label for="abq-midtrans-server-key"><?php esc_html_e( 'Server Key', 'archon-booking-qris' ); ?></label>
							<input
								type="password"
								id="abq-midtrans-server-key"
								name="midtrans_server_key"
								autocomplete="new-password"
								value="<?php echo esc_attr( $settings['midtrans_server_key'] ); ?>"
								placeholder="SB-Mid-server-..."
							/>
							<span class="abq-admin-help"><?php esc_html_e( 'Digunakan untuk otorisasi Basic Auth /v2/charge dan verifikasi signature SHA512 webhook.', 'archon-booking-qris' ); ?></span>
						</div>

						<div class="abq-admin-form-group">
							<label for="abq-qris-expiry"><?php esc_html_e( 'Durasi Kedaluwarsa QRIS (Menit)', 'archon-booking-qris' ); ?></label>
							<input
								type="number"
								id="abq-qris-expiry"
								name="qris_expiry_minutes"
								min="1"
								max="1440"
								step="1"
								required
								value="<?php echo esc_attr( (string) $settings['qris_expiry_minutes'] ); ?>"
							/>
							<span class="abq-admin-help"><?php esc_html_e( 'Default 15 menit. Booking yang belum dibayar melewati batas ini akan otomatis kedaluwarsa.', 'archon-booking-qris' ); ?></span>
						</div>

						<div class="abq-admin-form-actions">
							<button type="submit" class="button button-primary">
								<?php esc_html_e( 'Simpan Pengaturan', 'archon-booking-qris' ); ?>
							</button>
						</div>
					</form>
				</div>

				<div class="abq-admin-card">
					<h2 class="abq-admin-card-title"><?php esc_html_e( 'Endpoint Webhook Midtrans', 'archon-booking-qris' ); ?></h2>
					<p class="abq-admin-subtitle"><?php esc_html_e( 'Salin URL di bawah ini ke Midtrans Dashboard (Settings → Payment Notification URL):', 'archon-booking-qris' ); ?></p>
					<p>
						<input
							type="text"
							readonly
							class="large-text code"
							value="<?php echo esc_url( $webhook_url ); ?>"
							onclick="this.select();"
						/>
					</p>
					<p class="abq-admin-help">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: active environment */
								__( 'Status mode aktif saat ini: %s.', 'archon-booking-qris' ),
								strtoupper( $settings['midtrans_environment'] )
							)
						);
						?>
					</p>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Build URL for the Settings admin page.
	 *
	 * @return string
	 */
	private function get_page_url(): string {
		return add_query_arg(
			array( 'page' => MenuPage::SETTINGS_SLUG ),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Persist a one-time notice across PRG redirect.
	 *
	 * @param string $type    Notice type ('success' or 'error').
	 * @param string $message Notice text.
	 * @return void
	 */
	private function set_notice( string $type, string $message ): void {
		set_transient(
			self::NOTICE_TRANSIENT_PREFIX . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			60
		);
	}

	/**
	 * Retrieve and clear pending notice for the current user.
	 *
	 * @return array{type: string, message: string}|null
	 */
	private function consume_notice(): ?array {
		$key    = self::NOTICE_TRANSIENT_PREFIX . get_current_user_id();
		$notice = get_transient( $key );

		if ( false !== $notice && is_array( $notice ) && isset( $notice['type'], $notice['message'] ) ) {
			delete_transient( $key );
			return $notice;
		}

		return null;
	}
}
