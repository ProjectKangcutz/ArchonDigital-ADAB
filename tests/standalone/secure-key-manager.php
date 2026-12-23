<?php
/**
 * Standalone Secure Key Manager regression gate.
 *
 * Exercises the production KeyManager against isolated WordPress option/database
 * stubs. The full WordPress/Laragon suite remains a separate required check.
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    foreach (array('AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT') as $name) {
        if (!defined($name)) {
            define($name, 'adab-test-salt-' . $name . '-0123456789-abcdefghijklmnopqrstuvwxyz');
        }
    }

    $GLOBALS['adab_test_options'] = array();
    $GLOBALS['adab_test_autoload'] = array();
    $GLOBALS['adab_test_db_mode'] = 'empty';

    function get_option($name, $default = false) {
        return array_key_exists($name, $GLOBALS['adab_test_options']) ? $GLOBALS['adab_test_options'][$name] : $default;
    }
    function add_option($name, $value, $deprecated = '', $autoload = 'yes') {
        if (array_key_exists($name, $GLOBALS['adab_test_options'])) return false;
        $GLOBALS['adab_test_options'][$name] = $value;
        $GLOBALS['adab_test_autoload'][$name] = $autoload;
        return true;
    }
    function update_option($name, $value, $autoload = null) {
        $GLOBALS['adab_test_options'][$name] = $value;
        if ($autoload !== null) $GLOBALS['adab_test_autoload'][$name] = $autoload;
        return true;
    }

    class ADAB_Test_WPDB {
        public $last_error = '';
        public function esc_like($value) { return addcslashes($value, '_%\\\\'); }
        public function prepare($query, ...$args) { return $query; }
        public function get_var($query) {
            if (strpos($query, 'SHOW TABLES LIKE') !== false) {
                return $GLOBALS['adab_test_db_mode'] === 'legacy' ? 'wp_adab_provider_configs' : null;
            }
            if (strpos($query, 'COUNT(*)') !== false) {
                return $GLOBALS['adab_test_db_mode'] === 'legacy' ? '1' : '0';
            }
            return null;
        }
    }
    $GLOBALS['wpdb'] = new ADAB_Test_WPDB();
}

namespace ArchonDigital\AutoBlog\Database {
    final class Database {
        public static function table_name($name) { return 'wp_adab_' . $name; }
    }
}
namespace ArchonDigital\AutoBlog\License {
    final class LicenseRepository {
        public const INSTANCE_OPTION_KEY = 'adab_license_instance';
    }
}

namespace {
    require dirname(__DIR__, 2) . '/includes/Security/KeyManager.php';

    use ArchonDigital\AutoBlog\Security\KeyManager;

    $failures = 0;
    $assert = static function (bool $condition, string $label) use (&$failures): void {
        if (!$condition) {
            ++$failures;
            fwrite(STDERR, "FAIL: {$label}\n");
        } else {
            fwrite(STDOUT, "PASS: {$label}\n");
        }
    };

    $key1 = KeyManager::get_master_key();
    $assert(is_string($key1) && strlen($key1) === 32, 'first activation creates a random 32-byte key');
    $envelope = get_option(KeyManager::OPTION_KEY, null);
    $assert(is_array($envelope), 'key is stored as an authenticated envelope');
    $assert(($GLOBALS['adab_test_autoload'][KeyManager::OPTION_KEY] ?? null) === 'no', 'wrapped key option is non-autoloaded');
    $assert(is_string($key1) && $key1 === KeyManager::get_master_key(), 'repeated activation preserves the same key');

    if (is_array($envelope)) {
        $tampered = $envelope;
        $tampered['ciphertext'] = base64_encode((string) ($tampered['ciphertext'] ?? '') . 'tamper');
        update_option(KeyManager::OPTION_KEY, $tampered, false);
        $assert(KeyManager::get_master_key() === null, 'tampered envelope fails closed');
        $assert(KeyManager::status() === 'key_unwrap_failed', 'tampered envelope reports a non-secret status');
        $assert(get_option(KeyManager::OPTION_KEY) === $tampered, 'tampered envelope is not silently replaced');
        update_option(KeyManager::OPTION_KEY, $envelope, false);
        $assert(KeyManager::get_master_key() === $key1, 'restored envelope unlocks the original key');
    }

    // Existing legacy ciphertext without its original key must block re-keying.
    $GLOBALS['adab_test_options'] = array();
    $GLOBALS['adab_test_db_mode'] = 'legacy';
    $assert(KeyManager::get_master_key() === null, 'legacy ciphertext without its key blocks automatic re-keying');
    $assert(KeyManager::status() === 'legacy_key_required', 'legacy-key requirement is surfaced safely');
    $assert(get_option(KeyManager::OPTION_KEY, null) === null, 'legacy ciphertext check creates no replacement key');

    // Configured legacy ADAB_MASTER_KEY (44-char base64, 64-char hex, raw 32-byte, malformed).
    $raw_legacy = random_bytes(32);
    $prev_env = getenv('ADAB_MASTER_KEY');
    putenv('ADAB_MASTER_KEY=' . base64_encode($raw_legacy));
    $GLOBALS['adab_test_options'] = array();
    $GLOBALS['adab_test_db_mode'] = 'empty';
    $b64_key = KeyManager::get_master_key();
    $assert(is_string($b64_key) && strlen($b64_key) === 32 && $b64_key === $raw_legacy, '44-char base64 ADAB_MASTER_KEY normalizes to raw 32 bytes');
    $assert(get_option(KeyManager::OPTION_KEY, null) === null, 'configured legacy base64 key does not create a wrapped option');

    putenv('ADAB_MASTER_KEY=' . bin2hex($raw_legacy));
    $hex_key = KeyManager::get_master_key();
    $assert(is_string($hex_key) && strlen($hex_key) === 32 && $hex_key === $raw_legacy, '64-char hex ADAB_MASTER_KEY normalizes to raw 32 bytes');

    putenv('ADAB_MASTER_KEY=not-a-valid-key');
    $assert(KeyManager::get_master_key() === null, 'malformed ADAB_MASTER_KEY fails closed');
    $assert(KeyManager::status() === 'invalid_master_key', 'malformed ADAB_MASTER_KEY reports non-secret status');
    $assert(get_option(KeyManager::OPTION_KEY, null) === null, 'malformed ADAB_MASTER_KEY does not trigger key replacement');

    if ($prev_env === false) {
        putenv('ADAB_MASTER_KEY');
    } else {
        putenv('ADAB_MASTER_KEY=' . $prev_env);
    }

    if ($failures > 0) {
        fwrite(STDERR, "Secure Key Manager standalone tests: {$failures} failure(s).\n");
        exit(1);
    }
    fwrite(STDOUT, "Secure Key Manager standalone tests: PASS\n");
}
