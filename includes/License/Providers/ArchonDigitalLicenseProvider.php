<?php
/**
 * ArchonDigital Central License Server Provider Adapter (Indonesia Channel — IDR).
 *
 * Serves unified ArchonDigital licensing for Indonesia customers regardless of
 * whether checkout occurred via WooCommerce or FluentCart on ArchonDigital's
 * external commerce infrastructure. Neither WooCommerce nor FluentCart is treated
 * as a direct client-side license provider inside this WordPress plugin.
 *
 * Security invariants:
 * - Official server host comes strictly from `ADAB_LICENSE_API_BASE_URL` (never
 *   from admin form inputs or database options) and must pass the explicit
 *   HTTPS + non-IP + host allowlist check (`OFFICIAL_ALLOWED_HOSTS`).
 * - Uses `HttpTransport` (HTTPS only, `sslverify => true`, `redirection => 0`,
 *   2 MiB response cap, bounded timeout, 0 automatic retries).
 * - ALL entitlement-granting/updating responses (`activate`, `validate`, `status`)
 *   REQUIRE a valid Sodium Ed25519 signature verified by `LicenseSignatureVerifier`
 *   before returning `ok => true`. Unsigned/forged/replayed/mismatched responses
 *   strictly fail closed.
 * - Never embeds server private signing keys or gateway secrets, and never logs
 *   raw license keys or instance tokens.
 *
 * Target ArchonDigital Server Contract:
 * - POST /v1/license/activate
 * - POST /v1/license/validate
 * - POST /v1/license/deactivate
 * - GET  /v1/license/status
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License\Providers;

use ArchonDigital\AutoBlog\License\Contracts\LicenseProviderInterface;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseSignatureVerifier;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\Providers\HttpTransport;
use ArchonDigital\AutoBlog\Providers\ProviderException;

defined( 'ABSPATH' ) || exit;

final class ArchonDigitalLicenseProvider implements LicenseProviderInterface {

	public const REQUEST_TIMEOUT_SECONDS = 15;

	public const ENDPOINT_ACTIVATE   = '/v1/license/activate';
	public const ENDPOINT_VALIDATE   = '/v1/license/validate';
	public const ENDPOINT_DEACTIVATE = '/v1/license/deactivate';
	public const ENDPOINT_STATUS     = '/v1/license/status';

	/**
	 * Explicit host allowlist for official ArchonDigital License Server.
	 *
	 * @var string[]
	 */
	public const OFFICIAL_ALLOWED_HOSTS = array(
		'license.archondigital.id',
		'api.archondigital.id',
	);

	private const ALLOWED_CHECKOUT_CHANNELS = array(
		'',
		'woocommerce',
		'fluentcart',
		'manual',
	);

	/** @var HttpTransport */
	private $http;

	/** @var LicenseSignatureVerifier */
	private $verifier;

	/** @var callable */
	private $clock;

	/** @var string|null */
	private $base_url_override;

	/** @var string[] */
	private $allowed_hosts;

	/** @var string|null */
	private $site_url_override;

	/**
	 * @param HttpTransport|null            $http
	 * @param LicenseSignatureVerifier|null $verifier
	 * @param string|null                   $base_url_override     CLI test context only.
	 * @param string[]|null                 $allowed_hosts_override CLI test context only.
	 * @param callable|null                 $clock                 CLI test context only.
	 * @param string|null                   $site_url_override     CLI test context only.
	 * @throws \LogicException When test-only parameters are passed outside CLI tests.
	 */
	public function __construct(
		?HttpTransport $http = null,
		?LicenseSignatureVerifier $verifier = null,
		?string $base_url_override = null,
		?array $allowed_hosts_override = null,
		?callable $clock = null,
		?string $site_url_override = null
	) {
		$is_test_ctx = EntitlementResolver::can_create_test_fixture();

		if ( ! $is_test_ctx && ( $base_url_override !== null || $allowed_hosts_override !== null || $clock !== null || $site_url_override !== null ) ) {
			throw new \LogicException( 'Test overrides for ArchonDigitalLicenseProvider are restricted to CLI test execution.' );
		}

		if ( $verifier !== null && $verifier->is_test_override() && ! $is_test_ctx ) {
			$verifier = LicenseSignatureVerifier::from_config();
		}

		$this->http              = $http ?? new HttpTransport();
		$this->verifier          = $verifier ?? LicenseSignatureVerifier::from_config();
		$this->base_url_override = $is_test_ctx ? $base_url_override : null;
		$this->allowed_hosts     = ( $is_test_ctx && is_array( $allowed_hosts_override ) && ! empty( $allowed_hosts_override ) )
			? self::normalize_allowed_hosts( $allowed_hosts_override )
			: self::OFFICIAL_ALLOWED_HOSTS;
		$this->clock             = $clock ?? static function (): int {
			return time();
		};
		$this->site_url_override = $is_test_ctx ? $site_url_override : null;
	}

	public function id(): string {
		return LicenseStatus::PROVIDER_ARCHONDIGITAL;
	}

	public function label(): string {
		return __( 'ArchonDigital License (Indonesia · WooCommerce / FluentCart)', 'archondigital-autoblog' );
	}

	/**
	 * Whether a valid allowlisted HTTPS license server base URL is configured.
	 */
	public function is_configured(): bool {
		return $this->resolve_base_url() !== null;
	}

	/**
	 * Resolve and strictly validate the explicit server base URL against the host allowlist.
	 */
	public function resolve_base_url(): ?string {
		$raw = null;
		if ( $this->base_url_override !== null && EntitlementResolver::can_create_test_fixture() ) {
			$raw = $this->base_url_override;
		} elseif ( defined( 'ADAB_LICENSE_API_BASE_URL' ) && is_string( ADAB_LICENSE_API_BASE_URL ) ) {
			$raw = ADAB_LICENSE_API_BASE_URL;
		} else {
			$env = getenv( 'ADAB_LICENSE_API_BASE_URL' );
			if ( is_string( $env ) && trim( $env ) !== '' ) {
				$raw = $env;
			}
		}

		if ( ! is_string( $raw ) || trim( $raw ) === '' ) {
			return null;
		}

		return self::validate_base_url( $raw, $this->allowed_hosts );
	}

	/**
	 * Validate an HTTPS URL strictly against an explicit host allowlist.
	 * Rejects non-HTTPS, credentials in URL, query/fragment, IP literals, and unlisted hosts.
	 *
	 * @param string[] $allowed_hosts
	 */
	public static function validate_base_url( string $url, array $allowed_hosts ): ?string {
		$trimmed = trim( $url );
		if ( $trimmed === '' || stripos( $trimmed, 'https://' ) !== 0 ) {
			return null;
		}

		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $trimmed ) : parse_url( $trimmed );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}
		if ( strtolower( (string) $parts['scheme'] ) !== 'https' ) {
			return null;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return null;
		}

		$host = strtolower( rtrim( trim( (string) $parts['host'] ), '.' ) );
		if ( $host === '' || filter_var( $host, FILTER_VALIDATE_IP ) !== false ) {
			return null;
		}
		if ( ! in_array( $host, self::normalize_allowed_hosts( $allowed_hosts ), true ) ) {
			return null;
		}

		$port_str = '';
		if ( isset( $parts['port'] ) ) {
			$port = (int) $parts['port'];
			if ( $port <= 0 || $port > 65535 ) {
				return null;
			}
			if ( $port !== 443 ) {
				$port_str = ':' . $port;
			}
		}

		$path = isset( $parts['path'] ) && is_string( $parts['path'] ) ? rtrim( $parts['path'], '/' ) : '';
		return 'https://' . $host . $port_str . $path;
	}

	/**
	 * Activate a license key against `POST /v1/license/activate`.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function activate( array $payload ): array {
		$base_url = $this->resolve_base_url();
		if ( $base_url === null ) {
			return $this->unavailable_result(
				__( 'ArchonDigital license server host is not configured yet.', 'archondigital-autoblog' )
			);
		}

		$raw_key = isset( $payload['license_key'] ) && is_string( $payload['license_key'] )
			? trim( $payload['license_key'] )
			: '';

		if ( $raw_key === '' ) {
			return $this->rejected_result(
				LicenseStatus::FREE,
				LicenseStatus::TYPE_FREE,
				LicenseStatus::ERROR_INVALID_LICENSE,
				__( 'License key is required for ArchonDigital activation.', 'archondigital-autoblog' )
			);
		}

		$site_hash = LicenseRepository::current_site_hash( $this->site_url_override );
		$site_url  = $this->current_site_url();
		$now_ts    = (int) call_user_func( $this->clock );

		$body = array(
			'license_key'    => $raw_key,
			'site_url'       => $site_url,
			'site_hash'      => $site_hash,
			'wp_version'     => $this->wp_version_string(),
			'plugin_version' => defined( 'ADAB_VERSION' ) ? (string) ADAB_VERSION : '0.1.0',
			'php_version'    => PHP_VERSION,
		);

		$headers       = $this->common_headers( $site_hash, $now_ts, true );
		$fallback_hint = LicenseRepository::mask_key_hint( $raw_key );

		try {
			$res = $this->http->post_json(
				$base_url . self::ENDPOINT_ACTIVATE,
				$headers,
				$body,
				self::REQUEST_TIMEOUT_SECONDS
			);
		} catch ( ProviderException $e ) {
			return $this->handle_transport_exception( $e );
		} finally {
			if ( function_exists( 'sodium_memzero' ) ) {
				sodium_memzero( $body['license_key'] );
				if ( $raw_key !== '' ) {
					sodium_memzero( $raw_key );
				}
			}
		}

		return $this->normalize_server_response(
			(int) $res['status'],
			(string) $res['body'],
			'activate',
			$fallback_hint,
			$site_hash,
			$now_ts
		);
	}

	/**
	 * Re-validate an existing activation against `POST /v1/license/validate`.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function validate( array $payload = array() ): array {
		$base_url = $this->resolve_base_url();
		if ( $base_url === null ) {
			return $this->unavailable_result(
				__( 'ArchonDigital license server host is not configured yet.', 'archondigital-autoblog' )
			);
		}

		$activation_id  = isset( $payload['activation_id'] ) && is_string( $payload['activation_id'] ) ? trim( $payload['activation_id'] ) : '';
		$instance_token = isset( $payload['instance_token'] ) && is_string( $payload['instance_token'] ) ? trim( $payload['instance_token'] ) : '';

		if ( $activation_id === '' || $instance_token === '' ) {
			return $this->rejected_result(
				LicenseStatus::FREE,
				LicenseStatus::TYPE_FREE,
				LicenseStatus::ERROR_UNVERIFIED_ENTITLEMENT,
				__( 'Encrypted activation credential is missing; please re-activate your license.', 'archondigital-autoblog' )
			);
		}

		$site_hash = LicenseRepository::current_site_hash( $this->site_url_override );
		$now_ts    = (int) call_user_func( $this->clock );

		$body = array(
			'activation_id'  => $activation_id,
			'site_url'       => $this->current_site_url(),
			'site_hash'      => $site_hash,
			'plugin_version' => defined( 'ADAB_VERSION' ) ? (string) ADAB_VERSION : '0.1.0',
		);

		$headers                  = $this->common_headers( $site_hash, $now_ts, false );
		$headers['Authorization'] = 'Bearer ' . $instance_token;

		try {
			$res = $this->http->post_json(
				$base_url . self::ENDPOINT_VALIDATE,
				$headers,
				$body,
				self::REQUEST_TIMEOUT_SECONDS
			);
		} catch ( ProviderException $e ) {
			return $this->handle_transport_exception( $e );
		} finally {
			if ( function_exists( 'sodium_memzero' ) ) {
				sodium_memzero( $headers['Authorization'] );
				sodium_memzero( $instance_token );
			}
		}

		return $this->normalize_server_response(
			(int) $res['status'],
			(string) $res['body'],
			'validate',
			isset( $payload['key_hint'] ) && is_string( $payload['key_hint'] ) ? $payload['key_hint'] : '',
			$site_hash,
			$now_ts
		);
	}

	/**
	 * Deactivate this site against `POST /v1/license/deactivate`.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function deactivate( array $payload = array() ): array {
		$base_url = $this->resolve_base_url();
		if ( $base_url === null ) {
			return $this->unavailable_result(
				__( 'ArchonDigital license server host is unavailable for deactivation.', 'archondigital-autoblog' )
			);
		}

		$activation_id  = isset( $payload['activation_id'] ) && is_string( $payload['activation_id'] ) ? trim( $payload['activation_id'] ) : '';
		$instance_token = isset( $payload['instance_token'] ) && is_string( $payload['instance_token'] ) ? trim( $payload['instance_token'] ) : '';
		$raw_key        = isset( $payload['license_key'] ) && is_string( $payload['license_key'] ) ? trim( $payload['license_key'] ) : '';

		if ( $instance_token === '' && $raw_key === '' ) {
			return $this->rejected_result(
				LicenseStatus::DEACTIVATION_PENDING,
				LicenseStatus::TYPE_FREE,
				LicenseStatus::ERROR_UNVERIFIED_ENTITLEMENT,
				__( 'Encrypted instance token is unavailable; deactivation cannot be confirmed with server yet.', 'archondigital-autoblog' )
			);
		}

		$site_hash = LicenseRepository::current_site_hash( $this->site_url_override );
		$now_ts    = (int) call_user_func( $this->clock );

		$body = array(
			'activation_id' => $activation_id,
			'site_hash'     => $site_hash,
			'reason'        => isset( $payload['reason'] ) && is_string( $payload['reason'] ) ? substr( sanitize_key( $payload['reason'] ), 0, 48 ) : 'user_requested',
		);

		$headers = $this->common_headers( $site_hash, $now_ts, true );
		if ( $instance_token !== '' ) {
			$headers['Authorization'] = 'Bearer ' . $instance_token;
		} else {
			$body['license_key'] = $raw_key;
		}

		try {
			$res = $this->http->post_json(
				$base_url . self::ENDPOINT_DEACTIVATE,
				$headers,
				$body,
				self::REQUEST_TIMEOUT_SECONDS
			);
		} catch ( ProviderException $e ) {
			return $this->handle_transport_exception( $e );
		} finally {
			if ( function_exists( 'sodium_memzero' ) ) {
				if ( isset( $headers['Authorization'] ) ) {
					sodium_memzero( $headers['Authorization'] );
				}
				if ( isset( $body['license_key'] ) ) {
					sodium_memzero( $body['license_key'] );
				}
				sodium_memzero( $instance_token );
			}
		}

		return $this->normalize_deactivate_response( (int) $res['status'], (string) $res['body'] );
	}

	/**
	 * Query read-only license status against `GET /v1/license/status`.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function get_status( array $payload = array() ): array {
		$base_url = $this->resolve_base_url();
		if ( $base_url === null ) {
			return $this->unavailable_result(
				__( 'ArchonDigital license server host is not configured yet.', 'archondigital-autoblog' )
			);
		}

		$activation_id  = isset( $payload['activation_id'] ) && is_string( $payload['activation_id'] ) ? trim( $payload['activation_id'] ) : '';
		$instance_token = isset( $payload['instance_token'] ) && is_string( $payload['instance_token'] ) ? trim( $payload['instance_token'] ) : '';

		if ( $activation_id === '' || $instance_token === '' ) {
			return $this->rejected_result(
				LicenseStatus::FREE,
				LicenseStatus::TYPE_FREE,
				LicenseStatus::ERROR_UNVERIFIED_ENTITLEMENT,
				__( 'Encrypted activation credential is missing; please activate a license first.', 'archondigital-autoblog' )
			);
		}

		$site_hash = LicenseRepository::current_site_hash( $this->site_url_override );
		$now_ts    = (int) call_user_func( $this->clock );

		$url = $base_url . self::ENDPOINT_STATUS . '?' . http_build_query(
			array(
				'activation_id' => $activation_id,
				'site_hash'     => $site_hash,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);

		$headers                  = $this->common_headers( $site_hash, $now_ts, false );
		$headers['Accept']        = 'application/json';
		$headers['Authorization'] = 'Bearer ' . $instance_token;

		try {
			$res = $this->http->get( $url, $headers, self::REQUEST_TIMEOUT_SECONDS );
		} catch ( ProviderException $e ) {
			return $this->handle_transport_exception( $e );
		} finally {
			if ( function_exists( 'sodium_memzero' ) ) {
				sodium_memzero( $headers['Authorization'] );
				sodium_memzero( $instance_token );
			}
		}

		return $this->normalize_server_response(
			(int) $res['status'],
			(string) $res['body'],
			'get_status',
			isset( $payload['key_hint'] ) && is_string( $payload['key_hint'] ) ? $payload['key_hint'] : '',
			$site_hash,
			$now_ts
		);
	}

	/**
	 * Normalize & cryptographically verify an ArchonDigital Server response
	 * for `activate`, `validate`, and `get_status`.
	 *
	 * @return array<string,mixed>
	 */
	public function normalize_server_response(
		int $http_status,
		string $raw_body,
		string $operation,
		string $fallback_key_hint,
		string $expected_site_hash,
		?int $now_utc = null
	): array {
		$now_ts  = $now_utc ?? (int) call_user_func( $this->clock );
		$now_str = gmdate( 'Y-m-d H:i:s', $now_ts );

		if ( $http_status === 0 || $http_status >= 500 || $http_status === 429 ) {
			return $this->unavailable_result(
				__( 'ArchonDigital license server is temporarily unavailable.', 'archondigital-autoblog' )
			);
		}

		$decoded = json_decode( $raw_body, true );
		if ( ! is_array( $decoded ) ) {
			return $this->invalid_response_result(
				__( 'ArchonDigital license server returned malformed JSON.', 'archondigital-autoblog' )
			);
		}

		// Handle non-200 or explicit ok=false rejection responses cleanly.
		if ( $http_status >= 400 || empty( $decoded['ok'] ) ) {
			$err_code = $this->map_error_code(
				$http_status,
				isset( $decoded['error_code'] ) && is_string( $decoded['error_code'] ) ? $decoded['error_code'] : '',
				isset( $decoded['status'] ) && is_string( $decoded['status'] ) ? $decoded['status'] : ''
			);
			$status   = $this->status_from_rejection(
				isset( $decoded['status'] ) && is_string( $decoded['status'] ) ? $decoded['status'] : '',
				$err_code
			);
			$plan     = isset( $decoded['plan'] ) && is_string( $decoded['plan'] ) ? strtolower( trim( $decoded['plan'] ) ) : LicenseStatus::PLAN_FREE;
			$lic_type = isset( $decoded['license_type'] ) && is_string( $decoded['license_type'] )
				? LicenseStatus::normalize_type( $decoded['license_type'] )
				: LicenseStatus::TYPE_FREE;

			return array(
				'ok'               => false,
				'status'           => $status,
				'license_type'     => $lic_type,
				'provider'         => $this->id(),
				'checkout_channel' => $this->sanitize_checkout_channel( $decoded['checkout_channel'] ?? '' ),
				'plan'             => $plan,
				'product_id'       => isset( $decoded['product_id'] ) && is_string( $decoded['product_id'] ) ? substr( trim( $decoded['product_id'] ), 0, 64 ) : '',
				'expires_at'       => LicenseRepository::normalize_utc_string( $decoded['expires_at'] ?? null ),
				'grace_until'      => LicenseRepository::normalize_utc_string( $decoded['grace_until'] ?? null ),
				'key_hint'         => $this->resolve_safe_hint( $decoded['key_hint'] ?? '', $fallback_key_hint ),
				'activation_used'  => isset( $decoded['activation_used'] ) && is_numeric( $decoded['activation_used'] ) ? max( 0, (int) $decoded['activation_used'] ) : 0,
				'activation_limit' => isset( $decoded['activation_limit'] ) && is_numeric( $decoded['activation_limit'] ) ? max( 0, (int) $decoded['activation_limit'] ) : 0,
				'error_code'       => $err_code,
				'message'          => $this->safe_error_message( $err_code ),
			);
		}

		// Server claims ok === true. Verify Ed25519 signature BEFORE trusting any field.
		$sig = isset( $decoded['signature'] ) && is_string( $decoded['signature'] )
			? trim( $decoded['signature'] )
			: '';

		$sig_result = $this->verifier->verify_entitlement_payload(
			$decoded,
			$sig,
			$this->id(),
			$expected_site_hash,
			$now_ts,
			'online'
		);

		if ( empty( $sig_result['ok'] ) || ! is_array( $sig_result['canonical'] ) ) {
			return array(
				'ok'           => false,
				'status'       => LicenseStatus::UNKNOWN,
				'license_type' => LicenseStatus::TYPE_UNKNOWN,
				'provider'     => $this->id(),
				'plan'         => LicenseStatus::PLAN_FREE,
				'expires_at'   => null,
				'error_code'   => $sig_result['error_code'] ?? LicenseStatus::ERROR_INVALID_SIGNATURE,
				'reason'       => $sig_result['reason'] ?? 'invalid_signature',
				'message'      => __( 'License response failed Ed25519 signature verification.', 'archondigital-autoblog' ),
			);
		}

		$canonical = $sig_result['canonical'];

		if ( ! EntitlementResolver::is_valid_provider_plan( $this->id(), $canonical['plan'], $canonical['license_type'] ) ) {
			return $this->invalid_response_result(
				__( 'License response contained an unrecognized plan mapping.', 'archondigital-autoblog' )
			);
		}

		// If server returned a non-entitling signed status (e.g. `expired`/`revoked`/`suspended`)
		// inside an HTTP 200 payload, fail closed cleanly.
		if ( ! LicenseStatus::is_entitling_status( $canonical['status'] ) ) {
			$err_code = $this->error_from_status( $canonical['status'] );
			return array(
				'ok'               => false,
				'status'           => $canonical['status'],
				'license_type'     => $canonical['license_type'],
				'provider'         => $this->id(),
				'checkout_channel' => $this->sanitize_checkout_channel( $decoded['checkout_channel'] ?? '' ),
				'plan'             => $canonical['plan'],
				'expires_at'       => $canonical['expires_at'],
				'grace_until'      => $canonical['grace_until'],
				'key_hint'         => $this->resolve_safe_hint( $decoded['key_hint'] ?? '', $fallback_key_hint ),
				'error_code'       => $err_code,
				'message'          => $this->safe_error_message( $err_code ),
			);
		}

		$entitlements = null;
		if ( array_key_exists( 'entitlements', $decoded ) && $decoded['entitlements'] !== null ) {
			if ( ! is_array( $decoded['entitlements'] ) ) {
				return $this->invalid_response_result(
					__( 'License response contained malformed entitlements.', 'archondigital-autoblog' )
				);
			}
			$entitlements = $decoded['entitlements'];
		}

		$instance_token = '';
		if ( isset( $decoded['rotated_instance_token'] ) && is_string( $decoded['rotated_instance_token'] ) && trim( $decoded['rotated_instance_token'] ) !== '' ) {
			$instance_token = trim( $decoded['rotated_instance_token'] );
		} elseif ( isset( $decoded['instance_token'] ) && is_string( $decoded['instance_token'] ) && trim( $decoded['instance_token'] ) !== '' ) {
			$instance_token = trim( $decoded['instance_token'] );
		}

		return array(
			'ok'                  => true,
			'status'              => $canonical['status'],
			'license_type'        => $canonical['license_type'],
			'provider'            => $this->id(),
			'checkout_channel'    => $this->sanitize_checkout_channel( $decoded['checkout_channel'] ?? '' ),
			'plan'                => $canonical['plan'],
			'product_id'          => isset( $decoded['product_id'] ) && is_string( $decoded['product_id'] ) ? substr( trim( $decoded['product_id'] ), 0, 64 ) : '',
			'activation_id'       => $canonical['activation_id'],
			'instance_token'      => $instance_token,
			'entitlements'        => $entitlements,
			'server_issued'       => true,
			'trial_started_at'    => $canonical['license_type'] === LicenseStatus::TYPE_TRIAL ? $canonical['issued_at'] : null,
			'issued_at'           => $canonical['issued_at'],
			'expires_at'          => $canonical['expires_at'],
			'grace_until'         => $canonical['grace_until'],
			'offline_ttl_seconds' => $canonical['offline_ttl_seconds'],
			'verified_at'         => $now_str,
			'activation_used'     => isset( $decoded['activation_used'] ) && is_numeric( $decoded['activation_used'] ) ? max( 0, (int) $decoded['activation_used'] ) : 1,
			'activation_limit'    => isset( $decoded['activation_limit'] ) && is_numeric( $decoded['activation_limit'] ) ? max( 0, (int) $decoded['activation_limit'] ) : 0,
			'key_hint'            => $this->resolve_safe_hint( $decoded['key_hint'] ?? '', $fallback_key_hint ),
			'site_hash'           => $canonical['site_hash'],
			'attestation'         => array(
				'alg'     => 'ed25519',
				'sig'     => $sig,
				'payload' => $canonical,
			),
			'error_code'          => LicenseStatus::ERROR_NONE,
			'message'             => $canonical['status'] === LicenseStatus::GRACE
				? __( 'ArchonDigital license is in grace period. Please renew to retain Premium access.', 'archondigital-autoblog' )
				: __( 'ArchonDigital license verified.', 'archondigital-autoblog' ),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function normalize_deactivate_response( int $http_status, string $raw_body ): array {
		if ( $http_status === 0 || $http_status >= 500 || $http_status === 429 ) {
			return $this->unavailable_result(
				__( 'ArchonDigital license server is unavailable; deactivation pending confirmation.', 'archondigital-autoblog' )
			);
		}

		$decoded = json_decode( $raw_body, true );
		if ( ! is_array( $decoded ) ) {
			return $this->invalid_response_result(
				__( 'ArchonDigital license server returned malformed deactivation response.', 'archondigital-autoblog' )
			);
		}

		if ( $http_status < 400 && ! empty( $decoded['ok'] ) && ( ! array_key_exists( 'deactivated', $decoded ) || ! empty( $decoded['deactivated'] ) ) ) {
			return array(
				'ok'            => true,
				'status'        => LicenseStatus::DEACTIVATED,
				'license_type'  => LicenseStatus::TYPE_FREE,
				'provider'      => $this->id(),
				'plan'          => LicenseStatus::PLAN_FREE,
				'server_issued' => true,
				'expires_at'    => null,
				'error_code'    => LicenseStatus::ERROR_NONE,
				'message'       => __( 'License deactivated cleanly on ArchonDigital server.', 'archondigital-autoblog' ),
			);
		}

		$err = $this->map_error_code(
			$http_status,
			isset( $decoded['error_code'] ) && is_string( $decoded['error_code'] ) ? $decoded['error_code'] : '',
			isset( $decoded['status'] ) && is_string( $decoded['status'] ) ? $decoded['status'] : ''
		);

		return $this->rejected_result(
			LicenseStatus::DEACTIVATION_PENDING,
			LicenseStatus::TYPE_FREE,
			$err,
			__( 'Server could not confirm license deactivation.', 'archondigital-autoblog' )
		);
	}

	/**
	 * @return array<string,string>
	 */
	private function common_headers( string $site_hash, int $now_ts, bool $with_idempotency ): array {
		$headers = array(
			'X-ADAB-Plugin-Version'    => defined( 'ADAB_VERSION' ) ? (string) ADAB_VERSION : '0.1.0',
			'X-ADAB-Site-Hash'         => $site_hash,
			'X-ADAB-Request-Timestamp' => (string) $now_ts,
		);
		if ( $with_idempotency ) {
			$headers['X-ADAB-Idempotency-Key'] = self::generate_idempotency_key();
		}
		return $headers;
	}

	private static function generate_idempotency_key(): string {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return (string) wp_generate_uuid4();
		}
		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable $e ) {
			return hash( 'sha256', uniqid( 'adab', true ) );
		}
	}

	private function handle_transport_exception( ProviderException $e ): array {
		$code = $e->error_code();
		if ( $code === 'network_error' || $code === 'response_too_large' ) {
			return array(
				'ok'           => false,
				'status'       => LicenseStatus::UNKNOWN,
				'license_type' => LicenseStatus::TYPE_UNKNOWN,
				'provider'     => $this->id(),
				'plan'         => LicenseStatus::PLAN_FREE,
				'expires_at'   => null,
				'error_code'   => LicenseStatus::ERROR_NETWORK,
				'message'      => __( 'Unable to reach ArchonDigital license server.', 'archondigital-autoblog' ),
			);
		}

		return $this->unavailable_result(
			__( 'ArchonDigital license transport check failed.', 'archondigital-autoblog' )
		);
	}

	private function map_error_code( int $http_status, string $server_err, string $server_status ): string {
		$clean = strtolower( trim( $server_err ) );
		switch ( $clean ) {
			case 'invalid_license':
			case 'license_not_found':
			case 'activation_not_found':
			case 'invalid_token':
				return LicenseStatus::ERROR_INVALID_LICENSE;
			case 'expired_license':
				return LicenseStatus::ERROR_EXPIRED_LICENSE;
			case 'revoked_license':
			case 'refunded':
				return LicenseStatus::ERROR_REVOKED_LICENSE;
			case 'suspended_license':
				return LicenseStatus::ERROR_SUSPENDED_LICENSE;
			case 'activation_limit_reached':
				return LicenseStatus::ERROR_ACTIVATION_LIMIT_REACHED;
			case 'domain_mismatch':
				return LicenseStatus::ERROR_DOMAIN_MISMATCH;
			case 'trial_not_eligible':
				return LicenseStatus::ERROR_TRIAL_NOT_ELIGIBLE;
			case 'rate_limited':
			case 'provider_unavailable':
				return LicenseStatus::ERROR_PROVIDER_UNAVAILABLE;
		}

		$norm_status = LicenseStatus::normalize_status( $server_status );
		if ( $norm_status === LicenseStatus::REVOKED ) {
			return LicenseStatus::ERROR_REVOKED_LICENSE;
		}
		if ( $norm_status === LicenseStatus::SUSPENDED ) {
			return LicenseStatus::ERROR_SUSPENDED_LICENSE;
		}
		if ( $norm_status === LicenseStatus::EXPIRED ) {
			return LicenseStatus::ERROR_EXPIRED_LICENSE;
		}

		if ( $http_status === 409 ) {
			return LicenseStatus::ERROR_ACTIVATION_LIMIT_REACHED;
		}
		if ( $http_status === 410 ) {
			return LicenseStatus::ERROR_EXPIRED_LICENSE;
		}
		if ( $http_status === 401 || $http_status === 403 || $http_status === 404 ) {
			return LicenseStatus::ERROR_INVALID_LICENSE;
		}
		if ( $http_status === 400 || $http_status === 422 ) {
			return LicenseStatus::ERROR_INVALID_RESPONSE;
		}

		return LicenseStatus::ERROR_INVALID_RESPONSE;
	}

	private function status_from_rejection( string $server_status, string $error_code ): string {
		$norm = LicenseStatus::normalize_status( $server_status );
		if ( $norm !== LicenseStatus::UNKNOWN && ! LicenseStatus::is_entitling_status( $norm ) ) {
			return $norm;
		}
		switch ( $error_code ) {
			case LicenseStatus::ERROR_EXPIRED_LICENSE:
				return LicenseStatus::EXPIRED;
			case LicenseStatus::ERROR_REVOKED_LICENSE:
				return LicenseStatus::REVOKED;
			case LicenseStatus::ERROR_SUSPENDED_LICENSE:
				return LicenseStatus::SUSPENDED;
			default:
				return LicenseStatus::FREE;
		}
	}

	private function error_from_status( string $status ): string {
		switch ( $status ) {
			case LicenseStatus::EXPIRED:
			case LicenseStatus::TRIAL_EXPIRED:
				return LicenseStatus::ERROR_EXPIRED_LICENSE;
			case LicenseStatus::REVOKED:
				return LicenseStatus::ERROR_REVOKED_LICENSE;
			case LicenseStatus::SUSPENDED:
				return LicenseStatus::ERROR_SUSPENDED_LICENSE;
			default:
				return LicenseStatus::ERROR_INVALID_LICENSE;
		}
	}

	private function safe_error_message( string $error_code ): string {
		switch ( $error_code ) {
			case LicenseStatus::ERROR_ACTIVATION_LIMIT_REACHED:
				return __( 'Activation limit reached for this license key. Deactivate an unused site first.', 'archondigital-autoblog' );
			case LicenseStatus::ERROR_DOMAIN_MISMATCH:
				return __( 'Site identity does not match this activation. Please re-activate on this domain.', 'archondigital-autoblog' );
			case LicenseStatus::ERROR_EXPIRED_LICENSE:
				return __( 'This license has expired. Please renew to restore Premium features.', 'archondigital-autoblog' );
			case LicenseStatus::ERROR_REVOKED_LICENSE:
				return __( 'This license has been revoked or refunded.', 'archondigital-autoblog' );
			case LicenseStatus::ERROR_SUSPENDED_LICENSE:
				return __( 'This license is currently suspended.', 'archondigital-autoblog' );
			case LicenseStatus::ERROR_TRIAL_NOT_ELIGIBLE:
				return __( 'This site is not eligible for a server-issued trial.', 'archondigital-autoblog' );
			case LicenseStatus::ERROR_INVALID_SIGNATURE:
				return __( 'License response failed signature verification.', 'archondigital-autoblog' );
			case LicenseStatus::ERROR_INVALID_LICENSE:
				return __( 'The provided license key or activation is invalid.', 'archondigital-autoblog' );
			default:
				return __( 'License verification failed.', 'archondigital-autoblog' );
		}
	}

	private function sanitize_checkout_channel( $channel ): string {
		if ( ! is_string( $channel ) ) {
			return '';
		}
		$clean = strtolower( trim( $channel ) );
		return in_array( $clean, self::ALLOWED_CHECKOUT_CHANNELS, true ) ? $clean : '';
	}

	private function resolve_safe_hint( $server_hint, string $fallback_hint ): string {
		if ( is_string( $server_hint ) ) {
			$clean = trim( (string) preg_replace( '/[^A-Za-z0-9*\-]/', '', $server_hint ) );
			if ( $clean !== '' && strlen( $clean ) <= 24 && strpos( $clean, '*' ) !== false ) {
				return $clean;
			}
		}
		return $fallback_hint;
	}

	private function current_site_url(): string {
		if ( $this->site_url_override !== null && EntitlementResolver::can_create_test_fixture() ) {
			return $this->site_url_override;
		}
		return function_exists( 'home_url' ) ? (string) home_url( '/' ) : 'http://localhost/';
	}

	private function wp_version_string(): string {
		global $wp_version;
		return isset( $wp_version ) && is_string( $wp_version ) ? $wp_version : '6.8';
	}

	/**
	 * @param string[] $hosts
	 * @return string[]
	 */
	private static function normalize_allowed_hosts( array $hosts ): array {
		$out = array();
		foreach ( $hosts as $h ) {
			if ( is_string( $h ) ) {
				$clean = strtolower( rtrim( trim( $h ), '.' ) );
				if ( $clean !== '' ) {
					$out[] = $clean;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function unavailable_result( string $message ): array {
		return array(
			'ok'           => false,
			'status'       => LicenseStatus::UNKNOWN,
			'license_type' => LicenseStatus::TYPE_UNKNOWN,
			'provider'     => $this->id(),
			'plan'         => LicenseStatus::PLAN_FREE,
			'expires_at'   => null,
			'error_code'   => LicenseStatus::ERROR_PROVIDER_UNAVAILABLE,
			'message'      => $message,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function invalid_response_result( string $message ): array {
		return array(
			'ok'           => false,
			'status'       => LicenseStatus::UNKNOWN,
			'license_type' => LicenseStatus::TYPE_UNKNOWN,
			'provider'     => $this->id(),
			'plan'         => LicenseStatus::PLAN_FREE,
			'expires_at'   => null,
			'error_code'   => LicenseStatus::ERROR_INVALID_RESPONSE,
			'message'      => $message,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function rejected_result( string $status, string $type, string $error_code, string $message ): array {
		return array(
			'ok'           => false,
			'status'       => $status,
			'license_type' => $type,
			'provider'     => $this->id(),
			'plan'         => LicenseStatus::PLAN_FREE,
			'expires_at'   => null,
			'error_code'   => $error_code,
			'message'      => $message,
		);
	}
}
