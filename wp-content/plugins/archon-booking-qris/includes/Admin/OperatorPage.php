<?php
/**
 * WP Admin Queue Operator Counter Panel (Operator Loket).
 *
 * @package ArchonDigital\BookingQris\Admin
 */

namespace ArchonDigital\BookingQris\Admin;

use ArchonDigital\BookingQris\Plugin;
use ArchonDigital\BookingQris\Services\QueueService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders and handles the daily queue operator panel for staff.
 */
final class OperatorPage {

	/**
	 * Transient prefix for admin feedback notices.
	 *
	 * @var string
	 */
	private const NOTICE_TRANSIENT_PREFIX = 'abq_operator_notice_';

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
	 * Handle non-JS POST fallback actions before headers are sent (PRG).
	 *
	 * @return void
	 */
	public function handle_actions(): void {
		if ( ! $this->can_access() ) {
			return;
		}

		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $request_method ) {
			return;
		}

		if ( isset( $_POST['abq_refund_status'], $_POST['booking_id'] ) ) {
			check_admin_referer( 'abq_operator_refund', 'abq_refund_nonce' );

			$booking_id    = absint( $_POST['booking_id'] );
			$service_id    = isset( $_POST['service_id'] ) ? absint( $_POST['service_id'] ) : 0;
			$refund_status = sanitize_key( wp_unslash( $_POST['abq_refund_status'] ) );

			$result = $this->queue_service->update_refund_status( $booking_id, $refund_status );
			if ( is_wp_error( $result ) ) {
				$this->set_notice( 'error', $result->get_error_message() );
			} else {
				$this->set_notice(
					'success',
					sprintf(
						/* translators: %s: new refund status */
						__( 'Status refund transaksi diperbarui menjadi %s.', 'archon-booking-qris' ),
						strtoupper( str_replace( '_', ' ', (string) $result['refund_status'] ) )
					)
				);
			}

			wp_safe_redirect( $this->get_page_url( $service_id > 0 ? array( 'service_id' => $service_id ) : array() ) );
			exit;
		}

		if ( ! isset( $_POST['abq_operator_action'] ) ) {
			return;
		}

		check_admin_referer( 'abq_operator_action', 'abq_operator_nonce' );

		$action     = sanitize_key( wp_unslash( $_POST['abq_operator_action'] ) );
		$booking_id = isset( $_POST['booking_id'] ) ? absint( $_POST['booking_id'] ) : 0;
		$service_id = isset( $_POST['service_id'] ) ? absint( $_POST['service_id'] ) : 0;

		$result = $this->queue_service->perform_operator_action(
			$action,
			$booking_id,
			$service_id > 0 ? $service_id : null
		);

		if ( is_wp_error( $result ) ) {
			$this->set_notice( 'error', $result->get_error_message() );
		} else {
			$this->set_notice(
				'success',
				sprintf(
					/* translators: 1: queue number, 2: new status */
					__( 'Antrean %1$s diperbarui ke status %2$s.', 'archon-booking-qris' ),
					(string) $result['queue_number'],
					strtoupper( str_replace( '_', ' ', (string) $result['status'] ) )
				)
			);
		}

		wp_safe_redirect( $this->get_page_url( $service_id > 0 ? array( 'service_id' => $service_id ) : array() ) );
		exit;
	}

	/**
	 * Render the Operator Loket admin panel.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! $this->can_access() ) {
			wp_die( esc_html__( 'Anda tidak memiliki izin untuk mengakses panel operator antrean.', 'archon-booking-qris' ) );
		}

		$today             = current_time( 'Y-m-d' );
		$filter_service_id = isset( $_GET['service_id'] ) ? absint( $_GET['service_id'] ) : 0;
		$services          = $this->queue_service->get_active_services();
		$rows              = $this->queue_service->get_operator_queue( $today, $filter_service_id > 0 ? $filter_service_id : null );
		$notice            = $this->consume_notice();

		$status_labels = array(
			'pending_payment' => __( 'Menunggu Bayar', 'archon-booking-qris' ),
			'confirmed'       => __( 'Terkonfirmasi', 'archon-booking-qris' ),
			'checked_in'      => __( 'Sudah Check-In', 'archon-booking-qris' ),
			'in_progress'     => __( 'Sedang Dilayani', 'archon-booking-qris' ),
			'completed'       => __( 'Selesai', 'archon-booking-qris' ),
			'skipped'         => __( 'Dilewati', 'archon-booking-qris' ),
			'no_show'         => __( 'No-Show', 'archon-booking-qris' ),
			'cancelled'       => __( 'Dibatalkan', 'archon-booking-qris' ),
			'expired'         => __( 'Kedaluwarsa', 'archon-booking-qris' ),
		);

		$refund_labels = array(
			'none'           => __( 'Tanpa Refund', 'archon-booking-qris' ),
			'refund_pending' => __( 'Refund Pending', 'archon-booking-qris' ),
			'refunded'       => __( 'Sudah Refund', 'archon-booking-qris' ),
		);
		?>
		<div class="wrap abq-admin-wrap abq-admin-operator-wrap" data-service-id="<?php echo esc_attr( (string) $filter_service_id ); ?>">
			<div class="abq-admin-header abq-admin-operator-header">
				<div>
					<h1><?php esc_html_e( 'Archon Booking — Operator Loket', 'archon-booking-qris' ); ?></h1>
					<p class="abq-admin-subtitle">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: today's date */
								__( 'Antrean aktif tanggal %s. Kelola check-in, pemanggilan, dan penyelesaian layanan.', 'archon-booking-qris' ),
								$today
							)
						);
						?>
					</p>
				</div>

				<div class="abq-admin-operator-toolbar">
					<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="abq-admin-filter-form">
						<input type="hidden" name="page" value="<?php echo esc_attr( MenuPage::OPERATOR_SLUG ); ?>" />
						<select name="service_id" onchange="this.form.submit();">
							<option value="0"><?php esc_html_e( 'Semua Layanan', 'archon-booking-qris' ); ?></option>
							<?php foreach ( $services as $service ) : ?>
								<option value="<?php echo esc_attr( (string) (int) $service->id ); ?>" <?php selected( $filter_service_id, (int) $service->id ); ?>>
									<?php echo esc_html( (string) $service->name ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</form>

					<form method="post" action="<?php echo esc_url( $this->get_page_url() ); ?>" class="abq-admin-inline-form">
						<?php wp_nonce_field( 'abq_operator_action', 'abq_operator_nonce' ); ?>
						<input type="hidden" name="abq_operator_action" value="call_next" />
						<input type="hidden" name="service_id" value="<?php echo esc_attr( (string) $filter_service_id ); ?>" />
						<button
							type="submit"
							class="button button-primary js-abq-operator-btn"
							data-action="call_next"
							data-booking-id="0"
							data-service-id="<?php echo esc_attr( (string) $filter_service_id ); ?>"
						>
							<?php esc_html_e( 'Panggil Antrean Berikutnya', 'archon-booking-qris' ); ?>
						</button>
					</form>
				</div>
			</div>

			<div id="abq-operator-live-notice" class="notice" style="display:none;"><p></p></div>

			<?php if ( null !== $notice ) : ?>
				<div class="notice notice-<?php echo 'error' === $notice['type'] ? 'error' : 'success'; ?> is-dismissible">
					<p><?php echo esc_html( $notice['message'] ); ?></p>
				</div>
			<?php endif; ?>

			<div class="abq-admin-card">
				<?php if ( empty( $rows ) ) : ?>
					<p class="abq-admin-empty"><?php esc_html_e( 'Belum ada antrean untuk tanggal hari ini.', 'archon-booking-qris' ); ?></p>
				<?php else : ?>
					<div class="abq-admin-table-wrap">
						<table class="wp-list-table widefat striped abq-admin-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'No. Antrean', 'archon-booking-qris' ); ?></th>
									<th><?php esc_html_e( 'Kode Booking', 'archon-booking-qris' ); ?></th>
									<th><?php esc_html_e( 'Layanan & Mode', 'archon-booking-qris' ); ?></th>
									<th><?php esc_html_e( 'Pelanggan', 'archon-booking-qris' ); ?></th>
									<th><?php esc_html_e( 'Status Antrean', 'archon-booking-qris' ); ?></th>
									<th><?php esc_html_e( 'Status Refund', 'archon-booking-qris' ); ?></th>
									<th class="abq-admin-col-operator-actions"><?php esc_html_e( 'Aksi Loket', 'archon-booking-qris' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $rows as $row ) : ?>
									<?php
									$booking_id     = (int) $row->id;
									$status         = (string) $row->status;
									$booking_mode   = ! empty( $row->booking_mode ) ? (string) $row->booking_mode : 'scheduled';
									$payment_status = ! empty( $row->payment_status ) ? (string) $row->payment_status : '';
									$refund_status  = ! empty( $row->refund_status ) ? (string) $row->refund_status : 'none';
									$is_paid_tx     = in_array( $payment_status, array( 'settlement', 'capture' ), true );

									$badge_cls = 'abq-admin-badge--inactive';
									if ( in_array( $status, array( 'confirmed', 'checked_in' ), true ) ) {
										$badge_cls = 'abq-admin-badge--active';
									} elseif ( 'in_progress' === $status ) {
										$badge_cls = 'abq-admin-badge--serving';
									} elseif ( in_array( $status, array( 'expired', 'skipped', 'no_show', 'cancelled' ), true ) ) {
										$badge_cls = 'abq-admin-badge--closed';
									}

									$refund_cls = 'abq-admin-badge--inactive';
									if ( 'refund_pending' === $refund_status ) {
										$refund_cls = 'abq-admin-badge--warning';
									} elseif ( 'refunded' === $refund_status ) {
										$refund_cls = 'abq-admin-badge--serving';
									}
									?>
									<tr data-booking-id="<?php echo esc_attr( (string) $booking_id ); ?>">
										<td><strong class="abq-admin-queue-code"><?php echo esc_html( (string) $row->queue_number ); ?></strong></td>
										<td>
											<code><?php echo esc_html( (string) $row->booking_code ); ?></code>
											<?php if ( ! empty( $row->ticket_token ) ) : ?>
												<div class="abq-admin-row-desc" title="<?php esc_attr_e( 'Token Tiket', 'archon-booking-qris' ); ?>">
													<?php echo esc_html( substr( (string) $row->ticket_token, 0, 10 ) . '...' ); ?>
												</div>
											<?php endif; ?>
										</td>
										<td>
											<strong><?php echo esc_html( (string) $row->service_name ); ?></strong>
											<div class="abq-admin-row-desc">
												<?php
												echo 'walk_in' === $booking_mode
													? esc_html( sprintf( __( 'Walk-In · %s', 'archon-booking-qris' ), substr( (string) $row->slot_time, 0, 5 ) ) )
													: esc_html( sprintf( __( 'Terjadwal · %s', 'archon-booking-qris' ), substr( (string) $row->slot_time, 0, 5 ) ) );
												?>
											</div>
										</td>
										<td>
											<strong><?php echo esc_html( (string) $row->customer_name ); ?></strong>
											<div class="abq-admin-row-desc"><?php echo esc_html( (string) $row->customer_phone ); ?></div>
										</td>
										<td>
											<span class="abq-admin-badge <?php echo esc_attr( $badge_cls ); ?>">
												<?php echo esc_html( $status_labels[ $status ] ?? $status ); ?>
											</span>
										</td>
										<td>
											<?php if ( $is_paid_tx ) : ?>
												<span class="abq-admin-badge <?php echo esc_attr( $refund_cls ); ?>">
													<?php echo esc_html( $refund_labels[ $refund_status ] ?? $refund_status ); ?>
												</span>
												<div class="abq-admin-refund-actions">
													<?php if ( 'none' === $refund_status ) : ?>
														<?php $this->render_refund_button( $booking_id, $filter_service_id, 'refund_pending', __( 'Ajukan Refund', 'archon-booking-qris' ) ); ?>
													<?php elseif ( 'refund_pending' === $refund_status ) : ?>
														<?php $this->render_refund_button( $booking_id, $filter_service_id, 'refunded', __( 'Tandai Refunded', 'archon-booking-qris' ) ); ?>
														<?php $this->render_refund_button( $booking_id, $filter_service_id, 'none', __( 'Batal Refund', 'archon-booking-qris' ) ); ?>
													<?php endif; ?>
												</div>
											<?php else : ?>
												<span class="abq-admin-row-desc"><?php esc_html_e( 'N/A', 'archon-booking-qris' ); ?></span>
											<?php endif; ?>
										</td>
										<td>
											<div class="abq-admin-actions">
												<?php if ( in_array( $status, array( 'confirmed', 'skipped' ), true ) ) : ?>
													<?php $this->render_action_button( $booking_id, $filter_service_id, 'check_in', __( 'Check-In', 'archon-booking-qris' ) ); ?>
												<?php endif; ?>

												<?php if ( in_array( $status, array( 'checked_in', 'confirmed' ), true ) ) : ?>
													<?php $this->render_action_button( $booking_id, $filter_service_id, 'call_next', __( 'Panggil', 'archon-booking-qris' ), 'button-primary' ); ?>
												<?php endif; ?>

												<?php if ( in_array( $status, array( 'in_progress', 'skipped' ), true ) ) : ?>
													<?php $this->render_action_button( $booking_id, $filter_service_id, 'recall', __( 'Panggil Ulang', 'archon-booking-qris' ), 'skipped' === $status ? 'button-primary' : '' ); ?>
												<?php endif; ?>

												<?php if ( in_array( $status, array( 'confirmed', 'checked_in', 'in_progress' ), true ) ) : ?>
													<?php $this->render_action_button( $booking_id, $filter_service_id, 'complete', __( 'Selesai', 'archon-booking-qris' ) ); ?>
													<?php $this->render_action_button( $booking_id, $filter_service_id, 'skip', __( 'Lewati', 'archon-booking-qris' ) ); ?>
												<?php endif; ?>

												<?php if ( in_array( $status, array( 'confirmed', 'checked_in', 'in_progress', 'skipped' ), true ) ) : ?>
													<?php $this->render_action_button( $booking_id, $filter_service_id, 'no_show', __( 'No-Show', 'archon-booking-qris' ), 'abq-admin-btn-danger' ); ?>
												<?php endif; ?>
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
		<?php
	}

	/**
	 * Render a single nonce-protected operator action form button enhanced with JS REST handler.
	 *
	 * @param int    $booking_id Booking ID.
	 * @param int    $service_id Active service filter ID.
	 * @param string $action     Action name.
	 * @param string $label      Button text.
	 * @param string $extra_cls  Optional CSS class.
	 * @return void
	 */
	private function render_action_button( int $booking_id, int $service_id, string $action, string $label, string $extra_cls = '' ): void {
		?>
		<form method="post" action="<?php echo esc_url( $this->get_page_url() ); ?>" class="abq-admin-inline-form">
			<?php wp_nonce_field( 'abq_operator_action', 'abq_operator_nonce' ); ?>
			<input type="hidden" name="abq_operator_action" value="<?php echo esc_attr( $action ); ?>" />
			<input type="hidden" name="booking_id" value="<?php echo esc_attr( (string) $booking_id ); ?>" />
			<input type="hidden" name="service_id" value="<?php echo esc_attr( (string) $service_id ); ?>" />
			<button
				type="submit"
				class="button button-small js-abq-operator-btn <?php echo esc_attr( $extra_cls ); ?>"
				data-action="<?php echo esc_attr( $action ); ?>"
				data-booking-id="<?php echo esc_attr( (string) $booking_id ); ?>"
				data-service-id="<?php echo esc_attr( (string) $service_id ); ?>"
			>
				<?php echo esc_html( $label ); ?>
			</button>
		</form>
		<?php
	}

	/**
	 * Render a nonce-protected refund status action button enhanced with JS REST handler.
	 *
	 * @param int    $booking_id    Booking ID.
	 * @param int    $service_id    Active service filter ID.
	 * @param string $refund_status Target refund status.
	 * @param string $label         Button label.
	 * @return void
	 */
	private function render_refund_button( int $booking_id, int $service_id, string $refund_status, string $label ): void {
		?>
		<form method="post" action="<?php echo esc_url( $this->get_page_url() ); ?>" class="abq-admin-inline-form">
			<?php wp_nonce_field( 'abq_operator_refund', 'abq_refund_nonce' ); ?>
			<input type="hidden" name="abq_refund_status" value="<?php echo esc_attr( $refund_status ); ?>" />
			<input type="hidden" name="booking_id" value="<?php echo esc_attr( (string) $booking_id ); ?>" />
			<input type="hidden" name="service_id" value="<?php echo esc_attr( (string) $service_id ); ?>" />
			<button
				type="submit"
				class="button button-small button-link js-abq-refund-btn"
				data-refund-status="<?php echo esc_attr( $refund_status ); ?>"
				data-booking-id="<?php echo esc_attr( (string) $booking_id ); ?>"
			>
				<?php echo esc_html( $label ); ?>
			</button>
		</form>
		<?php
	}

	/**
	 * Check whether the current user has permission to operate the queue.
	 *
	 * @return bool
	 */
	private function can_access(): bool {
		return current_user_can( Plugin::CAPABILITY_MANAGE_QUEUE ) || current_user_can( 'manage_options' );
	}

	/**
	 * Build Operator page URL.
	 *
	 * @param array<string, int|string> $args Optional query args.
	 * @return string
	 */
	private function get_page_url( array $args = array() ): string {
		return add_query_arg(
			array_merge(
				array( 'page' => MenuPage::OPERATOR_SLUG ),
				$args
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Persist a one-time notice across redirect.
	 *
	 * @param string $type    Notice type.
	 * @param string $message Notice message.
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
	 * Retrieve and clear pending notice.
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
