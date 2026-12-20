<?php
/**
 * Admin screen for managing weekly operating hours and blackout dates (abq_schedules).
 *
 * @package ArchonDigital\BookingQris\Admin
 */

namespace ArchonDigital\BookingQris\Admin;

use ArchonDigital\BookingQris\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles weekly operating schedule rules and special closed/blackout dates.
 */
final class SchedulesPage {

	/**
	 * Transient prefix for admin feedback notices.
	 *
	 * @var string
	 */
	private const NOTICE_TRANSIENT_PREFIX = 'abq_schedules_notice_';

	/**
	 * Return localized day-of-week labels (0 = Sunday to 6 = Saturday).
	 *
	 * @return array<int, string>
	 */
	private function get_day_labels(): array {
		return array(
			0 => __( 'Minggu', 'archon-booking-qris' ),
			1 => __( 'Senin', 'archon-booking-qris' ),
			2 => __( 'Selasa', 'archon-booking-qris' ),
			3 => __( 'Rabu', 'archon-booking-qris' ),
			4 => __( 'Kamis', 'archon-booking-qris' ),
			5 => __( 'Jumat', 'archon-booking-qris' ),
			6 => __( 'Sabtu', 'archon-booking-qris' ),
		);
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

		if ( 'POST' === $request_method && isset( $_POST['abq_action'] ) ) {
			$action = sanitize_key( wp_unslash( $_POST['abq_action'] ) );

			if ( 'save_operating_hours' === $action ) {
				$this->handle_save_operating_hours();
				return;
			}

			if ( 'save_blackout_date' === $action ) {
				$this->handle_save_blackout_date();
				return;
			}
		}

		if ( 'GET' === $request_method && isset( $_GET['action'], $_GET['schedule_id'] ) ) {
			$action      = sanitize_key( wp_unslash( $_GET['action'] ) );
			$schedule_id = absint( $_GET['schedule_id'] );

			if ( $schedule_id > 0 && 'delete' === $action ) {
				$this->handle_delete( $schedule_id );
				return;
			}
		}
	}

	/**
	 * Validate and save a weekly operating hours entry.
	 *
	 * @return void
	 */
	private function handle_save_operating_hours(): void {
		check_admin_referer( 'abq_save_operating_hours', 'abq_operating_nonce' );

		$raw_service_id = isset( $_POST['service_id'] ) ? sanitize_text_field( wp_unslash( $_POST['service_id'] ) ) : '';
		$raw_day        = isset( $_POST['day_of_week'] ) ? sanitize_text_field( wp_unslash( $_POST['day_of_week'] ) ) : '';
		$start_time     = isset( $_POST['start_time'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['start_time'] ) ) ) : '';
		$end_time       = isset( $_POST['end_time'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['end_time'] ) ) ) : '';

		$errors     = array();
		$service_id = null;

		if ( '' !== $raw_service_id && '0' !== $raw_service_id ) {
			$parsed_service_id = absint( $raw_service_id );
			if ( ! $this->service_exists( $parsed_service_id ) ) {
				$errors[] = __( 'Layanan yang dipilih tidak ditemukan.', 'archon-booking-qris' );
			} else {
				$service_id = $parsed_service_id;
			}
		}

		if ( '' === $raw_day || ! is_numeric( $raw_day ) || (int) $raw_day < 0 || (int) $raw_day > 6 ) {
			$errors[]    = __( 'Hari operasional tidak valid.', 'archon-booking-qris' );
			$day_of_week = 0;
		} else {
			$day_of_week = (int) $raw_day;
		}

		$time_pattern = '/^([01]\d|2[0-3]):[0-5]\d$/';

		if ( ! preg_match( $time_pattern, $start_time ) ) {
			$errors[] = __( 'Format jam buka harus HH:MM (contoh: 08:00).', 'archon-booking-qris' );
		}

		if ( ! preg_match( $time_pattern, $end_time ) ) {
			$errors[] = __( 'Format jam tutup harus HH:MM (contoh: 17:00).', 'archon-booking-qris' );
		}

		if ( preg_match( $time_pattern, $start_time ) && preg_match( $time_pattern, $end_time ) && $end_time <= $start_time ) {
			$errors[] = __( 'Jam tutup harus lebih besar daripada jam buka.', 'archon-booking-qris' );
		}

		if ( ! empty( $errors ) ) {
			$this->set_notice( 'error', implode( ' ', $errors ) );
			wp_safe_redirect( $this->get_page_url() );
			exit;
		}

		global $wpdb;

		$tables = Schema::get_table_names();
		$table  = $tables['schedules'];
		$now    = current_time( 'mysql' );

		$start_mysql = $start_time . ':00';
		$end_mysql   = $end_time . ':00';

		if ( null === $service_id ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO `{$table}` (service_id, day_of_week, start_time, end_time, blackout_date, is_closed, created_at)
					VALUES (NULL, %d, %s, %s, NULL, 0, %s)",
					$day_of_week,
					$start_mysql,
					$end_mysql,
					$now
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO `{$table}` (service_id, day_of_week, start_time, end_time, blackout_date, is_closed, created_at)
					VALUES (%d, %d, %s, %s, NULL, 0, %s)",
					$service_id,
					$day_of_week,
					$start_mysql,
					$end_mysql,
					$now
				)
			);
		}

		if ( false === $inserted ) {
			$this->set_notice( 'error', __( 'Gagal menyimpan jam operasional ke database.', 'archon-booking-qris' ) );
		} else {
			$this->set_notice( 'success', __( 'Jam operasional mingguan berhasil ditambahkan.', 'archon-booking-qris' ) );
		}

		wp_safe_redirect( $this->get_page_url() );
		exit;
	}

	/**
	 * Validate and save a special closed / blackout date entry.
	 *
	 * @return void
	 */
	private function handle_save_blackout_date(): void {
		check_admin_referer( 'abq_save_blackout_date', 'abq_blackout_nonce' );

		$raw_service_id = isset( $_POST['service_id'] ) ? sanitize_text_field( wp_unslash( $_POST['service_id'] ) ) : '';
		$blackout_date  = isset( $_POST['blackout_date'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['blackout_date'] ) ) ) : '';

		$errors     = array();
		$service_id = null;

		if ( '' !== $raw_service_id && '0' !== $raw_service_id ) {
			$parsed_service_id = absint( $raw_service_id );
			if ( ! $this->service_exists( $parsed_service_id ) ) {
				$errors[] = __( 'Layanan yang dipilih tidak ditemukan.', 'archon-booking-qris' );
			} else {
				$service_id = $parsed_service_id;
			}
		}

		if ( ! $this->is_valid_date( $blackout_date ) ) {
			$errors[] = __( 'Format tanggal libur tidak valid. Gunakan format YYYY-MM-DD.', 'archon-booking-qris' );
		}

		if ( ! empty( $errors ) ) {
			$this->set_notice( 'error', implode( ' ', $errors ) );
			wp_safe_redirect( $this->get_page_url() );
			exit;
		}

		global $wpdb;

		$tables = Schema::get_table_names();
		$table  = $tables['schedules'];

		if ( null === $service_id ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$existing_id = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM `{$table}` WHERE service_id IS NULL AND blackout_date = %s AND is_closed = 1 LIMIT 1",
					$blackout_date
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$existing_id = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM `{$table}` WHERE service_id = %d AND blackout_date = %s AND is_closed = 1 LIMIT 1",
					$service_id,
					$blackout_date
				)
			);
		}

		if ( null !== $existing_id ) {
			$this->set_notice( 'error', __( 'Tanggal libur untuk target layanan tersebut sudah terdaftar.', 'archon-booking-qris' ) );
			wp_safe_redirect( $this->get_page_url() );
			exit;
		}

		$timestamp   = strtotime( $blackout_date . ' 00:00:00' );
		$day_of_week = false !== $timestamp ? (int) gmdate( 'w', $timestamp ) : 0;
		$now         = current_time( 'mysql' );

		if ( null === $service_id ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO `{$table}` (service_id, day_of_week, start_time, end_time, blackout_date, is_closed, created_at)
					VALUES (NULL, %d, %s, %s, %s, 1, %s)",
					$day_of_week,
					'00:00:00',
					'23:59:59',
					$blackout_date,
					$now
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO `{$table}` (service_id, day_of_week, start_time, end_time, blackout_date, is_closed, created_at)
					VALUES (%d, %d, %s, %s, %s, 1, %s)",
					$service_id,
					$day_of_week,
					'00:00:00',
					'23:59:59',
					$blackout_date,
					$now
				)
			);
		}

		if ( false === $inserted ) {
			$this->set_notice( 'error', __( 'Gagal menyimpan tanggal libur ke database.', 'archon-booking-qris' ) );
		} else {
			$this->set_notice( 'success', __( 'Tanggal libur / tutup khusus berhasil ditambahkan.', 'archon-booking-qris' ) );
		}

		wp_safe_redirect( $this->get_page_url() );
		exit;
	}

	/**
	 * Delete a schedule or blackout date entry.
	 *
	 * @param int $schedule_id Schedule row ID.
	 * @return void
	 */
	private function handle_delete( int $schedule_id ): void {
		check_admin_referer( 'abq_delete_schedule_' . $schedule_id );

		global $wpdb;

		$tables = Schema::get_table_names();
		$table  = $tables['schedules'];

		$deleted = $wpdb->delete(
			$table,
			array( 'id' => $schedule_id ),
			array( '%d' )
		);

		if ( false === $deleted || 0 === $deleted ) {
			$this->set_notice( 'error', __( 'Data jadwal tidak ditemukan atau gagal dihapus.', 'archon-booking-qris' ) );
		} else {
			$this->set_notice( 'success', __( 'Data jadwal berhasil dihapus.', 'archon-booking-qris' ) );
		}

		wp_safe_redirect( $this->get_page_url() );
		exit;
	}

	/**
	 * Render the Schedules & Blackout Dates page.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki izin untuk mengakses halaman ini.', 'archon-booking-qris' ) );
		}

		global $wpdb;

		$tables          = Schema::get_table_names();
		$services_table  = $tables['services'];
		$schedules_table = $tables['schedules'];

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$services = $wpdb->get_results( "SELECT id, name, is_active FROM `{$services_table}` ORDER BY name ASC" );
		if ( ! is_array( $services ) ) {
			$services = array();
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$operating_hours = $wpdb->get_results(
			"SELECT sc.*, sv.name AS service_name
			FROM `{$schedules_table}` sc
			LEFT JOIN `{$services_table}` sv ON sc.service_id = sv.id
			WHERE sc.is_closed = 0 AND sc.blackout_date IS NULL
			ORDER BY COALESCE(sc.service_id, 0) ASC, sc.day_of_week ASC, sc.start_time ASC"
		);
		if ( ! is_array( $operating_hours ) ) {
			$operating_hours = array();
		}

		$today = current_time( 'Y-m-d' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$blackout_dates = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT sc.*, sv.name AS service_name
				FROM `{$schedules_table}` sc
				LEFT JOIN `{$services_table}` sv ON sc.service_id = sv.id
				WHERE sc.is_closed = 1 AND sc.blackout_date IS NOT NULL AND sc.blackout_date >= %s
				ORDER BY sc.blackout_date ASC, COALESCE(sc.service_id, 0) ASC",
				$today
			)
		);
		if ( ! is_array( $blackout_dates ) ) {
			$blackout_dates = array();
		}

		$day_labels = $this->get_day_labels();
		$notice     = $this->consume_notice();
		?>
		<div class="wrap abq-admin-wrap">
			<div class="abq-admin-header">
				<div>
					<h1><?php esc_html_e( 'Archon Booking — Jadwal & Hari Libur', 'archon-booking-qris' ); ?></h1>
					<p class="abq-admin-subtitle"><?php esc_html_e( 'Atur jam operasional mingguan dan tanggal tutup khusus (blackout dates) secara global maupun per layanan.', 'archon-booking-qris' ); ?></p>
				</div>
			</div>

			<?php if ( null !== $notice ) : ?>
				<div class="notice notice-<?php echo 'error' === $notice['type'] ? 'error' : 'success'; ?> is-dismissible">
					<p><?php echo esc_html( $notice['message'] ); ?></p>
				</div>
			<?php endif; ?>

			<div class="abq-admin-stack">
				<!-- Bagian A: Jam Operasional Mingguan -->
				<section class="abq-admin-section">
					<h2 class="abq-admin-section-heading"><?php esc_html_e( 'Bagian A — Jam Operasional Mingguan', 'archon-booking-qris' ); ?></h2>

					<div class="abq-admin-grid">
						<div class="abq-admin-card">
							<h3 class="abq-admin-card-title"><?php esc_html_e( 'Tambah Jam Operasional', 'archon-booking-qris' ); ?></h3>

							<form method="post" action="<?php echo esc_url( $this->get_page_url() ); ?>" class="abq-admin-form">
								<?php wp_nonce_field( 'abq_save_operating_hours', 'abq_operating_nonce' ); ?>
								<input type="hidden" name="abq_action" value="save_operating_hours" />

								<div class="abq-admin-form-group">
									<label for="abq-op-service"><?php esc_html_e( 'Target Layanan', 'archon-booking-qris' ); ?></label>
									<select id="abq-op-service" name="service_id">
										<option value=""><?php esc_html_e( 'Semua Layanan (Default)', 'archon-booking-qris' ); ?></option>
										<?php foreach ( $services as $service ) : ?>
											<option value="<?php echo esc_attr( (string) (int) $service->id ); ?>">
												<?php
												echo esc_html( (string) $service->name );
												if ( 1 !== (int) $service->is_active ) {
													echo esc_html( ' (' . __( 'Nonaktif', 'archon-booking-qris' ) . ')' );
												}
												?>
											</option>
										<?php endforeach; ?>
									</select>
								</div>

								<div class="abq-admin-form-group">
									<label for="abq-op-day"><?php esc_html_e( 'Hari', 'archon-booking-qris' ); ?></label>
									<select id="abq-op-day" name="day_of_week" required>
										<?php foreach ( $day_labels as $day_index => $day_name ) : ?>
											<option value="<?php echo esc_attr( (string) $day_index ); ?>"><?php echo esc_html( $day_name ); ?></option>
										<?php endforeach; ?>
									</select>
								</div>

								<div class="abq-admin-form-row">
									<div class="abq-admin-form-group">
										<label for="abq-op-start"><?php esc_html_e( 'Jam Buka', 'archon-booking-qris' ); ?></label>
										<input
											type="time"
											id="abq-op-start"
											name="start_time"
											required
											value="08:00"
										/>
									</div>

									<div class="abq-admin-form-group">
										<label for="abq-op-end"><?php esc_html_e( 'Jam Tutup', 'archon-booking-qris' ); ?></label>
										<input
											type="time"
											id="abq-op-end"
											name="end_time"
											required
											value="17:00"
										/>
									</div>
								</div>

								<div class="abq-admin-form-actions">
									<button type="submit" class="button button-primary">
										<?php esc_html_e( 'Simpan Jam Operasional', 'archon-booking-qris' ); ?>
									</button>
								</div>
							</form>
						</div>

						<div class="abq-admin-card">
							<h3 class="abq-admin-card-title"><?php esc_html_e( 'Daftar Jam Operasional Aktif', 'archon-booking-qris' ); ?></h3>

							<?php if ( empty( $operating_hours ) ) : ?>
								<p class="abq-admin-empty"><?php esc_html_e( 'Belum ada jadwal jam operasional mingguan yang diatur.', 'archon-booking-qris' ); ?></p>
							<?php else : ?>
								<div class="abq-admin-table-wrap">
									<table class="wp-list-table widefat striped abq-admin-table abq-admin-schedules-table">
										<thead>
											<tr>
												<th class="abq-admin-col-target"><?php esc_html_e( 'Target Layanan', 'archon-booking-qris' ); ?></th>
												<th class="abq-admin-col-day"><?php esc_html_e( 'Hari', 'archon-booking-qris' ); ?></th>
												<th class="abq-admin-col-time"><?php esc_html_e( 'Jam Buka', 'archon-booking-qris' ); ?></th>
												<th class="abq-admin-col-time"><?php esc_html_e( 'Jam Tutup', 'archon-booking-qris' ); ?></th>
												<th class="abq-admin-col-actions abq-admin-col-actions--compact"><?php esc_html_e( 'Aksi', 'archon-booking-qris' ); ?></th>
											</tr>
										</thead>
										<tbody>
											<?php foreach ( $operating_hours as $row ) : ?>
												<?php
												$schedule_id   = (int) $row->id;
												$day_index     = (int) $row->day_of_week;
												$day_label     = $day_labels[ $day_index ] ?? (string) $day_index;
												$service_label = null === $row->service_id
													? __( 'Semua Layanan (Default)', 'archon-booking-qris' )
													: ( ! empty( $row->service_name ) ? (string) $row->service_name : sprintf( '#%d', (int) $row->service_id ) );
												$delete_url    = wp_nonce_url(
													$this->get_page_url(
														array(
															'action'      => 'delete',
															'schedule_id' => $schedule_id,
														)
													),
													'abq_delete_schedule_' . $schedule_id
												);
												?>
												<tr>
													<td class="abq-admin-col-target">
														<div class="abq-admin-target-cell">
															<?php if ( null === $row->service_id ) : ?>
																<span class="abq-admin-badge abq-admin-badge--active"><?php echo esc_html( $service_label ); ?></span>
															<?php else : ?>
																<strong class="abq-admin-target-name"><?php echo esc_html( $service_label ); ?></strong>
															<?php endif; ?>
														</div>
													</td>
													<td class="abq-admin-col-day"><?php echo esc_html( $day_label ); ?></td>
													<td class="abq-admin-col-time"><code><?php echo esc_html( substr( (string) $row->start_time, 0, 5 ) ); ?></code></td>
													<td class="abq-admin-col-time"><code><?php echo esc_html( substr( (string) $row->end_time, 0, 5 ) ); ?></code></td>
													<td class="abq-admin-col-actions abq-admin-col-actions--compact">
														<div class="abq-admin-actions">
															<a
																href="<?php echo esc_url( $delete_url ); ?>"
																class="button button-small abq-admin-btn-danger"
																onclick="return confirm('<?php echo esc_js( __( 'Hapus jam operasional ini?', 'archon-booking-qris' ) ); ?>');"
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
				</section>

				<!-- Bagian B: Tanggal Libur / Tutup Khusus (Blackout Dates) -->
				<section class="abq-admin-section">
					<h2 class="abq-admin-section-heading"><?php esc_html_e( 'Bagian B — Tanggal Libur / Tutup Khusus (Blackout Dates)', 'archon-booking-qris' ); ?></h2>

					<div class="abq-admin-grid">
						<div class="abq-admin-card">
							<h3 class="abq-admin-card-title"><?php esc_html_e( 'Tambah Tanggal Libur', 'archon-booking-qris' ); ?></h3>

							<form method="post" action="<?php echo esc_url( $this->get_page_url() ); ?>" class="abq-admin-form">
								<?php wp_nonce_field( 'abq_save_blackout_date', 'abq_blackout_nonce' ); ?>
								<input type="hidden" name="abq_action" value="save_blackout_date" />

								<div class="abq-admin-form-group">
									<label for="abq-blackout-service"><?php esc_html_e( 'Target Layanan', 'archon-booking-qris' ); ?></label>
									<select id="abq-blackout-service" name="service_id">
										<option value=""><?php esc_html_e( 'Semua Layanan', 'archon-booking-qris' ); ?></option>
										<?php foreach ( $services as $service ) : ?>
											<option value="<?php echo esc_attr( (string) (int) $service->id ); ?>">
												<?php
												echo esc_html( (string) $service->name );
												if ( 1 !== (int) $service->is_active ) {
													echo esc_html( ' (' . __( 'Nonaktif', 'archon-booking-qris' ) . ')' );
												}
												?>
											</option>
										<?php endforeach; ?>
									</select>
								</div>

								<div class="abq-admin-form-group">
									<label for="abq-blackout-date"><?php esc_html_e( 'Tanggal Libur / Tutup', 'archon-booking-qris' ); ?></label>
									<input
										type="date"
										id="abq-blackout-date"
										name="blackout_date"
										min="<?php echo esc_attr( $today ); ?>"
										required
									/>
								</div>

								<div class="abq-admin-form-actions">
									<button type="submit" class="button button-primary">
										<?php esc_html_e( 'Simpan Tanggal Libur', 'archon-booking-qris' ); ?>
									</button>
								</div>
							</form>
						</div>

						<div class="abq-admin-card">
							<h3 class="abq-admin-card-title"><?php esc_html_e( 'Daftar Tanggal Libur Mendatang', 'archon-booking-qris' ); ?></h3>

							<?php if ( empty( $blackout_dates ) ) : ?>
								<p class="abq-admin-empty"><?php esc_html_e( 'Tidak ada tanggal libur mendatang yang terjadwal.', 'archon-booking-qris' ); ?></p>
							<?php else : ?>
								<div class="abq-admin-table-wrap">
									<table class="wp-list-table widefat striped abq-admin-table abq-admin-schedules-table">
										<thead>
											<tr>
												<th class="abq-admin-col-date"><?php esc_html_e( 'Tanggal Libur', 'archon-booking-qris' ); ?></th>
												<th class="abq-admin-col-day"><?php esc_html_e( 'Hari', 'archon-booking-qris' ); ?></th>
												<th class="abq-admin-col-target"><?php esc_html_e( 'Target Layanan', 'archon-booking-qris' ); ?></th>
												<th class="abq-admin-col-status"><?php esc_html_e( 'Status', 'archon-booking-qris' ); ?></th>
												<th class="abq-admin-col-actions abq-admin-col-actions--compact"><?php esc_html_e( 'Aksi', 'archon-booking-qris' ); ?></th>
											</tr>
										</thead>
										<tbody>
											<?php foreach ( $blackout_dates as $row ) : ?>
												<?php
												$schedule_id   = (int) $row->id;
												$day_index     = (int) $row->day_of_week;
												$day_label     = $day_labels[ $day_index ] ?? (string) $day_index;
												$service_label = null === $row->service_id
													? __( 'Semua Layanan', 'archon-booking-qris' )
													: ( ! empty( $row->service_name ) ? (string) $row->service_name : sprintf( '#%d', (int) $row->service_id ) );
												$delete_url    = wp_nonce_url(
													$this->get_page_url(
														array(
															'action'      => 'delete',
															'schedule_id' => $schedule_id,
														)
													),
													'abq_delete_schedule_' . $schedule_id
												);
												?>
												<tr>
													<td class="abq-admin-col-date"><code><?php echo esc_html( (string) $row->blackout_date ); ?></code></td>
													<td class="abq-admin-col-day"><?php echo esc_html( $day_label ); ?></td>
													<td class="abq-admin-col-target">
														<div class="abq-admin-target-cell">
															<?php if ( null === $row->service_id ) : ?>
																<span class="abq-admin-badge abq-admin-badge--inactive"><?php echo esc_html( $service_label ); ?></span>
															<?php else : ?>
																<strong class="abq-admin-target-name"><?php echo esc_html( $service_label ); ?></strong>
															<?php endif; ?>
														</div>
													</td>
													<td class="abq-admin-col-status">
														<span class="abq-admin-badge abq-admin-badge--closed"><?php esc_html_e( 'Tutup', 'archon-booking-qris' ); ?></span>
													</td>
													<td class="abq-admin-col-actions abq-admin-col-actions--compact">
														<div class="abq-admin-actions">
															<a
																href="<?php echo esc_url( $delete_url ); ?>"
																class="button button-small abq-admin-btn-danger"
																onclick="return confirm('<?php echo esc_js( __( 'Hapus tanggal libur ini?', 'archon-booking-qris' ) ); ?>');"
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
				</section>
			</div>
		</div>
		<?php
	}

	/**
	 * Check whether a service ID exists in abq_services.
	 *
	 * @param int $service_id Service record ID.
	 * @return bool
	 */
	private function service_exists( int $service_id ): bool {
		if ( $service_id <= 0 ) {
			return false;
		}

		global $wpdb;

		$tables = Schema::get_table_names();
		$table  = $tables['services'];

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE id = %d", $service_id ) );

		return null !== $found;
	}

	/**
	 * Validate a YYYY-MM-DD calendar date string.
	 *
	 * @param string $date Date string.
	 * @return bool
	 */
	private function is_valid_date( string $date ): bool {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $matches ) ) {
			return false;
		}

		return checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] );
	}

	/**
	 * Build the URL for the Schedules & Blackout Dates admin page.
	 *
	 * @param array<string, int|string> $args Optional query arguments.
	 * @return string
	 */
	private function get_page_url( array $args = array() ): string {
		return add_query_arg(
			array_merge(
				array( 'page' => MenuPage::SCHEDULES_SLUG ),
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
}
