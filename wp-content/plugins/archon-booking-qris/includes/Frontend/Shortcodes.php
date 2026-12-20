<?php
/**
 * Frontend shortcodes for booking + QRIS checkout and live queue display.
 *
 * @package ArchonDigital\BookingQris\Frontend
 */

namespace ArchonDigital\BookingQris\Frontend;

use ArchonDigital\BookingQris\Monetization\SlotRenderer;
use ArchonDigital\BookingQris\Services\QueueService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers [archon_booking_form] and [archon_queue_display] with conditional assets.
 */
final class Shortcodes {

	/**
	 * Queue domain service.
	 *
	 * @var QueueService
	 */
	private QueueService $queue_service;

	/**
	 * Inject QueueService dependency.
	 *
	 * @param QueueService $queue_service Queue service instance.
	 */
	public function __construct( QueueService $queue_service ) {
		$this->queue_service = $queue_service;
	}

	/**
	 * Hook shortcodes and asset registration into WordPress.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_shortcodes' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
	}

	/**
	 * Register plugin shortcodes.
	 *
	 * @return void
	 */
	public function register_shortcodes(): void {
		add_shortcode( 'archon_booking_form', array( $this, 'render_booking_form' ) );
		add_shortcode( 'archon_queue_display', array( $this, 'render_queue_display' ) );
	}

	/**
	 * Register frontend assets and conditionally enqueue on pages containing shortcodes.
	 *
	 * @return void
	 */
	public function register_assets(): void {
		wp_register_style(
			'abq-frontend',
			ABQ_PLUGIN_URL . 'assets/css/frontend.css',
			array(),
			ABQ_VERSION
		);

		wp_register_script(
			'abq-frontend',
			ABQ_PLUGIN_URL . 'assets/js/frontend.js',
			array(),
			ABQ_VERSION,
			true
		);

		wp_localize_script(
			'abq-frontend',
			'abqFrontendConfig',
			array(
				'restBase' => esc_url_raw( untrailingslashit( rest_url( 'archon-bq/v1' ) ) ),
			)
		);

		global $post;
		if ( is_a( $post, 'WP_Post' ) ) {
			if ( has_shortcode( $post->post_content, 'archon_booking_form' ) || has_shortcode( $post->post_content, 'archon_queue_display' ) ) {
				$this->enqueue_assets();
			}
		}
	}

	/**
	 * Enqueue frontend CSS/JS when a shortcode renders.
	 *
	 * @return void
	 */
	private function enqueue_assets(): void {
		wp_enqueue_style( 'abq-frontend' );
		wp_enqueue_script( 'abq-frontend' );
	}

	/**
	 * Render [archon_booking_form] shortcode.
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_booking_form( $atts = array() ): string {
		$this->enqueue_assets();

		$atts = shortcode_atts(
			array(
				'service_id' => '0',
			),
			is_array( $atts ) ? $atts : array(),
			'archon_booking_form'
		);

		$preset_service_id = absint( $atts['service_id'] );
		$services          = $this->queue_service->get_active_services();
		$today             = current_time( 'Y-m-d' );

		$header_slot = SlotRenderer::render( 'booking_page_header' );

		ob_start();
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside SlotRenderer.
		echo $header_slot;
		SlotRenderer::enter_transactional_zone();
		?>
		<div class="abq-booking-widget" data-today="<?php echo esc_attr( $today ); ?>">
			<div class="abq-card">
				<div class="abq-header">
					<h2 class="abq-title"><?php esc_html_e( 'Booking & Antrean QRIS', 'archon-booking-qris' ); ?></h2>
					<p class="abq-subtitle"><?php esc_html_e( 'Pilih layanan, tanggal, dan jam tersedia untuk mendapatkan nomor antrean.', 'archon-booking-qris' ); ?></p>
				</div>

				<?php if ( empty( $services ) ) : ?>
					<div class="abq-alert abq-alert--info">
						<?php esc_html_e( 'Belum ada layanan aktif yang tersedia saat ini.', 'archon-booking-qris' ); ?>
					</div>
				<?php else : ?>
					<form class="abq-form js-abq-booking-form" novalidate>
						<div class="abq-field-row">
							<div class="abq-field">
								<label for="abq-input-service"><?php esc_html_e( 'Pilih Layanan', 'archon-booking-qris' ); ?></label>
								<select id="abq-input-service" name="service_id" class="abq-input js-abq-service" required>
									<option value=""><?php esc_html_e( '-- Pilih Layanan --', 'archon-booking-qris' ); ?></option>
									<?php foreach ( $services as $service ) : ?>
										<?php
										$sid          = (int) $service->id;
										$service_mode = ! empty( $service->booking_mode ) ? (string) $service->booking_mode : 'scheduled';
										$price_label  = (int) $service->price > 0
											? 'Rp ' . number_format( (int) $service->price, 0, ',', '.' )
											: __( 'Gratis', 'archon-booking-qris' );
										?>
										<option
											value="<?php echo esc_attr( (string) $sid ); ?>"
											data-price="<?php echo esc_attr( (string) (int) $service->price ); ?>"
											data-booking-mode="<?php echo esc_attr( $service_mode ); ?>"
											<?php selected( $preset_service_id, $sid ); ?>
										>
											<?php
											echo esc_html(
												sprintf(
													'%s (%d menit — %s)',
													(string) $service->name,
													(int) $service->duration_minutes,
													$price_label
												)
											);
											?>
										</option>
									<?php endforeach; ?>
								</select>
							</div>

							<div class="abq-field js-abq-date-wrap">
								<label for="abq-input-date"><?php esc_html_e( 'Tanggal Kunjungan', 'archon-booking-qris' ); ?></label>
								<input
									type="date"
									id="abq-input-date"
									name="booking_date"
									class="abq-input js-abq-date"
									min="<?php echo esc_attr( $today ); ?>"
									value="<?php echo esc_attr( $today ); ?>"
									required
								/>
							</div>
						</div>

						<div class="abq-field js-abq-mode-wrap" style="display:none;">
							<label><?php esc_html_e( 'Mode Pemesanan', 'archon-booking-qris' ); ?></label>
							<div class="abq-mode-switcher">
								<label class="abq-mode-option">
									<input type="radio" name="booking_mode" value="scheduled" class="js-abq-mode-radio" checked />
									<span><?php esc_html_e( 'Booking Terjadwal (Pilih Slot)', 'archon-booking-qris' ); ?></span>
								</label>
								<label class="abq-mode-option">
									<input type="radio" name="booking_mode" value="walk_in" class="js-abq-mode-radio" />
									<span><?php esc_html_e( 'Walk-In (Antrean Langsung Hari Ini)', 'archon-booking-qris' ); ?></span>
								</label>
							</div>
						</div>

						<div class="abq-alert abq-alert--info abq-walkin-note js-abq-walkin-banner" style="display:none;">
							<?php esc_html_e( 'Mode Walk-In aktif: Anda akan langsung mendapatkan nomor antrean untuk hari ini tanpa perlu memilih slot jam.', 'archon-booking-qris' ); ?>
						</div>

						<div class="abq-field js-abq-slots-wrap">
							<label><?php esc_html_e( 'Pilih Slot Waktu', 'archon-booking-qris' ); ?></label>
							<input type="hidden" name="slot_time" class="js-abq-slot-input" value="" />
							<div class="abq-slots-grid js-abq-slots-grid">
								<p class="abq-muted"><?php esc_html_e( 'Pilih layanan dan tanggal untuk melihat slot tersedia.', 'archon-booking-qris' ); ?></p>
							</div>
						</div>

						<div class="abq-field-row">
							<div class="abq-field">
								<label for="abq-input-name"><?php esc_html_e( 'Nama Lengkap', 'archon-booking-qris' ); ?></label>
								<input type="text" id="abq-input-name" name="customer_name" class="abq-input" maxlength="150" required />
							</div>

							<div class="abq-field">
								<label for="abq-input-phone"><?php esc_html_e( 'Nomor WhatsApp / HP', 'archon-booking-qris' ); ?></label>
								<input type="tel" id="abq-input-phone" name="customer_phone" class="abq-input" maxlength="40" placeholder="08123456789" required />
							</div>
						</div>

						<div class="abq-field">
							<label for="abq-input-email"><?php esc_html_e( 'Email (Opsional)', 'archon-booking-qris' ); ?></label>
							<input type="email" id="abq-input-email" name="customer_email" class="abq-input" maxlength="150" />
						</div>

						<div class="abq-alert abq-alert--error js-abq-error" style="display:none;"></div>

						<button type="submit" class="abq-btn abq-btn--primary js-abq-submit">
							<?php esc_html_e( 'Buat Booking & Bayar QRIS', 'archon-booking-qris' ); ?>
						</button>
					</form>

					<div class="abq-payment-panel js-abq-payment-panel" style="display:none;">
						<div class="abq-ticket-head">
							<div>
								<span class="abq-label-sm"><?php esc_html_e( 'Nomor Antrean', 'archon-booking-qris' ); ?></span>
								<strong class="abq-queue-badge js-abq-queue-number">-</strong>
							</div>
							<div>
								<span class="abq-label-sm"><?php esc_html_e( 'Kode Booking', 'archon-booking-qris' ); ?></span>
								<code class="js-abq-booking-code">-</code>
							</div>
							<div>
								<span class="abq-label-sm"><?php esc_html_e( 'Batas Waktu', 'archon-booking-qris' ); ?></span>
								<strong class="abq-countdown js-abq-countdown">--:--</strong>
							</div>
						</div>

						<div class="abq-qris-box js-abq-qris-box">
							<p class="abq-qris-caption"><?php esc_html_e( 'Scan kode QRIS berikut menggunakan aplikasi e-wallet atau mobile banking Anda:', 'archon-booking-qris' ); ?></p>
							<div class="abq-qr-media js-abq-qr-media"></div>
							<p class="abq-qris-amount js-abq-amount"></p>
						</div>

						<div class="abq-digital-ticket js-abq-digital-ticket" style="display:none;">
							<h3 class="abq-ticket-title"><?php esc_html_e( 'Tiket Antrean Digital', 'archon-booking-qris' ); ?></h3>
							<dl class="abq-ticket-details">
								<div class="abq-ticket-row">
									<dt><?php esc_html_e( 'Layanan', 'archon-booking-qris' ); ?></dt>
									<dd class="js-abq-ticket-service">-</dd>
								</div>
								<div class="abq-ticket-row">
									<dt><?php esc_html_e( 'Mode Antrean', 'archon-booking-qris' ); ?></dt>
									<dd class="js-abq-ticket-mode">-</dd>
								</div>
								<div class="abq-ticket-row">
									<dt><?php esc_html_e( 'Jadwal', 'archon-booking-qris' ); ?></dt>
									<dd class="js-abq-ticket-schedule">-</dd>
								</div>
								<div class="abq-ticket-row">
									<dt><?php esc_html_e( 'Pemesan', 'archon-booking-qris' ); ?></dt>
									<dd class="js-abq-ticket-customer">-</dd>
								</div>
								<div class="abq-ticket-row">
									<dt><?php esc_html_e( 'Total Bayar', 'archon-booking-qris' ); ?></dt>
									<dd class="js-abq-ticket-total">-</dd>
								</div>
								<div class="abq-ticket-row">
									<dt><?php esc_html_e( 'Token Tiket', 'archon-booking-qris' ); ?></dt>
									<dd><code class="js-abq-ticket-token">-</code></dd>
								</div>
							</dl>
							<p class="abq-ticket-note"><?php esc_html_e( 'Simpan kode booking, token tiket, atau nomor antrean ini dan tunjukkan kepada petugas loket saat tiba.', 'archon-booking-qris' ); ?></p>
						</div>

						<div class="abq-status-banner js-abq-status-banner">
							<?php esc_html_e( 'Menunggu pembayaran QRIS...', 'archon-booking-qris' ); ?>
						</div>

						<button type="button" class="abq-btn abq-btn--secondary js-abq-reset" style="display:none;">
							<?php esc_html_e( 'Buat Booking Baru', 'archon-booking-qris' ); ?>
						</button>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
		SlotRenderer::leave_transactional_zone();
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside SlotRenderer.
		echo SlotRenderer::render( 'booking_page_info' );

		return (string) ob_get_clean();
	}

	/**
	 * Render [archon_queue_display] shortcode.
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_queue_display( $atts = array() ): string {
		$this->enqueue_assets();

		$atts = shortcode_atts(
			array(
				'service_id' => '0',
				'refresh'    => '5',
			),
			is_array( $atts ) ? $atts : array(),
			'archon_queue_display'
		);

		$service_id = absint( $atts['service_id'] );
		$refresh    = max( 3, absint( $atts['refresh'] ) );
		$snapshot   = $this->queue_service->get_daily_queue_snapshot( $service_id > 0 ? $service_id : null );

		ob_start();
		SlotRenderer::enter_transactional_zone();
		?>
		<div
			class="abq-queue-display js-abq-queue-display"
			data-service-id="<?php echo esc_attr( (string) $service_id ); ?>"
			data-refresh="<?php echo esc_attr( (string) $refresh ); ?>"
		>
			<div class="abq-display-header">
				<h2><?php esc_html_e( 'Monitor Antrean Hari Ini', 'archon-booking-qris' ); ?></h2>
				<span class="abq-display-date js-abq-display-date"><?php echo esc_html( (string) $snapshot['date'] ); ?></span>
			</div>

			<div class="abq-display-grid">
				<div class="abq-display-panel abq-display-panel--serving">
					<h3><?php esc_html_e( 'Sedang Dilayani', 'archon-booking-qris' ); ?></h3>
					<div class="abq-serving-list js-abq-serving-list">
						<?php if ( empty( $snapshot['now_serving'] ) ) : ?>
							<div class="abq-serving-empty"><?php esc_html_e( 'Belum ada panggilan aktif', 'archon-booking-qris' ); ?></div>
						<?php else : ?>
							<?php foreach ( $snapshot['now_serving'] as $item ) : ?>
								<div class="abq-serving-item">
									<span class="abq-serving-number"><?php echo esc_html( (string) $item['queue_number'] ); ?></span>
									<span class="abq-serving-service"><?php echo esc_html( (string) $item['service_name'] ); ?></span>
								</div>
							<?php endforeach; ?>
						<?php endif; ?>
					</div>
				</div>

				<div class="abq-display-panel">
					<h3><?php esc_html_e( 'Daftar Antrean Menunggu', 'archon-booking-qris' ); ?></h3>
					<ul class="abq-waiting-list js-abq-waiting-list">
						<?php if ( empty( $snapshot['waiting'] ) ) : ?>
							<li class="abq-waiting-empty"><?php esc_html_e( 'Tidak ada antrean menunggu.', 'archon-booking-qris' ); ?></li>
						<?php else : ?>
							<?php foreach ( $snapshot['waiting'] as $item ) : ?>
								<li class="abq-waiting-item">
									<strong class="abq-waiting-number"><?php echo esc_html( (string) $item['queue_number'] ); ?></strong>
									<span class="abq-waiting-meta">
										<?php
										$item_mode = isset( $item['booking_mode'] ) ? (string) $item['booking_mode'] : 'scheduled';
										echo 'walk_in' === $item_mode
											? esc_html( (string) $item['service_name'] . ' · Walk-In (' . (string) $item['slot_time'] . ')' )
											: esc_html( (string) $item['service_name'] . ' · ' . (string) $item['slot_time'] );
										?>
									</span>
									<span class="abq-status-pill abq-status-pill--<?php echo esc_attr( (string) $item['status'] ); ?>">
										<?php echo 'checked_in' === $item['status'] ? esc_html__( 'Check-In', 'archon-booking-qris' ) : esc_html__( 'Siap', 'archon-booking-qris' ); ?>
									</span>
								</li>
							<?php endforeach; ?>
						<?php endif; ?>
					</ul>
				</div>
			</div>
		</div>
		<?php
		SlotRenderer::leave_transactional_zone();
		return (string) ob_get_clean();
	}
}
