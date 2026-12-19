<?php
/**
 * Stage 8 Tahap 1 Comprehensive Lifecycle & Security Test Suite:
 * - Ed25519 signature verification (`ADAB-LICENSE-V1`), host allowlist, anti-replay, anti-tamper.
 * - `SecretManager` encrypted `instance_token` (`adab_license_instance`), missing `ADAB_MASTER_KEY`
 *   honest warning (no plaintext / no WP salt fallback), and inline `Logger` secret redaction.
 * - Canonical `site_hash` (`adab-site-v1`) scheme-agnostic equivalence & clone/domain mismatch isolation.
 * - Lifecycle (`activate`, `validate`, `refresh`, `deactivate`, `deactivation_pending`),
 *   bounded offline TTL (`<= 604800s`), bounded annual grace (`<= 604800s`), revoke/suspend.
 * - Legacy WooCommerce transition isolation (read-only Free, no auto-migrate, preserved on failure).
 * - `LicenseCronScheduler` hook registration (`Plugin::boot()`), jitter bounds, transient lock,
 *   failure cooldown backoff, pre-flight guards, `DEACTIVATION_PENDING` retry, `clear_all()`.
 * - `LicensePage` banners (grace, pending deactivation, missing master key, legacy WooCommerce).
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Admin\LicensePage;
use ArchonDigital\AutoBlog\Core\Plugin;
use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Database\MigrationManager;
use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\LicenseCronScheduler;
use ArchonDigital\AutoBlog\License\LicenseManager;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseSignatureVerifier;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\License\Providers\ArchonDigitalLicenseProvider;
use ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Providers\HttpTransport;
use ArchonDigital\AutoBlog\Security\SecretManager;

require_once dirname( __DIR__ ) . '/lib/LicenseTestHelper.php';

$runner->suite( '19 Stage 8 Tahap 1 Lifecycle & Security' );

$fixed_now = 1780000000;
$clock_fn  = static function () use ( $fixed_now ): int {
	return $fixed_now;
};

$kp           = LicenseTestHelper::generate_keypair();
$kp_other     = LicenseTestHelper::generate_keypair();
$master_hex   = str_repeat( '5c', 32 );
$test_secrets = new SecretManager( $master_hex );
$no_secrets   = new SecretManager( '' );

$repo          = new LicenseRepository();
$orig_opt      = get_option( LicenseRepository::OPTION_KEY, null );
$orig_inst_opt = get_option( LicenseRepository::INSTANCE_OPTION_KEY, null );
$orig_cooldown = get_option( LicenseCronScheduler::COOLDOWN_OPTION, null );
$captured_logs = array();

Logger::set_sink(
	static function ( array $entry ) use ( &$captured_logs ) {
		$captured_logs[] = $entry;
	}
);

try {
	delete_option( LicenseRepository::OPTION_KEY );
	delete_option( LicenseRepository::INSTANCE_OPTION_KEY );
	delete_option( LicenseCronScheduler::COOLDOWN_OPTION );
	delete_transient( LicenseCronScheduler::LOCK_TRANSIENT );

	$site_hash  = LicenseRepository::current_site_hash();
	$future_utc = gmdate( 'Y-m-d H:i:s', $fixed_now + 86400 * 60 );
	$past_utc   = gmdate( 'Y-m-d H:i:s', $fixed_now - 3600 );

	// =========================================================================
	// 1. Ed25519 Signature Verification & Host Allowlist Security
	// =========================================================================
	$valid_payload = array(
		'activation_id'       => 'act_ed_101',
		'expires_at'          => $future_utc,
		'grace_until'         => null,
		'issued_at'           => gmdate( 'Y-m-d H:i:s', $fixed_now - 10 ),
		'license_type'        => LicenseStatus::TYPE_ANNUAL,
		'offline_ttl_seconds' => 604800,
		'plan'                => LicenseStatus::PLAN_PRO_ANNUAL,
		'provider'            => LicenseStatus::PROVIDER_ARCHONDIGITAL,
		'site_hash'           => $site_hash,
		'status'              => LicenseStatus::ACTIVE,
	);
	$valid_sig = LicenseTestHelper::sign_payload( $valid_payload, $kp['secret_bin'] );

	$v_ok_online = $kp['verifier']->verify_entitlement_payload( $valid_payload, $valid_sig, LicenseStatus::PROVIDER_ARCHONDIGITAL, $site_hash, $fixed_now, 'online' );
	$runner->assert( ! empty( $v_ok_online['ok'] ), 'Valid Ed25519 signature passes online verification' );

	$v_wrong_key = $kp_other['verifier']->verify_entitlement_payload( $valid_payload, $valid_sig, LicenseStatus::PROVIDER_ARCHONDIGITAL, $site_hash, $fixed_now, 'online' );
	$runner->assert( empty( $v_wrong_key['ok'] ) && $v_wrong_key['error_code'] === LicenseStatus::ERROR_INVALID_SIGNATURE, 'Signature verified with wrong public key fails closed' );

	// Tamper single field after signing.
	$tampered_plan         = $valid_payload;
	$tampered_plan['plan'] = LicenseStatus::PLAN_PRO_LIFETIME;
	$v_tampered            = $kp['verifier']->verify_entitlement_payload( $tampered_plan, $valid_sig, LicenseStatus::PROVIDER_ARCHONDIGITAL, $site_hash, $fixed_now, 'online' );
	$runner->assert( empty( $v_tampered['ok'] ) && $v_tampered['error_code'] === LicenseStatus::ERROR_INVALID_SIGNATURE, 'Tampered plan field fails Ed25519 signature verification' );

	$v_missing_sig = $kp['verifier']->verify_entitlement_payload( $valid_payload, '', LicenseStatus::PROVIDER_ARCHONDIGITAL, $site_hash, $fixed_now, 'online' );
	$runner->assert( empty( $v_missing_sig['ok'] ) && $v_missing_sig['reason'] === 'missing_signature', 'Empty signature fails closed' );

	$v_bad_b64 = $kp['verifier']->verify_entitlement_payload( $valid_payload, 'not-valid-base64-sig', LicenseStatus::PROVIDER_ARCHONDIGITAL, $site_hash, $fixed_now, 'online' );
	$runner->assert( empty( $v_bad_b64['ok'] ) && $v_bad_b64['reason'] === 'malformed_signature', 'Malformed base64 signature fails closed' );

	$v_prov_mismatch = $kp['verifier']->verify_entitlement_payload( $valid_payload, $valid_sig, LicenseStatus::PROVIDER_FREEMIUS, $site_hash, $fixed_now, 'online' );
	$runner->assert( empty( $v_prov_mismatch['ok'] ) && $v_prov_mismatch['reason'] === 'provider_mismatch', 'Provider mismatch fails closed' );

	$other_site_hash = LicenseRepository::site_hash_for_url( 'https://other-site.example/' );
	$v_hash_mismatch = $kp['verifier']->verify_entitlement_payload( $valid_payload, $valid_sig, LicenseStatus::PROVIDER_ARCHONDIGITAL, $other_site_hash, $fixed_now, 'online' );
	$runner->assert( empty( $v_hash_mismatch['ok'] ) && $v_hash_mismatch['error_code'] === LicenseStatus::ERROR_DOMAIN_MISMATCH, 'Site hash mismatch returns domain_mismatch' );

	// Replay check: issued_at 20 minutes ago is rejected in online mode, accepted in offline_cache within TTL.
	$stale_payload              = $valid_payload;
	$stale_payload['issued_at'] = gmdate( 'Y-m-d H:i:s', $fixed_now - ( LicenseSignatureVerifier::MAX_ONLINE_REPLAY_SECONDS + 120 ) );
	$stale_sig                  = LicenseTestHelper::sign_payload( $stale_payload, $kp['secret_bin'] );
	$v_replay_online            = $kp['verifier']->verify_entitlement_payload( $stale_payload, $stale_sig, LicenseStatus::PROVIDER_ARCHONDIGITAL, $site_hash, $fixed_now, 'online' );
	$runner->assert( empty( $v_replay_online['ok'] ) && $v_replay_online['reason'] === 'stale_signed_response_replay', 'Stale online response replay rejected fail-closed' );
	$v_replay_offline = $kp['verifier']->verify_entitlement_payload( $stale_payload, $stale_sig, LicenseStatus::PROVIDER_ARCHONDIGITAL, $site_hash, $fixed_now, 'offline_cache' );
	$runner->assert( ! empty( $v_replay_offline['ok'] ), 'Offline cache mode accepts previously signed payload within offline TTL' );

	// Host allowlist enforcement.
	$runner->assert_same( 'https://license.archondigital.id', ArchonDigitalLicenseProvider::validate_base_url( 'https://LICENSE.ARCHONDIGITAL.ID/', ArchonDigitalLicenseProvider::OFFICIAL_ALLOWED_HOSTS ), 'Official license host passes allowlist' );
	$runner->assert_same( 'https://api.archondigital.id', ArchonDigitalLicenseProvider::validate_base_url( 'https://api.archondigital.id:443/', ArchonDigitalLicenseProvider::OFFICIAL_ALLOWED_HOSTS ), 'Official api host passes allowlist' );
	foreach ( array(
		'http://license.archondigital.id',
		'https://127.0.0.1',
		'https://[::1]',
		'https://user:pass@license.archondigital.id',
		'https://license.archondigital.id?next=evil.com',
		'https://evil.example.com',
	) as $bad_url ) {
		$runner->assert_same( null, ArchonDigitalLicenseProvider::validate_base_url( $bad_url, ArchonDigitalLicenseProvider::OFFICIAL_ALLOWED_HOSTS ), "Disallowed server URL rejected: {$bad_url}" );
	}

	// Verify zero private signing keys exist in includes/License source files.
	$lic_it   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( ADAB_PLUGIN_DIR . 'includes/License', FilesystemIterator::SKIP_DOTS ) );
	$priv_hit = false;
	foreach ( $lic_it as $lic_file ) {
		if ( $lic_file->isFile() && substr( $lic_file->getFilename(), -4 ) === '.php' ) {
			$src = (string) file_get_contents( $lic_file->getPathname() );
			if ( strpos( $src, 'sodium_crypto_sign_detached' ) !== false || strpos( $src, 'BEGIN PRIVATE KEY' ) !== false ) {
				$priv_hit = true;
			}
		}
	}
	$runner->assert( ! $priv_hit, 'Plugin includes/License/ contains zero private signing keys or signing primitives' );

	// Isolated subprocess test for global ADAB_LICENSE_PUBLIC_KEY & ADAB_LICENSE_API_BASE_URL constants.
	$probe_out = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( dirname( __DIR__ ) . '/run.php' ) . ' --probe=license-config-public-key 2>&1' );
	$runner->assert( strpos( $probe_out, 'LICENSE_CONFIG_PUBLIC_KEY_OK=1' ) !== false, 'Subprocess probe verifies ADAB_LICENSE_PUBLIC_KEY & ADAB_LICENSE_API_BASE_URL integration' );

	// =========================================================================
	// 2. Secret Storage (Encrypted Instance Token) & Inline Log Redaction
	// =========================================================================
	$stored_ok = $repo->save_instance_token( 'inst_live_9876543210', 'act_ed_101', $site_hash, $test_secrets );
	$runner->assert( $stored_ok === true && $repo->has_encrypted_instance_token( $site_hash ), 'save_instance_token encrypts token into adab_license_instance' );
	$enc_row = get_option( LicenseRepository::INSTANCE_OPTION_KEY, array() );
	$runner->assert( is_array( $enc_row ) && ! empty( $enc_row['ciphertext'] ) && strpos( (string) wp_json_encode( $enc_row ), 'inst_live_9876543210' ) === false, 'Stored instance row contains ciphertext and ZERO plaintext token' );
	$runner->assert_same( 'inst_live_9876543210', $repo->get_instance_token( $site_hash, $test_secrets ), 'get_instance_token decrypts accurately for matching site_hash' );
	$runner->assert_same( null, $repo->get_instance_token( $other_site_hash, $test_secrets ), 'get_instance_token fails closed on mismatched site_hash' );

	// Tamper ciphertext -> decryption fails closed cleanly.
	$tampered_row               = $enc_row;
	$tampered_row['ciphertext'] = base64_encode( str_repeat( "\xff", 32 ) );
	update_option( LicenseRepository::INSTANCE_OPTION_KEY, $tampered_row, false );
	$runner->assert_same( null, $repo->get_instance_token( $site_hash, $test_secrets ), 'Tampered encrypted instance_token fails closed to null' );
	$repo->clear_instance_token();

	// Inline log scrubbing across tokens, Bearer headers, license keys, JWTs.
	$scrub_res = Logger::scrub(
		array(
			'msg'     => 'Authorization: Bearer sk_live_abc123456789 token=inst_raw_secret_xyz key: ADAB-PRO-1122-3344 jwt=eyJhbGciOiJFZERTQSJ9.eyJzdWIiOiIxMjMifQ.sigvalue123',
			'nested'  => array(
				'instance_token' => 'inst_nested_token',
				'plain_msg'      => 'Failed for IDWC-9988-7766-5544 and cs_1234567890abcdef',
			),
		)
	);
	$scrub_json = (string) wp_json_encode( $scrub_res );
	$runner->assert(
		strpos( $scrub_json, 'sk_live_abc123456789' ) === false
			&& strpos( $scrub_json, 'inst_raw_secret_xyz' ) === false
			&& strpos( $scrub_json, 'ADAB-PRO-1122-3344' ) === false
			&& strpos( $scrub_json, 'eyJhbGciOiJFZERTQSJ9' ) === false
			&& strpos( $scrub_json, 'inst_nested_token' ) === false
			&& strpos( $scrub_json, 'IDWC-9988-7766-5544' ) === false
			&& strpos( $scrub_json, 'cs_1234567890abcdef' ) === false,
		'Logger::scrub() redacts all inline tokens, license keys, Bearer headers, and JWTs'
	);

	// Logger::log() redacts inline tokens inside $message string itself.
	$captured_before = count( $captured_logs );
	Logger::info( 'license', 'Debug token inst_inline_leak_556677 and ADAB-INLINE-8899-0011 failed' );
	$last_log_msg = (string) ( $captured_logs[ $captured_before ]['message'] ?? '' );
	$runner->assert(
		strpos( $last_log_msg, 'inst_inline_leak_556677' ) === false
			&& strpos( $last_log_msg, 'ADAB-INLINE-8899-0011' ) === false,
		'Logger::log() scrubs inline tokens and license keys inside log message strings'
	);

	// Regression: variable-segment license keys & arbitrary inst_* tokens scrub cleanly without corrupting safe identifiers.
	$scrub_reg = Logger::scrub(
		array(
			'safe_slug'   => 'adab-license-key-input adab-pro-annual network_error ADAB_MASTER_KEY',
			'mixed_secrets' => 'Keys ADAB-CRON-1111 WC-PRO-1111-2222 ADAB-ID-7788-LIVE token inst_secret_123',
		)
	);
	$runner->assert_same(
		'adab-license-key-input adab-pro-annual network_error ADAB_MASTER_KEY',
		$scrub_reg['safe_slug'],
		'Logger::scrub() preserves safe kebab-case slugs and config identifiers'
	);
	$runner->assert(
		strpos( $scrub_reg['mixed_secrets'], 'ADAB-CRON-1111' ) === false
			&& strpos( $scrub_reg['mixed_secrets'], 'WC-PRO-1111-2222' ) === false
			&& strpos( $scrub_reg['mixed_secrets'], 'ADAB-ID-7788-LIVE' ) === false
			&& strpos( $scrub_reg['mixed_secrets'], 'inst_secret_123' ) === false,
		'Logger::scrub() redacts variable-segment license keys and inst_* tokens'
	);

	// =========================================================================
	// 3. Canonical Site Hash Normalization & Clone Mismatch Protection
	// =========================================================================
	$h_https  = LicenseRepository::site_hash_for_url( 'https://Example.COM/' );
	$h_http   = LicenseRepository::site_hash_for_url( 'http://example.com:80' );
	$h_443    = LicenseRepository::site_hash_for_url( 'https://example.com:443///?utm=1#top' );
	$h_sub    = LicenseRepository::site_hash_for_url( 'https://example.com/subsite/' );
	$h_port   = LicenseRepository::site_hash_for_url( 'https://example.com:8443/' );
	$runner->assert_same( $h_https, $h_http, 'Canonical site_hash matches across HTTP and HTTPS (SSL friendly)' );
	$runner->assert_same( $h_https, $h_443, 'Canonical site_hash normalizes uppercase host, port 443, trailing slashes, and query/fragment' );
	$runner->assert( $h_https !== $h_sub, 'Canonical site_hash distinguishes subdirectory multisite/path installs' );
	$runner->assert( $h_https !== $h_port, 'Canonical site_hash preserves non-default ports like :8443' );

	// Clone simulation: state belongs to current site, evaluated against cloned domain URL -> fails closed.
	$signed_curr = LicenseTestHelper::signed_archondigital_state(
		array( 'expires_at' => $future_utc ),
		$kp['secret_bin'],
		$fixed_now
	);
	$clone_eval = EntitlementResolver::for_testing( $signed_curr, $fixed_now, $kp['verifier'], 'https://cloned-staging.example/' )->resolve();
	$runner->assert( ! $clone_eval['is_premium'] && $clone_eval['reason'] === 'domain_mismatch', 'Cloned domain evaluation fails closed with domain_mismatch' );

	// =========================================================================
	// 4. Lifecycle: Missing ADAB_MASTER_KEY Warning, Online Flow, Offline TTL,
	//    Bounded Grace, Forged Response Immunity, Revoke, & Deactivation Pending
	// =========================================================================
	$repo->clear( true );
	$http_calls = array();
	$scenario   = 'ok_activate';

	$mock_http = new HttpTransport(
		static function ( string $url, array $args ) use ( &$http_calls, &$scenario, $kp, $fixed_now, $future_utc, $past_utc, $site_hash ) {
			$http_calls[] = array( 'url' => $url, 'headers' => $args['headers'] ?? array() );

			if ( $scenario === 'network_error' ) {
				return new \WP_Error( 'http_request_timed_out', 'Connection timed out' );
			}
			if ( $scenario === 'server_503' ) {
				return array( 'response' => array( 'code' => 503 ), 'body' => '{"ok":false}' );
			}
			if ( $scenario === 'forged_sig' ) {
				$body              = LicenseTestHelper::signed_archondigital_response( array( 'plan' => LicenseStatus::PLAN_PRO_LIFETIME ), $kp['secret_bin'], $fixed_now, null );
				$body['signature'] = base64_encode( str_repeat( "\xaa", 64 ) );
				return array( 'response' => array( 'code' => 200 ), 'body' => (string) wp_json_encode( $body ) );
			}
			if ( $scenario === 'revoked' ) {
				return array(
					'response' => array( 'code' => 403 ),
					'body'     => (string) wp_json_encode( array( 'ok' => false, 'status' => 'revoked', 'error_code' => 'revoked_license' ) ),
				);
			}
			if ( $scenario === 'deact_ok' ) {
				return array( 'response' => array( 'code' => 200 ), 'body' => (string) wp_json_encode( array( 'ok' => true, 'deactivated' => true ) ) );
			}

			$body = LicenseTestHelper::signed_archondigital_response(
				array(
					'checkout_channel' => 'fluentcart',
					'activation_id'    => 'act_lifecycle_01',
					'instance_token'   => 'inst_lifecycle_secret_01',
					'expires_at'       => $future_utc,
					'site_hash'        => $site_hash,
				),
				$kp['secret_bin'],
				$fixed_now
			);
			return array( 'response' => array( 'code' => 200 ), 'body' => (string) wp_json_encode( $body ) );
		}
	);

	$ad_provider = new ArchonDigitalLicenseProvider(
		$mock_http,
		$kp['verifier'],
		'https://license.archondigital.id',
		array( 'license.archondigital.id' ),
		$clock_fn
	);
	$resolver = EntitlementResolver::for_testing_with_repository( $repo, $clock_fn, $kp['verifier'] );

	// 4a. Activation WITHOUT ADAB_MASTER_KEY stores ZERO plaintext token & reports honest warning.
	$mgr_no_key = new LicenseManager( $repo, array( $ad_provider ), $resolver, $clock_fn, $no_secrets );
	$res_no_key = $mgr_no_key->activate( LicenseStatus::PROVIDER_ARCHONDIGITAL, array( 'license_key' => 'ADAB-FC-1111-2222' ) );
	$runner->assert(
		! empty( $res_no_key['ok'] )
			&& ! empty( $res_no_key['token_storage_warning'] )
			&& $res_no_key['warning_code'] === LicenseStatus::ERROR_MASTER_KEY_UNAVAILABLE
			&& $res_no_key['background_validation_active'] === false,
		'Activation without ADAB_MASTER_KEY surfaces token_storage_warning & inactive background validation'
	);
	$runner->assert( get_option( LicenseRepository::INSTANCE_OPTION_KEY, null ) === null, 'Missing ADAB_MASTER_KEY stores ZERO instance token (no plaintext/WP salt fallback)' );

	// 4b. Activation WITH ADAB_MASTER_KEY encrypts instance_token & activates background validation.
	$mgr      = new LicenseManager( $repo, array( $ad_provider ), $resolver, $clock_fn, $test_secrets );
	$res_ok   = $mgr->activate( LicenseStatus::PROVIDER_ARCHONDIGITAL, array( 'license_key' => 'ADAB-FC-1111-2222' ) );
	$runner->assert(
		! empty( $res_ok['ok'] )
			&& empty( $res_ok['token_storage_warning'] )
			&& $res_ok['background_validation_active'] === true
			&& $mgr->is_background_validation_active() === true,
		'Activation with ADAB_MASTER_KEY encrypts token and enables background validation'
	);

	// 4c. Validate & refresh send Bearer instance_token.
	$http_calls = array();
	$val_res    = $mgr->validate();
	$ref_res    = $mgr->refresh_status();
	$runner->assert( ! empty( $val_res['ok'] ) && ! empty( $ref_res['ok'] ), 'validate() and refresh_status() succeed with hydrated encrypted instance_token' );
	$runner->assert(
		count( $http_calls ) === 2
			&& ( $http_calls[0]['headers']['Authorization'] ?? '' ) === 'Bearer inst_lifecycle_secret_01'
			&& ( $http_calls[1]['headers']['Authorization'] ?? '' ) === 'Bearer inst_lifecycle_secret_01',
		'validate() and refresh_status() authenticate with decrypted Bearer instance_token'
	);

	// 4d. Network timeout & forged signature preserve valid offline state without elevating or breaking.
	$scenario  = 'network_error';
	$net_res   = $mgr->validate();
	$runner->assert( empty( $net_res['ok'] ) && $net_res['error_code'] === LicenseStatus::ERROR_NETWORK && ! empty( $net_res['entitlement']['is_premium'] ), 'Network outage during validate() preserves valid offline entitlement within TTL' );

	$scenario  = 'forged_sig';
	$forg_res  = $mgr->refresh_status();
	$runner->assert(
		empty( $forg_res['ok'] )
			&& $forg_res['error_code'] === LicenseStatus::ERROR_INVALID_SIGNATURE
			&& ( $repo->get()['plan'] ?? '' ) === LicenseStatus::PLAN_PRO_ANNUAL,
		'Forged signature on refresh_status() is rejected without overwriting valid stored state'
	);

	// 4e. Bounded Offline TTL: within 7d -> active; past 7d -> revoked Free even with future expires_at.
	$state_now  = $repo->get();
	$eval_6d    = EntitlementResolver::for_testing( $state_now, $fixed_now + ( 6 * 86400 ), $kp['verifier'] )->resolve();
	$eval_8d    = EntitlementResolver::for_testing( $state_now, $fixed_now + ( 8 * 86400 ), $kp['verifier'] )->resolve();
	$runner->assert( ! empty( $eval_6d['is_premium'] ), 'Offline entitlement remains valid within 7-day offline TTL' );
	$runner->assert( empty( $eval_8d['is_premium'] ) && $eval_8d['reason'] === 'offline_cache_expired', 'Offline entitlement fails closed past 7-day offline TTL cap' );

	// 4f. Bounded Annual Grace Period: server claims +30d grace_until, plugin enforces hard cap expires_at + 604800s.
	$grace_state = LicenseTestHelper::signed_archondigital_state(
		array(
			'status'              => LicenseStatus::ACTIVE,
			'license_type'        => LicenseStatus::TYPE_ANNUAL,
			'plan'                => LicenseStatus::PLAN_PRO_ANNUAL,
			'expires_at'          => gmdate( 'Y-m-d H:i:s', $fixed_now - 3600 ),
			'grace_until'         => gmdate( 'Y-m-d H:i:s', $fixed_now + 30 * 86400 ), // Excessive 30-day claim.
			'verified_at'         => gmdate( 'Y-m-d H:i:s', $fixed_now ),
			'offline_ttl_seconds' => 604800,
		),
		$kp['secret_bin'],
		$fixed_now
	);
	$grace_inside = EntitlementResolver::for_testing( $grace_state, $fixed_now + ( 2 * 86400 ), $kp['verifier'] )->resolve();
	$grace_beyond = EntitlementResolver::for_testing( $grace_state, $fixed_now + ( 8 * 86400 ), $kp['verifier'] )->resolve();
	$runner->assert( ! empty( $grace_inside['is_premium'] ) && $grace_inside['status'] === LicenseStatus::GRACE, 'Expired annual within 7-day grace window resolves to GRACE (Premium)' );
	$runner->assert( empty( $grace_beyond['is_premium'] ) && $grace_beyond['status'] === LicenseStatus::EXPIRED, 'Annual license past capped 7-day grace limit reverts to EXPIRED (Free) even if server sent +30d grace_until' );

	// 4g. Clone site_hash blocks validate() before sending old site's Bearer token.
	$http_calls = array();
	$scenario   = 'ok_activate';
	$mgr_clone  = new LicenseManager( $repo, array( $ad_provider ), null, $clock_fn, $test_secrets, 'https://cloned-site.example/' );
	$clone_val  = $mgr_clone->validate();
	$runner->assert( empty( $clone_val['ok'] ) && $clone_val['error_code'] === LicenseStatus::ERROR_DOMAIN_MISMATCH && empty( $http_calls ), 'Cloned domain validate() blocks with domain_mismatch without transmitting old site instance_token' );

	// 4h. Revoked response clears encrypted instance_token & revokes Premium immediately.
	$scenario = 'revoked';
	$rev_res  = $mgr->validate();
	$runner->assert(
		empty( $rev_res['ok'] )
			&& $rev_res['status'] === LicenseStatus::REVOKED
			&& empty( $rev_res['entitlement']['is_premium'] )
			&& ! $repo->has_encrypted_instance_token(),
		'Revoked license response revokes Premium immediately and clears encrypted instance_token'
	);

	// 4i. Deactivate during network outage -> `deactivation_pending`, revokes local Premium, keeps encrypted token,
	//     then subsequent validate() automatically retries deactivation and finishes cleanly (`DEACTIVATED`).
	$scenario = 'ok_activate';
	$mgr->activate( LicenseStatus::PROVIDER_ARCHONDIGITAL, array( 'license_key' => 'ADAB-FC-1111-2222' ) );
	$scenario  = 'network_error';
	$pend_res  = $mgr->deactivate();
	$runner->assert(
		empty( $pend_res['ok'] )
			&& $pend_res['status'] === LicenseStatus::DEACTIVATION_PENDING
			&& empty( $pend_res['entitlement']['is_premium'] )
			&& $repo->has_encrypted_instance_token(),
		'Offline deactivate() enters deactivation_pending, disables local Premium immediately, and preserves encrypted token for retry'
	);
	$scenario  = 'deact_ok';
	$retry_res = $mgr->validate();
	$runner->assert(
		! empty( $retry_res['ok'] )
			&& $retry_res['status'] === LicenseStatus::DEACTIVATED
			&& ! $repo->has_encrypted_instance_token(),
		'validate() on deactivation_pending retries server deactivation and clears token cleanly'
	);

	// =========================================================================
	// 5. Legacy WooCommerce Transition Isolation
	// =========================================================================
	$legacy_wc_opt = array(
		'provider'     => LicenseStatus::PROVIDER_WOOCOMMERCE,
		'status'       => LicenseStatus::ACTIVE,
		'license_type' => LicenseStatus::TYPE_ANNUAL,
		'plan'         => LicenseStatus::PLAN_PRO_ANNUAL,
		'product_id'   => '501',
		'key_hint'     => '****-OLD1',
		'expires_at'   => $future_utc,
		'site_hash'    => $site_hash,
	);
	$repo->save( $legacy_wc_opt );
	$saved_legacy = $repo->get();
	$runner->assert_same( LicenseStatus::PROVIDER_WOOCOMMERCE, $saved_legacy['provider'], 'Legacy WooCommerce provider string is preserved without auto-migrating to archondigital' );

	$legacy_ent = $resolver->resolve();
	$runner->assert( empty( $legacy_ent['is_premium'] ) && $legacy_ent['reason'] === 'legacy_woocommerce_requires_reclaim', 'Legacy WooCommerce record stays Free and requires explicit re-claim' );

	// Failed ArchonDigital claim preserves legacy WooCommerce record untouched.
	$scenario     = 'network_error';
	$fail_reclaim = $mgr->switch_provider( LicenseStatus::PROVIDER_ARCHONDIGITAL, array( 'license_key' => 'ADAB-NEW-9999' ) );
	$runner->assert( empty( $fail_reclaim['ok'] ) && $repo->get()['provider'] === LicenseStatus::PROVIDER_WOOCOMMERCE && $repo->get()['key_hint'] === '****-OLD1', 'Failed re-claim preserves legacy WooCommerce record intact' );

	// Verified ArchonDigital claim transitions cleanly and keeps non-secret legacy summary.
	$scenario   = 'ok_activate';
	$ok_reclaim = $mgr->switch_provider( LicenseStatus::PROVIDER_ARCHONDIGITAL, array( 'license_key' => 'ADAB-NEW-9999' ) );
	$after_rec  = $repo->get();
	$runner->assert(
		! empty( $ok_reclaim['ok'] )
			&& $after_rec['provider'] === LicenseStatus::PROVIDER_ARCHONDIGITAL
			&& ! empty( $ok_reclaim['entitlement']['is_premium'] )
			&& is_array( $after_rec['legacy_woocommerce'] )
			&& ( $after_rec['legacy_woocommerce']['key_hint'] ?? '' ) === '****-OLD1',
		'Verified ArchonDigital claim succeeds and preserves non-secret legacy_woocommerce summary'
	);

	// =========================================================================
	// 6. LicenseCronScheduler Hooks, Jitter, Lock, Cooldown Backoff, Pre-Flight
	// =========================================================================
	$runner->assert( has_action( LicenseCronScheduler::CRON_HOOK, array( LicenseCronScheduler::class, 'handle_cron' ) ) !== false, 'Plugin::boot() / LicenseCronScheduler::register() hooks cron action unconditionally (outside is_admin)' );

	$jitter_ok = true;
	for ( $j = 0; $j < 15; $j++ ) {
		$jv = LicenseCronScheduler::compute_jitter_seconds();
		if ( $jv < LicenseCronScheduler::JITTER_MIN_SEC || $jv > LicenseCronScheduler::JITTER_MAX_SEC ) {
			$jitter_ok = false;
			break;
		}
	}
	$runner->assert( $jitter_ok, 'Cron jitter stays strictly within [60, 900] seconds' );

	// Lock skips concurrent execution cleanly.
	set_transient( LicenseCronScheduler::LOCK_TRANSIENT, $fixed_now + 60, 60 );
	$cron_locked = LicenseCronScheduler::run_sync( $mgr, $repo, $test_secrets, $clock_fn );
	$runner->assert_same( 'skipped_locked', $cron_locked['outcome'], 'LicenseCronScheduler skips run when transient lock is held' );
	delete_transient( LicenseCronScheduler::LOCK_TRANSIENT );

	// Pre-flight guard: missing ADAB_MASTER_KEY skips HTTP request cleanly.
	$http_calls = array();
	$cron_nokey = LicenseCronScheduler::run_sync( $mgr, $repo, $no_secrets, $clock_fn );
	$runner->assert(
		$cron_nokey['outcome'] === 'skipped_master_key_unavailable' && empty( $http_calls ),
		'LicenseCronScheduler skips remote HTTP call when ADAB_MASTER_KEY is unavailable'
	);

	// Pre-flight guard: missing encrypted instance token skips HTTP request cleanly.
	$repo->clear_instance_token();
	$http_calls   = array();
	$cron_notoken = LicenseCronScheduler::run_sync( $mgr, $repo, $test_secrets, $clock_fn );
	$runner->assert(
		$cron_notoken['outcome'] === 'skipped_missing_token' && empty( $http_calls ),
		'LicenseCronScheduler skips remote HTTP call when encrypted instance_token is missing'
	);

	// Failure cooldown backoff: network error triggers cooldown -> subsequent run skips without HTTP -> after cooldown recovers.
	$scenario = 'ok_activate';
	$mgr->activate( LicenseStatus::PROVIDER_ARCHONDIGITAL, array( 'license_key' => 'ADAB-CRON-1111' ) );
	$scenario    = 'network_error';
	$cron_fail   = LicenseCronScheduler::run_sync( $mgr, $repo, $test_secrets, $clock_fn );
	$runner->assert_same( 'deferred_with_backoff', $cron_fail['outcome'], 'Cron network failure records cooldown backoff' );

	$http_calls    = array();
	$cron_cooldown = LicenseCronScheduler::run_sync( $mgr, $repo, $test_secrets, static function () use ( $fixed_now ): int { return $fixed_now + 60; } );
	$runner->assert( $cron_cooldown['outcome'] === 'skipped_cooldown' && empty( $http_calls ), 'Cron skips remote HTTP calls while in cooldown backoff' );

	$scenario  = 'ok_activate';
	$cron_rec  = LicenseCronScheduler::run_sync( $mgr, $repo, $test_secrets, static function () use ( $fixed_now ): int { return $fixed_now + LicenseCronScheduler::MAX_BACKOFF_SEC + 10; } );
	$runner->assert_same( 'validated', $cron_rec['outcome'], 'Cron resumes normal validation cleanly once cooldown expires' );

	// Cron automatically retries `deactivation_pending` and releases slot when server recovers.
	$scenario = 'network_error';
	$mgr->deactivate();
	$runner->assert_same( LicenseStatus::DEACTIVATION_PENDING, $repo->get()['status'], 'Setup deactivation_pending for cron retry' );
	LicenseCronScheduler::clear_cooldown();
	$scenario   = 'deact_ok';
	$cron_deact = LicenseCronScheduler::run_sync( $mgr, $repo, $test_secrets, $clock_fn );
	$runner->assert(
		$cron_deact['outcome'] === 'deactivation_retried'
			&& $cron_deact['ok'] === true
			&& $repo->get()['status'] === LicenseStatus::DEACTIVATED,
		'Cron automatically retries deactivation_pending and transitions to DEACTIVATED'
	);

	if ( ! LicenseCronScheduler::is_wp_cron_disabled() ) {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( LicenseCronScheduler::CRON_HOOK );
		}
		LicenseCronScheduler::ensure_scheduled( true, $fixed_now );
		$next_cron = wp_next_scheduled( LicenseCronScheduler::CRON_HOOK );
		$runner->assert( is_int( $next_cron ) && $next_cron >= ( $fixed_now + 60 ) && $next_cron <= ( $fixed_now + 900 ), 'ensure_scheduled() schedules adab_license_sync_cron with bounded jitter' );
		Plugin::deactivate();
		$runner->assert( wp_next_scheduled( LicenseCronScheduler::CRON_HOOK ) === false, 'Plugin::deactivate() clears adab_license_sync_cron schedule' );
	} else {
		LicenseCronScheduler::clear_all();
		$runner->assert( ! LicenseCronScheduler::is_in_cooldown( $fixed_now ), 'LicenseCronScheduler::clear_all() clears cooldown & lock cleanly' );
	}

	// =========================================================================
	// 7. LicensePage Banners (Grace, Deactivation Pending, Legacy WooCommerce)
	// =========================================================================
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
	if ( $admins ) {
		wp_set_current_user( $admins[0]->ID );

		// Grace banner + legacy WC banner + active AD state.
		$grace_with_legacy                        = $grace_state;
		$grace_with_legacy['legacy_woocommerce']  = LicenseRepository::build_legacy_woocommerce_summary( $legacy_wc_opt, gmdate( 'Y-m-d H:i:s', $fixed_now ) );
		$repo->save( $grace_with_legacy );
		$repo->save_instance_token( 'inst_ui_secret_xyz', 'act_test_001', $site_hash, $test_secrets );

		ob_start();
		LicensePage::render_with_dependencies( new FreemiusLicenseProvider(), $ad_provider, $fixed_now + 3600, $test_secrets, $kp['verifier'] );
		$html_grace = ob_get_clean();

		$runner->assert( strpos( $html_grace, 'License Grace Period Active' ) !== false, 'LicensePage renders Grace Period warning banner' );
		$runner->assert( strpos( $html_grace, 'Legacy WooCommerce LMFWC License Preserved' ) !== false, 'LicensePage renders preserved legacy WooCommerce warning banner' );
		$runner->assert( strpos( $html_grace, 'inst_ui_secret_xyz' ) === false, 'LicensePage never renders raw instance_token in HTML' );

		// Deactivation pending banner + Retry Deactivation button label.
		$repo->save(
			array(
				'provider'      => LicenseStatus::PROVIDER_ARCHONDIGITAL,
				'status'        => LicenseStatus::DEACTIVATION_PENDING,
				'license_type'  => LicenseStatus::TYPE_ANNUAL,
				'plan'          => LicenseStatus::PLAN_PRO_ANNUAL,
				'activation_id' => 'act_ui_pending',
				'site_hash'     => $site_hash,
			)
		);
		ob_start();
		LicensePage::render_with_dependencies( new FreemiusLicenseProvider(), $ad_provider, $fixed_now, $test_secrets, $kp['verifier'], null, null, \ArchonDigital\AutoBlog\License\UpdateGuard::CHANNEL_INDONESIA_PRO );
		$html_pend = ob_get_clean();
		$runner->assert(
			strpos( $html_pend, 'Server Deactivation Pending' ) !== false
				&& strpos( $html_pend, 'Retry Deactivation' ) !== false,
			'LicensePage renders Server Deactivation Pending warning and Retry Deactivation button'
		);
	}

	// Stage 1-7 DB schema non-regression assertion.
	$runner->assert_same( 7, MigrationManager::TARGET_VERSION, 'MigrationManager::TARGET_VERSION unchanged at 7' );
	$runner->assert_same( 12, count( Database::TABLES ), 'Database::TABLES count unchanged at 12' );
} finally {
	wp_set_current_user( 0 );
	Logger::set_sink( null );
	LicenseCronScheduler::clear_all();
	$repo->clear_instance_token();
	if ( $orig_opt !== null ) {
		update_option( LicenseRepository::OPTION_KEY, $orig_opt, false );
	} else {
		delete_option( LicenseRepository::OPTION_KEY );
	}
	if ( $orig_inst_opt !== null ) {
		update_option( LicenseRepository::INSTANCE_OPTION_KEY, $orig_inst_opt, false );
	} else {
		delete_option( LicenseRepository::INSTANCE_OPTION_KEY );
	}
	if ( $orig_cooldown !== null ) {
		update_option( LicenseCronScheduler::COOLDOWN_OPTION, $orig_cooldown, false );
	} else {
		delete_option( LicenseCronScheduler::COOLDOWN_OPTION );
	}
}
