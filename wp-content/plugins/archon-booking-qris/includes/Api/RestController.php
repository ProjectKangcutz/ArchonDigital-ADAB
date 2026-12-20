<?php
/**
 * REST API controller for slots lookup, QRIS bookings, status polling, and Midtrans webhook.
 *
 * @package ArchonDigital\BookingQris\Api
 */

namespace ArchonDigital\BookingQris\Api;

use ArchonDigital\BookingQris\Payment\MidtransClient;
use ArchonDigital\BookingQris\Plugin;
use ArchonDigital\BookingQris\Services\QueueService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and handles archon-bq/v1 REST endpoints.
 */
final class RestController {

	/**
	 * REST API namespace.
	 *
	 * @var string
	 */
	public const API_NAMESPACE = 'archon-bq/v1';

	/**
	 * Queue & booking domain service.
	 *
	 * @var QueueService
	 */
	private QueueService $queue_service;

	/**
	 * Midtrans Core API client.
	 *
	 * @var MidtransClient
	 */
	private MidtransClient $midtrans_client;

	/**
	 * Inject domain service dependencies.
	 *
	 * @param QueueService   $queue_service   Queue service instance.
	 * @param MidtransClient $midtrans_client Midtrans client instance.
	 */
	public function __construct( QueueService $queue_service, MidtransClient $midtrans_client ) {
		$this->queue_service   = $queue_service;
		$this->midtrans_client = $midtrans_client;
	}

	/**
	 * Hook REST route registration into WordPress.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register public booking, status, and Midtrans webhook routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::API_NAMESPACE,
			'/slots',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_slots' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'service_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'validate_callback' => static function ( $value ): bool {
							return is_numeric( $value ) && (int) $value > 0;
						},
					),
					'date'       => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => static function ( $value ): bool {
							return is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', trim( $value ) );
						},
					),
				),
			)
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/bookings',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_booking' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'service_id'     => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'booking_mode'   => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
					'booking_date'   => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'slot_time'      => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'customer_name'  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'customer_phone' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'customer_email' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_email',
					),
				),
			)
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/bookings/(?P<code>[A-Za-z0-9-]+)/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_booking_status' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'code'  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'token' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/midtrans-webhook',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_midtrans_webhook' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/queue/display',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_queue_display' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'service_id' => array(
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'date'       => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/operator/action',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_operator_action' ),
				'permission_callback' => array( $this, 'can_manage_queue' ),
				'args'                => array(
					'action'     => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
					'booking_id' => array(
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'service_id' => array(
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/operator/refund',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_operator_refund' ),
				'permission_callback' => array( $this, 'can_manage_queue' ),
				'args'                => array(
					'booking_id'    => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'refund_status' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
	}

	/**
	 * Permission callback for operator queue management routes.
	 *
	 * @return bool
	 */
	public function can_manage_queue(): bool {
		return current_user_can( Plugin::CAPABILITY_MANAGE_QUEUE ) || current_user_can( 'manage_options' );
	}

	/**
	 * Handle GET /wp-json/archon-bq/v1/slots.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_slots( WP_REST_Request $request ) {
		$service_id = absint( $request->get_param( 'service_id' ) );
		$date       = trim( sanitize_text_field( (string) $request->get_param( 'date' ) ) );

		$result = $this->queue_service->get_available_slots( $service_id, $date );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Handle POST /wp-json/archon-bq/v1/bookings and trigger QRIS charge when price > 0.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_booking( WP_REST_Request $request ) {
		$payload = array(
			'service_id'     => $request->get_param( 'service_id' ),
			'booking_mode'   => $request->get_param( 'booking_mode' ),
			'booking_date'   => $request->get_param( 'booking_date' ),
			'slot_time'      => $request->get_param( 'slot_time' ),
			'customer_name'  => $request->get_param( 'customer_name' ),
			'customer_phone' => $request->get_param( 'customer_phone' ),
			'customer_email' => $request->get_param( 'customer_email' ),
		);

		$booking = $this->queue_service->create_booking( $payload );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}

		if ( (int) $booking['price'] > 0 ) {
			$transaction = $this->midtrans_client->charge_qris( $booking );
			if ( is_wp_error( $transaction ) ) {
				$this->queue_service->mark_booking_status( (int) $booking['id'], 'cancelled' );
				return $transaction;
			}

			$booking['transaction'] = $transaction;
		} else {
			$this->queue_service->mark_booking_status( (int) $booking['id'], 'confirmed' );
			$booking['status']      = 'confirmed';
			$booking['transaction'] = null;
		}

		unset( $booking['id'], $booking['customer_phone'], $booking['customer_email'] );

		return new WP_REST_Response( $booking, 201 );
	}

	/**
	 * Handle GET /wp-json/archon-bq/v1/bookings/{code}/status.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_booking_status( WP_REST_Request $request ) {
		$code   = (string) $request->get_param( 'code' );
		$token  = (string) $request->get_param( 'token' );
		$result = $this->queue_service->get_booking_status_by_code( $code, $token );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Handle POST /wp-json/archon-bq/v1/midtrans-webhook.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_midtrans_webhook( WP_REST_Request $request ) {
		$payload = $request->get_json_params();
		if ( ! is_array( $payload ) || empty( $payload ) ) {
			$raw_body = $request->get_body();
			$decoded  = json_decode( $raw_body, true );
			$payload  = is_array( $decoded ) ? $decoded : array();
		}

		$result = $this->midtrans_client->handle_webhook( $payload );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Handle GET /wp-json/archon-bq/v1/queue/display.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response
	 */
	public function get_queue_display( WP_REST_Request $request ): WP_REST_Response {
		$service_id = absint( $request->get_param( 'service_id' ) );
		$date       = trim( sanitize_text_field( (string) $request->get_param( 'date' ) ) );

		$snapshot = $this->queue_service->get_daily_queue_snapshot(
			$service_id > 0 ? $service_id : null,
			'' !== $date ? $date : null
		);

		return new WP_REST_Response( $snapshot, 200 );
	}

	/**
	 * Handle POST /wp-json/archon-bq/v1/operator/action.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_operator_action( WP_REST_Request $request ) {
		$action     = sanitize_key( (string) $request->get_param( 'action' ) );
		$booking_id = absint( $request->get_param( 'booking_id' ) );
		$service_id = absint( $request->get_param( 'service_id' ) );

		$result = $this->queue_service->perform_operator_action(
			$action,
			$booking_id,
			$service_id > 0 ? $service_id : null
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Handle POST /wp-json/archon-bq/v1/operator/refund.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_operator_refund( WP_REST_Request $request ) {
		$booking_id    = absint( $request->get_param( 'booking_id' ) );
		$refund_status = sanitize_key( (string) $request->get_param( 'refund_status' ) );

		$result = $this->queue_service->update_refund_status( $booking_id, $refund_status );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, 200 );
	}
}
