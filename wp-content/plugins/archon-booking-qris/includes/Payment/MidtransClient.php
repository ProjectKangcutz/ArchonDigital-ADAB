<?php
/**
 * Midtrans Core API QRIS client and SHA512 webhook processor.
 *
 * @package ArchonDigital\BookingQris\Payment
 */

namespace ArchonDigital\BookingQris\Payment;

use ArchonDigital\BookingQris\Admin\SettingsPage;
use ArchonDigital\BookingQris\Database\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles Midtrans /v2/charge QRIS requests and idempotent webhook notifications.
 */
final class MidtransClient {

	/**
	 * Sandbox Core API base URL.
	 *
	 * @var string
	 */
	private const SANDBOX_BASE_URL = 'https://api.sandbox.midtrans.com';

	/**
	 * Production Core API base URL.
	 *
	 * @var string
	 */
	private const PRODUCTION_BASE_URL = 'https://api.midtrans.com';

	/**
	 * Create a QRIS charge on Midtrans Core API and persist transaction data.
	 *
	 * @param array<string, mixed> $booking Booking data created by QueueService.
	 * @return array<string, mixed>|WP_Error
	 */
	public function charge_qris( array $booking ) {
		$settings   = SettingsPage::get_settings();
		$server_key = $settings['midtrans_server_key'];

		if ( '' === $server_key ) {
			return new WP_Error(
				'abq_midtrans_not_configured',
				__( 'Midtrans Server Key belum dikonfigurasi di pengaturan.', 'archon-booking-qris' ),
				array( 'status' => 500 )
			);
		}

		$booking_id   = isset( $booking['id'] ) ? absint( $booking['id'] ) : 0;
		$order_id     = isset( $booking['booking_code'] ) ? sanitize_text_field( (string) $booking['booking_code'] ) : '';
		$gross_amount = isset( $booking['price'] ) ? absint( $booking['price'] ) : 0;

		if ( $booking_id <= 0 || '' === $order_id || $gross_amount < 1 ) {
			return new WP_Error(
				'abq_invalid_charge_payload',
				__( 'Data booking atau nominal transaksi QRIS tidak valid.', 'archon-booking-qris' ),
				array( 'status' => 400 )
			);
		}

		$base_url = 'production' === $settings['midtrans_environment']
			? self::PRODUCTION_BASE_URL
			: self::SANDBOX_BASE_URL;

		$customer_details = array(
			'first_name' => (string) ( $booking['customer_name'] ?? 'Customer' ),
			'phone'      => (string) ( $booking['customer_phone'] ?? '' ),
		);

		if ( ! empty( $booking['customer_email'] ) ) {
			$customer_details['email'] = (string) $booking['customer_email'];
		}

		$payload = array(
			'payment_type'        => 'qris',
			'transaction_details' => array(
				'order_id'     => $order_id,
				'gross_amount' => $gross_amount,
			),
			'item_details'        => array(
				array(
					'id'       => (string) absint( $booking['service_id'] ?? 0 ),
					'price'    => $gross_amount,
					'quantity' => 1,
					'name'     => substr( (string) ( $booking['service_name'] ?? 'Layanan Booking' ), 0, 50 ),
				),
			),
			'customer_details'    => $customer_details,
			'custom_expiry'       => array(
				'order_time'      => current_datetime()->format( 'Y-m-d H:i:s O' ),
				'expiry_duration' => $settings['qris_expiry_minutes'],
				'unit'            => 'minute',
			),
			'qris'                => array(
				'acquirer' => 'gopay',
			),
		);

		/**
		 * Filter the Midtrans Core API /v2/charge payload before sending.
		 *
		 * @param array<string, mixed> $payload Request payload.
		 * @param array<string, mixed> $booking Booking data.
		 */
		$payload = apply_filters( 'abq_midtrans_qris_charge_payload', $payload, $booking );

		$response = wp_remote_post(
			$base_url . '/v2/charge',
			array(
				'headers' => array(
					'Accept'        => 'application/json',
					'Content-Type'  => 'application/json',
					'Authorization' => 'Basic ' . base64_encode( $server_key . ':' ),
				),
				'body'    => wp_json_encode( $payload ),
				'timeout' => 20,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'abq_midtrans_connection_error',
				$response->get_error_message(),
				array( 'status' => 502 )
			);
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$raw_body  = wp_remote_retrieve_body( $response );
		$decoded   = json_decode( $raw_body, true );

		if ( ! is_array( $decoded ) ) {
			return new WP_Error(
				'abq_midtrans_invalid_response',
				__( 'Respons Midtrans tidak valid.', 'archon-booking-qris' ),
				array( 'status' => 502 )
			);
		}

		$status_code = isset( $decoded['status_code'] ) ? (string) $decoded['status_code'] : '';
		if ( $http_code >= 400 || ! in_array( $status_code, array( '200', '201' ), true ) ) {
			$error_message = isset( $decoded['status_message'] )
				? sanitize_text_field( (string) $decoded['status_message'] )
				: __( 'Gagal membuat transaksi QRIS Midtrans.', 'archon-booking-qris' );

			return new WP_Error(
				'abq_midtrans_charge_failed',
				$error_message,
				array( 'status' => 502 )
			);
		}

		$midtrans_tx_id = isset( $decoded['transaction_id'] ) ? sanitize_text_field( (string) $decoded['transaction_id'] ) : null;
		$payment_status = isset( $decoded['transaction_status'] ) ? sanitize_key( (string) $decoded['transaction_status'] ) : 'pending';
		$qr_string      = isset( $decoded['qr_string'] ) ? sanitize_text_field( (string) $decoded['qr_string'] ) : null;
		$qr_url         = $this->extract_qr_url( $decoded );

		if ( empty( $qr_string ) && empty( $qr_url ) ) {
			return new WP_Error(
				'abq_midtrans_missing_qr',
				__( 'Midtrans tidak mengembalikan data QRIS yang valid.', 'archon-booking-qris' ),
				array( 'status' => 502 )
			);
		}

		$now = current_time( 'mysql' );

		global $wpdb;

		$tables = Schema::get_table_names();
		$table  = $tables['transactions'];

		$inserted = $wpdb->insert(
			$table,
			array(
				'booking_id'              => $booking_id,
				'order_id'                => $order_id,
				'midtrans_transaction_id' => $midtrans_tx_id,
				'gross_amount'            => $gross_amount,
				'qr_string'               => $qr_string,
				'qr_url'                  => $qr_url,
				'payment_status'          => $payment_status,
				'raw_payload'             => $raw_body,
				'created_at'              => $now,
				'updated_at'              => $now,
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return new WP_Error(
				'abq_transaction_db_error',
				__( 'Gagal menyimpan transaksi QRIS ke database.', 'archon-booking-qris' ),
				array( 'status' => 500 )
			);
		}

		return array(
			'transaction_id'          => (int) $wpdb->insert_id,
			'order_id'                => $order_id,
			'midtrans_transaction_id' => $midtrans_tx_id,
			'gross_amount'            => $gross_amount,
			'qr_string'               => $qr_string,
			'qr_url'                  => $qr_url,
			'payment_status'          => $payment_status,
		);
	}

	/**
	 * Validate SHA512 signature and process Midtrans webhook idempotently.
	 *
	 * @param array<string, mixed> $payload Decoded JSON notification payload.
	 * @return array<string, mixed>|WP_Error
	 */
	public function handle_webhook( array $payload ) {
		$settings   = SettingsPage::get_settings();
		$server_key = $settings['midtrans_server_key'];

		if ( '' === $server_key ) {
			return new WP_Error( 'abq_midtrans_not_configured', __( 'Midtrans Server Key belum dikonfigurasi.', 'archon-booking-qris' ), array( 'status' => 500 ) );
		}

		$order_id           = isset( $payload['order_id'] ) ? trim( sanitize_text_field( (string) $payload['order_id'] ) ) : '';
		$status_code        = isset( $payload['status_code'] ) ? trim( sanitize_text_field( (string) $payload['status_code'] ) ) : '';
		$gross_amount_raw   = isset( $payload['gross_amount'] ) ? trim( sanitize_text_field( (string) $payload['gross_amount'] ) ) : '';
		$signature_key      = isset( $payload['signature_key'] ) ? trim( sanitize_text_field( (string) $payload['signature_key'] ) ) : '';
		$transaction_status = isset( $payload['transaction_status'] ) ? sanitize_key( (string) $payload['transaction_status'] ) : '';
		$fraud_status       = isset( $payload['fraud_status'] ) ? sanitize_key( (string) $payload['fraud_status'] ) : '';
		$midtrans_tx_id     = isset( $payload['transaction_id'] ) ? sanitize_text_field( (string) $payload['transaction_id'] ) : null;

		if ( '' === $order_id || '' === $status_code || '' === $gross_amount_raw || '' === $signature_key || '' === $transaction_status ) {
			return new WP_Error( 'abq_invalid_webhook_payload', __( 'Payload webhook Midtrans tidak lengkap.', 'archon-booking-qris' ), array( 'status' => 400 ) );
		}

		$expected_signature = hash( 'sha512', $order_id . $status_code . $gross_amount_raw . $server_key );
		if ( ! hash_equals( strtolower( $expected_signature ), strtolower( $signature_key ) ) ) {
			return new WP_Error( 'abq_invalid_signature', __( 'Signature webhook Midtrans tidak valid.', 'archon-booking-qris' ), array( 'status' => 403 ) );
		}

		global $wpdb;

		$tables             = Schema::get_table_names();
		$transactions_table = $tables['transactions'];
		$bookings_table     = $tables['bookings'];
		$now                = current_time( 'mysql' );

		$wpdb->query( 'START TRANSACTION' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$transaction = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM `{$transactions_table}` WHERE order_id = %s LIMIT 1 FOR UPDATE",
				$order_id
			)
		);

		if ( ! is_object( $transaction ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'abq_transaction_not_found', __( 'Transaksi tidak ditemukan.', 'archon-booking-qris' ), array( 'status' => 404 ) );
		}

		if ( (int) round( (float) $gross_amount_raw ) !== (int) $transaction->gross_amount ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'abq_amount_mismatch', __( 'Nominal gross_amount tidak sesuai.', 'archon-booking-qris' ), array( 'status' => 400 ) );
		}

		$booking_id = (int) $transaction->booking_id;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$booking = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, booking_code, status FROM `{$bookings_table}` WHERE id = %d LIMIT 1 FOR UPDATE",
				$booking_id
			)
		);

		if ( ! is_object( $booking ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'abq_booking_not_found', __( 'Data booking terkait tidak ditemukan.', 'archon-booking-qris' ), array( 'status' => 404 ) );
		}

		$current_booking_status = (string) $booking->status;
		$new_booking_status     = $current_booking_status;

		$is_paid = ( 'settlement' === $transaction_status )
			|| ( 'capture' === $transaction_status && 'accept' === $fraud_status );

		if ( $is_paid ) {
			// Idempotent transition: confirm if awaiting payment or safely recover if expired just before webhook arrival.
			if ( in_array( $current_booking_status, array( 'pending_payment', 'expired' ), true ) ) {
				$new_booking_status = 'confirmed';
				$booking_updated    = $wpdb->update(
					$bookings_table,
					array(
						'status'     => 'confirmed',
						'updated_at' => $now,
					),
					array( 'id' => $booking_id ),
					array( '%s', '%s' ),
					array( '%d' )
				);

				if ( false === $booking_updated ) {
					$wpdb->query( 'ROLLBACK' );
					return new WP_Error( 'abq_webhook_db_error', __( 'Gagal memperbarui status booking.', 'archon-booking-qris' ), array( 'status' => 500 ) );
				}
			}
		} elseif ( in_array( $transaction_status, array( 'expire', 'cancel', 'deny' ), true ) ) {
			if ( 'pending_payment' === $current_booking_status ) {
				$new_booking_status = 'expire' === $transaction_status ? 'expired' : 'cancelled';
				$booking_updated    = $wpdb->update(
					$bookings_table,
					array(
						'status'     => $new_booking_status,
						'updated_at' => $now,
					),
					array( 'id' => $booking_id ),
					array( '%s', '%s' ),
					array( '%d' )
				);

				if ( false === $booking_updated ) {
					$wpdb->query( 'ROLLBACK' );
					return new WP_Error( 'abq_webhook_db_error', __( 'Gagal memperbarui status booking.', 'archon-booking-qris' ), array( 'status' => 500 ) );
				}
			}
		}

		$audit_payload               = $payload;
		$audit_payload['_abq_audit'] = array(
			'previous_booking_status' => $current_booking_status,
			'new_booking_status'      => $new_booking_status,
			'recovered_from_expired'  => ( $is_paid && 'expired' === $current_booking_status ),
			'processed_at'            => $now,
		);

		$tx_updated = $wpdb->update(
			$transactions_table,
			array(
				'midtrans_transaction_id' => null !== $midtrans_tx_id && '' !== $midtrans_tx_id ? $midtrans_tx_id : $transaction->midtrans_transaction_id,
				'payment_status'          => $transaction_status,
				'raw_payload'             => wp_json_encode( $audit_payload ),
				'updated_at'              => $now,
			),
			array( 'id' => (int) $transaction->id ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);

		if ( false === $tx_updated ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'abq_webhook_db_error', __( 'Gagal menyimpan log webhook transaksi.', 'archon-booking-qris' ), array( 'status' => 500 ) );
		}

		$wpdb->query( 'COMMIT' );

		return array(
			'ok'             => true,
			'order_id'       => $order_id,
			'booking_code'   => (string) $booking->booking_code,
			'payment_status' => $transaction_status,
			'booking_status' => $new_booking_status,
		);
	}

	/**
	 * Extract QR code image URL from Midtrans response actions array.
	 *
	 * @param array<string, mixed> $response_data Decoded Midtrans JSON body.
	 * @return string|null
	 */
	private function extract_qr_url( array $response_data ): ?string {
		if ( empty( $response_data['actions'] ) || ! is_array( $response_data['actions'] ) ) {
			return null;
		}

		foreach ( $response_data['actions'] as $action ) {
			if ( is_array( $action ) && isset( $action['name'], $action['url'] ) && 'generate-qr-code' === $action['name'] ) {
				return esc_url_raw( (string) $action['url'] );
			}
		}

		return null;
	}
}
