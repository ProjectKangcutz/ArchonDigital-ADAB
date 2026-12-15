<?php
/**
 * Stage 8C-3C.1: FreemiusBootstrap & single SDK initialization test suite.
 *
 * Covers:
 * 1. Global `ada_fs()` availability and non-admin bootstrap execution before `Plugin::boot()`.
 * 2. Official Freemius SDK 2.13.5 `sdk_config()` shape for `wp_org_free` vs `global_pro`,
 *    and null isolation for `indonesia_pro` / missing / invalid public keys.
 * 3. Fail-closed runtime behavior on missing/invalid `ADAB_FREEMIUS_PUBLIC_KEY` and
 *    missing `vendor/freemius/start.php`, without firing `ada_fs_loaded`.
 * 4. Strict single `fs_dynamic_init()` invocation, singleton identity (`ada_fs()` & `$ada_fs`),
 *    single `ada_fs_loaded` firing, `Plugin::boot()` non-duplication, and zero trial triggers.
 * 5. `indonesia_pro` isolation, exception/non-object fail-closed handling, and key log safety.
 * 6. CLI-test guard enforcement (`\LogicException` when `ADAB_RUNNING_TESTS` is absent).
 * 7. Optional real Freemius SDK 2.13.5 integration probe when SDK path is provided/present.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\License\FreemiusBootstrap;
use ArchonDigital\AutoBlog\License\UpdateGuard;

$runner->suite( '20 FreemiusBootstrap (Stage 8C-3C.1)' );

$plugin_dir = dirname( __DIR__, 2 );

try {
	// 1. Live WordPress boot context verification (non-admin CLI load ran archondigital-autoblog.php).
	$runner->assert( function_exists( 'ada_fs' ), 'Global ada_fs() helper is defined after plugin boot' );
	$runner->assert( ! is_admin(), 'Test runner executes in non-admin context (!is_admin())' );
	$runner->assert( FreemiusBootstrap::is_initialized(), 'FreemiusBootstrap::boot() executed during plugin load outside is_admin()' );

	// 2. Static source ordering & security invariants (Stage 8C-3C.1 strict scope).
	$entry_src = (string) file_get_contents( $plugin_dir . '/archondigital-autoblog.php' );
	$bs_pos    = strpos( $entry_src, 'FreemiusBootstrap::boot()' );
	$plug_pos  = strpos( $entry_src, 'Plugin::boot()' );
	$runner->assert(
		$bs_pos !== false && $plug_pos !== false && $bs_pos < $plug_pos,
		'archondigital-autoblog.php runs FreemiusBootstrap::boot() before Plugin::boot()'
	);
	$runner->assert(
		strpos( $entry_src, 'is_admin()' ) === false,
		'archondigital-autoblog.php does not wrap FreemiusBootstrap::boot() inside is_admin()'
	);

	$bs_src = (string) file_get_contents( $plugin_dir . '/includes/License/FreemiusBootstrap.php' );
	$runner->assert(
		strpos( $bs_src, 'secret_key' ) === false
			&& strpos( $bs_src, '->start_trial' ) === false
			&& strpos( $bs_src, 'delete_account_event' ) === false
			&& strpos( $bs_src, 'wp_org_gatekeeper' ) === false,
		'FreemiusBootstrap.php contains zero secret_key, start_trial(), delete_account_event(), or wp_org_gatekeeper'
	);

	// 3. Channel-aware sdk_config() contract.
	$cfg_free = FreemiusBootstrap::sdk_config( UpdateGuard::CHANNEL_WP_ORG_FREE, 'pk_test_1234567890abcdef' );
	$runner->assert( is_array( $cfg_free ), 'sdk_config() returns array for wp_org_free with valid public key' );
	if ( is_array( $cfg_free ) ) {
		$runner->assert_same( '49149', $cfg_free['id'] ?? null, 'sdk_config() id is 49149' );
		$runner->assert_same( 'archon-digital-autoblog', $cfg_free['slug'] ?? null, 'sdk_config() slug is archon-digital-autoblog' );
		$runner->assert_same( 'plugin', $cfg_free['type'] ?? null, 'sdk_config() type is plugin' );
		$runner->assert_same( 'pk_test_1234567890abcdef', $cfg_free['public_key'] ?? null, 'sdk_config() preserves validated public_key' );
		$runner->assert_same( false, $cfg_free['is_premium'] ?? null, 'wp_org_free sets is_premium => false' );
		$runner->assert_same( 'Premium', $cfg_free['premium_suffix'] ?? null, 'sdk_config() sets premium_suffix => Premium' );
		$runner->assert_same( true, $cfg_free['has_premium_version'] ?? null, 'sdk_config() sets has_premium_version => true' );
		$runner->assert_same( false, $cfg_free['has_addons'] ?? null, 'sdk_config() sets has_addons => false' );
		$runner->assert_same( true, $cfg_free['has_paid_plans'] ?? null, 'sdk_config() sets has_paid_plans => true' );
		$runner->assert_same( true, $cfg_free['is_org_compliant'] ?? null, 'sdk_config() sets is_org_compliant => true' );
		$runner->assert_same(
			array( 'days' => 30, 'is_require_payment' => false ),
			$cfg_free['trial'] ?? null,
			'sdk_config() configures 30-day cardless native trial metadata'
		);
		$runner->assert_same(
			array( 'slug' => 'archondigital-autoblog', 'support' => false ),
			$cfg_free['menu'] ?? null,
			'sdk_config() sets menu.slug => archondigital-autoblog and menu.support => false'
		);
		$runner->assert( ! array_key_exists( 'secret_key', $cfg_free ), 'sdk_config() never includes secret_key on wp_org_free' );
	}

	$cfg_pro = FreemiusBootstrap::sdk_config( UpdateGuard::CHANNEL_GLOBAL_PRO, 'pk_test_1234567890abcdef' );
	$runner->assert(
		is_array( $cfg_pro )
			&& ( $cfg_pro['is_premium'] ?? null ) === true
			&& ! array_key_exists( 'secret_key', $cfg_pro ),
		'global_pro sets is_premium => true and never includes secret_key'
	);

	$runner->assert_same(
		null,
		FreemiusBootstrap::sdk_config( UpdateGuard::CHANNEL_INDONESIA_PRO, 'pk_test_1234567890abcdef' ),
		'sdk_config() returns null for indonesia_pro'
	);
	$runner->assert_same(
		null,
		FreemiusBootstrap::sdk_config( UpdateGuard::CHANNEL_WP_ORG_FREE, '' ),
		'sdk_config() returns null when public key is empty'
	);
	foreach ( array( 'sk_live_1234567890abcdef', 'pk_short', 'invalid key with spaces' ) as $bad_pk ) {
		$runner->assert_same(
			null,
			FreemiusBootstrap::sdk_config( UpdateGuard::CHANNEL_WP_ORG_FREE, $bad_pk ),
			"sdk_config() rejects malformed public key: {$bad_pk}"
		);
	}

	// 4. Fail-closed runtime boot paths (in-process via boot_for_testing).
	$loaded_events = 0;
	$loaded_cb     = static function () use ( &$loaded_events ): void {
		$loaded_events++;
	};
	add_action( FreemiusBootstrap::LOADED_ACTION, $loaded_cb );

	// 4a. Missing public key fails closed without calling fs_dynamic_init() or firing ada_fs_loaded.
	$res_no_pk = FreemiusBootstrap::boot_for_testing( UpdateGuard::CHANNEL_WP_ORG_FREE, '' );
	$runner->assert(
		$res_no_pk === null
			&& ada_fs() === null
			&& FreemiusBootstrap::init_count() === 0
			&& FreemiusBootstrap::unavailable_reason() === 'public_key_missing'
			&& $loaded_events === 0,
		'Missing ADAB_FREEMIUS_PUBLIC_KEY fails closed without init or ada_fs_loaded'
	);

	// 4b. Invalid public key fails closed without calling fs_dynamic_init() or firing ada_fs_loaded.
	$res_bad_pk = FreemiusBootstrap::boot_for_testing( UpdateGuard::CHANNEL_WP_ORG_FREE, 'sk_live_1234567890abcdef' );
	$runner->assert(
		$res_bad_pk === null
			&& ada_fs() === null
			&& FreemiusBootstrap::init_count() === 0
			&& FreemiusBootstrap::unavailable_reason() === 'public_key_invalid'
			&& $loaded_events === 0,
		'Invalid ADAB_FREEMIUS_PUBLIC_KEY fails closed without init or ada_fs_loaded'
	);

	// 4c. Missing vendor/freemius/start.php fails closed without fatal error or retry on repeated calls.
	$missing_sdk = $plugin_dir . '/vendor/freemius/definitely-missing-start.php';
	$res_no_sdk  = FreemiusBootstrap::boot_for_testing( UpdateGuard::CHANNEL_WP_ORG_FREE, 'pk_test_1234567890abcdef', $missing_sdk );
	$res_retry1  = FreemiusBootstrap::boot();
	$res_retry2  = ada_fs();
	$runner->assert(
		$res_no_sdk === null
			&& $res_retry1 === null
			&& $res_retry2 === null
			&& FreemiusBootstrap::init_count() === 0
			&& FreemiusBootstrap::unavailable_reason() === 'sdk_file_missing'
			&& $loaded_events === 0,
		'Missing vendor/freemius/start.php fails closed and repeated boot()/ada_fs() do not retry'
	);

	// 4d. indonesia_pro isolation returns null even with valid key and does not require SDK.
	$res_id = FreemiusBootstrap::boot_for_testing( UpdateGuard::CHANNEL_INDONESIA_PRO, 'pk_test_1234567890abcdef', $missing_sdk );
	$runner->assert(
		$res_id === null
			&& ada_fs() === null
			&& FreemiusBootstrap::init_count() === 0
			&& FreemiusBootstrap::unavailable_reason() === 'channel_indonesia_pro_isolated'
			&& $loaded_events === 0,
		'indonesia_pro channel stays isolated and never loads Freemius SDK'
	);

	remove_action( FreemiusBootstrap::LOADED_ACTION, $loaded_cb );

	// 5. Subprocess probes for isolated fs_dynamic_init() behavior.
	$php_bin = PHP_BINARY;
	$run_php = dirname( __DIR__ ) . '/run.php';

	$single_out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=freemius-bootstrap-single-init 2>&1' );
	$runner->assert(
		strpos( $single_out, 'FREEMIUS_BOOTSTRAP_SINGLE_INIT_OK=1' ) !== false,
		'Subprocess probe verifies single fs_dynamic_init(), ada_fs() singleton, ada_fs_loaded once, non-admin boot, Plugin::boot() safety, and zero trial trigger'
	);

	$iso_out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=freemius-bootstrap-isolation 2>&1' );
	$runner->assert(
		strpos( $iso_out, 'FREEMIUS_BOOTSTRAP_ISOLATION_OK=1' ) !== false,
		'Subprocess probe verifies indonesia_pro isolation, SDK exception/non-object fail-closed, and zero key leakage in logs'
	);

	$real_out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=freemius-bootstrap-real-sdk 2>&1' );
	$runner->assert(
		strpos( $real_out, 'FREEMIUS_BOOTSTRAP_REAL_SDK_FAIL' ) === false
			&& ( strpos( $real_out, 'FREEMIUS_BOOTSTRAP_REAL_SDK_OK=1' ) !== false
				|| strpos( $real_out, 'FREEMIUS_BOOTSTRAP_REAL_SDK_SKIPPED=1' ) !== false ),
		'Real Freemius SDK 2.13.5 integration probe passes when SDK present (or skips cleanly when absent)'
	);

	// 6. Enforce LogicException guard on test-only helpers when ADAB_RUNNING_TESTS is not defined.
	$guard_code = sprintf(
		'define("ABSPATH", %s); require_once %s; \ArchonDigital\AutoBlog\Autoloader::register(); $caught = 0; foreach (array("reset_for_testing", "boot_for_testing") as $m) { try { \ArchonDigital\AutoBlog\License\FreemiusBootstrap::$m(); } catch (\LogicException $e) { $caught++; } } echo "GUARD_OK=" . ($caught === 2 ? "1" : "0");',
		var_export( $plugin_dir . '/', true ),
		var_export( $plugin_dir . '/includes/Autoloader.php', true )
	);
	$guard_out = (string) shell_exec( escapeshellarg( $php_bin ) . ' -r ' . escapeshellarg( $guard_code ) . ' 2>&1' );
	$runner->assert(
		strpos( $guard_out, 'GUARD_OK=1' ) !== false,
		'reset_for_testing() and boot_for_testing() throw LogicException outside ADAB_RUNNING_TESTS context'
	);
} finally {
	FreemiusBootstrap::reset_for_testing();
	FreemiusBootstrap::boot();
}
