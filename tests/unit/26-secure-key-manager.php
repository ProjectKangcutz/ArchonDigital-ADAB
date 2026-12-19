<?php
/**
 * Secure Key Manager: one-time initialization, persistence, and ciphertext safety.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Security\KeyManager;
use ArchonDigital\AutoBlog\Security\SecretManager;

$runner->suite( '26 Secure Key Manager' );

$key_one = KeyManager::get_master_key();
$key_two = KeyManager::get_master_key();

if ( $key_one === null ) {
	$runner->assert( false, 'Secure Key Manager initializes on a supported WordPress installation (reason: ' . KeyManager::status() . ')' );
} else {
	$runner->assert_same( 32, strlen( $key_one ), 'generated or configured data key is exactly 32 bytes' );
	$runner->assert_same( $key_one, $key_two, 'repeated resolution returns the same installation key' );

	$secrets = new SecretManager( $key_one );
	$payload = $secrets->encrypt( 'adab-secure-key-manager-regression' );
	$runner->assert_same(
		'adab-secure-key-manager-regression',
		$secrets->decrypt( $payload ),
		'installation key encrypt/decrypt roundtrip'
	);

	$wrapped = get_option( KeyManager::OPTION_KEY, null );
	if ( is_array( $wrapped ) ) {
		$runner->assert_same( 1, (int) ( $wrapped['v'] ?? 0 ), 'wrapped key envelope has a supported version' );
		$runner->assert( ! in_array( bin2hex( $key_one ), $wrapped, true ), 'raw key is not stored as a plaintext envelope field' );

		// A damaged envelope must fail closed and must not trigger key regeneration.
		$tampered = $wrapped;
		$ciphertext = (string) ( $tampered['ciphertext'] ?? '' );
		$tampered['ciphertext'] = base64_encode( $ciphertext . 'tamper' );
		update_option( KeyManager::OPTION_KEY, $tampered, false );
		$runner->assert_same( null, KeyManager::get_master_key(), 'tampered wrapped key is rejected without replacement' );
		$runner->assert_same( 'key_unwrap_failed', KeyManager::status(), 'tampered wrapped key reports a non-secret failure code' );
		update_option( KeyManager::OPTION_KEY, $wrapped, false );
		$runner->assert_same( $key_one, KeyManager::get_master_key(), 'restoring the original envelope restores key access' );
	} else {
		// A legacy ADAB_MASTER_KEY installation intentionally has no wrapped option.
		$runner->assert(
			( defined( 'ADAB_MASTER_KEY' ) && trim( (string) ADAB_MASTER_KEY ) !== '' )
			|| ( is_string( getenv( 'ADAB_MASTER_KEY' ) ) && trim( (string) getenv( 'ADAB_MASTER_KEY' ) ) !== '' ),
			'no wrapped option is present only when an explicit legacy key is configured'
		);
	}
}
