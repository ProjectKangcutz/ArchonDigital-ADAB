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

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );
ini_set( 'display_startup_errors', '1' );
if ( function_exists( 'ob_implicit_flush' ) ) {
	ob_implicit_flush( true );
}

$probe_cli_arg = null;
$argv_list = $_SERVER['argv'] ?? array();
foreach ( $argv_list as $i => $cli_arg ) {
	if ( is_string( $cli_arg ) ) {
		if ( strncmp( $cli_arg, '--probe=', 8 ) === 0 ) {
			$probe_cli_arg = substr( $cli_arg, 8 );
			break;
		} elseif ( $cli_arg === '--probe' && isset( $argv_list[ $i + 1 ] ) ) {
			$probe_cli_arg = (string) $argv_list[ $i + 1 ];
			break;
		}
	}
}

$real_sdk_isolated_probes = array(
	'freemius-single-init',
	'freemius-provider-real-sdk',
	'freemius-trial-real-sdk',
	'freemius-sync-listener-real-sdk',
);
$GLOBALS['adab_probe_iso_hits'] = array(
	'pre_option'      => 0,
	'pre_update'      => 0,
	'pre_site_option' => 0,
	'pre_update_site' => 0,
);
if ( is_string( $probe_cli_arg ) && in_array( $probe_cli_arg, $real_sdk_isolated_probes, true ) ) {
	if ( ! isset( $GLOBALS['wp_filter'] ) || ! is_array( $GLOBALS['wp_filter'] ) ) {
		$GLOBALS['wp_filter'] = array();
	}
	$fs_isolated_options = array(
		'fs_accounts'        => array(),
		'fs_dbg_accounts'    => array(),
		'fs_active_plugins'  => new \stdClass(),
		'fs_api_cache'       => array(),
		'fs_dbg_api_cache'   => array(),
		'fs_gdpr'            => array(),
		'fs_dbg_gdpr'        => array(),
		'fs_options'         => array(),
		'fs_dbg_options'     => array(),
		'fs_cache_49149'     => array(),
		'fs_dbg_cache_49149' => array(),
		'fs_clone'           => array(),
		'fs_dbg_clone'       => array(),
		'fs_debug_mode'      => 0,
		'fs_storage_logger'  => 0,
	);
	foreach ( array_keys( $fs_isolated_options ) as $fs_opt_name ) {
		$GLOBALS['wp_filter'][ 'pre_option_' . $fs_opt_name ][1]['adab_probe_pre_opt'] = array(
			'function'      => static function () use ( &$fs_isolated_options, $fs_opt_name ) {
				$GLOBALS['adab_probe_iso_hits']['pre_option']++;
				$val = $fs_isolated_options[ $fs_opt_name ];
				return is_object( $val ) ? clone $val : $val;
			},
			'accepted_args' => 1,
		);
		$GLOBALS['wp_filter'][ 'pre_update_option_' . $fs_opt_name ][1]['adab_probe_pre_upd'] = array(
			'function'      => static function ( $new_value, $old_value ) use ( &$fs_isolated_options, $fs_opt_name ) {
				$GLOBALS['adab_probe_iso_hits']['pre_update']++;
				$fs_isolated_options[ $fs_opt_name ] = is_object( $new_value ) ? clone $new_value : $new_value;
				return $old_value;
			},
			'accepted_args' => 2,
		);
		$GLOBALS['wp_filter'][ 'pre_site_option_' . $fs_opt_name ][1]['adab_probe_pre_sopt'] = array(
			'function'      => static function () use ( &$fs_isolated_options, $fs_opt_name ) {
				$GLOBALS['adab_probe_iso_hits']['pre_site_option']++;
				$val = $fs_isolated_options[ $fs_opt_name ];
				return is_object( $val ) ? clone $val : $val;
			},
			'accepted_args' => 1,
		);
		$GLOBALS['wp_filter'][ 'pre_update_site_option_' . $fs_opt_name ][1]['adab_probe_pre_supd'] = array(
			'function'      => static function ( $new_value, $old_value ) use ( &$fs_isolated_options, $fs_opt_name ) {
				$GLOBALS['adab_probe_iso_hits']['pre_update_site']++;
				$fs_isolated_options[ $fs_opt_name ] = is_object( $new_value ) ? clone $new_value : $new_value;
				return $old_value;
			},
			'accepted_args' => 2,
		);
	}
}

require_once __DIR__ . '/bootstrap.php';

use ArchonDigital\AutoBlog\Admin\Admin;
use ArchonDigital\AutoBlog\Security\Capabilities;

$options = getopt( '', array( 'probe:' ) );
if ( isset( $options['probe'] ) ) {
	$probe_baseline_ob               = ob_get_level();
	$probe_completed                 = false;
	$probe_name                      = (string) $options['probe'];
	$GLOBALS['adab_probe_exit_code'] = 0;

	register_shutdown_function(
		static function () use ( &$probe_completed, $probe_baseline_ob, $probe_name ): void {
			if ( $probe_completed ) {
				return;
			}
			$last_err   = error_get_last();
			$fatal_mask = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
			if ( is_array( $last_err ) && ( ( (int) ( $last_err['type'] ?? 0 ) & $fatal_mask ) !== 0 ) ) {
				while ( ob_get_level() > $probe_baseline_ob ) {
					@ob_end_clean();
				}
				fwrite(
					STDERR,
					sprintf(
						"\n[PROBE FATAL] %s: %s in %s:%d\n",
						$probe_name,
						(string) ( $last_err['message'] ?? 'Fatal error' ),
						(string) ( $last_err['file'] ?? 'unknown' ),
						(int) ( $last_err['line'] ?? 0 )
					)
				);
			}
		}
	);

	try {
		run_probe( $probe_name );
	} catch ( \Throwable $e ) {
		while ( ob_get_level() > $probe_baseline_ob ) {
			@ob_end_clean();
		}
		fwrite(
			STDERR,
			sprintf(
				"\n[PROBE EXCEPTION] %s: %s: %s in %s:%d\n",
				$probe_name,
				get_class( $e ),
				$e->getMessage(),
				$e->getFile(),
				$e->getLine()
			)
		);
		$probe_completed = true;
		exit( 1 );
	}

	$probe_completed = true;
	exit( (int) ( $GLOBALS['adab_probe_exit_code'] ?? 0 ) );
}

/**
 * Execute a CLI test subprocess and return both exit code and captured output.
 *
 * @return array{exit_code:int,output:string}
 */
function adab_run_test_subprocess( string $command ): array {
	$lines     = array();
	$exit_code = 1;
	exec( $command, $lines, $exit_code );
	return array(
		'exit_code' => (int) $exit_code,
		'output'    => implode( "\n", $lines ),
	);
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
	/** @var int */
	private $baseline_ob_level = 0;

	public function __construct( int $baseline_ob_level = 0 ) {
		$this->baseline_ob_level = $baseline_ob_level;
	}

	public function suite( string $name ): void {
		$this->suite = $name;
		echo "\n== {$name} ==\n";
		$this->flush_cli();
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
		$this->flush_cli();
	}

	/** @param mixed $expected @param mixed $actual */
	public function assert_same( $expected, $actual, string $name ): void {
		$this->assert(
			$expected === $actual,
			$name . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')'
		);
	}

	public function record_failure( string $label, string $detail = '' ): void {
		$this->failed++;
		$suite_tag        = $this->suite !== '' ? $this->suite : 'runner';
		$entry            = $detail !== '' ? "[{$suite_tag}] {$label}: {$detail}" : "[{$suite_tag}] {$label}";
		$this->failures[] = $entry;
		echo "  FAIL  {$entry}\n";
		$this->flush_cli();
	}

	public function summary(): int {
		echo "\n----------------------------------------\n";
		echo "Passed: {$this->passed}  Failed: {$this->failed}\n";
		foreach ( $this->failures as $failure ) {
			echo "  FAILED: {$failure}\n";
		}
		$this->flush_cli();
		return $this->failed === 0 ? 0 : 1;
	}

	private function flush_cli(): void {
		if ( ob_get_level() === $this->baseline_ob_level && function_exists( 'flush' ) ) {
			@flush();
		}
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
		'license-start-trial-cap-denied'=> array( Admin::class, 'handle_start_trial' ),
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
		|| $probe === 'license-start-trial-editor-denied'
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
		} elseif ( $probe === 'license-start-trial-editor-denied' ) {
			Admin::handle_start_trial();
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

	if ( $probe === 'license-start-trial-get-rejected' ) {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$nonce                     = wp_create_nonce( Admin::LICENSE_START_TRIAL_NONCE );
		$_GET                      = array(
			'action'   => 'adab_start_trial',
			'_wpnonce' => $nonce,
		);
		$_REQUEST                  = $_GET;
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
		Admin::handle_start_trial();
		echo "HANDLER_RETURNED_WITHOUT_DYING\n";
		return;
	}

	if ( $probe === 'license-activate-get-rejected' ) {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$nonce                     = wp_create_nonce( Admin::LICENSE_ACTIVATE_NONCE );
		$_GET                      = array(
			'action'   => 'adab_activate_license',
			'_wpnonce' => $nonce,
		);
		$_REQUEST                  = $_GET;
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
		Admin::handle_activate_license();
		echo "HANDLER_RETURNED_WITHOUT_DYING\n";
		return;
	}

	if ( $probe === 'license-start-trial-nonce-invalid' ) {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array( 'action' => 'adab_start_trial' );
		$_REQUEST                  = $_POST;
		Admin::handle_start_trial(); // Expected to wp_die() inside.
		echo "HANDLER_RETURNED_WITHOUT_DYING\n";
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
		$GLOBALS['adab_test_fs_init_calls'] = 0;
		$using_stub                         = ! function_exists( 'fs_dynamic_init' );
		if ( $using_stub ) {
			function fs_dynamic_init( array $args ) {
				$GLOBALS['adab_test_fs_init_calls']++;
				return new class {
					public function get_id(): string { return '49149'; }
					public function is_anonymous(): bool { return false; }
					public function is_pending_activation(): bool { return false; }
					public function is_registered( bool $ignore_anon = false ): bool { return false; }
					public function is_paying(): bool { return false; }
					public function is_free_plan(): bool { return true; }
					public function is_trial(): bool { return false; }
					public function is_trial_utilized(): bool { return false; }
					public function has_active_valid_license( bool $check_expiration = true ): bool { return false; }
					public function can_use_premium_code(): bool { return false; }
					public function get_site() { return null; }
					public function _get_license() { return null; }
					public function get_user() { return null; }
					public function get_upgrade_url(): string { return 'https://checkout.freemius.example/upgrade'; }
					public function get_account_url(): string { return 'https://wp.example/wp-admin/admin.php?page=archondigital-autoblog-account'; }
				};
			}
		}

		\ArchonDigital\AutoBlog\License\FreemiusBootstrap::boot_for_testing(
			\ArchonDigital\AutoBlog\License\UpdateGuard::CHANNEL_WP_ORG_FREE,
			'pk_test_1234567890abcdef'
		);
		$p1     = new \ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider();
		$p2     = new \ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider();
		$r1     = $p1->is_ready();
		$r2     = $p2->is_ready();
		$s1     = $p1->get_status();
		$s2     = $p2->get_status();
		$calls  = $using_stub ? (int) $GLOBALS['adab_test_fs_init_calls'] : 1;
		$count  = \ArchonDigital\AutoBlog\License\FreemiusBootstrap::init_count();
		$ok_res = ! empty( $s1['ok'] ) && ! empty( $s2['ok'] )
			&& ( $s1['status'] ?? '' ) === \ArchonDigital\AutoBlog\License\LicenseStatus::FREE
			&& ( $s2['status'] ?? '' ) === \ArchonDigital\AutoBlog\License\LicenseStatus::FREE;

		if ( $r1 && $r2 && $ok_res && $calls === 1 && $count === 1 ) {
			echo "FREEMIUS_SINGLE_INIT_OK=1\n";
		} else {
			echo sprintf(
				"FREEMIUS_SINGLE_INIT_FAIL calls=%d count=%d r1=%d r2=%d s1_ok=%d s1_status=%s s2_status=%s\n",
				$calls,
				$count,
				$r1 ? 1 : 0,
				$r2 ? 1 : 0,
				! empty( $s1['ok'] ) ? 1 : 0,
				(string) ( $s1['status'] ?? '' ),
				(string) ( $s2['status'] ?? '' )
			);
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

	if ( $probe === 'freemius-provider-real-sdk' ) {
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
			echo "FREEMIUS_PROVIDER_REAL_SDK_SKIPPED=1\n";
			return;
		}

		$sdk = \ArchonDigital\AutoBlog\License\FreemiusBootstrap::boot_for_testing(
			\ArchonDigital\AutoBlog\License\UpdateGuard::CHANNEL_WP_ORG_FREE,
			'pk_test_1234567890abcdef',
			$real_sdk_path
		);

		if ( ! is_object( $sdk ) || ! class_exists( 'Freemius' ) || ! class_exists( 'FS_Site' ) || ! class_exists( 'FS_Plugin_License' ) ) {
			echo "FREEMIUS_PROVIDER_REAL_SDK_FAIL missing_classes\n";
			$GLOBALS['adab_probe_exit_code'] = 1;
			return;
		}

		$public_fs_methods = array(
			'get_id',
			'is_anonymous',
			'is_pending_activation',
			'get_site',
			'_get_license',
			'is_registered',
			'is_trial',
			'is_trial_utilized',
			'is_paying',
			'is_free_plan',
			'has_active_valid_license',
			'can_use_premium_code',
			'_sync_licenses',
			'get_user',
			'get_upgrade_url',
			'get_account_url',
		);
		foreach ( $public_fs_methods as $m ) {
			if ( ! method_exists( 'Freemius', $m ) || ! ( new \ReflectionMethod( 'Freemius', $m ) )->isPublic() ) {
				echo "FREEMIUS_PROVIDER_REAL_SDK_FAIL fs_method={$m}\n";
				$GLOBALS['adab_probe_exit_code'] = 1;
				return;
			}
		}

		$public_lic_methods = array(
			'is_lifetime',
			'is_expired',
			'is_valid',
			'is_active',
			'is_features_enabled',
			'is_unlimited',
			'total_activations',
		);
		foreach ( $public_lic_methods as $m ) {
			if ( ! method_exists( 'FS_Plugin_License', $m ) || ! ( new \ReflectionMethod( 'FS_Plugin_License', $m ) )->isPublic() ) {
				echo "FREEMIUS_PROVIDER_REAL_SDK_FAIL lic_method={$m}\n";
				$GLOBALS['adab_probe_exit_code'] = 1;
				return;
			}
		}

		$act_ref   = new \ReflectionMethod( 'Freemius', 'activate_license' );
		$deact_ref = new \ReflectionMethod( 'Freemius', '_deactivate_license' );
		if ( ! $act_ref->isPrivate() || ! $deact_ref->isProtected() ) {
			echo "FREEMIUS_PROVIDER_REAL_SDK_FAIL unexpected_visibility\n";
			$GLOBALS['adab_probe_exit_code'] = 1;
			return;
		}
		if ( method_exists( 'Freemius', '_get_site' ) || method_exists( 'Freemius', 'deactivate_license' ) ) {
			echo "FREEMIUS_PROVIDER_REAL_SDK_FAIL unexpected_phantom_methods\n";
			$GLOBALS['adab_probe_exit_code'] = 1;
			return;
		}

		$provider = new \ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider();
		$status   = $provider->get_status();
		$validate = $provider->validate();
		$act_key  = $provider->activate( array( 'license_key' => 'sk_test_12345678' ) );
		$deact    = $provider->deactivate();

		$real_now      = time();
		$tamper_filter = static function () use ( $real_now ): array {
			return array(
				'provider'            => \ArchonDigital\AutoBlog\License\LicenseStatus::PROVIDER_FREEMIUS,
				'checkout_channel'    => 'freemius',
				'status'              => \ArchonDigital\AutoBlog\License\LicenseStatus::ACTIVE,
				'license_type'        => \ArchonDigital\AutoBlog\License\LicenseStatus::TYPE_ANNUAL,
				'plan'                => \ArchonDigital\AutoBlog\License\LicenseStatus::PLAN_PRO_ANNUAL,
				'server_issued'       => true,
				'expires_at'          => gmdate( 'Y-m-d H:i:s', $real_now + 86400 * 120 ),
				'offline_ttl_seconds' => 604800,
				'verified_at'         => gmdate( 'Y-m-d H:i:s', $real_now - 60 ),
				'site_hash'           => \ArchonDigital\AutoBlog\License\LicenseRepository::current_site_hash(),
			);
		};
		add_filter( 'pre_option_' . \ArchonDigital\AutoBlog\License\LicenseRepository::OPTION_KEY, $tamper_filter );
		$tamper_decision = \ArchonDigital\AutoBlog\License\EntitlementResolver::from_repository()->resolve();
		remove_filter( 'pre_option_' . \ArchonDigital\AutoBlog\License\LicenseRepository::OPTION_KEY, $tamper_filter );

		$check_ready   = $provider->is_ready() ? 1 : 0;
		$check_status_ok = ! empty( $status['ok'] ) ? 1 : 0;
		$check_status_val = (string) ( $status['status'] ?? '' );
		$check_status_free = ( $check_status_val === \ArchonDigital\AutoBlog\License\LicenseStatus::FREE ) ? 1 : 0;
		$check_plan_free   = ( ( $status['plan'] ?? '' ) === \ArchonDigital\AutoBlog\License\LicenseStatus::PLAN_FREE ) ? 1 : 0;
		$check_val_ok      = ! empty( $validate['ok'] ) ? 1 : 0;
		$check_val_free    = ( ( $validate['status'] ?? '' ) === \ArchonDigital\AutoBlog\License\LicenseStatus::FREE ) ? 1 : 0;
		$check_act_empty   = empty( $act_key['ok'] ) ? 1 : 0;
		$check_act_err     = ( ( $act_key['error_code'] ?? '' ) === \ArchonDigital\AutoBlog\License\LicenseStatus::ERROR_INVALID_LICENSE ) ? 1 : 0;
		$check_deact_ok    = ! empty( $deact['ok'] ) ? 1 : 0;
		$check_deact_st    = ( ( $deact['status'] ?? '' ) === \ArchonDigital\AutoBlog\License\LicenseStatus::DEACTIVATED ) ? 1 : 0;
		$check_slot_rel    = ( ( $deact['remote_slot_released'] ?? true ) === false ) ? 1 : 0;
		$check_tamper_prem = empty( $tamper_decision['is_premium'] ) ? 1 : 0;
		$check_tamper_rsn  = ( ( $tamper_decision['reason'] ?? '' ) === 'freemius_sdk_not_entitled' ) ? 1 : 0;

		$provider_ok = $check_ready
			&& $check_status_ok
			&& $check_status_free
			&& $check_plan_free
			&& $check_val_ok
			&& $check_val_free
			&& $check_act_empty
			&& $check_act_err
			&& $check_deact_ok
			&& $check_deact_st
			&& $check_slot_rel
			&& $check_tamper_prem
			&& $check_tamper_rsn;

		if ( $provider_ok ) {
			echo "FREEMIUS_PROVIDER_REAL_SDK_OK=1\n";
		} else {
			echo sprintf(
				"FREEMIUS_PROVIDER_REAL_SDK_FAIL rdy=%d st_ok=%d st=%s pl=%s val_ok=%d val_st=%s act_emp=%d act_err=%s deact_ok=%d deact_st=%s slot_rel=%d tamp_free=%d tamp_rsn=%s iso_pre=%d\n",
				$check_ready,
				$check_status_ok,
				(string) ( $status['status'] ?? '' ),
				(string) ( $status['plan'] ?? '' ),
				$check_val_ok,
				(string) ( $validate['status'] ?? '' ),
				$check_act_empty,
				(string) ( $act_key['error_code'] ?? '' ),
				$check_deact_ok,
				(string) ( $deact['status'] ?? '' ),
				$check_slot_rel,
				$check_tamper_prem,
				(string) ( $tamper_decision['reason'] ?? '' ),
				(int) ( $GLOBALS['adab_probe_iso_hits']['pre_option'] ?? 0 )
			);
			$GLOBALS['adab_probe_exit_code'] = 1;
		}
		return;
	}

	if ( $probe === 'freemius-trial-real-sdk' ) {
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
			echo "FREEMIUS_TRIAL_REAL_SDK_SKIPPED=1\n";
			return;
		}

		$sdk = \ArchonDigital\AutoBlog\License\FreemiusBootstrap::boot_for_testing(
			\ArchonDigital\AutoBlog\License\UpdateGuard::CHANNEL_GLOBAL_PRO,
			'pk_test_1234567890abcdef',
			$real_sdk_path
		);

		if ( ! is_object( $sdk ) || ! class_exists( 'Freemius' ) || ! class_exists( 'FS_Plugin_Plan' ) ) {
			echo "FREEMIUS_TRIAL_REAL_SDK_FAIL missing_classes\n";
			$GLOBALS['adab_probe_exit_code'] = 1;
			return;
		}

		foreach ( array( '_get_plan_by_id', 'start_trial', 'get_activation_url' ) as $m ) {
			if ( ! method_exists( 'Freemius', $m ) || ! ( new \ReflectionMethod( 'Freemius', $m ) )->isPublic() ) {
				echo "FREEMIUS_TRIAL_REAL_SDK_FAIL fs_method={$m}\n";
				$GLOBALS['adab_probe_exit_code'] = 1;
				return;
			}
		}
		foreach ( array( 'is_free', 'has_trial' ) as $pm ) {
			if ( ! method_exists( 'FS_Plugin_Plan', $pm ) || ! ( new \ReflectionMethod( 'FS_Plugin_Plan', $pm ) )->isPublic() ) {
				echo "FREEMIUS_TRIAL_REAL_SDK_FAIL plan_method={$pm}\n";
				$GLOBALS['adab_probe_exit_code'] = 1;
				return;
			}
		}
		$get_plan_name_ref = new \ReflectionMethod( 'Freemius', 'get_plan_by_name' );
		$sync_lic_ref      = new \ReflectionMethod( 'Freemius', '_sync_license' );
		if ( ! $get_plan_name_ref->isPrivate() || ! $sync_lic_ref->isPrivate() ) {
			echo "FREEMIUS_TRIAL_REAL_SDK_FAIL unexpected_private_visibility\n";
			$GLOBALS['adab_probe_exit_code'] = 1;
			return;
		}

		$orig_state = get_option( \ArchonDigital\AutoBlog\License\LicenseRepository::OPTION_KEY, null );
		delete_option( \ArchonDigital\AutoBlog\License\LicenseRepository::OPTION_KEY );

		try {
			$trial_service = new \ArchonDigital\AutoBlog\License\FreemiusTrialService();
			$elig          = $trial_service->check_eligibility();
			$summary       = $trial_service->get_status_summary();
			$req           = $trial_service->request_trial();
			$ent           = \ArchonDigital\AutoBlog\License\EntitlementResolver::from_repository()->resolve();

			$guard_blocks  = \ArchonDigital\AutoBlog\License\FreemiusBootstrap::is_sandbox_e2e_guard_enabled()
				&& \ArchonDigital\AutoBlog\License\FreemiusBootstrap::environment_mode( $sdk ) !== 'sandbox';
			$expected_rsns = $guard_blocks
				? array( 'sandbox_required_live_detected', 'sandbox_mode_unverified' )
				: array( 'not_opted_in' );
			$expected_ui   = $guard_blocks ? 'sandbox_blocked' : 'not_opted_in';

			$check_ready    = ! empty( $elig['sdk_ready'] ) ? 1 : 0;
			$check_elig     = ( isset( $elig['eligible'] ) && $elig['eligible'] === false ) ? 1 : 0;
			$check_reason   = in_array( (string) ( $elig['reason'] ?? '' ), $expected_rsns, true ) ? 1 : 0;
			$check_ui       = ( ( $summary['ui_state'] ?? '' ) === $expected_ui ) ? 1 : 0;
			$check_tr_act   = ( isset( $summary['trial_active'] ) && $summary['trial_active'] === false ) ? 1 : 0;
			$check_req_emp  = empty( $req['ok'] ) ? 1 : 0;
			$check_req_rsn  = in_array( (string) ( $req['reason'] ?? '' ), $expected_rsns, true ) ? 1 : 0;
			$check_ent_prem = empty( $ent['is_premium'] ) ? 1 : 0;

			$ok = $check_ready
				&& $check_elig
				&& $check_reason
				&& $check_ui
				&& $check_tr_act
				&& $check_req_emp
				&& $check_req_rsn
				&& $check_ent_prem;

			if ( $ok ) {
				echo "FREEMIUS_TRIAL_REAL_SDK_OK=1\n";
			} else {
				echo sprintf(
					"FREEMIUS_TRIAL_REAL_SDK_FAIL rdy=%d elig=%d rsn=%s ui=%s tr_act=%s req_emp=%d req_rsn=%s prem=%d iso_pre=%d\n",
					$check_ready,
					$check_elig,
					(string) ( $elig['reason'] ?? '' ),
					(string) ( $summary['ui_state'] ?? '' ),
					isset( $summary['trial_active'] ) ? ( $summary['trial_active'] ? '1' : '0' ) : 'null',
					$check_req_emp,
					(string) ( $req['reason'] ?? '' ),
					! empty( $ent['is_premium'] ) ? 1 : 0,
					(int) ( $GLOBALS['adab_probe_iso_hits']['pre_option'] ?? 0 )
				);
				$GLOBALS['adab_probe_exit_code'] = 1;
			}
		} finally {
			if ( $orig_state !== null ) {
				update_option( \ArchonDigital\AutoBlog\License\LicenseRepository::OPTION_KEY, $orig_state, false );
			} else {
				delete_option( \ArchonDigital\AutoBlog\License\LicenseRepository::OPTION_KEY );
			}
		}
		return;
	}

	if ( $probe === 'freemius-trial-no-autostart' ) {
		$GLOBALS['adab_test_no_autostart_trial_calls'] = 0;

		if ( ! function_exists( 'fs_dynamic_init' ) ) {
			function fs_dynamic_init( array $args ) {
				unset( $args );
				return new class {
					public function get_id(): string { return '49149'; }
					public function is_registered( bool $ignore_anon = false ): bool { unset( $ignore_anon ); return false; }
					public function is_paying(): bool { return false; }
					public function is_trial(): bool { return false; }
					public function can_use_premium_code(): bool { return false; }
					public function start_trial( $plan_name = false, $add_sticky_notice = false ): bool {
						unset( $plan_name, $add_sticky_notice );
						$GLOBALS['adab_test_no_autostart_trial_calls']++;
						return true;
					}
				};
			}
		}

		$sdk1 = \ArchonDigital\AutoBlog\License\FreemiusBootstrap::boot_for_testing(
			\ArchonDigital\AutoBlog\License\UpdateGuard::CHANNEL_GLOBAL_PRO,
			'pk_test_1234567890abcdef'
		);
		$sdk2 = \ArchonDigital\AutoBlog\License\FreemiusBootstrap::boot();
		$sdk3 = ada_fs();
		\ArchonDigital\AutoBlog\Core\Plugin::boot();

		$ok = is_object( $sdk1 )
			&& $sdk1 === $sdk2
			&& $sdk2 === $sdk3
			&& \ArchonDigital\AutoBlog\License\FreemiusBootstrap::init_count() === 1
			&& (int) $GLOBALS['adab_test_no_autostart_trial_calls'] === 0
			&& ! $sdk1->is_trial();

		echo $ok ? "FREEMIUS_TRIAL_NO_AUTOSTART_OK=1\n" : "FREEMIUS_TRIAL_NO_AUTOSTART_FAIL\n";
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

	if ( $probe === 'freemius-sync-listener-real-sdk' ) {
		$sdk_path = \ArchonDigital\AutoBlog\License\FreemiusBootstrap::sdk_path();
		if ( ! is_file( $sdk_path ) || ! is_readable( $sdk_path ) ) {
			echo "FREEMIUS_SYNC_REAL_SDK_SKIPPED=1 reason=sdk_missing\n";
			return;
		}

		\ArchonDigital\AutoBlog\License\FreemiusSyncListener::reset_for_testing();
		\ArchonDigital\AutoBlog\License\FreemiusSyncListener::register();

		$sdk = \ArchonDigital\AutoBlog\License\FreemiusBootstrap::boot_for_testing(
			\ArchonDigital\AutoBlog\License\UpdateGuard::CHANNEL_GLOBAL_PRO,
			'pk_test_1234567890abcdef'
		);

		if ( ! is_object( $sdk ) ) {
			echo "FREEMIUS_SYNC_REAL_SDK_FAIL sdk_not_loaded\n";
			$GLOBALS['adab_probe_exit_code'] = 1;
			return;
		}

		// Calling register() again must remain idempotent (still 1 attached SDK).
		\ArchonDigital\AutoBlog\License\FreemiusSyncListener::register();

		$lic_tag  = method_exists( $sdk, 'get_action_tag' ) ? $sdk->get_action_tag( 'after_license_change' ) : '';
		$acc_tag  = method_exists( $sdk, 'get_action_tag' ) ? $sdk->get_action_tag( 'after_account_connection' ) : '';
		$plan_tag = method_exists( $sdk, 'get_action_tag' ) ? $sdk->get_action_tag( 'after_account_plan_sync' ) : '';

		$attached_ok = \ArchonDigital\AutoBlog\License\FreemiusSyncListener::attached_count_for_testing() === 1
			&& $lic_tag !== ''
			&& has_action( $lic_tag, array( \ArchonDigital\AutoBlog\License\FreemiusSyncListener::class, 'on_after_license_change' ) ) !== false
			&& $acc_tag !== ''
			&& has_action( $acc_tag, array( \ArchonDigital\AutoBlog\License\FreemiusSyncListener::class, 'on_after_account_connection' ) ) !== false
			&& $plan_tag !== ''
			&& has_action( $plan_tag, array( \ArchonDigital\AutoBlog\License\FreemiusSyncListener::class, 'on_after_account_plan_sync' ) ) !== false
			&& \ArchonDigital\AutoBlog\License\FreemiusBootstrap::init_count() === 1;

		$sync_wp_org = \ArchonDigital\AutoBlog\License\FreemiusSyncListener::sync_from_event(
			'after_account_connection',
			null,
			null,
			\ArchonDigital\AutoBlog\License\UpdateGuard::CHANNEL_WP_ORG_FREE
		);

		$sync_invalid = \ArchonDigital\AutoBlog\License\FreemiusSyncListener::sync_from_event(
			'after_account_plan_sync',
			null,
			null,
			'bogus_channel'
		);

		$ok = $attached_ok
			&& empty( $sync_wp_org['ok'] )
			&& ( $sync_wp_org['reason'] ?? '' ) === 'channel_not_global_pro'
			&& empty( $sync_invalid['ok'] )
			&& ( $sync_invalid['reason'] ?? '' ) === 'channel_invalid'
			&& \ArchonDigital\AutoBlog\License\FreemiusBootstrap::init_count() === 1;

		if ( $ok ) {
			echo "FREEMIUS_SYNC_REAL_SDK_OK=1\n";
		} else {
			echo "FREEMIUS_SYNC_REAL_SDK_FAIL\n";
			$GLOBALS['adab_probe_exit_code'] = 1;
		}
		return;
	}

	echo "UNKNOWN_PROBE\n";
	$GLOBALS['adab_probe_exit_code'] = 1;
}

echo "ArchonDigital AutoBlog — Stage 1–7 test suite\n";
echo 'PHP ' . PHP_VERSION . ' | WordPress ' . get_bloginfo( 'version' ) . "\n";

$runner_baseline_ob   = ob_get_level();
$runner               = new TestRunner( $runner_baseline_ob );
$runner_completed     = false;
$runner_current_suite = 'bootstrap';
$runner_in_throwable  = false;

register_shutdown_function(
	static function () use ( &$runner_completed, &$runner_current_suite, $runner_baseline_ob, &$runner_in_throwable, $runner ): void {
		while ( ob_get_level() > $runner_baseline_ob ) {
			@ob_end_clean();
		}

		if ( $runner_completed ) {
			return;
		}

		$last_err   = error_get_last();
		$fatal_mask = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
		$is_fatal   = is_array( $last_err ) && ( ( (int) ( $last_err['type'] ?? 0 ) & $fatal_mask ) !== 0 );

		if ( ! $runner_in_throwable ) {
			if ( $is_fatal ) {
				$detail = sprintf(
					'%s in %s:%d',
					(string) ( $last_err['message'] ?? 'Unknown fatal error' ),
					(string) ( $last_err['file'] ?? 'unknown' ),
					(int) ( $last_err['line'] ?? 0 )
				);
				$runner->record_failure( "Fatal PHP error in {$runner_current_suite}", $detail );
				fwrite( STDERR, "\n[TEST RUNNER FATAL] {$runner_current_suite}: {$detail}\n" );
			} else {
				$runner->record_failure( "Unexpected early termination in {$runner_current_suite}" );
				fwrite( STDERR, "\n[TEST RUNNER ABORT] Unexpected early termination in {$runner_current_suite}\n" );
			}
		}

		$runner->summary();
	}
);

$suites = glob( __DIR__ . '/unit/*.php' );
if ( ! is_array( $suites ) ) {
	$suites = array();
}
sort( $suites );

foreach ( $suites as $suite_file ) {
	$suite_label          = basename( $suite_file );
	$runner_current_suite = $suite_label;
	$suite_ob_baseline    = ob_get_level();

	try {
		require $suite_file;
	} catch ( \Throwable $e ) {
		$runner_in_throwable = true;
		while ( ob_get_level() > $suite_ob_baseline ) {
			@ob_end_clean();
		}
		$detail = sprintf(
			'%s: %s in %s:%d',
			get_class( $e ),
			$e->getMessage(),
			$e->getFile(),
			$e->getLine()
		);
		$runner->record_failure( "Uncaught Throwable in {$suite_label}", $detail );
		fwrite( STDERR, "\n[SUITE EXCEPTION] {$suite_label}: {$detail}\n" );
		$runner_in_throwable = false;
	} finally {
		while ( ob_get_level() > $suite_ob_baseline ) {
			@ob_end_clean();
		}
	}
}

$runner_completed = true;
exit( $runner->summary() );
