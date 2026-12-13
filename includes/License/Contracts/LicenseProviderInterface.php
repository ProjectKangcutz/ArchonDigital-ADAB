<?php
/**
 * Contract for remote/local license provider adapters (Freemius,
 * WooCommerce License Manager, or test doubles).
 *
 * Normalized result contract returned by activate(), validate(), deactivate(),
 * and get_status():
 * - `ok` (bool): true only when the provider confirmed a valid operation.
 * - `status` (string): one of LicenseStatus::ALL_STATUSES.
 * - `license_type` (string): one of LicenseStatus::ALL_TYPES.
 * - `provider` (string): provider identifier (`$this->id()`).
 * - `plan` (string): canonical plan ID (`free`, `trial_30d`, `pro_annual`, `pro_lifetime`).
 * - `product_id` (string, optional): provider-specific product/SKU identifier.
 * - `expires_at` (?string): UTC 'Y-m-d H:i:s' or null (required for trial & annual).
 * - `issued_at` (?string, optional): UTC 'Y-m-d H:i:s'.
 * - `verified_at` (?string, optional): UTC 'Y-m-d H:i:s'.
 * - `server_issued` (bool, optional): true only when issued/verified by remote authority.
 * - `entitlements` (array|null, optional): explicit recognized feature entitlement map/list, or null for plan default.
 * - `key_hint` (string, optional): masked hint only (e.g. '****-9F2A'), never raw key or fingerprint.
 * - `error_code` (string): LicenseStatus::ERROR_* (empty when ok=true).
 * - `message` (string): safe human-readable status/error message without secrets.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\License\Contracts;

defined( 'ABSPATH' ) || exit;

interface LicenseProviderInterface {

	/**
	 * Stable lowercase machine identifier (e.g. 'freemius', 'woocommerce').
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
