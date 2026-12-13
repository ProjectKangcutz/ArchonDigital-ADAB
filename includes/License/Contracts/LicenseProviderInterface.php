<?php
/**
 * Contract for remote/local license provider adapters (Freemius,
 * ArchonDigital License Server, or test doubles).
 *
 * Stage 8A defines the contract only; full provider SDKs, payment flows,
 * webhooks, and License Server REST integrations are deferred to later stages.
 *
 * Normalized result contract returned by activate(), validate(), deactivate(),
 * and get_status():
 * - `ok` (bool): true only when the provider confirmed a valid operation.
 * - `status` (string): one of LicenseStatus::ALL_STATUSES.
 * - `license_type` (string): one of LicenseStatus::ALL_TYPES.
 * - `provider` (string): provider identifier (`$this->id()`).
 * - `plan` (string): provider-specific plan slug (never assumed identical across providers).
 * - `product_id` (string, optional): provider-specific product/SKU identifier.
 * - `expires_at` (?string): UTC 'Y-m-d H:i:s' or null (required for trial & annual).
 * - `issued_at` (?string, optional): UTC 'Y-m-d H:i:s'.
 * - `verified_at` (?string, optional): UTC 'Y-m-d H:i:s'.
 * - `server_issued` (bool, optional): true only when issued/verified by remote authority.
 * - `entitlements` (array, optional): explicit recognized feature entitlement map/list.
 * - `key_hint` (string, optional): masked hint only (e.g. 'ADAB-****-9F2A'), never raw key.
 * - `key_fingerprint` (string, optional): 64-char SHA-256 fingerprint only, never raw key.
 * - `error_code` (string): LicenseStatus::ERROR_* (empty when ok=true).
 * - `message` (string): safe human-readable status/error message without secrets.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License\Contracts;

defined( 'ABSPATH' ) || exit;

interface LicenseProviderInterface {

	/**
	 * Stable lowercase machine identifier (e.g. 'freemius', 'archondigital').
	 */
	public function id(): string;

	/**
	 * Human-readable provider display name.
	 */
	public function label(): string;

	/**
	 * Activate a license or server-issued trial with this provider.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function activate( array $payload ): array;

	/**
	 * Re-validate an existing license/trial entitlement with the provider.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function validate( array $payload = array() ): array;

	/**
	 * Deactivate the active license for this site.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function deactivate( array $payload = array() ): array;

	/**
	 * Query current normalized license status from the provider.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function get_status( array $payload = array() ): array;
}
