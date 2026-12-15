<?php
/**
 * Standalone test runner for ArchonDigital AutoBlog (Stages 1–7).
 *
 * Usage:
 *   php tests/run.php                  Run all suites.
 *   php tests/run.php --probe=nonce-invalid   (internal: nonce probe)
 *   php tests/run.php --probe=nonce-valid     (internal: nonce probe)
 *
 * Exit codes: 0 = all pass, 1 = failures, 2 = environment unusable.
 * Suites mutate only this plugin's own tables/options and clean up
 * their sentinel rows. The plugin is left ACTIVATED after a run.
 *
 * @package ArchonDigital\AutoBlog
 */

if ( php_sapi_name() !== 'cli' ) {
	exit;
}

require_once __DIR__ . '/bootstrap.php';

use ArchonDigital\AutoBlog\Admin\Admin;
use ArchonDigital\AutoBlog\Security\Capabilities;

$options = getopt( '', array( 'probe:' ) );
if ( isset( $options['probe'] ) ) {
	run_probe( $options['probe'] );
	exit( 0 );
}

final class TestRunner {

	/** @var int */
	public $passed = 0;
	/** @var int */
	public $failed = 0;
	/** @var string[] */
	public $failures = array();
	/** @var string */
	private $suite = '';

	public function suite( string $name ): void {
		$this->suite = $name;
		echo "\n== {$name} ==\n";
	}

	public function assert( bool $condition, string $name ): void {
		if ( $condition ) {
			$this->passed++;
			echo "  PASS  {$name}\n";
		} else {
			$this->failed++;
			$this->failures[] = "[{$this->suite}] {$name}";
			echo "  FAIL  {$name}\n";
		}
	}

	/** @param mixed $expected @param mixed $actual */
	public function assert_same( $expected, $actual, string $name ): void {
		$this->assert(
			$expected === $actual,
			$name . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')'
		);
	}

	public function summary(): int {
		echo "\n----------------------------------------\n";
		echo "Passed: {$this->passed}  Failed: {$this->failed}\n";
		foreach ( $this->failures as $failure ) {
			echo "  FAILED: {$failure}\n";
		}
		return $this->failed === 0 ? 0 : 1;
	}
}

function run_probe( string $probe ): void {
	$cap_denied_probes = array(
		'cap-denied'                  => array( Admin::class, 'handle_diagnostics' ),
		'providers-save-cap-denied'   => array( Admin::class, 'handle_save_providers' ),
		'providers-test-cap-denied'   => array( Admin::class, 'handle_test_provider' ),
		'providers-clear-cap-denied'  => array( Admin::class, 'handle_clear_provider_key' ),
		'research-save-cap-denied'    => array( Admin::class, 'handle_save_research_provider' ),
		'research-test-cap-denied'    => array( Admin::class, 'handle_test_research_provider' ),
		'research-clear-cap-denied'   => array( Admin::class, 'handle_clear_research_key' ),
		'generate-cap-denied'         => array( Admin::class, 'handle_generate_article' ),
		'bulk-create-cap-denied'      => array( Admin::class, 'handle_create_batch' ),
		'bulk-action-cap-denied'      => array( Admin::class, 'handle_batch_action' ),
		'publish-single-cap-denied'   => array( Admin::class, 'handle_publish_single' ),
		'publish-bulk-cap-denied'     => array( Admin::class, 'handle_publish_bulk' ),
		'publish-settings-cap-denied' => array( Admin::class, 'handle_save_publishing_settings' ),
		'seo-analyze-cap-denied'        => array( Admin::class, 'handle_seo_analyze' ),
		'seo-apply-meta-cap-denied'     => array( Admin::class, 'handle_seo_apply_metadata' ),
		'seo-settings-cap-denied'       => array( Admin::class, 'handle_save_seo_settings' ),
		'license-activate-cap-denied'   => array( Admin::class, 'handle_activate_license' ),
		'license-deactivate-cap-denied' => array( Admin::class, 'handle_deactivate_license' ),
		'license-refresh-cap-denied'    => array( Admin::class, 'handle_refresh_license' ),
	);

	if ( isset( $cap_denied_probes[ $probe ] ) ) {
		wp_set_current_user( 0 );
		add_filter(
			'wp_die_handler',
			static function () {
				return static function ( $message, $title = '', $args = array() ) {
					$status = is_array( $args ) && isset( $args['response'] )
						? (int) $args['response']
						: ( is_int( $args ) ? $args : 500 );
					echo "WP_DIE_STATUS={$status}\n";
					exit( 0 );
				};
			}
		);
		call_user_func( $cap_denied_probes[ $probe ] );
		echo "HANDLER_RETURNED_WITHOUT_DYING\n";
		return;
	}

	if ( $probe === 'bulk-ajax-status-cap-denied' || $probe === 'bulk-ajax-step-cap-denied' ) {
		wp_set_current_user( 0 );
		$ajax_nonce = wp_create_nonce( Admin::BULK_AJAX_NONCE );
		$_REQUEST['nonce'] = $ajax_nonce;
		if ( $probe === 'bulk-ajax-status-cap-denied' ) {
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$_GET['nonce']             = $ajax_nonce;
			$_GET['batch_id']          = '1';
			Admin::ajax_bulk_batch_status();
		} else {
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST['nonce']            = $ajax_nonce;
			$_POST['batch_id']         = '1';
			Admin::ajax_bulk_process_step();
		}
		return;
	}

	if (
		$probe === 'publish-settings-editor-denied'
		|| $probe === 'seo-settings-editor-denied'
		|| $probe === 'license-activate-editor-denied'
	) {
		$editors = get_users( array( 'role' => 'editor', 'number' => 1 ) );
		if ( $editors ) {
			$editor_id = (int) $editors[0]->ID;
		} else {
			$suffix         = function_exists( 'wp_generate_password' ) ? strtolower( wp_generate_password( 6, false, false ) ) : (string) getmypid();
			$temp_login     = 'adab_probe_editor_' . $suffix;
			$temp_editor_id = wp_insert_user(
				array(
					'user_login' => $temp_login,
					'user_pass'  => function_exists( 'wp_generate_password' ) ? wp_generate_password( 24, true, true ) : bin2hex( random_bytes( 16 ) ),
					'user_email' => $temp_login . '@example.invalid',
					'role'       => 'editor',
				)
			);
			if ( is_wp_error( $temp_editor_id ) || ! is_int( $temp_editor_id ) || $temp_editor_id <= 0 ) {
				echo "NO_EDITOR\n";
				return;
			}
			$editor_id = $temp_editor_id;
			register_shutdown_function(
				static function () use ( $temp_editor_id ): void {
					if ( function_exists( 'wp_set_current_user' ) ) {
						wp_set_current_user( 0 );
					}
					if ( defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/user.php' ) ) {
						require_once ABSPATH . 'wp-admin/includes/user.php';
					}
					if ( function_exists( 'is_multisite' ) && is_multisite() && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/ms.php' ) ) {
						require_once ABSPATH . 'wp-admin/includes/ms.php';
						if ( function_exists( 'wpmu_delete_user' ) ) {
							wpmu_delete_user( $temp_editor_id );
							return;
						}
					}
					if ( function_exists( 'wp_delete_user' ) ) {
						wp_delete_user( $temp_editor_id );
					}
				}
			);
		}
		wp_set_current_user( $editor_id );
		add_filter(
			'wp_die_handler',
			static function () {
				return static function ( $message, $title = '', $args = array() ) {
					$status = is_array( $args ) && isset( $args['response'] )
						? (int) $args['response']
						: ( is_int( $args ) ? $args : 500 );
					echo "WP_DIE_STATUS={$status}\n";
					exit( 0 );
				};
			}
		);
		if ( $probe === 'seo-settings-editor-denied' ) {
			Admin::handle_save_seo_settings();
		} elseif ( $probe === 'license-activate-editor-denied' ) {
			Admin::handle_activate_license();
		} else {
			Admin::handle_save_publishing_settings();
		}
		echo "HANDLER_RETURNED_WITHOUT_DYING\n";
		return;
	}

	$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
	if ( ! $admins ) {
		echo "NO_ADMIN\n";
		return;
	}
	wp_set_current_user( $admins[0]->ID );

	if ( $probe === 'nonce-invalid' ) {
		$_POST = array( 'action' => 'adab_run_diagnostics' );
		$_REQUEST = $_POST;
		Admin::handle_diagnostics(); // Expected to wp_die() inside.
		echo "HANDLER_RETURNED_WITHOUT_DYING\n";
		return;
	}

	if ( $probe === 'nonce-valid' ) {
		$nonce             = wp_create_nonce( Admin::NONCE_ACTION );
		$_POST             = array(
			'action'   => 'adab_run_diagnostics',
			'_wpnonce' => $nonce,
		);
		$_REQUEST        = $_POST;
		Admin::handle_diagnostics(); // Expected to redirect + exit silently in CLI.
		echo "HANDLER_RETURNED_WITHOUT_EXIT\n";
		return;
	}

	if ( $probe === 'bulk-ajax-step-get-rejected' ) {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		Admin::ajax_bulk_process_step();
		return;
	}

	if ( $probe === 'bulk-ajax-status-nonce-invalid' ) {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_REQUEST['nonce']         = 'bad-nonce';
		$_GET['nonce']             = 'bad-nonce';
		$_GET['batch_id']          = '1';
		Admin::ajax_bulk_batch_status();
		return;
	}

	if ( $probe === 'bulk-ajax-step-nonce-invalid' ) {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_REQUEST['nonce']         = 'bad-nonce';
		$_POST['nonce']            = 'bad-nonce';
		$_POST['batch_id']         = '1';
		Admin::ajax_bulk_process_step();
		return;
	}

	$nonce_invalid_probes = array(
		'providers-save-nonce-invalid'  => array( 'adab_save_providers', array( Admin::class, 'handle_save_providers' ) ),
		'providers-test-nonce-invalid'  => array( 'adab_test_provider', array( Admin::class, 'handle_test_provider' ) ),
		'providers-clear-nonce-invalid' => array( 'adab_clear_provider_key', array( Admin::class, 'handle_clear_provider_key' ) ),
		'research-save-nonce-invalid'   => array( 'adab_save_research_provider', array( Admin::class, 'handle_save_research_provider' ) ),
		'research-test-nonce-invalid'   => array( 'adab_test_research_provider', array( Admin::class, 'handle_test_research_provider' ) ),
		'research-clear-nonce-invalid'  => array( 'adab_clear_research_key', array( Admin::class, 'handle_clear_research_key' ) ),
		'generate-nonce-invalid'        => array( 'adab_generate_article', array( Admin::class, 'handle_generate_article' ) ),
		'bulk-create-nonce-invalid'     => array( 'adab_create_batch', array( Admin::class, 'handle_create_batch' ) ),
		'bulk-action-nonce-invalid'     => array( 'adab_batch_action', array( Admin::class, 'handle_batch_action' ) ),
		'publish-single-nonce-invalid'  => array( 'adab_publish_single', array( Admin::class, 'handle_publish_single' ) ),
		'publish-bulk-nonce-invalid'    => array( 'adab_publish_bulk', array( Admin::class, 'handle_publish_bulk' ) ),
		'publish-settings-nonce-invalid'=> array( 'adab_save_publishing_settings', array( Admin::class, 'handle_save_publishing_settings' ) ),
		'seo-analyze-nonce-invalid'        => array( 'adab_seo_analyze', array( Admin::class, 'handle_seo_analyze' ) ),
		'seo-apply-meta-nonce-invalid'     => array( 'adab_seo_apply_meta', array( Admin::class, 'handle_seo_apply_metadata' ) ),
		'seo-settings-nonce-invalid'       => array( 'adab_save_seo_settings', array( Admin::class, 'handle_save_seo_settings' ) ),
		'license-activate-nonce-invalid'   => array( 'adab_activate_license', array( Admin::class, 'handle_activate_license' ) ),
		'license-deactivate-nonce-invalid' => array( 'adab_deactivate_license', array( Admin::class, 'handle_deactivate_license' ) ),
		'license-refresh-nonce-invalid'    => array( 'adab_refresh_license', array( Admin::class, 'handle_refresh_license' ) ),
	);

	if ( isset( $nonce_invalid_probes[ $probe ] ) ) {
		list( $action, $callable ) = $nonce_invalid_probes[ $probe ];
		$_POST    = array( 'action' => $action );
		$_REQUEST = $_POST;
		call_user_func( $callable ); // Expected to wp_die() inside.
		echo "HANDLER_RETURNED_WITHOUT_DYING\n";
		return;
	}

	if ( $probe === 'freemius-single-init' ) {
		if ( ! defined( 'ADAB_FREEMIUS_PRODUCT_ID' ) ) {
			define( 'ADAB_FREEMIUS_PRODUCT_ID', '12345' );
		}
		if ( ! defined( 'ADAB_FREEMIUS_PUBLIC_KEY' ) ) {
			define( 'ADAB_FREEMIUS_PUBLIC_KEY', 'pk_test_1234567890abcdef' );
		}
		$GLOBALS['adab_test_fs_init_calls'] = 0;
		if ( ! function_exists( 'fs_dynamic_init' ) ) {
			function fs_dynamic_init( array $args ) {
				$GLOBALS['adab_test_fs_init_calls']++;
				return new class {
					public function is_registered(): bool { return false; }
					public function is_paying(): bool { return false; }
					public function is_trial(): bool { return false; }
					public function can_use_premium_code(): bool { return false; }
					public function get_upgrade_url(): string { return 'https://checkout.freemius.example/upgrade'; }
					public function get_account_url(): string { return 'https://wp.example/wp-admin/admin.php?page=archondigital-autoblog-account'; }
				};
			}
		}
		\ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider::reset_singleton_for_testing();
		$p1 = new \ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider();
		$p2 = new \ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider();
		$r1 = $p1->is_ready();
		$r2 = $p2->is_ready();
		unset( $GLOBALS['adab_fs'] );
		$p2->get_status();
		$calls = (int) $GLOBALS['adab_test_fs_init_calls'];
		$count = \ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider::init_count();
		if ( $r1 && $r2 && $calls === 1 && $count === 1 ) {
			echo "FREEMIUS_SINGLE_INIT_OK=1\n";
		} else {
			echo "FREEMIUS_SINGLE_INIT_FAIL calls={$calls} count={$count}\n";
		}
		return;
	}

	if ( $probe === 'freemius-bootstrap-single-init' ) {
		$booted_during_wp_load = \ArchonDigital\AutoBlog\License\FreemiusBootstrap::is_initialized();
		$was_non_admin         = ! is_admin();

		$GLOBALS['adab_test_bs_calls']              = 0;
		$GLOBALS['adab_test_bs_args']               = array();
		$GLOBALS['adab_test_bs_start_trial_called'] = false;
		$GLOBALS['adab_test_bs_delete_acct_called'] = false;

		$using_stub = ! function_exists( 'fs_dynamic_init' );
		if ( $using_stub ) {
			function fs_dynamic_init( array $args ) {
				$GLOBALS['adab_test_bs_calls']++;
				$GLOBALS['adab_test_bs_args'][] = $args;
				return new class {
					public function is_registered(): bool { return false; }
					public function is_paying(): bool { return false; }
					public function is_trial(): bool { return false; }
					public function can_use_premium_code(): bool { return false; }
					public function start_trial(): void {
						$GLOBALS['adab_test_bs_start_trial_called'] = true;
					}
					public function delete_account_event(): void {
						$GLOBALS['adab_test_bs_delete_acct_called'] = true;
					}
				};
			}
		}

		$loaded_count = 0;
		add_action(
			\ArchonDigital\AutoBlog\License\FreemiusBootstrap::LOADED_ACTION,
			static function () use ( &$loaded_count ): void {
				$loaded_count++;
			}
		);

		$inst1 = \ArchonDigital\AutoBlog\License\FreemiusBootstrap::boot_for_testing( 'wp_org_free', 'pk_test_1234567890abcdef' );
		$inst2 = \ArchonDigital\AutoBlog\License\FreemiusBootstrap::boot();
		$inst3 = ada_fs();
		$inst4 = ada_fs();
		\ArchonDigital\AutoBlog\Core\Plugin::boot();

		$calls_free   = $using_stub ? (int) $GLOBALS['adab_test_bs_calls'] : 1;
		$count_free   = \ArchonDigital\AutoBlog\License\FreemiusBootstrap::init_count();
		$args_free    = $using_stub
			? ( $GLOBALS['adab_test_bs_args'][0] ?? array() )
			: ( \ArchonDigital\AutoBlog\License\FreemiusBootstrap::sdk_config( 'wp_org_free', 'pk_test_1234567890abcdef' ) ?? array() );
		$global_match = isset( $GLOBALS['ada_fs'] ) && $GLOBALS['ada_fs'] === $inst1;

		$free_ok = $booted_during_wp_load
			&& $was_non_admin
			&& is_object( $inst1 )
			&& $inst1 === $inst2
			&& $inst2 === $inst3
			&& $inst3 === $inst4
			&& $global_match
			&& $calls_free === 1
			&& $count_free === 1
			&& $loaded_count === 1
			&& ! $GLOBALS['adab_test_bs_start_trial_called']
			&& ! $GLOBALS['adab_test_bs_delete_acct_called']
			&& ( $args_free['id'] ?? '' ) === '49149'
			&& ( $args_free['slug'] ?? '' ) === 'archon-digital-autoblog'
			&& ( $args_free['type'] ?? '' ) === 'plugin'
			&& ( $args_free['public_key'] ?? '' ) === 'pk_test_1234567890abcdef'
			&& ( $args_free['is_premium'] ?? true ) === false
			&& ( $args_free['premium_suffix'] ?? '' ) === 'Premium'
			&& ( $args_free['has_premium_version'] ?? false ) === true
			&& ( $args_free['has_addons'] ?? true ) === false
			&& ( $args_free['has_paid_plans'] ?? false ) === true
			&& ( $args_free['is_org_compliant'] ?? false ) === true
			&& ( $args_free['trial']['days'] ?? 0 ) === 30
			&& ( $args_free['trial']['is_require_payment'] ?? true ) === false
			&& ( $args_free['menu']['slug'] ?? '' ) === 'archondigital-autoblog'
			&& ( $args_free['menu']['support'] ?? true ) === false
			&& ! array_key_exists( 'secret_key', $args_free );

		$inst_pro  = \ArchonDigital\AutoBlog\License\FreemiusBootstrap::boot_for_testing( 'global_pro', 'pk_test_1234567890abcdef' );
		$inst_pro2 = ada_fs();
		$args_pro  = $using_stub
			? ( $GLOBALS['adab_test_bs_args'][1] ?? array() )
			: ( \ArchonDigital\AutoBlog\License\FreemiusBootstrap::sdk_config( 'global_pro', 'pk_test_1234567890abcdef' ) ?? array() );
		$pro_ok    = is_object( $inst_pro )
			&& $inst_pro === $inst_pro2
			&& ( ! $using_stub || (int) $GLOBALS['adab_test_bs_calls'] === 2 )
			&& \ArchonDigital\AutoBlog\License\FreemiusBootstrap::init_count() === 1
			&& $loaded_count === 2
			&& ( $args_pro['is_premium'] ?? false ) === true
			&& ! array_key_exists( 'secret_key', $args_pro );

		if ( $free_ok && $pro_ok ) {
			echo "FREEMIUS_BOOTSTRAP_SINGLE_INIT_OK=1\n";
		} else {
			echo "FREEMIUS_BOOTSTRAP_SINGLE_INIT_FAIL\n";
		}
		return;
	}

	if ( $probe === 'freemius-bootstrap-isolation' ) {
		$GLOBALS['adab_test_iso_mode']  = 'normal';
		$GLOBALS['adab_test_iso_calls'] = 0;

		$using_stub = ! function_exists( 'fs_dynamic_init' );
		if ( $using_stub ) {
			function fs_dynamic_init( array $args ) {
				$GLOBALS['adab_test_iso_calls']++;
				if ( $GLOBALS['adab_test_iso_mode'] === 'throw' ) {
					throw new \RuntimeException( 'Simulated SDK failure with pk_test_1234567890abcdef' );
				}
				if ( $GLOBALS['adab_test_iso_mode'] === 'null' ) {
					return null;
				}
				return new \stdClass();
			}
		}

		$loaded_count = 0;
		add_action(
			\ArchonDigital\AutoBlog\License\FreemiusBootstrap::LOADED_ACTION,
			static function () use ( &$loaded_count ): void {
				$loaded_count++;
			}
		);

		$captured_logs = array();
		\ArchonDigital\AutoBlog\Logging\Logger::set_sink(
			static function ( array $entry ) use ( &$captured_logs ): void {
				$captured_logs[] = $entry;
			}
		);

		$id_res = \ArchonDigital\AutoBlog\License\FreemiusBootstrap::boot_for_testing( 'indonesia_pro', 'pk_test_1234567890abcdef' );
		$id_ok  = $id_res === null
			&& ada_fs() === null
			&& (int) $GLOBALS['adab_test_iso_calls'] === 0
			&& \ArchonDigital\AutoBlog\License\FreemiusBootstrap::init_count() === 0
			&& $loaded_count === 0
			&& \ArchonDigital\AutoBlog\License\FreemiusBootstrap::unavailable_reason() === 'channel_indonesia_pro_isolated';

		$ex_ok   = true;
		$null_ok = true;
		if ( $using_stub ) {
			$GLOBALS['adab_test_iso_mode'] = 'throw';
			$ex_res                        = \ArchonDigital\AutoBlog\License\FreemiusBootstrap::boot_for_testing( 'wp_org_free', 'pk_test_1234567890abcdef' );
			$log_blob                      = (string) wp_json_encode( $captured_logs );
			$ex_ok                         = $ex_res === null
				&& ada_fs() === null
				&& $loaded_count === 0
				&& \ArchonDigital\AutoBlog\License\FreemiusBootstrap::unavailable_reason() === 'sdk_init_exception'
				&& strpos( $log_blob, 'pk_test_1234567890abcdef' ) === false;

			$GLOBALS['adab_test_iso_mode'] = 'null';
			$null_res                      = \ArchonDigital\AutoBlog\License\FreemiusBootstrap::boot_for_testing( 'wp_org_free', 'pk_test_1234567890abcdef' );
			$null_ok                       = $null_res === null
				&& ada_fs() === null
				&& $loaded_count === 0
				&& \ArchonDigital\AutoBlog\License\FreemiusBootstrap::unavailable_reason() === 'sdk_returned_non_object';
		}

		\ArchonDigital\AutoBlog\Logging\Logger::set_sink( null );

		if ( $id_ok && $ex_ok && $null_ok ) {
			echo "FREEMIUS_BOOTSTRAP_ISOLATION_OK=1\n";
		} else {
			echo "FREEMIUS_BOOTSTRAP_ISOLATION_FAIL\n";
		}
		return;
	}

	if ( $probe === 'freemius-bootstrap-real-sdk' ) {
		$candidates = array();
		$env_sdk    = getenv( 'ADAB_TEST_FREEMIUS_SDK_PATH' );
		if ( is_string( $env_sdk ) && $env_sdk !== '' ) {
			$candidates[] = $env_sdk;
		}
		$candidates[] = ADAB_PLUGIN_DIR . 'vendor/freemius/start.php';

		$real_sdk_path = null;
		foreach ( $candidates as $cand ) {
			if ( is_file( $cand ) && is_readable( $cand ) ) {
				$real_sdk_path = $cand;
				break;
			}
		}

		if ( $real_sdk_path === null ) {
			echo "FREEMIUS_BOOTSTRAP_REAL_SDK_SKIPPED=1\n";
			return;
		}

		$sdk = \ArchonDigital\AutoBlog\License\FreemiusBootstrap::boot_for_testing(
			'wp_org_free',
			'pk_test_1234567890abcdef',
			$real_sdk_path
		);
		$sdk2 = ada_fs();

		$ok = is_object( $sdk )
			&& $sdk === $sdk2
			&& \ArchonDigital\AutoBlog\License\FreemiusBootstrap::init_count() === 1
			&& method_exists( $sdk, 'is_trial' )
			&& method_exists( $sdk, 'is_paying' )
			&& ! $sdk->is_trial();

		echo $ok ? "FREEMIUS_BOOTSTRAP_REAL_SDK_OK=1\n" : "FREEMIUS_BOOTSTRAP_REAL_SDK_FAIL\n";
		return;
	}

	if ( $probe === 'license-config-public-key' ) {
		$kp       = sodium_crypto_sign_keypair();
		$pk_b64   = base64_encode( sodium_crypto_sign_publickey( $kp ) );
		$sk_bin   = sodium_crypto_sign_secretkey( $kp );

		if ( ! defined( 'ADAB_LICENSE_PUBLIC_KEY' ) ) {
			define( 'ADAB_LICENSE_PUBLIC_KEY', $pk_b64 );
		}
		if ( ! defined( 'ADAB_LICENSE_API_BASE_URL' ) ) {
			define( 'ADAB_LICENSE_API_BASE_URL', 'https://license.archondigital.id' );
		}

		$verifier = \ArchonDigital\AutoBlog\License\LicenseSignatureVerifier::from_config();
		$provider = new \ArchonDigital\AutoBlog\License\Providers\ArchonDigitalLicenseProvider( null, $verifier );
		$now_ts   = 1780000000;
		$site_hash = \ArchonDigital\AutoBlog\License\LicenseRepository::current_site_hash();
		$payload   = array(
			'activation_id'       => 'act_probe_01',
			'expires_at'          => gmdate( 'Y-m-d H:i:s', $now_ts + 86400 ),
			'grace_until'         => null,
			'issued_at'           => gmdate( 'Y-m-d H:i:s', $now_ts - 5 ),
			'license_type'        => \ArchonDigital\AutoBlog\License\LicenseStatus::TYPE_ANNUAL,
			'offline_ttl_seconds' => 604800,
			'plan'                => \ArchonDigital\AutoBlog\License\LicenseStatus::PLAN_PRO_ANNUAL,
			'provider'            => \ArchonDigital\AutoBlog\License\LicenseStatus::PROVIDER_ARCHONDIGITAL,
			'site_hash'           => $site_hash,
			'status'              => \ArchonDigital\AutoBlog\License\LicenseStatus::ACTIVE,
		);
		$msg = \ArchonDigital\AutoBlog\License\LicenseSignatureVerifier::build_canonical_message( $payload );
		$sig = is_string( $msg ) ? base64_encode( sodium_crypto_sign_detached( $msg, $sk_bin ) ) : '';
		$res = $verifier->verify_entitlement_payload(
			$payload,
			$sig,
			\ArchonDigital\AutoBlog\License\LicenseStatus::PROVIDER_ARCHONDIGITAL,
			$site_hash,
			$now_ts,
			'online'
		);

		$ok = $verifier->is_ready()
			&& ! $verifier->is_test_override()
			&& $provider->is_configured()
			&& $provider->resolve_base_url() === 'https://license.archondigital.id'
			&& ! empty( $res['ok'] );

		echo $ok ? "LICENSE_CONFIG_PUBLIC_KEY_OK=1\n" : "LICENSE_CONFIG_PUBLIC_KEY_FAIL\n";
		return;
	}

	echo "UNKNOWN_PROBE\n";
}

echo "ArchonDigital AutoBlog — Stage 1–7 test suite\n";
echo 'PHP ' . PHP_VERSION . ' | WordPress ' . get_bloginfo( 'version' ) . "\n";

$runner = new TestRunner();

$suites = glob( __DIR__ . '/unit/*.php' );
sort( $suites );
foreach ( $suites as $suite_file ) {
	require $suite_file;
}

exit( $runner->summary() );
