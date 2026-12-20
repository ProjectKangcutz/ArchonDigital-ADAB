<?php
/**
 * Core queue, slot availability, and booking creation service.
 *
 * @package ArchonDigital\BookingQris\Services
 */

namespace ArchonDigital\BookingQris\Services;

use ArchonDigital\BookingQris\Admin\SettingsPage;
use ArchonDigital\BookingQris\Database\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calculates available booking slots and creates queued bookings atomically.
 */
final class QueueService {

	/**
	 * Booking payment hold duration in minutes.
	 *
	 * @var int
	 */
	public const PAYMENT_HOLD_MINUTES = 15;

	/**
	 * Allowed service booking modes.
	 *
	 * @var string[]
	 */
	public const VALID_BOOKING_MODES = array( 'scheduled', 'walk_in', 'both' );

	/**
	 * Allowed transaction refund statuses.
	 *
	 * @var string[]
	 */
	public const VALID_REFUND_STATUSES = array( 'none', 'refund_pending', 'refunded' );

	/**
	 * Return active statuses that occupy slot capacity.
	 *
	 * @return string[]
	 */
	public function get_occupying_statuses(): array {
		return array( 'confirmed', 'checked_in', 'in_progress' );
	}

	/**
	 * Fetch available slots and remaining quota for a service on a given date.
	 *
	 * @param int    $service_id Service ID.
	 * @param string $date       Booking date in YYYY-MM-DD format.
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_available_slots( int $service_id, string $date ) {
		if ( $service_id <= 0 ) {
			return new WP_Error( 'abq_invalid_service', __( 'ID layanan tidak valid.', 'archon-booking-qris' ), array( 'status' => 400 ) );
		}

		if ( ! $this->is_valid_date( $date ) ) {
			return new WP_Error( 'abq_invalid_date', __( 'Format tanggal harus YYYY-MM-DD.', 'archon-booking-qris' ), array( 'status' => 400 ) );
		}

		$service = $this->get_active_service( $service_id );
		if ( null === $service ) {
			return new WP_Error( 'abq_service_not_found', __( 'Layanan tidak ditemukan atau sedang nonaktif.', 'archon-booking-qris' ), array( 'status' => 404 ) );
		}

		$service_mode = $this->normalize_service_booking_mode( (string) ( $service->booking_mode ?? 'scheduled' ) );
		$today        = current_time( 'Y-m-d' );

		if ( $date < $today ) {
			return array(
				'service_id'        => $service_id,
				'booking_mode'      => $service_mode,
				'date'              => $date,
				'is_closed'         => true,
				'walk_in_available' => false,
				'reason'            => __( 'Tanggal sudah terlewat.', 'archon-booking-qris' ),
				'slots'             => array(),
			);
		}

		if ( $this->is_blackout_date( $service_id, $date ) ) {
			return array(
				'service_id'        => $service_id,
				'booking_mode'      => $service_mode,
				'date'              => $date,
				'is_closed'         => true,
				'walk_in_available' => false,
				'reason'            => __( 'Layanan tutup pada tanggal libur ini.', 'archon-booking-qris' ),
				'slots'             => array(),
			);
		}

		$walk_in_available = ( $date === $today && in_array( $service_mode, array( 'walk_in', 'both' ), true ) );

		if ( 'walk_in' === $service_mode ) {
			return array(
				'service_id'        => $service_id,
				'service_name'      => (string) $service->name,
				'price'             => (int) $service->price,
				'duration_minutes'  => max( 5, (int) $service->duration_minutes ),
				'booking_mode'      => $service_mode,
				'date'              => $date,
				'is_closed'         => ( $date !== $today ),
				'walk_in_available' => $walk_in_available,
				'reason'            => ( $date !== $today ) ? __( 'Antrean walk-in hanya tersedia untuk hari ini.', 'archon-booking-qris' ) : '',
				'slots'             => array(),
			);
		}

		$day_of_week = $this->get_day_of_week( $date );
		$windows     = $this->get_operating_windows( $service_id, $day_of_week );

		if ( empty( $windows ) ) {
			return array(
				'service_id'        => $service_id,
				'booking_mode'      => $service_mode,
				'date'              => $date,
				'is_closed'         => true,
				'walk_in_available' => $walk_in_available,
				'reason'            => __( 'Tidak ada jam operasional pada hari ini.', 'archon-booking-qris' ),
				'slots'             => array(),
			);
		}

		$duration_minutes = max( 5, (int) $service->duration_minutes );
		$slot_capacity    = max( 1, (int) $service->slot_capacity );
		$used_counts      = $this->get_booked_counts_by_slot( $service_id, $date );
		$now_time         = current_time( 'H:i:s' );
		$is_today         = ( $date === $today );

		$slots      = array();
		$seen_times = array();

		foreach ( $windows as $window ) {
			$start_ts = strtotime( $date . ' ' . $window->start_time . ' UTC' );
			$end_ts   = strtotime( $date . ' ' . $window->end_time . ' UTC' );
			$step_sec = $duration_minutes * 60;

			if ( false === $start_ts || false === $end_ts || $end_ts <= $start_ts ) {
				continue;
			}

			for ( $cursor = $start_ts; ( $cursor + $step_sec ) <= $end_ts; $cursor += $step_sec ) {
				$slot_mysql = gmdate( 'H:i:s', $cursor );

				if ( isset( $seen_times[ $slot_mysql ] ) ) {
					continue;
				}
				$seen_times[ $slot_mysql ] = true;

				$used            = isset( $used_counts[ $slot_mysql ] ) ? (int) $used_counts[ $slot_mysql ] : 0;
				$remaining_quota = max( 0, $slot_capacity - $used );
				$is_past         = ( $is_today && $slot_mysql <= $now_time );

				if ( $is_past ) {
					$remaining_quota = 0;
				}

				$slots[] = array(
					'time'            => substr( $slot_mysql, 0, 5 ),
					'slot_time'       => $slot_mysql,
					'capacity'        => $slot_capacity,
					'used'            => $used,
					'remaining_quota' => $remaining_quota,
					'sisa_kuota'      => $remaining_quota,
					'is_available'    => ( ! $is_past && $remaining_quota > 0 ),
				);
			}
		}

		return array(
			'service_id'        => $service_id,
			'service_name'      => (string) $service->name,
			'price'             => (int) $service->price,
			'duration_minutes'  => $duration_minutes,
			'booking_mode'      => $service_mode,
			'date'              => $date,
			'is_closed'         => false,
			'walk_in_available' => $walk_in_available,
			'slots'             => $slots,
		);
	}

	/**
	 * Validate and create a scheduled or walk-in booking with daily queue numbering and unique ticket token.
	 *
	 * @param array<string, mixed> $input Raw booking request data.
	 * @return array<string, mixed>|WP_Error
	 */
	public function create_booking( array $input ) {
		$service_id     = isset( $input['service_id'] ) ? absint( $input['service_id'] ) : 0;
		$requested_mode = isset( $input['booking_mode'] ) ? sanitize_key( (string) $input['booking_mode'] ) : '';
		$booking_date   = isset( $input['booking_date'] ) ? trim( sanitize_text_field( (string) $input['booking_date'] ) ) : '';
		$raw_slot_time  = isset( $input['slot_time'] ) ? trim( sanitize_text_field( (string) $input['slot_time'] ) ) : '';
		$customer_name  = isset( $input['customer_name'] ) ? trim( sanitize_text_field( (string) $input['customer_name'] ) ) : '';
		$customer_phone = isset( $input['customer_phone'] ) ? trim( sanitize_text_field( (string) $input['customer_phone'] ) ) : '';
		$customer_email = isset( $input['customer_email'] ) ? trim( sanitize_email( (string) $input['customer_email'] ) ) : '';

		if ( $service_id <= 0 ) {
			return new WP_Error( 'abq_invalid_service', __( 'Layanan wajib dipilih.', 'archon-booking-qris' ), array( 'status' => 400 ) );
		}

		if ( '' === $customer_name || strlen( $customer_name ) > 150 ) {
			return new WP_Error( 'abq_invalid_name', __( 'Nama pelanggan wajib diisi (maks. 150 karakter).', 'archon-booking-qris' ), array( 'status' => 400 ) );
		}

		if ( '' === $customer_phone || ! preg_match( '/^[0-9+\-\s()]{8,40}$/', $customer_phone ) ) {
			return new WP_Error( 'abq_invalid_phone', __( 'Nomor telepon/WhatsApp tidak valid.', 'archon-booking-qris' ), array( 'status' => 400 ) );
		}

		if ( isset( $input['customer_email'] ) && '' !== trim( (string) $input['customer_email'] ) && ! is_email( $customer_email ) ) {
			return new WP_Error( 'abq_invalid_email', __( 'Format email tidak valid.', 'archon-booking-qris' ), array( 'status' => 400 ) );
		}

		$service = $this->get_active_service( $service_id );
		if ( null === $service ) {
			return new WP_Error( 'abq_service_not_found', __( 'Layanan tidak ditemukan atau sedang nonaktif.', 'archon-booking-qris' ), array( 'status' => 404 ) );
		}

		$service_mode = $this->normalize_service_booking_mode( (string) ( $service->booking_mode ?? 'scheduled' ) );

		if ( '' === $requested_mode ) {
			$booking_mode = ( 'walk_in' === $service_mode ) ? 'walk_in' : 'scheduled';
		} elseif ( in_array( $requested_mode, array( 'scheduled', 'walk_in' ), true ) ) {
			$booking_mode = $requested_mode;
		} else {
			return new WP_Error( 'abq_invalid_booking_mode', __( 'Mode booking tidak valid.', 'archon-booking-qris' ), array( 'status' => 400 ) );
		}

		if ( 'scheduled' === $service_mode && 'walk_in' === $booking_mode ) {
			return new WP_Error( 'abq_mode_not_allowed', __( 'Layanan ini hanya menerima pemesanan terjadwal.', 'archon-booking-qris' ), array( 'status' => 400 ) );
		}

		if ( 'walk_in' === $service_mode && 'scheduled' === $booking_mode ) {
			return new WP_Error( 'abq_mode_not_allowed', __( 'Layanan ini hanya menerima antrean langsung (walk-in).', 'archon-booking-qris' ), array( 'status' => 400 ) );
		}

		$today = current_time( 'Y-m-d' );

		if ( 'walk_in' === $booking_mode ) {
			if ( '' === $booking_date ) {
				$booking_date = $today;
			} elseif ( ! $this->is_valid_date( $booking_date ) ) {
				return new WP_Error( 'abq_invalid_date', __( 'Format tanggal booking harus YYYY-MM-DD.', 'archon-booking-qris' ), array( 'status' => 400 ) );
			} elseif ( $booking_date !== $today ) {
				return new WP_Error( 'abq_walk_in_today_only', __( 'Antrean walk-in hanya berlaku untuk tanggal hari ini.', 'archon-booking-qris' ), array( 'status' => 400 ) );
			}

			if ( $this->is_blackout_date( $service_id, $booking_date ) ) {
				return new WP_Error( 'abq_schedule_closed', __( 'Layanan tutup pada tanggal libur ini.', 'archon-booking-qris' ), array( 'status' => 409 ) );
			}

			$slot_mysql = current_time( 'H:i:00' );
		} else {
			if ( ! $this->is_valid_date( $booking_date ) ) {
				return new WP_Error( 'abq_invalid_date', __( 'Format tanggal booking harus YYYY-MM-DD.', 'archon-booking-qris' ), array( 'status' => 400 ) );
			}

			$slot_mysql = $this->normalize_time( $raw_slot_time );
			if ( null === $slot_mysql ) {
				return new WP_Error( 'abq_invalid_slot', __( 'Format waktu slot tidak valid (HH:MM).', 'archon-booking-qris' ), array( 'status' => 400 ) );
			}

			$slots_result = $this->get_available_slots( $service_id, $booking_date );
			if ( is_wp_error( $slots_result ) ) {
				return $slots_result;
			}

			if ( ! empty( $slots_result['is_closed'] ) ) {
				return new WP_Error( 'abq_schedule_closed', (string) ( $slots_result['reason'] ?? __( 'Jadwal tutup.', 'archon-booking-qris' ) ), array( 'status' => 409 ) );
			}

			$slot_matched = false;
			foreach ( $slots_result['slots'] as $slot_item ) {
				if ( $slot_item['slot_time'] === $slot_mysql ) {
					$slot_matched = true;
					if ( empty( $slot_item['is_available'] ) ) {
						return new WP_Error( 'abq_slot_unavailable', __( 'Slot waktu sudah penuh atau terlewat.', 'archon-booking-qris' ), array( 'status' => 409 ) );
					}
					break;
				}
			}

			if ( ! $slot_matched ) {
				return new WP_Error( 'abq_slot_not_found', __( 'Slot waktu tidak sesuai jam operasional layanan.', 'archon-booking-qris' ), array( 'status' => 400 ) );
			}
		}

		global $wpdb;

		$tables         = Schema::get_table_names();
		$services_table = $tables['services'];
		$bookings_table = $tables['bookings'];

		$settings       = SettingsPage::get_settings();
		$expiry_minutes = max( 1, (int) $settings['qris_expiry_minutes'] );
		$now            = current_time( 'mysql' );
		$expires_ts     = strtotime( $now . ' UTC' ) + ( $expiry_minutes * MINUTE_IN_SECONDS );
		$expires_at     = gmdate( 'Y-m-d H:i:s', $expires_ts );

		$wpdb->query( 'START TRANSACTION' );

		// Lock service row to serialize concurrent quota & queue sequence allocation.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$locked_service = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM `{$services_table}` WHERE id = %d AND is_active = 1 FOR UPDATE",
				$service_id
			)
		);

		if ( null === $locked_service ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'abq_service_not_found', __( 'Layanan tidak ditemukan atau sedang nonaktif.', 'archon-booking-qris' ), array( 'status' => 404 ) );
		}

		if ( 'scheduled' === $booking_mode ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$used_in_slot = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM `{$bookings_table}`
					WHERE service_id = %d
					AND booking_date = %s
					AND slot_time = %s
					AND booking_mode = 'scheduled'
					AND (
						status IN ('confirmed', 'checked_in', 'in_progress')
						OR (status = 'pending_payment' AND expires_at > %s)
					)",
					$service_id,
					$booking_date,
					$slot_mysql,
					$now
				)
			);

			if ( $used_in_slot >= max( 1, (int) $locked_service->slot_capacity ) ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'abq_slot_full', __( 'Kuota slot waktu baru saja terisi penuh.', 'archon-booking-qris' ), array( 'status' => 409 ) );
			}
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$max_seq = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(MAX(queue_sequence), 0) FROM `{$bookings_table}`
				WHERE service_id = %d AND booking_date = %s FOR UPDATE",
				$service_id,
				$booking_date
			)
		);

		$queue_sequence = $max_seq + 1;
		$queue_prefix   = (string) $locked_service->queue_prefix;
		$queue_number   = $queue_prefix . str_pad( (string) $queue_sequence, 3, '0', STR_PAD_LEFT );
		$booking_code   = $this->generate_unique_booking_code( $booking_date );
		$ticket_token   = $this->generate_unique_ticket_token();

		$inserted = $wpdb->insert(
			$bookings_table,
			array(
				'booking_code'   => $booking_code,
				'ticket_token'   => $ticket_token,
				'service_id'     => $service_id,
				'booking_mode'   => $booking_mode,
				'booking_date'   => $booking_date,
				'slot_time'      => $slot_mysql,
				'queue_number'   => $queue_number,
				'queue_sequence' => $queue_sequence,
				'customer_name'  => $customer_name,
				'customer_phone' => $customer_phone,
				'customer_email' => '' === $customer_email ? null : $customer_email,
				'status'         => 'pending_payment',
				'expires_at'     => $expires_at,
				'created_at'     => $now,
				'updated_at'     => $now,
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'abq_db_error', __( 'Gagal menyimpan data booking.', 'archon-booking-qris' ), array( 'status' => 500 ) );
		}

		$booking_id = (int) $wpdb->insert_id;
		$wpdb->query( 'COMMIT' );

		return array(
			'id'             => $booking_id,
			'booking_code'   => $booking_code,
			'ticket_token'   => $ticket_token,
			'service_id'     => $service_id,
			'service_name'   => (string) $locked_service->name,
			'booking_mode'   => $booking_mode,
			'price'          => (int) $locked_service->price,
			'booking_date'   => $booking_date,
			'slot_time'      => substr( $slot_mysql, 0, 5 ),
			'queue_number'   => $queue_number,
			'queue_sequence' => $queue_sequence,
			'customer_name'  => $customer_name,
			'customer_phone' => $customer_phone,
			'customer_email' => '' === $customer_email ? null : $customer_email,
			'status'         => 'pending_payment',
			'expires_at'     => $expires_at,
			'created_at'     => $now,
		);
	}

	/**
	 * Update booking status by ID.
	 *
	 * @param int    $booking_id Booking ID.
	 * @param string $status     New booking status.
	 * @return bool
	 */
	public function mark_booking_status( int $booking_id, string $status ): bool {
		if ( $booking_id <= 0 ) {
			return false;
		}

		global $wpdb;

		$tables  = Schema::get_table_names();
		$updated = $wpdb->update(
			$tables['bookings'],
			array(
				'status'     => sanitize_key( $status ),
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => $booking_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Fetch public booking and QRIS payment status by booking code with ticket_token validation.
	 *
	 * @param string $booking_code Unique booking code.
	 * @param string $token        Unique ticket token for verification.
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_booking_status_by_code( string $booking_code, string $token = '' ) {
		$code  = strtoupper( trim( sanitize_text_field( $booking_code ) ) );
		$token = trim( sanitize_text_field( $token ) );

		if ( '' === $code || ! preg_match( '/^[A-Z0-9-]{6,40}$/', $code ) ) {
			return new WP_Error( 'abq_invalid_booking_code', __( 'Kode booking tidak valid.', 'archon-booking-qris' ), array( 'status' => 400 ) );
		}

		if ( '' === $token ) {
			return new WP_Error( 'abq_missing_ticket_token', __( 'Token tiket wajib disertakan.', 'archon-booking-qris' ), array( 'status' => 403 ) );
		}

		global $wpdb;

		$tables             = Schema::get_table_names();
		$bookings_table     = $tables['bookings'];
		$services_table     = $tables['services'];
		$transactions_table = $tables['transactions'];

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT b.id, b.booking_code, b.ticket_token, b.service_id, b.booking_mode, b.booking_date, b.slot_time,
					b.queue_number, b.queue_sequence, b.customer_name, b.status, b.expires_at,
					s.name AS service_name, s.price AS service_price,
					t.order_id, t.gross_amount, t.qr_string, t.qr_url, t.payment_status, t.refund_status
				FROM `{$bookings_table}` b
				INNER JOIN `{$services_table}` s ON b.service_id = s.id
				LEFT JOIN `{$transactions_table}` t ON t.booking_id = b.id
				WHERE b.booking_code = %s
				ORDER BY t.id DESC
				LIMIT 1",
				$code
			)
		);

		if ( ! is_object( $row ) ) {
			return new WP_Error( 'abq_booking_not_found', __( 'Booking tidak ditemukan.', 'archon-booking-qris' ), array( 'status' => 404 ) );
		}

		$stored_token = (string) ( $row->ticket_token ?? '' );
		if ( '' === $stored_token || ! hash_equals( $stored_token, $token ) ) {
			return new WP_Error( 'abq_invalid_ticket_token', __( 'Token tiket tidak valid atau tidak sesuai.', 'archon-booking-qris' ), array( 'status' => 403 ) );
		}

		$status = (string) $row->status;
		if ( 'pending_payment' === $status && null !== $row->expires_at && (string) $row->expires_at <= current_time( 'mysql' ) ) {
			$expired_rows = $wpdb->update(
				$bookings_table,
				array(
					'status'     => 'expired',
					'updated_at' => current_time( 'mysql' ),
				),
				array(
					'id'     => (int) $row->id,
					'status' => 'pending_payment',
				),
				array( '%s', '%s' ),
				array( '%d', '%s' )
			);

			if ( false !== $expired_rows && $expired_rows > 0 ) {
				$status = 'expired';
			} else {
				// Re-read in case a concurrent webhook confirmed the booking.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$latest_status = $wpdb->get_var(
					$wpdb->prepare( "SELECT status FROM `{$bookings_table}` WHERE id = %d LIMIT 1", (int) $row->id )
				);
				if ( is_string( $latest_status ) && '' !== $latest_status ) {
					$status = $latest_status;
				}
			}
		}

		$is_pending = ( 'pending_payment' === $status );

		return array(
			'booking_code'   => (string) $row->booking_code,
			'ticket_token'   => $stored_token,
			'booking_mode'   => (string) ( $row->booking_mode ?? 'scheduled' ),
			'status'         => $status,
			'service_id'     => (int) $row->service_id,
			'service_name'   => (string) $row->service_name,
			'price'          => (int) $row->service_price,
			'booking_date'   => (string) $row->booking_date,
			'slot_time'      => substr( (string) $row->slot_time, 0, 5 ),
			'queue_number'   => (string) $row->queue_number,
			'queue_sequence' => (int) $row->queue_sequence,
			'customer_name'  => (string) $row->customer_name,
			'expires_at'     => $is_pending ? $row->expires_at : null,
			'payment'        => null !== $row->order_id ? array(
				'order_id'       => (string) $row->order_id,
				'gross_amount'   => (int) $row->gross_amount,
				'payment_status' => (string) $row->payment_status,
				'refund_status'  => (string) ( $row->refund_status ?: 'none' ),
				'qr_string'      => $is_pending ? $row->qr_string : null,
				'qr_url'         => $is_pending ? $row->qr_url : null,
			) : null,
		);
	}

	/**
	 * Fetch all active services ordered by ID.
	 *
	 * @return object[]
	 */
	public function get_active_services(): array {
		global $wpdb;

		$tables = Schema::get_table_names();
		$table  = $tables['services'];

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT id, name, description, price, duration_minutes, slot_capacity, queue_prefix, booking_mode FROM `{$table}` WHERE is_active = 1 ORDER BY id ASC" );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Compute daily dashboard summary metrics for WP Admin.
	 *
	 * @param string|null $date Optional YYYY-MM-DD date (defaults to today).
	 * @return array<string, int|string>
	 */
	public function get_daily_dashboard_metrics( ?string $date = null ): array {
		global $wpdb;

		$target_date        = ( null !== $date && $this->is_valid_date( $date ) ) ? $date : current_time( 'Y-m-d' );
		$tables             = Schema::get_table_names();
		$bookings_table     = $tables['bookings'];
		$transactions_table = $tables['transactions'];

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$summary = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COUNT(*) AS total_bookings,
					SUM(CASE WHEN booking_mode = 'walk_in' THEN 1 ELSE 0 END) AS walk_in_count,
					SUM(CASE WHEN booking_mode = 'scheduled' THEN 1 ELSE 0 END) AS scheduled_count,
					SUM(CASE WHEN status IN ('confirmed', 'checked_in', 'in_progress') THEN 1 ELSE 0 END) AS active_count,
					SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed_count,
					SUM(CASE WHEN status = 'no_show' THEN 1 ELSE 0 END) AS no_show_count,
					SUM(CASE WHEN status = 'skipped' THEN 1 ELSE 0 END) AS skipped_count
				FROM `{$bookings_table}`
				WHERE booking_date = %s",
				$target_date
			)
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$paid_revenue = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(t.gross_amount), 0)
				FROM `{$transactions_table}` t
				INNER JOIN `{$bookings_table}` b ON t.booking_id = b.id
				WHERE b.booking_date = %s
				AND t.payment_status IN ('settlement', 'capture')",
				$target_date
			)
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$pending_refund_count = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM `{$transactions_table}` WHERE refund_status = 'refund_pending'"
		);

		return array(
			'date'                 => $target_date,
			'total_bookings'       => is_object( $summary ) ? (int) $summary->total_bookings : 0,
			'walk_in_count'        => is_object( $summary ) ? (int) $summary->walk_in_count : 0,
			'scheduled_count'      => is_object( $summary ) ? (int) $summary->scheduled_count : 0,
			'active_count'         => is_object( $summary ) ? (int) $summary->active_count : 0,
			'completed_count'      => is_object( $summary ) ? (int) $summary->completed_count : 0,
			'no_show_count'        => is_object( $summary ) ? (int) $summary->no_show_count : 0,
			'skipped_count'        => is_object( $summary ) ? (int) $summary->skipped_count : 0,
			'paid_revenue'         => $paid_revenue,
			'pending_refund_count' => $pending_refund_count,
		);
	}

	/**
	 * Fetch sanitized daily queue snapshot for public display boards.
	 *
	 * @param int|null    $service_id Optional service ID filter.
	 * @param string|null $date       Optional YYYY-MM-DD date (defaults to today).
	 * @return array<string, mixed>
	 */
	public function get_daily_queue_snapshot( ?int $service_id = null, ?string $date = null ): array {
		$target_date = ( null !== $date && $this->is_valid_date( $date ) ) ? $date : current_time( 'Y-m-d' );
		$rows        = $this->query_daily_queue_rows(
			$target_date,
			$service_id,
			array( 'confirmed', 'checked_in', 'in_progress', 'completed', 'skipped' )
		);

		$now_serving = array();
		$waiting     = array();
		$completed   = 0;

		foreach ( $rows as $row ) {
			$item = array(
				'queue_number'   => (string) $row->queue_number,
				'queue_sequence' => (int) $row->queue_sequence,
				'service_id'     => (int) $row->service_id,
				'service_name'   => (string) $row->service_name,
				'booking_mode'   => (string) ( $row->booking_mode ?? 'scheduled' ),
				'slot_time'      => substr( (string) $row->slot_time, 0, 5 ),
				'status'         => (string) $row->status,
				'updated_at'     => (string) $row->updated_at,
			);

			if ( 'in_progress' === $row->status ) {
				$now_serving[] = $item;
			} elseif ( in_array( $row->status, array( 'checked_in', 'confirmed' ), true ) ) {
				$waiting[] = $item;
			} elseif ( 'completed' === $row->status ) {
				++$completed;
			}
		}

		usort(
			$now_serving,
			static function ( array $a, array $b ): int {
				return strcmp( $b['updated_at'], $a['updated_at'] );
			}
		);

		return array(
			'date'            => $target_date,
			'generated_at'    => current_time( 'mysql' ),
			'now_serving'     => $now_serving,
			'waiting'         => $waiting,
			'waiting_count'   => count( $waiting ),
			'completed_count' => $completed,
		);
	}

	/**
	 * Fetch full daily booking queue rows for the WP Admin operator panel.
	 *
	 * @param string|null $date       Optional YYYY-MM-DD date (defaults to today).
	 * @param int|null    $service_id Optional service ID filter.
	 * @return object[]
	 */
	public function get_operator_queue( ?string $date = null, ?int $service_id = null ): array {
		$target_date = ( null !== $date && $this->is_valid_date( $date ) ) ? $date : current_time( 'Y-m-d' );

		return $this->query_daily_queue_rows(
			$target_date,
			$service_id,
			array( 'pending_payment', 'confirmed', 'checked_in', 'in_progress', 'completed', 'skipped', 'no_show', 'cancelled', 'expired' )
		);
	}

	/**
	 * Execute an operator queue state transition (check_in, call_next, recall, skip, no_show, complete).
	 *
	 * @param string   $action     Operator action name.
	 * @param int      $booking_id Target booking ID (optional for call_next).
	 * @param int|null $service_id Optional service filter for auto call_next.
	 * @return array<string, mixed>|WP_Error
	 */
	public function perform_operator_action( string $action, int $booking_id = 0, ?int $service_id = null ) {
		$action = sanitize_key( $action );
		$valid  = array( 'check_in', 'call_next', 'recall', 'skip', 'no_show', 'complete' );

		if ( ! in_array( $action, $valid, true ) ) {
			return new WP_Error( 'abq_invalid_operator_action', __( 'Aksi operator tidak valid.', 'archon-booking-qris' ), array( 'status' => 400 ) );
		}

		global $wpdb;

		$tables         = Schema::get_table_names();
		$bookings_table = $tables['bookings'];
		$today          = current_time( 'Y-m-d' );

		if ( $booking_id <= 0 && 'call_next' === $action ) {
			$sql = "SELECT id FROM `{$bookings_table}`
				WHERE booking_date = %s
				AND status IN ('checked_in', 'confirmed')";
			$params = array( $today );

			if ( null !== $service_id && $service_id > 0 ) {
				$sql     .= ' AND service_id = %d';
				$params[] = $service_id;
			}

			$sql .= " ORDER BY CASE WHEN status = 'checked_in' THEN 0 ELSE 1 END ASC, slot_time ASC, queue_sequence ASC LIMIT 1";

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$booking_id = (int) $wpdb->get_var( $wpdb->prepare( $sql, $params ) );

			if ( $booking_id <= 0 ) {
				return new WP_Error( 'abq_no_waiting_queue', __( 'Tidak ada antrean berikutnya yang menunggu.', 'archon-booking-qris' ), array( 'status' => 404 ) );
			}
		}

		if ( $booking_id <= 0 ) {
			return new WP_Error( 'abq_invalid_booking_id', __( 'ID booking wajib diisi.', 'archon-booking-qris' ), array( 'status' => 400 ) );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$booking = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, booking_code, queue_number, status FROM `{$bookings_table}` WHERE id = %d LIMIT 1",
				$booking_id
			)
		);

		if ( ! is_object( $booking ) ) {
			return new WP_Error( 'abq_booking_not_found', __( 'Booking tidak ditemukan.', 'archon-booking-qris' ), array( 'status' => 404 ) );
		}

		$current = (string) $booking->status;
		$next    = $current;

		switch ( $action ) {
			case 'check_in':
				if ( ! in_array( $current, array( 'confirmed', 'skipped' ), true ) ) {
					return new WP_Error( 'abq_invalid_transition', __( 'Hanya booking berstatus Confirmed/Skipped yang dapat Check-In.', 'archon-booking-qris' ), array( 'status' => 409 ) );
				}
				$next = 'checked_in';
				break;

			case 'call_next':
				if ( ! in_array( $current, array( 'checked_in', 'confirmed', 'skipped' ), true ) ) {
					return new WP_Error( 'abq_invalid_transition', __( 'Booking tidak dalam antrean tunggu untuk dipanggil.', 'archon-booking-qris' ), array( 'status' => 409 ) );
				}
				$next = 'in_progress';
				break;

			case 'recall':
				if ( ! in_array( $current, array( 'in_progress', 'skipped' ), true ) ) {
					return new WP_Error( 'abq_invalid_transition', __( 'Hanya antrean berstatus Sedang Dilayani atau Dilewati yang dapat dipanggil ulang.', 'archon-booking-qris' ), array( 'status' => 409 ) );
				}
				$next = 'in_progress';
				break;

			case 'skip':
				if ( ! in_array( $current, array( 'confirmed', 'checked_in', 'in_progress' ), true ) ) {
					return new WP_Error( 'abq_invalid_transition', __( 'Status booking tidak dapat dilewati.', 'archon-booking-qris' ), array( 'status' => 409 ) );
				}
				$next = 'skipped';
				break;

			case 'no_show':
				if ( ! in_array( $current, array( 'confirmed', 'checked_in', 'in_progress', 'skipped' ), true ) ) {
					return new WP_Error( 'abq_invalid_transition', __( 'Status booking tidak dapat ditandai sebagai No-Show.', 'archon-booking-qris' ), array( 'status' => 409 ) );
				}
				$next = 'no_show';
				break;

			case 'complete':
				if ( ! in_array( $current, array( 'in_progress', 'checked_in', 'confirmed' ), true ) ) {
					return new WP_Error( 'abq_invalid_transition', __( 'Status booking tidak dapat diselesaikan.', 'archon-booking-qris' ), array( 'status' => 409 ) );
				}
				$next = 'completed';
				break;
		}

		$now     = current_time( 'mysql' );
		$updated = $wpdb->update(
			$bookings_table,
			array(
				'status'     => $next,
				'updated_at' => $now,
			),
			array( 'id' => $booking_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			return new WP_Error( 'abq_db_error', __( 'Gagal memperbarui status antrean.', 'archon-booking-qris' ), array( 'status' => 500 ) );
		}

		return array(
			'ok'           => true,
			'booking_id'   => $booking_id,
			'booking_code' => (string) $booking->booking_code,
			'queue_number' => (string) $booking->queue_number,
			'action'       => $action,
			'status'       => $next,
			'updated_at'   => $now,
		);
	}

	/**
	 * Update transaction refund_status independently from booking status.
	 *
	 * @param int    $booking_id    Booking ID.
	 * @param string $refund_status Target refund status ('none', 'refund_pending', 'refunded').
	 * @return array<string, mixed>|WP_Error
	 */
	public function update_refund_status( int $booking_id, string $refund_status ) {
		$refund_status = sanitize_key( $refund_status );

		if ( $booking_id <= 0 ) {
			return new WP_Error( 'abq_invalid_booking_id', __( 'ID booking tidak valid.', 'archon-booking-qris' ), array( 'status' => 400 ) );
		}

		if ( ! in_array( $refund_status, self::VALID_REFUND_STATUSES, true ) ) {
			return new WP_Error( 'abq_invalid_refund_status', __( 'Status refund tidak valid.', 'archon-booking-qris' ), array( 'status' => 400 ) );
		}

		global $wpdb;

		$tables             = Schema::get_table_names();
		$transactions_table = $tables['transactions'];

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$tx = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, order_id, payment_status, refund_status FROM `{$transactions_table}` WHERE booking_id = %d ORDER BY id DESC LIMIT 1",
				$booking_id
			)
		);

		if ( ! is_object( $tx ) ) {
			return new WP_Error( 'abq_transaction_not_found', __( 'Transaksi QRIS untuk booking ini tidak ditemukan.', 'archon-booking-qris' ), array( 'status' => 404 ) );
		}

		if ( 'none' !== $refund_status && ! in_array( (string) $tx->payment_status, array( 'settlement', 'capture' ), true ) ) {
			return new WP_Error( 'abq_refund_requires_paid', __( 'Status refund hanya dapat diubah untuk transaksi yang sudah lunas.', 'archon-booking-qris' ), array( 'status' => 409 ) );
		}

		$now     = current_time( 'mysql' );
		$updated = $wpdb->update(
			$transactions_table,
			array(
				'refund_status' => $refund_status,
				'updated_at'    => $now,
			),
			array( 'id' => (int) $tx->id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			return new WP_Error( 'abq_db_error', __( 'Gagal memperbarui status refund transaksi.', 'archon-booking-qris' ), array( 'status' => 500 ) );
		}

		return array(
			'ok'             => true,
			'booking_id'     => $booking_id,
			'transaction_id' => (int) $tx->id,
			'order_id'       => (string) $tx->order_id,
			'refund_status'  => $refund_status,
			'updated_at'     => $now,
		);
	}

	/**
	 * Query daily queue rows joined with service metadata and latest transaction status.
	 *
	 * @param string   $date       Date (YYYY-MM-DD).
	 * @param int|null $service_id Optional service ID filter.
	 * @param string[] $statuses   Allowed booking statuses.
	 * @return object[]
	 */
	private function query_daily_queue_rows( string $date, ?int $service_id, array $statuses ): array {
		global $wpdb;

		$tables             = Schema::get_table_names();
		$bookings_table     = $tables['bookings'];
		$services_table     = $tables['services'];
		$transactions_table = $tables['transactions'];

		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$params       = array_merge( array( $date ), $statuses );

		$sql = "SELECT b.id, b.booking_code, b.ticket_token, b.service_id, b.booking_mode, b.booking_date, b.slot_time,
				b.queue_number, b.queue_sequence, b.customer_name, b.customer_phone,
				b.status, b.expires_at, b.updated_at, s.name AS service_name, s.price AS service_price,
				t.order_id, t.gross_amount, t.payment_status, t.refund_status
			FROM `{$bookings_table}` b
			INNER JOIN `{$services_table}` s ON b.service_id = s.id
			LEFT JOIN `{$transactions_table}` t ON t.id = (
				SELECT MAX(t2.id) FROM `{$transactions_table}` t2 WHERE t2.booking_id = b.id
			)
			WHERE b.booking_date = %s
			AND b.status IN ({$placeholders})";

		if ( null !== $service_id && $service_id > 0 ) {
			$sql     .= ' AND b.service_id = %d';
			$params[] = $service_id;
		}

		$sql .= ' ORDER BY b.slot_time ASC, b.queue_sequence ASC, b.id ASC';

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Retrieve an active service record by ID.
	 *
	 * @param int $service_id Service ID.
	 * @return object|null
	 */
	private function get_active_service( int $service_id ): ?object {
		global $wpdb;

		$tables = Schema::get_table_names();
		$table  = $tables['services'];

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM `{$table}` WHERE id = %d AND is_active = 1 LIMIT 1",
				$service_id
			)
		);

		return is_object( $row ) ? $row : null;
	}

	/**
	 * Check if a given date is marked closed globally or for the service.
	 *
	 * @param int    $service_id Service ID.
	 * @param string $date       Date (YYYY-MM-DD).
	 * @return bool
	 */
	private function is_blackout_date( int $service_id, string $date ): bool {
		global $wpdb;

		$tables = Schema::get_table_names();
		$table  = $tables['schedules'];

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM `{$table}`
				WHERE is_closed = 1 AND blackout_date = %s AND (service_id = %d OR service_id IS NULL)
				LIMIT 1",
				$date,
				$service_id
			)
		);

		return null !== $found;
	}

	/**
	 * Fetch operating hour windows for the service or fallback to global default.
	 *
	 * @param int $service_id  Service ID.
	 * @param int $day_of_week Day of week (0 = Sunday .. 6 = Saturday).
	 * @return object[]
	 */
	private function get_operating_windows( int $service_id, int $day_of_week ): array {
		global $wpdb;

		$tables = Schema::get_table_names();
		$table  = $tables['schedules'];

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$specific = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT start_time, end_time FROM `{$table}`
				WHERE service_id = %d AND day_of_week = %d AND is_closed = 0 AND blackout_date IS NULL
				ORDER BY start_time ASC",
				$service_id,
				$day_of_week
			)
		);

		if ( is_array( $specific ) && ! empty( $specific ) ) {
			return $specific;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$default = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT start_time, end_time FROM `{$table}`
				WHERE service_id IS NULL AND day_of_week = %d AND is_closed = 0 AND blackout_date IS NULL
				ORDER BY start_time ASC",
				$day_of_week
			)
		);

		return is_array( $default ) ? $default : array();
	}

	/**
	 * Count active + non-expired pending_payment bookings grouped by slot_time.
	 *
	 * @param int    $service_id Service ID.
	 * @param string $date       Date (YYYY-MM-DD).
	 * @return array<string, int>
	 */
	private function get_booked_counts_by_slot( int $service_id, string $date ): array {
		global $wpdb;

		$tables = Schema::get_table_names();
		$table  = $tables['bookings'];
		$now    = current_time( 'mysql' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT slot_time, COUNT(*) AS booked_count
				FROM `{$table}`
				WHERE service_id = %d
				AND booking_date = %s
				AND booking_mode = 'scheduled'
				AND (
					status IN ('confirmed', 'checked_in', 'in_progress')
					OR (status = 'pending_payment' AND expires_at > %s)
				)
				GROUP BY slot_time",
				$service_id,
				$date,
				$now
			)
		);

		$counts = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$counts[ (string) $row->slot_time ] = (int) $row->booked_count;
			}
		}

		return $counts;
	}

	/**
	 * Generate a unique booking code (ABQ-YYMMDD-XXXXXX).
	 *
	 * @param string $booking_date Booking date (YYYY-MM-DD).
	 * @return string
	 */
	private function generate_unique_booking_code( string $booking_date ): string {
		global $wpdb;

		$tables = Schema::get_table_names();
		$table  = $tables['bookings'];
		$prefix = 'ABQ-' . gmdate( 'ymd', (int) strtotime( $booking_date . ' 00:00:00 UTC' ) ) . '-';

		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$suffix = strtoupper( substr( bin2hex( random_bytes( 3 ) ), 0, 6 ) );
			$code   = $prefix . $suffix;

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE booking_code = %s LIMIT 1", $code ) );
			if ( null === $exists ) {
				return $code;
			}
		}

		return $prefix . strtoupper( substr( wp_generate_password( 6, false, false ), 0, 6 ) );
	}

	/**
	 * Generate a cryptographically random unique ticket verification token.
	 *
	 * @return string
	 */
	private function generate_unique_ticket_token(): string {
		global $wpdb;

		$tables = Schema::get_table_names();
		$table  = $tables['bookings'];

		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$token = bin2hex( random_bytes( 16 ) );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE ticket_token = %s LIMIT 1", $token ) );
			if ( null === $exists ) {
				return $token;
			}
		}

		return bin2hex( random_bytes( 20 ) );
	}

	/**
	 * Normalize service booking_mode into a valid value.
	 *
	 * @param string $mode Raw booking mode.
	 * @return string
	 */
	private function normalize_service_booking_mode( string $mode ): string {
		$mode = sanitize_key( $mode );
		return in_array( $mode, self::VALID_BOOKING_MODES, true ) ? $mode : 'scheduled';
	}

	/**
	 * Validate YYYY-MM-DD date string.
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
	 * Compute day of week (0 = Sunday .. 6 = Saturday) from YYYY-MM-DD.
	 *
	 * @param string $date Date string.
	 * @return int
	 */
	private function get_day_of_week( string $date ): int {
		$ts = strtotime( $date . ' 00:00:00 UTC' );
		return false !== $ts ? (int) gmdate( 'w', $ts ) : 0;
	}

	/**
	 * Normalize HH:MM or HH:MM:SS into HH:MM:00.
	 *
	 * @param string $time Raw time string.
	 * @return string|null
	 */
	private function normalize_time( string $time ): ?string {
		if ( preg_match( '/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $time, $matches ) ) {
			return $matches[1] . ':' . $matches[2] . ':00';
		}

		return null;
	}
}
