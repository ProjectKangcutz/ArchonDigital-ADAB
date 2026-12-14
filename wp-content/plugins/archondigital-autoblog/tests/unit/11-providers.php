<?php
/**
 * Stage 2 BYOK Provider Foundation: autoloading, schema v2, encrypted config
 * persistence, single-active-provider consistency, transport hardening,
 * Gemini & OpenAI adapter behavior, UsageLogger SQL NULL integrity,
 * capability/nonce enforcement, and secret-free HTML rendering.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Admin\Admin;
use ArchonDigital\AutoBlog\Admin\Dashboard;
use ArchonDigital\AutoBlog\Admin\ProvidersPage;
use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Database\Installer;
use ArchonDigital\AutoBlog\Database\MigrationManager;
use ArchonDigital\AutoBlog\Providers\ConnectionTestResult;
use ArchonDigital\AutoBlog\Providers\GeminiProvider;
use ArchonDigital\AutoBlog\Providers\HttpTransport;
use ArchonDigital\AutoBlog\Providers\OpenAiProvider;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderException;
use ArchonDigital\AutoBlog\Providers\ProviderInterface;
use ArchonDigital\AutoBlog\Providers\ProviderRegistry;
use ArchonDigital\AutoBlog\Security\SecretManager;
use ArchonDigital\AutoBlog\Security\SecretUnavailableException;
use ArchonDigital\AutoBlog\Usage\UsageLogger;

$runner->suite( '11 Stage 2 BYOK Providers & Schema v2' );

global $wpdb;

// --- 1. Autoloader resolves all 10 Stage 2 classes / interfaces ------------
$runner->assert( interface_exists( ProviderInterface::class ), 'interface_exists(ProviderInterface)' );
$stage2_classes = array(
	ProviderException::class,
	ConnectionTestResult::class,
	HttpTransport::class,
	ProviderConfigRepository::class,
	GeminiProvider::class,
	OpenAiProvider::class,
	ProviderRegistry::class,
	UsageLogger::class,
	ProvidersPage::class,
);
foreach ( $stage2_classes as $class_name ) {
	$runner->assert( class_exists( $class_name ), "class_exists({$class_name})" );
}

// --- 2. Schema v2 migration & idempotency ----------------------------------
$usage_table = Database::table_name( 'usage_logs' );
$col_row     = $wpdb->get_row(
	$wpdb->prepare(
		"SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
		 FROM information_schema.COLUMNS
		 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'model'",
		$usage_table
	),
	ARRAY_A
);
$runner->assert( is_array( $col_row ) && $col_row['COLUMN_NAME'] === 'model', 'adab_usage_logs has model column' );
$runner->assert( is_array( $col_row ) && strtolower( (string) $col_row['IS_NULLABLE'] ) === 'yes', 'adab_usage_logs.model is NULLable' );

$usage_indexes = $wpdb->get_col(
	$wpdb->prepare(
		"SELECT DISTINCT INDEX_NAME
		 FROM information_schema.STATISTICS
		 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s",
		$usage_table
	)
);
$runner->assert( in_array( 'idx_usage_model_created', $usage_indexes, true ), 'index idx_usage_model_created exists on usage_logs' );

$v2_messages = Installer::install_schema_v2();
$runner->assert_same( array(), $v2_messages, 'install_schema_v2() is idempotent on re-run' );

update_option( 'adab_schema_version', 1 );
$runner->assert( MigrationManager::run_pending(), 'MigrationManager upgrades cleanly from v1 through TARGET_VERSION' );
$runner->assert_same( MigrationManager::TARGET_VERSION, MigrationManager::current_version(), 'schema version advances to MigrationManager::TARGET_VERSION' );
$post_mig_indexes = $wpdb->get_col(
	$wpdb->prepare(
		"SELECT DISTINCT INDEX_NAME
		 FROM information_schema.STATISTICS
		 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s",
		$usage_table
	)
);
$runner->assert( in_array( 'idx_usage_model_created', $post_mig_indexes, true ), 'Stage 2 index idx_usage_model_created preserved after migration from v1' );

// --- 3. Provider adapters: model normalization, auth headers, no URL key ---
$captured_requests = array();
$mock_sender       = static function ( string $url, array $args ) use ( &$captured_requests ) {
	$captured_requests[] = array( 'url' => $url, 'args' => $args );
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => wp_json_encode( array( 'name' => 'models/gemini-3.8-flash', 'id' => 'gpt-6.2-sol' ) ),
	);
};
$transport = new HttpTransport( $mock_sender );
$gemini    = new GeminiProvider( $transport );
$openai    = new OpenAiProvider( $transport );

$runner->assert_same( 'gemini-3.8-flash', $gemini->default_model(), 'Gemini default model is gemini-3.8-flash' );
$runner->assert_same( array( 'gemini-3.8-flash', 'gemini-3.5-flash-lite' ), $gemini->preset_models(), 'Gemini preset models match spec' );
$runner->assert_same( 'gemini-3.8-flash', $gemini->normalize_model( 'models/gemini-3.8-flash' ), 'Gemini strips leading models/ prefix cleanly' );
$runner->assert( ! $gemini->is_valid_model_format( 'models/models/bad/path' ), 'Gemini rejects nested path after single prefix strip' );

$runner->assert_same( 'gpt-6.2-sol', $openai->default_model(), 'OpenAI default model is gpt-6.2-sol' );
$runner->assert_same( array( 'gpt-6.2-sol', 'gpt-6.2-astra' ), $openai->preset_models(), 'OpenAI preset models match spec' );

$fake_gemini_key = 'AIzaTestFakeKey_' . bin2hex( random_bytes( 6 ) );
$fake_openai_key = 'sk-test-fake-' . bin2hex( random_bytes( 6 ) );

$gem_ok = $gemini->test_connection( $fake_gemini_key, 'models/gemini-3.8-flash', 99 );
$runner->assert( $gem_ok->ok, 'Gemini test_connection returns ok on HTTP 200' );
$runner->assert_same( 200, $gem_ok->http_status, 'Gemini HTTP status recorded' );
$runner->assert( strpos( $gem_ok->message, 'Generation, billing, and quota are not verified' ) !== false, 'Gemini success clarifies metadata-only verification' );
$runner->assert( strpos( $gem_ok->message, $fake_gemini_key ) === false, 'Gemini message never contains API key' );

$last_gem_req = $captured_requests[0];
$runner->assert_same( 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.8-flash', $last_gem_req['url'], 'Gemini endpoint avoids models/models/ and contains no key' );
$runner->assert( strpos( $last_gem_req['url'], $fake_gemini_key ) === false, 'Gemini API key absent from URL' );
$runner->assert_same( $fake_gemini_key, $last_gem_req['args']['headers']['x-goog-api-key'] ?? '', 'Gemini sends key in x-goog-api-key header' );
$runner->assert_same( 0, $last_gem_req['args']['redirection'] ?? -1, 'Gemini transport disables redirects (redirection => 0)' );
$runner->assert_same( true, $last_gem_req['args']['sslverify'] ?? false, 'Gemini transport enforces sslverify => true' );
$runner->assert_same( 30, $last_gem_req['args']['timeout'] ?? 0, 'Connection test timeout clamped to 30s max' );

$oai_ok = $openai->test_connection( $fake_openai_key, 'gpt-6.2-sol', 1 );
$runner->assert( $oai_ok->ok, 'OpenAI test_connection returns ok on HTTP 200' );
$last_oai_req = $captured_requests[1];
$runner->assert_same( 'https://api.openai.com/v1/models/gpt-6.2-sol', $last_oai_req['url'], 'OpenAI endpoint URL matches spec' );
$runner->assert( strpos( $last_oai_req['url'], $fake_openai_key ) === false, 'OpenAI API key absent from URL' );
$runner->assert_same( 'Bearer ' . $fake_openai_key, $last_oai_req['args']['headers']['Authorization'] ?? '', 'OpenAI sends Authorization: Bearer header' );
$runner->assert_same( 0, $last_oai_req['args']['redirection'] ?? -1, 'OpenAI transport disables redirects' );
$runner->assert_same( true, $last_oai_req['args']['sslverify'] ?? false, 'OpenAI transport enforces sslverify' );
$runner->assert_same( 5, $last_oai_req['args']['timeout'] ?? 0, 'Connection test timeout clamped to 5s min' );

// --- 4. HTTP error status & WP_Error mapping without raw body/key leaks ----
$status_cases = array(
	401 => 'auth_failed',
	403 => 'auth_failed',
	404 => 'model_not_found',
	429 => 'rate_limited',
	500 => 'server_error',
	302 => 'unexpected_redirect',
);
foreach ( $status_cases as $code => $expected_err_code ) {
	$sentinel_body = 'RAW_SECRET_UPSTREAM_BODY_' . $code . '_' . $fake_openai_key;
	$t_case        = new HttpTransport(
		static function () use ( $code, $sentinel_body ) {
			return array(
				'response' => array( 'code' => $code ),
				'body'     => $sentinel_body,
			);
		}
	);
	$res_gem = ( new GeminiProvider( $t_case ) )->test_connection( $fake_gemini_key, 'gemini-3.8-flash' );
	$res_oai = ( new OpenAiProvider( $t_case ) )->test_connection( $fake_openai_key, 'gpt-6.2-sol' );

	$runner->assert( ! $res_gem->ok && $res_gem->error_code === $expected_err_code, "Gemini maps HTTP {$code} => {$expected_err_code}" );
	$runner->assert( strpos( $res_gem->message, $sentinel_body ) === false, "Gemini HTTP {$code} message does not leak upstream body" );
	$runner->assert( ! $res_oai->ok && $res_oai->error_code === $expected_err_code, "OpenAI maps HTTP {$code} => {$expected_err_code}" );
	$runner->assert( strpos( $res_oai->message, $sentinel_body ) === false, "OpenAI HTTP {$code} message does not leak upstream body" );
}

$t_wperr = new HttpTransport(
	static function () {
		return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
	}
);
$res_net = ( new GeminiProvider( $t_wperr ) )->test_connection( $fake_gemini_key, 'gemini-3.8-flash' );
$runner->assert( ! $res_net->ok && $res_net->error_code === 'network_error', 'WP_Error maps safely to network_error' );

// --- 5. Repository encryption, fail-closed, blank-key preserve, single active
$cfg_table      = Database::table_name( 'provider_configs' );
$existing_cfgs  = $wpdb->get_results( "SELECT * FROM {$cfg_table} WHERE name = 'default'", ARRAY_A ); // phpcs:ignore
$created_usage  = array();

$wpdb->query( "DELETE FROM {$cfg_table} WHERE name = 'default'" ); // phpcs:ignore

$test_master_b64 = base64_encode( random_bytes( 32 ) );
$test_secrets    = new SecretManager( $test_master_b64 );
$no_key_secrets  = new SecretManager( '' );
$repo            = new ProviderConfigRepository();

// Fail-closed without master key.
try {
	$repo->save( 'gemini', array( 'model' => 'gemini-3.8-flash', 'api_key' => $fake_gemini_key, 'is_active' => true ), $no_key_secrets );
	$runner->assert( false, 'save() with API key fails closed without ADAB_MASTER_KEY' );
} catch ( SecretUnavailableException $e ) {
	$runner->assert( true, 'save() with API key fails closed without ADAB_MASTER_KEY' );
}

// Save encrypted keys for both providers; only gemini active.
$repo->save_all(
	'gemini',
	array(
		'gemini' => array(
			'model'           => 'gemini-3.5-flash-lite',
			'timeout_seconds' => 45,
			'api_key'         => $fake_gemini_key,
		),
		'openai' => array(
			'model'           => 'gpt-6.2-astra',
			'timeout_seconds' => 60,
			'api_key'         => $fake_openai_key,
		),
	),
	$test_secrets
);

$raw_gem = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$cfg_table} WHERE provider = %s AND name = 'default'", 'gemini' ), ARRAY_A ); // phpcs:ignore
$runner->assert( is_array( $raw_gem ) && ! empty( $raw_gem['encrypted_key'] ), 'encrypted_key persisted in provider_configs' );
$runner->assert( strpos( (string) $raw_gem['encrypted_key'], $fake_gemini_key ) === false, 'DB ciphertext does not contain plaintext API key' );
$runner->assert_same( $fake_gemini_key, $repo->decrypt_key( 'gemini', $test_secrets ), 'decrypt_key() roundtrips Gemini API key' );
$runner->assert_same( $fake_openai_key, $repo->decrypt_key( 'openai', $test_secrets ), 'decrypt_key() roundtrips OpenAI API key' );

// Fail-closed decrypt without master key.
try {
	$repo->decrypt_key( 'gemini', $no_key_secrets );
	$runner->assert( false, 'decrypt_key() fails closed without ADAB_MASTER_KEY' );
} catch ( SecretUnavailableException $e ) {
	$runner->assert( true, 'decrypt_key() fails closed without ADAB_MASTER_KEY' );
}

// Single active provider invariant.
$active_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$cfg_table} WHERE name = 'default' AND is_active = 1" ); // phpcs:ignore
$runner->assert_same( 1, $active_count, 'exactly one active provider after save_all(gemini)' );
$runner->assert_same( 'gemini', $repo->get_active_provider(), 'active provider is gemini' );

// Update model/timeout with empty key preserves existing ciphertext; switch active to openai.
$repo->save_all(
	'openai',
	array(
		'gemini' => array(
			'model'           => 'gemini-3.8-flash',
			'timeout_seconds' => 200, // clamped to 120
			'api_key'         => '',
		),
		'openai' => array(
			'model'           => 'gpt-6.2-sol',
			'timeout_seconds' => 2, // clamped to 5
			'api_key'         => '',
		),
	),
	$test_secrets
);

$safe_all = $repo->get_all();
$runner->assert_same( $fake_gemini_key, $repo->decrypt_key( 'gemini', $test_secrets ), 'empty key on save preserves existing Gemini ciphertext' );
$runner->assert_same( $fake_openai_key, $repo->decrypt_key( 'openai', $test_secrets ), 'empty key on save preserves existing OpenAI ciphertext' );
$runner->assert_same( 120, $safe_all['gemini']['timeout_seconds'], 'timeout upper-clamped to 120s' );
$runner->assert_same( 5, $safe_all['openai']['timeout_seconds'], 'timeout lower-clamped to 5s' );
$runner->assert_same( 'openai', $repo->get_active_provider(), 'active provider switched atomically to openai' );
$runner->assert( ! $safe_all['gemini']['is_active'] && $safe_all['openai']['is_active'], 'at most one provider marked active' );
$runner->assert( ! array_key_exists( 'encrypted_key', $safe_all['openai'] ), 'get_all() never exposes ciphertext or key material' );

// --- 6. Rendered ProvidersPage & Dashboard contain zero plaintext secrets ---
$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
if ( $admins ) {
	wp_set_current_user( $admins[0]->ID );
	ob_start();
	ProvidersPage::render();
	$page_html = ob_get_clean();

	$runner->assert( strpos( $page_html, 'AI Providers (BYOK)' ) !== false, 'ProvidersPage renders heading for admin' );
	$runner->assert( strpos( $page_html, 'Configured (encrypted)' ) !== false, 'ProvidersPage shows encrypted status badge' );
	$runner->assert( strpos( $page_html, $fake_gemini_key ) === false, 'ProvidersPage HTML never contains Gemini plaintext key' );
	$runner->assert( strpos( $page_html, $fake_openai_key ) === false, 'ProvidersPage HTML never contains OpenAI plaintext key' );
	$runner->assert( strpos( $page_html, (string) $raw_gem['encrypted_key'] ) === false, 'ProvidersPage HTML never contains stored ciphertext' );
	$runner->assert( strpos( $page_html, 'value=""' ) !== false, 'ProvidersPage password input renders empty value=""' );

	ob_start();
	Dashboard::render();
	$dash_html = ob_get_clean();
	$runner->assert( strpos( $dash_html, 'OpenAI' ) !== false && strpos( $dash_html, 'gpt-6.2-sol' ) !== false, 'Dashboard Providers card reflects active OpenAI model' );
	$runner->assert( strpos( $dash_html, $fake_openai_key ) === false, 'Dashboard HTML never contains API key' );
} else {
	$runner->assert( false, 'administrator user required for ProvidersPage render checks' );
}

// Clear key action clears encrypted fields and deactivates provider.
$runner->assert( $repo->clear_key( 'openai' ), 'clear_key() succeeds' );
$runner->assert_same( null, $repo->decrypt_key( 'openai', $test_secrets ), 'cleared key returns null on decrypt' );
$runner->assert_same( null, $repo->get_active_provider(), 'clear_key() deactivates cleared active provider' );

// --- 7. UsageLogger SQL NULL integrity -------------------------------------
$logged = UsageLogger::record(
	array(
		'provider'    => 'gemini',
		'model'       => 'gemini-3.8-flash',
		'operation'   => 'connection_test',
		'duration_ms' => 142,
		'status'      => 'success',
		'tokens_in'   => null,
		'tokens_out'  => null,
		'cost_usd'    => null,
		'job_id'      => null,
		'article_id'  => null,
	)
);
$runner->assert( $logged, 'UsageLogger::record() inserts connection_test row' );
$usage_id = (int) $wpdb->insert_id;
if ( $usage_id > 0 ) {
	$created_usage[] = $usage_id;
	$usage_row       = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$usage_table} WHERE id = %d", $usage_id ), ARRAY_A ); // phpcs:ignore
	$runner->assert_same( 'gemini', $usage_row['provider'] ?? '', 'usage_logs stores provider' );
	$runner->assert_same( 'gemini-3.8-flash', $usage_row['model'] ?? '', 'usage_logs stores model' );
	$runner->assert_same( 'connection_test', $usage_row['operation'] ?? '', 'usage_logs stores operation' );
	$runner->assert_same( '142', (string) ( $usage_row['duration_ms'] ?? '' ), 'usage_logs stores duration_ms' );
	$runner->assert_same( null, $usage_row['tokens_in'], 'tokens_in remains SQL NULL (not 0)' );
	$runner->assert_same( null, $usage_row['tokens_out'], 'tokens_out remains SQL NULL (not 0)' );
	$runner->assert_same( null, $usage_row['cost_usd'], 'cost_usd remains SQL NULL (not 0.00)' );
	$runner->assert_same( null, $usage_row['job_id'], 'job_id remains SQL NULL' );
	$runner->assert_same( null, $usage_row['article_id'], 'article_id remains SQL NULL' );
}

// --- 8. Capability & Nonce enforcement via subprocess probes ---------------
$php_bin = PHP_BINARY;
$run_php = dirname( __DIR__ ) . '/run.php';

foreach ( array( 'providers-save-cap-denied', 'providers-test-cap-denied', 'providers-clear-cap-denied' ) as $cap_probe ) {
	$out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=' . escapeshellarg( $cap_probe ) . ' 2>&1' );
	$runner->assert(
		strpos( $out, 'WP_DIE_STATUS=403' ) !== false && strpos( $out, 'HANDLER_RETURNED_WITHOUT_DYING' ) === false,
		"{$cap_probe} denies unauthorized user with HTTP 403"
	);
}

foreach ( array( 'providers-save-nonce-invalid', 'providers-test-nonce-invalid', 'providers-clear-nonce-invalid' ) as $nonce_probe ) {
	$out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=' . escapeshellarg( $nonce_probe ) . ' 2>&1' );
	$runner->assert(
		strpos( $out, 'HANDLER_RETURNED_WITHOUT_DYING' ) === false,
		"{$nonce_probe} rejects invalid nonce"
	);
}

// --- Cleanup sentinel rows & restore prior provider_configs ----------------
$wpdb->query( "DELETE FROM {$cfg_table} WHERE name = 'default'" ); // phpcs:ignore
if ( is_array( $existing_cfgs ) ) {
	foreach ( $existing_cfgs as $row ) {
		unset( $row['id'] );
		$wpdb->insert( $cfg_table, $row ); // phpcs:ignore
	}
}
foreach ( $created_usage as $uid ) {
	$wpdb->delete( $usage_table, array( 'id' => $uid ) ); // phpcs:ignore
}
wp_set_current_user( 0 );
