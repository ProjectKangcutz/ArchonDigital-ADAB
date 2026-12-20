<?php
/**
 * Admin CRUD screen for managing services (abq_services).
 *
 * @package ArchonDigital\BookingQris\Admin
 */

namespace ArchonDigital\BookingQris\Admin;

use ArchonDigital\BookingQris\Database\Schema;
use ArchonDigital\BookingQris\Services\QueueService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles service creation, editing, status toggling, deletion, and listing.
 */
final class ServicesPage {

	/**
	 * Transient prefix for admin feedback notices.
	 *
	 * @var string
	 */
	private const NOTICE_TRANSIENT_PREFIX = 'abq_services_notice_';

	/**
	 * Transient prefix for preserving invalid form submissions across PRG redirects.
	 *
	 * @var string
	 */
	private const FORM_STATE_TRANSIENT_PREFIX = 'abq_services_form_';

	/**
	 * Queue domain service for daily summary metrics.
	 *
	 * @var QueueService
	 */
	private QueueService $queue_service;

	/**
	 * Initialize ServicesPage controller.
	 *
	 * @param QueueService|null $queue_service Queue domain service.
	 */
	public function __construct( ?QueueService $queue_service = null ) {
		$this->queue_service = $queue_service ?? new QueueService();
	}

	/**
	 * Process POST and GET actions before headers are sent (Post-Redirect-Get).
	 *
	 * @return void
	 */
	public function handle_actions(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

		if ( 'POST' === $request_method && isset( $_POST['abq_action'] ) && 'save_service' === sanitize_key( wp_unslash( $_POST['abq_action'] ) ) ) {
			$this->handle_save();
			return;
		}

		if ( 'GET' === $request_method && isset( $_GET['action'], $_GET['service_id'] ) ) {
			$action     = sanitize_key( wp_unslash( $_GET['action'] ) );
			$service_id = absint( $_GET['service_id'] );

			if ( $service_id > 0 && 'toggle' === $action ) {
				$this->handle_toggle( $service_id );
				return;
			}

			if ( $service_id > 0 && 'delete' === $action ) {
				$this->handle_delete( $service_id );
				return;
			}
		}
	}

	/**
	 * Handle create/update form submission.
	 *
	 * @return void
	 */
	private function handle_save(): void {
		check_admin_referer( 'abq_save_service', 'abq_service_nonce' );

		$service_id       = isset( $_POST['service_id'] ) ? absint( $_POST['service_id'] ) : 0;
		$raw_name         = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$raw_description  = isset( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['description'] ) ) : '';
		$raw_price        = isset( $_POST['price'] ) ? sanitize_text_field( wp_unslash( $_POST['price'] ) ) : '0';
		$raw_duration     = isset( $_POST['duration_minutes'] ) ? sanitize_text_field( wp_unslash( $_POST['duration_minutes'] ) ) : '30';
		$raw_capacity     = isset( $_POST['slot_capacity'] ) ? sanitize_text_field( wp_unslash( $_POST['slot_capacity'] ) ) : '1';
		$raw_queue_prefix = isset( $_POST['queue_prefix'] ) ? sanitize_text_field( wp_unslash( $_POST['queue_prefix'] ) ) : 'A-';
		$booking_mode     = isset( $_POST['booking_mode'] ) ? sanitize_key( wp_unslash( $_POST['booking_mode'] ) ) : 'scheduled';
		$is_active        = isset( $_POST['is_active'] ) ? 1 : 0;

		$name         = trim( $raw_name );
		$description  = trim( $raw_description );
		$queue_prefix = strtoupper( trim( $raw_queue_prefix ) );

		$errors = array();

		$name_length = function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name );

		if ( '' === $name ) {
			$errors[] = __( 'Nama layanan wajib diisi.', 'archon-booking-qris' );
		} elseif ( $name_length > 150 ) {
			$errors[] = __( 'Nama layanan maksimal 150 karakter.', 'archon-booking-qris' );
		}

		if ( '' === $raw_price || ! is_numeric( $raw_price ) || (int) $raw_price < 0 ) {
			$errors[] = __( 'Harga layanan harus berupa angka bulat minimal 0.', 'archon-booking-qris' );
			$price    = 0;
		} else {
			$price = absint( $raw_price );
		}

		if ( '' === $raw_duration || ! is_numeric( $raw_duration ) || (int) $raw_duration < 5 ) {
			$errors[]         = __( 'Durasi layanan harus berupa angka bulat minimal 5 menit.', 'archon-booking-qris' );
			$duration_minutes = 30;
		} else {
			$duration_minutes = absint( $raw_duration );
		}

		if ( '' === $raw_capacity || ! is_numeric( $raw_capacity ) || (int) $raw_capacity < 1 ) {
			$errors[]      = __( 'Kapasitas slot harus berupa angka bulat minimal 1.', 'archon-booking-qris' );
			$slot_capacity = 1;
		} else {
			$slot_capacity = absint( $raw_capacity );
		}

		if ( '' === $queue_prefix || ! preg_match( '/^[A-Z0-9-]{1,10}$/', $queue_prefix ) ) {
			$errors[] = __( 'Prefix antrean hanya boleh berisi huruf, angka, atau tanda hubung (-) maksimal 10 karakter.', 'archon-booking-qris' );
		}

		if ( ! in_array( $booking_mode, QueueService::VALID_BOOKING_MODES, true ) ) {
			$errors[]     = __( 'Mode pemesanan layanan tidak valid.', 'archon-booking-qris' );
			$booking_mode = 'scheduled';
		}

		if ( ! empty( $errors ) ) {
			$this->set_notice( 'error', implode( ' ', $errors ) );
			$this->set_form_state(
				array(
					'id'               => $service_id,
					'name'             => $name,
					'description'      => $description,
					'price'            => $raw_price,
					'duration_minutes' => $raw_duration,
					'slot_capacity'    => $raw_capacity,
					'queue_prefix'     => $queue_prefix,
					'booking_mode'     => $booking_mode,
					'is_active'        => $is_active,
				)
			);

			$redirect_url = $service_id > 0
				? $this->get_page_url(
					array(
						'action'     => 'edit',
						'service_id' => $service_id,
					)
				)
				: $this->get_page_url();

			wp_safe_redirect( $redirect_url );
			exit;
		}

		global $wpdb;

		$tables = Schema::get_table_names();
		$table  = $tables['services'];
		$now    = current_time( 'mysql' );

		if ( $service_id > 0 ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE id = %d", $service_id ) );

			if ( null === $exists ) {
				$this->set_notice( 'error', __( 'Layanan yang akan diperbarui tidak ditemukan.', 'archon-booking-qris' ) );
				wp_safe_redirect( $this->get_page_url() );
				exit;
			}

			$updated = $wpdb->update(
				$table,
				array(
					'name'             => $name,
					'description'      => '' === $description ? null : $description,
					'price'            => $price,
					'duration_minutes' => $duration_minutes,
					'slot_capacity'    => $slot_capacity,
					'queue_prefix'     => $queue_prefix,
					'booking_mode'     => $booking_mode,
					'is_active'        => $is_active,
					'updated_at'       => $now,
				),
				array( 'id' => $service_id ),
				array( '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%d', '%s' ),
				array( '%d' )
			);

			if ( false === $updated ) {
				$this->set_notice( 'error', __( 'Gagal memperbarui data layanan ke database.', 'archon-booking-qris' ) );
			} else {
				$this->set_notice( 'success', __( 'Layanan berhasil diperbarui.', 'archon-booking-qris' ) );
			}
		} else {
			$inserted = $wpdb->insert(
				$table,
				array(
					'name'             => $name,
					'description'      => '' === $description ? null : $description,
					'price'            => $price,
					'duration_minutes' => $duration_minutes,
					'slot_capacity'    => $slot_capacity,
					'queue_prefix'     => $queue_prefix,
					'booking_mode'     => $booking_mode,
					'is_active'        => $is_active,
					'created_at'       => $now,
					'updated_at'       => $now,
				),
				array( '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s' )
			);

			if ( false === $inserted ) {
				$this->set_notice( 'error', __( 'Gagal menambahkan layanan baru ke database.', 'archon-booking-qris' ) );
			} else {
				$this->set_notice( 'success', __( 'Layanan baru berhasil ditambahkan.', 'archon-booking-qris' ) );
			}
		}

		wp_safe_redirect( $this->get_page_url() );
		exit;
	}

	/**
	 * Toggle active/inactive status of a service.
	 *
	 * @param int $service_id Service record ID.
	 * @return void
	 */
	private function handle_toggle( int $service_id ): void {
		check_admin_referer( 'abq_toggle_service_' . $service_id );

		global $wpdb;

		$tables = Schema::get_table_names();
		$table  = $tables['services'];

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$current_status = $wpdb->get_var( $wpdb->prepare( "SELECT is_active FROM `{$table}` WHERE id = %d", $service_id ) );

		if ( null === $current_status ) {
			$this->set_notice( 'error', __( 'Layanan tidak ditemukan.', 'archon-booking-qris' ) );
			wp_safe_redirect( $this->get_page_url() );
			exit;
		}

		$new_status = ( 1 === (int) $current_status ) ? 0 : 1;

		$updated = $wpdb->update(
			$table,
			array(
				'is_active'  => $new_status,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => $service_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			$this->set_notice( 'error', __( 'Gagal mengubah status layanan.', 'archon-booking-qris' ) );
		} else {
			$message = 1 === $new_status
				? __( 'Status layanan diubah menjadi Aktif.', 'archon-booking-qris' )
				: __( 'Status layanan diubah menjadi Nonaktif.', 'archon-booking-qris' );
			$this->set_notice( 'success', $message );
		}

		wp_safe_redirect( $this->get_page_url() );
		exit;
	}

	/**
	 * Delete a service record and its service-specific schedules.
	 *
	 * @param int $service_id Service record ID.
	 * @return void
	 */
	private function handle_delete( int $service_id ): void {
		check_admin_referer( 'abq_delete_service_' . $service_id );

		global $wpdb;

		$tables          = Schema::get_table_names();
		$services_table  = $tables['services'];
		$schedules_table = $tables['schedules'];

		$deleted = $wpdb->delete(
			$services_table,
			array( 'id' => $service_id ),
			array( '%d' )
		);

		if ( false === $deleted || 0 === $deleted ) {
			$this->set_notice( 'error', __( 'Layanan tidak ditemukan atau gagal dihapus.', 'archon-booking-qris' ) );
		} else {
			$wpdb->delete(
				$schedules_table,
				array( 'service_id' => $service_id ),
				array( '%d' )
			);

			$this->set_notice( 'success', __( 'Layanan berhasil dihapus.', 'archon-booking-qris' ) );
		}

		wp_safe_redirect( $this->get_page_url() );
		exit;
	}

	/**
	 * Render the Services management page.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki izin untuk mengakses halaman ini.', 'archon-booking-qris' ) );
		}

		global $wpdb;

		$tables = Schema::get_table_names();
		$table  = $tables['services'];

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$services = $wpdb->get_results( "SELECT * FROM `{$table}` ORDER BY id DESC" );
		if ( ! is_array( $services ) ) {
			$services = array();
		}

		$editing_id   = 0;
		$editing_item = null;

		if ( isset( $_GET['action'], $_GET['service_id'] ) && 'edit' === sanitize_key( wp_unslash( $_GET['action'] ) ) ) {
			$editing_id = absint( $_GET['service_id'] );
			if ( $editing_id > 0 ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$editing_item = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d", $editing_id ) );
			}
		}

		$form_state = $this->consume_form_state();

		$form_values = array(
			'id'               => $editing_item ? (int) $editing_item->id : 0,
			'name'             => $editing_item ? (string) $editing_item->name : '',
			'description'      => $editing_item && null !== $editing_item->description ? (string) $editing_item->description : '',
			'price'            => $editing_item ? (string) $editing_item->price : '0',
			'duration_minutes' => $editing_item ? (string) $editing_item->duration_minutes : '30',
			'slot_capacity'    => $editing_item ? (string) $editing_item->slot_capacity : '1',
			'queue_prefix'     => $editing_item ? (string) $editing_item->queue_prefix : 'A-',
			'booking_mode'     => $editing_item && ! empty( $editing_item->booking_mode ) ? (string) $editing_item->booking_mode : 'scheduled',
			'is_active'        => $editing_item ? (int) $editing_item->is_active : 1,
		);

		if ( null !== $form_state ) {
			$form_values = wp_parse_args( $form_state, $form_values );
		}

		$is_editing    = (int) $form_values['id'] > 0;
		$notice        = $this->consume_notice();
		$daily_metrics = $this->queue_service->get_daily_dashboard_metrics();
		$mode_labels   = array(
			'scheduled' => __( 'Terjadwal', 'archon-booking-qris' ),
			'walk_in'   => __( 'Walk-In', 'archon-booking-qris' ),
			'both'      => __( 'Terjadwal & Walk-In', 'archon-booking-qris' ),
		);
		?>
		<div class="wrap abq-admin-wrap">
			<div class="abq-admin-header">
				<div>
					<h1><?php esc_html_e( 'Archon Booking — Ringkasan & Manajemen Layanan', 'archon-booking-qris' ); ?></h1>
					<p class="abq-admin-subtitle"><?php esc_html_e( 'Pantau metrik harian dan kelola layanan, tarif QRIS, mode antrean (scheduled/walk-in), kapasitas slot, serta prefix antrean.', 'archon-booking-qris' ); ?></p>
				</div>
			</div>

			<?php if ( null !== $notice ) : ?>
				<div class="notice notice-<?php echo 'error' === $notice['type'] ? 'error' : 'success'; ?> is-dismissible">
					<p><?php echo esc_html( $notice['message'] ); ?></p>
				</div>
			<?php endif; ?>

			<div class="abq-admin-metrics-grid" aria-label="<?php esc_attr_e( 'Ringkasan Metrik Harian', 'archon-booking-qris' ); ?>">
				<div class="abq-admin-metric-card">
					<span class="abq-admin-metric-label"><?php esc_html_e( 'Total Booking Hari Ini', 'archon-booking-qris' ); ?></span>
					<strong class="abq-admin-metric-value"><?php echo esc_html( (string) $daily_metrics['total_bookings'] ); ?></strong>
					<span class="abq-admin-metric-meta">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: scheduled count, 2: walk-in count */
								__( 'Terjadwal: %1$d · Walk-In: %2$d', 'archon-booking-qris' ),
								(int) $daily_metrics['scheduled_count'],
								(int) $daily_metrics['walk_in_count']
							)
						);
						?>
					</span>
				</div>
				<div class="abq-admin-metric-card">
					<span class="abq-admin-metric-label"><?php esc_html_e( 'Antrean Aktif / Menunggu', 'archon-booking-qris' ); ?></span>
					<strong class="abq-admin-metric-value"><?php echo esc_html( (string) $daily_metrics['active_count'] ); ?></strong>
					<span class="abq-admin-metric-meta">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: completed count */
								__( 'Selesai hari ini: %d', 'archon-booking-qris' ),
								(int) $daily_metrics['completed_count']
							)
						);
						?>
					</span>
				</div>
				<div class="abq-admin-metric-card">
					<span class="abq-admin-metric-label"><?php esc_html_e( 'No-Show & Dilewati', 'archon-booking-qris' ); ?></span>
					<strong class="abq-admin-metric-value"><?php echo esc_html( (string) ( (int) $daily_metrics['no_show_count'] + (int) $daily_metrics['skipped_count'] ) ); ?></strong>
					<span class="abq-admin-metric-meta">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: no_show count, 2: skipped count */
								__( 'No-Show: %1$d · Dilewati: %2$d', 'archon-booking-qris' ),
								(int) $daily_metrics['no_show_count'],
								(int) $daily_metrics['skipped_count']
							)
						);
						?>
					</span>
				</div>
				<div class="abq-admin-metric-card">
					<span class="abq-admin-metric-label"><?php esc_html_e( 'Pendapatan QRIS Hari Ini', 'archon-booking-qris' ); ?></span>
					<strong class="abq-admin-metric-value"><?php echo esc_html( 'Rp ' . number_format( (int) $daily_metrics['paid_revenue'], 0, ',', '.' ) ); ?></strong>
					<span class="abq-admin-metric-meta">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: pending refund count */
								__( 'Pending Refund: %d transaksi', 'archon-booking-qris' ),
								(int) $daily_metrics['pending_refund_count']
							)
						);
						?>
					</span>
				</div>
			</div>

			<div class="abq-admin-grid">
				<div class="abq-admin-card">
					<h2 class="abq-admin-card-title">
						<?php
						echo $is_editing
							? esc_html__( 'Edit Layanan', 'archon-booking-qris' )
							: esc_html__( 'Tambah Layanan Baru', 'archon-booking-qris' );
						?>
					</h2>

					<form method="post" action="<?php echo esc_url( $this->get_page_url() ); ?>" class="abq-admin-form">
						<?php wp_nonce_field( 'abq_save_service', 'abq_service_nonce' ); ?>
						<input type="hidden" name="abq_action" value="save_service" />
						<input type="hidden" name="service_id" value="<?php echo esc_attr( (string) $form_values['id'] ); ?>" />

						<div class="abq-admin-form-group">
							<label for="abq-service-name"><?php esc_html_e( 'Nama Layanan', 'archon-booking-qris' ); ?> <span class="abq-admin-required">*</span></label>
							<input
								type="text"
								id="abq-service-name"
								name="name"
								maxlength="150"
								required
								value="<?php echo esc_attr( (string) $form_values['name'] ); ?>"
								placeholder="<?php esc_attr_e( 'Contoh: Konsultasi Dokter Umum', 'archon-booking-qris' ); ?>"
							/>
						</div>

						<div class="abq-admin-form-group">
							<label for="abq-service-description"><?php esc_html_e( 'Deskripsi', 'archon-booking-qris' ); ?></label>
							<textarea
								id="abq-service-description"
								name="description"
								rows="3"
								placeholder="<?php esc_attr_e( 'Keterangan singkat mengenai layanan ini (opsional).', 'archon-booking-qris' ); ?>"
							><?php echo esc_textarea( (string) $form_values['description'] ); ?></textarea>
						</div>

						<div class="abq-admin-form-row">
							<div class="abq-admin-form-group">
								<label for="abq-service-price"><?php esc_html_e( 'Harga (Rp)', 'archon-booking-qris' ); ?></label>
								<input
									type="number"
									id="abq-service-price"
									name="price"
									min="0"
									step="1"
									required
									value="<?php echo esc_attr( (string) $form_values['price'] ); ?>"
								/>
							</div>

							<div class="abq-admin-form-group">
								<label for="abq-service-prefix"><?php esc_html_e( 'Prefix Antrean', 'archon-booking-qris' ); ?></label>
								<input
									type="text"
									id="abq-service-prefix"
									name="queue_prefix"
									maxlength="10"
									pattern="[A-Za-z0-9-]{1,10}"
									required
									value="<?php echo esc_attr( (string) $form_values['queue_prefix'] ); ?>"
								/>
								<span class="abq-admin-help"><?php esc_html_e( 'Maks. 10 karakter (A-Z, 0-9, -). Otomatis kapital.', 'archon-booking-qris' ); ?></span>
							</div>
						</div>

						<div class="abq-admin-form-row">
							<div class="abq-admin-form-group">
								<label for="abq-service-duration"><?php esc_html_e( 'Durasi (Menit)', 'archon-booking-qris' ); ?></label>
								<input
									type="number"
									id="abq-service-duration"
									name="duration_minutes"
									min="5"
									step="1"
									required
									value="<?php echo esc_attr( (string) $form_values['duration_minutes'] ); ?>"
								/>
							</div>

							<div class="abq-admin-form-group">
								<label for="abq-service-capacity"><?php esc_html_e( 'Kapasitas / Slot', 'archon-booking-qris' ); ?></label>
								<input
									type="number"
									id="abq-service-capacity"
									name="slot_capacity"
									min="1"
									step="1"
									required
									value="<?php echo esc_attr( (string) $form_values['slot_capacity'] ); ?>"
								/>
							</div>
						</div>

						<div class="abq-admin-form-group">
							<label for="abq-service-booking-mode"><?php esc_html_e( 'Mode Pemesanan Layanan', 'archon-booking-qris' ); ?></label>
							<select id="abq-service-booking-mode" name="booking_mode">
								<option value="scheduled" <?php selected( (string) $form_values['booking_mode'], 'scheduled' ); ?>>
									<?php esc_html_e( 'Terjadwal (Pilih Slot Waktu)', 'archon-booking-qris' ); ?>
								</option>
								<option value="walk_in" <?php selected( (string) $form_values['booking_mode'], 'walk_in' ); ?>>
									<?php esc_html_e( 'Walk-In (Antrean Langsung Hari Ini)', 'archon-booking-qris' ); ?>
								</option>
								<option value="both" <?php selected( (string) $form_values['booking_mode'], 'both' ); ?>>
									<?php esc_html_e( 'Keduanya (Terjadwal & Walk-In)', 'archon-booking-qris' ); ?>
								</option>
							</select>
							<span class="abq-admin-help"><?php esc_html_e( 'Walk-In memungkinkan pelanggan mengambil nomor antrean hari berjalan tanpa memilih slot jam.', 'archon-booking-qris' ); ?></span>
						</div>

						<div class="abq-admin-form-group">
							<label class="abq-admin-checkbox-label" for="abq-service-active">
								<input
									type="checkbox"
									id="abq-service-active"
									name="is_active"
									value="1"
									<?php checked( 1, (int) $form_values['is_active'] ); ?>
								/>
								<span><?php esc_html_e( 'Aktifkan layanan ini untuk pemesanan', 'archon-booking-qris' ); ?></span>
							</label>
						</div>

						<div class="abq-admin-form-actions">
							<button type="submit" class="button button-primary">
								<?php
								echo $is_editing
									? esc_html__( 'Simpan Perubahan', 'archon-booking-qris' )
									: esc_html__( 'Tambah Layanan', 'archon-booking-qris' );
								?>
							</button>

							<?php if ( $is_editing ) : ?>
								<a href="<?php echo esc_url( $this->get_page_url() ); ?>" class="button button-secondary">
									<?php esc_html_e( 'Batal Edit', 'archon-booking-qris' ); ?>
								</a>
							<?php endif; ?>
						</div>
					</form>
				</div>

				<div class="abq-admin-card">
					<h2 class="abq-admin-card-title"><?php esc_html_e( 'Daftar Layanan', 'archon-booking-qris' ); ?></h2>

					<?php if ( empty( $services ) ) : ?>
						<p class="abq-admin-empty"><?php esc_html_e( 'Belum ada layanan yang ditambahkan. Silakan tambahkan layanan pertama melalui formulir di samping.', 'archon-booking-qris' ); ?></p>
					<?php else : ?>
						<div class="abq-admin-table-wrap">
							<table class="wp-list-table widefat striped abq-admin-table">
								<thead>
									<tr>
										<th class="abq-admin-col-id"><?php esc_html_e( 'ID', 'archon-booking-qris' ); ?></th>
										<th><?php esc_html_e( 'Nama Layanan', 'archon-booking-qris' ); ?></th>
										<th><?php esc_html_e( 'Mode', 'archon-booking-qris' ); ?></th>
										<th><?php esc_html_e( 'Prefix', 'archon-booking-qris' ); ?></th>
										<th><?php esc_html_e( 'Harga', 'archon-booking-qris' ); ?></th>
										<th><?php esc_html_e( 'Durasi', 'archon-booking-qris' ); ?></th>
										<th><?php esc_html_e( 'Kapasitas', 'archon-booking-qris' ); ?></th>
										<th><?php esc_html_e( 'Status', 'archon-booking-qris' ); ?></th>
										<th class="abq-admin-col-actions"><?php esc_html_e( 'Aksi', 'archon-booking-qris' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $services as $service ) : ?>
										<?php
										$id           = (int) $service->id;
										$is_active    = 1 === (int) $service->is_active;
										$mode_key     = ! empty( $service->booking_mode ) ? (string) $service->booking_mode : 'scheduled';
										$mode_label   = $mode_labels[ $mode_key ] ?? $mode_key;
										$edit_url     = $this->get_page_url(
											array(
												'action'     => 'edit',
												'service_id' => $id,
											)
										);
										$toggle_url   = wp_nonce_url(
											$this->get_page_url(
												array(
													'action'     => 'toggle',
													'service_id' => $id,
												)
											),
											'abq_toggle_service_' . $id
										);
										$delete_url   = wp_nonce_url(
											$this->get_page_url(
												array(
													'action'     => 'delete',
													'service_id' => $id,
												)
											),
											'abq_delete_service_' . $id
										);
										$price_label  = 'Rp ' . number_format( (int) $service->price, 0, ',', '.' );
										?>
										<tr>
											<td><?php echo esc_html( (string) $id ); ?></td>
											<td>
												<strong><?php echo esc_html( (string) $service->name ); ?></strong>
												<?php if ( ! empty( $service->description ) ) : ?>
													<div class="abq-admin-row-desc"><?php echo esc_html( wp_trim_words( (string) $service->description, 12 ) ); ?></div>
												<?php endif; ?>
											</td>
											<td class="abq-admin-col-status">
												<span class="abq-admin-badge abq-admin-badge--mode">
													<?php echo esc_html( $mode_label ); ?>
												</span>
											</td>
											<td><code><?php echo esc_html( (string) $service->queue_prefix ); ?></code></td>
											<td><?php echo esc_html( $price_label ); ?></td>
											<td><?php echo esc_html( sprintf( /* translators: %d: duration in minutes */ __( '%d menit', 'archon-booking-qris' ), (int) $service->duration_minutes ) ); ?></td>
											<td><?php echo esc_html( (string) (int) $service->slot_capacity ); ?></td>
											<td>
												<?php if ( $is_active ) : ?>
													<span class="abq-admin-badge abq-admin-badge--active"><?php esc_html_e( 'Aktif', 'archon-booking-qris' ); ?></span>
												<?php else : ?>
													<span class="abq-admin-badge abq-admin-badge--inactive"><?php esc_html_e( 'Nonaktif', 'archon-booking-qris' ); ?></span>
												<?php endif; ?>
											</td>
											<td>
												<div class="abq-admin-actions">
													<a href="<?php echo esc_url( $edit_url ); ?>" class="button button-small">
														<?php esc_html_e( 'Edit', 'archon-booking-qris' ); ?>
													</a>
													<a href="<?php echo esc_url( $toggle_url ); ?>" class="button button-small">
														<?php echo $is_active ? esc_html__( 'Nonaktifkan', 'archon-booking-qris' ) : esc_html__( 'Aktifkan', 'archon-booking-qris' ); ?>
													</a>
													<a
														href="<?php echo esc_url( $delete_url ); ?>"
														class="button button-small abq-admin-btn-danger"
														onclick="return confirm('<?php echo esc_js( __( 'Yakin ingin menghapus layanan ini? Jadwal spesifik untuk layanan ini juga akan dihapus.', 'archon-booking-qris' ) ); ?>');"
													>
														<?php esc_html_e( 'Hapus', 'archon-booking-qris' ); ?>
													</a>
												</div>
											</td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						</div>
					<?php endif; ?>
				</div>
			</div>

			<?php do_action( 'abq_render_monetization_slot', 'admin_dashboard_bottom' ); ?>
		</div>
		<?php
	}

	/**
	 * Build the URL for the Services admin page.
	 *
	 * @param array<string, int|string> $args Optional query arguments.
	 * @return string
	 */
	private function get_page_url( array $args = array() ): string {
		return add_query_arg(
			array_merge(
				array( 'page' => MenuPage::MENU_SLUG ),
				$args
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Persist a one-time notice for the current user across a redirect.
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
	 * Retrieve and clear any pending notice for the current user.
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

	/**
	 * Store invalid form values briefly so the user can fix validation errors.
	 *
	 * @param array<string, mixed> $state Submitted form fields.
	 * @return void
	 */
	private function set_form_state( array $state ): void {
		set_transient(
			self::FORM_STATE_TRANSIENT_PREFIX . get_current_user_id(),
			$state,
			60
		);
	}

	/**
	 * Retrieve and clear saved form state for the current user.
	 *
	 * @return array<string, mixed>|null
	 */
	private function consume_form_state(): ?array {
		$key   = self::FORM_STATE_TRANSIENT_PREFIX . get_current_user_id();
		$state = get_transient( $key );

		if ( false !== $state && is_array( $state ) ) {
			delete_transient( $key );
			return $state;
		}

		return null;
	}
}
