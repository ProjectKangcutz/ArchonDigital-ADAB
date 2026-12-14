<?php
/**
 * Cryptographic Ed25519 and signed fixture helpers for Stage 8 CLI tests.
 * Strictly restricted to CLI test runner execution (`ADAB_RUNNING_TESTS === true`).
 *
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseSignatureVerifier;
use ArchonDigital\AutoBlog\License\LicenseStatus;

if ( php_sapi_name() !== 'cli' || ! defined( 'ADAB_RUNNING_TESTS' ) || ADAB_RUNNING_TESTS !== true ) {
	exit;
}

final class LicenseTestHelper {

	/**
	 * Generate a real ephemeral Ed25519 keypair for tests using PHP Sodium.
	 *
	 * @return array{public_b64:string,secret_bin:string,verifier:LicenseSignatureVerifier}
	 */
	public static function generate_keypair(): array {
		$kp         = sodium_crypto_sign_keypair();
		$pk         = sodium_crypto_sign_publickey( $kp );
		$sk         = sodium_crypto_sign_secretkey( $kp );
		$public_b64 = base64_encode( $pk );

		return array(
			'public_b64' => $public_b64,
			'secret_bin' => $sk,
			'verifier'   => LicenseSignatureVerifier::for_testing( $public_b64 ),
		);
	}

	/**
	 * Sign a canonical entitlement payload using a test Ed25519 secret key.
	 *
	 * @param array<string,mixed> $payload
	 */
	public static function sign_payload( array $payload, string $secret_bin ): string {
		$message = LicenseSignatureVerifier::build_canonical_message( $payload );
		if ( ! is_string( $message ) || $message === '' ) {
			throw new \RuntimeException( 'Cannot canonicalize test license payload for Ed25519 signing.' );
		}
		return base64_encode( sodium_crypto_sign_detached( $message, $secret_bin ) );
	}

	/**
	 * Build a signed `archondigital` state array ready for EntitlementResolver or LicenseRepository.
	 *
	 * @param array<string,mixed> $overrides
	 * @return array<string,mixed>
	 */
	public static function signed_archondigital_state(
		array $overrides,
		string $secret_bin,
		int $now_utc,
		?string $site_url = null
	): array {
		$site_hash = $overrides['site_hash'] ?? LicenseRepository::current_site_hash( $site_url );
		$issued_at = $overrides['issued_at'] ?? gmdate( 'Y-m-d H:i:s', $now_utc - 60 );
		$verified  = array_key_exists( 'verified_at', $overrides )
			? $overrides['verified_at']
			: gmdate( 'Y-m-d H:i:s', $now_utc - 60 );

		$defaults = array(
			'provider'            => LicenseStatus::PROVIDER_ARCHONDIGITAL,
			'checkout_channel'    => 'woocommerce',
			'status'              => LicenseStatus::ACTIVE,
			'license_type'        => LicenseStatus::TYPE_ANNUAL,
			'plan'                => LicenseStatus::PLAN_PRO_ANNUAL,
			'product_id'          => 'adab_pro_annual',
			'activation_id'       => 'act_test_001',
			'entitlements'        => null,
			'server_issued'       => true,
			'trial_started_at'    => null,
			'issued_at'           => $issued_at,
			'expires_at'          => gmdate( 'Y-m-d H:i:s', $now_utc + 86400 * 30 ),
			'grace_until'         => null,
			'offline_ttl_seconds' => EntitlementResolver::MAX_OFFLINE_TTL_SECONDS,
			'verified_at'         => $verified,
			'last_check_at'       => gmdate( 'Y-m-d H:i:s', $now_utc - 60 ),
			'last_error_code'     => LicenseStatus::ERROR_NONE,
			'activation_used'     => 1,
			'activation_limit'    => 3,
			'key_hint'            => '****-TEST',
			'site_hash'           => $site_hash,
		);

		$state = array_merge( $defaults, $overrides );

		$payload_to_sign = array(
			'activation_id'       => (string) ( $state['activation_id'] ?? '' ),
			'expires_at'          => $state['expires_at'] ?? null,
			'grace_until'         => $state['grace_until'] ?? null,
			'issued_at'           => (string) ( $state['issued_at'] ?? gmdate( 'Y-m-d H:i:s', $now_utc - 60 ) ),
			'license_type'        => (string) $state['license_type'],
			'offline_ttl_seconds' => (int) $state['offline_ttl_seconds'],
			'plan'                => (string) $state['plan'],
			'provider'            => (string) $state['provider'],
			'site_hash'           => (string) $state['site_hash'],
			'status'              => (string) $state['status'],
		);

		if ( ! array_key_exists( 'attestation', $overrides ) ) {
			$canonical = LicenseSignatureVerifier::extract_canonical_payload( $payload_to_sign );
			$sig       = self::sign_payload( $payload_to_sign, $secret_bin );
			$state['attestation'] = array(
				'alg'     => 'ed25519',
				'sig'     => $sig,
				'payload' => $canonical,
			);
		}

		return $state;
	}

	/**
	 * Build a signed JSON-ready server response body array for ArchonDigital HTTP contract endpoints.
	 *
	 * @param array<string,mixed> $overrides
	 * @return array<string,mixed>
	 */
	public static function signed_archondigital_response(
		array $overrides,
		string $secret_bin,
		int $now_utc,
		?string $site_url = null
	): array {
		$site_hash = $overrides['site_hash'] ?? LicenseRepository::current_site_hash( $site_url );
		$issued_at = $overrides['issued_at'] ?? gmdate( 'Y-m-d H:i:s', $now_utc - 10 );

		$defaults = array(
			'ok'                  => true,
			'provider'            => LicenseStatus::PROVIDER_ARCHONDIGITAL,
			'checkout_channel'    => 'fluentcart',
			'status'              => LicenseStatus::ACTIVE,
			'license_type'        => LicenseStatus::TYPE_ANNUAL,
			'plan'                => LicenseStatus::PLAN_PRO_ANNUAL,
			'product_id'          => 'adab_pro_annual',
			'activation_id'       => 'act_srv_1001',
			'instance_token'      => 'inst_test_token_abcdef1234567890',
			'issued_at'           => $issued_at,
			'expires_at'          => gmdate( 'Y-m-d H:i:s', $now_utc + 86400 * 180 ),
			'grace_until'         => null,
			'offline_ttl_seconds' => EntitlementResolver::MAX_OFFLINE_TTL_SECONDS,
			'activation_used'     => 1,
			'activation_limit'    => 3,
			'key_hint'            => '****-8F3C',
			'site_hash'           => $site_hash,
		);

		$body = array_merge( $defaults, $overrides );
		if ( ! array_key_exists( 'signature', $overrides ) ) {
			$body['signature'] = self::sign_payload( $body, $secret_bin );
		}

		return $body;
	}
}
