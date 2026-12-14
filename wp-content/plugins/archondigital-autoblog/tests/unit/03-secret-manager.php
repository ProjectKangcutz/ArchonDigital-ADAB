<?php
/**
 * Secret Manager: key formats, Sodium + OpenSSL roundtrips, tamper and
 * fail-closed behavior. Pure PHP — no database involved.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Security\SecretDecryptionException;
use ArchonDigital\AutoBlog\Security\SecretManager;
use ArchonDigital\AutoBlog\Security\SecretUnavailableException;

$runner->suite( '03 Secret Manager' );

$raw_key  = random_bytes( 32 );
$hex_key  = bin2hex( $raw_key );
$b64_key  = base64_encode( $raw_key );
$secret   = 'sk-test-' . bin2hex( random_bytes( 8 ) );

$runner->assert( SecretManager::sodium_available() || SecretManager::openssl_available(), 'at least one AEAD algorithm available' );

// --- Key encodings -------------------------------------------------------
foreach ( array( 'hex' => $hex_key, 'base64' => $b64_key, 'raw' => $raw_key ) as $label => $material ) {
	$sm = new SecretManager( $material );
	$runner->assert( $sm->is_available(), "master key accepted as {$label}" );
}

// --- Default algorithm roundtrip -----------------------------------------
$sm       = new SecretManager( $b64_key );
$payload  = $sm->encrypt( $secret );
$runner->assert_same( $secret, $sm->decrypt( $payload ), 'default algorithm roundtrip' );
$runner->assert( strpos( $payload['ciphertext'], $secret ) === false, 'ciphertext does not contain plaintext' );
$runner->assert_same( 1, $payload['v'], 'payload carries format version' );

$payload2 = $sm->encrypt( $secret );
$runner->assert( $payload['nonce'] !== $payload2['nonce'], 'nonce is random per encryption' );

// --- Sodium explicit ------------------------------------------------------
if ( SecretManager::sodium_available() ) {
	$sodium = new SecretManager( $raw_key, SecretManager::ALG_SODIUM );
	$p      = $sodium->encrypt( $secret );
	$runner->assert_same( SecretManager::ALG_SODIUM, $p['alg'], 'sodium algorithm recorded' );
	$runner->assert_same( null, $p['tag'], 'sodium tag embedded in ciphertext' );
	$runner->assert_same( $secret, $sodium->decrypt( $p ), 'sodium roundtrip' );
	$runner->assert_same( $secret, $sm->decrypt( $p ), 'cross-instance sodium decrypt (payload-driven)' );
} else {
	echo "  SKIP  sodium not available on this host\n";
}

// --- OpenSSL explicit ------------------------------------------------------
if ( SecretManager::openssl_available() ) {
	$openssl = new SecretManager( $raw_key, SecretManager::ALG_OPENSSL );
	$p       = $openssl->encrypt( $secret );
	$runner->assert_same( SecretManager::ALG_OPENSSL, $p['alg'], 'openssl algorithm recorded' );
	$runner->assert( is_string( $p['tag'] ) && $p['tag'] !== '', 'openssl tag stored separately' );
	$runner->assert_same( 16, strlen( base64_decode( $p['tag'], true ) ), 'openssl valid tag is 16 bytes' );
	$runner->assert_same( $secret, $openssl->decrypt( $p ), 'openssl AES-256-GCM roundtrip with valid tag' );
	$runner->assert_same( $secret, $sm->decrypt( $p ), 'cross-instance openssl decrypt (payload-driven)' );
} else {
	echo "  SKIP  openssl AES-256-GCM not available on this host\n";
}

// --- Empty + unicode plaintext ---------------------------------------------
$runner->assert_same( '', $sm->decrypt( $sm->encrypt( '' ) ), 'empty plaintext roundtrip' );
$unicode = 'pässwörd-üñïçødé';
$runner->assert_same( $unicode, $sm->decrypt( $sm->encrypt( $unicode ) ), 'unicode plaintext roundtrip' );

// --- Tamper resistance ------------------------------------------------------
$tampered = $payload;
$last     = substr( $tampered['ciphertext'], -2, 1 );
$tampered['ciphertext'] = substr( $tampered['ciphertext'], 0, -2 ) . ( $last === 'A' ? 'B' : 'A' ) . '=';
try {
	$sm->decrypt( $tampered );
	$runner->assert( false, 'tampered ciphertext rejected' );
} catch ( SecretDecryptionException $e ) {
	$runner->assert( true, 'tampered ciphertext rejected' );
}

if ( SecretManager::openssl_available() ) {
	$op = $openssl->encrypt( $secret );
	$bad_tag = $op;
	$bad_tag['tag'] = base64_encode( str_repeat( "\x00", 16 ) );
	try {
		$openssl->decrypt( $bad_tag );
		$runner->assert( false, 'invalid authentication tag rejected' );
	} catch ( SecretDecryptionException $e ) {
		$runner->assert( true, 'invalid authentication tag rejected' );
	}

	$missing_tag = $op;
	unset( $missing_tag['tag'] );
	try {
		$openssl->decrypt( $missing_tag );
		$runner->assert( false, 'missing openssl tag rejected' );
	} catch ( SecretDecryptionException $e ) {
		$runner->assert( true, 'missing openssl tag rejected' );
	}

	$empty_tag        = $op;
	$empty_tag['tag'] = '';
	try {
		$openssl->decrypt( $empty_tag );
		$runner->assert( false, 'empty openssl tag rejected' );
	} catch ( SecretDecryptionException $e ) {
		$runner->assert( true, 'empty openssl tag rejected' );
	}

	foreach ( array( 8, 15, 24 ) as $bad_len ) {
		$len_tag        = $op;
		$len_tag['tag'] = base64_encode( random_bytes( $bad_len ) );
		try {
			$openssl->decrypt( $len_tag );
			$runner->assert( false, "invalid openssl tag length ({$bad_len} bytes) rejected" );
		} catch ( SecretDecryptionException $e ) {
			$runner->assert( true, "invalid openssl tag length ({$bad_len} bytes) rejected" );
		}
	}

	$non_b64_tag        = $op;
	$non_b64_tag['tag'] = 'not-base64!!!';
	try {
		$openssl->decrypt( $non_b64_tag );
		$runner->assert( false, 'non-base64 openssl tag rejected' );
	} catch ( SecretDecryptionException $e ) {
		$runner->assert( true, 'non-base64 openssl tag rejected' );
	}
}

$wrong_alg = $payload;
$wrong_alg['alg'] = 'rot13';
try {
	$sm->decrypt( $wrong_alg );
	$runner->assert( false, 'unknown algorithm rejected' );
} catch ( SecretDecryptionException $e ) {
	$runner->assert( true, 'unknown algorithm rejected' );
}

$other = new SecretManager( base64_encode( random_bytes( 32 ) ) );
try {
	$other->decrypt( $payload );
	$runner->assert( false, 'wrong master key rejected' );
} catch ( SecretDecryptionException $e ) {
	$runner->assert( true, 'wrong master key rejected' );
}

// --- Fail closed: no key / invalid key ---------------------------------------
$no_key = new SecretManager( '' );
$runner->assert( ! $no_key->is_available(), 'no master key => unavailable' );
$runner->assert_same( 'no_master_key', $no_key->unavailable_reason(), 'reason code without key' );
try {
	$no_key->encrypt( $secret );
	$runner->assert( false, 'encrypt without key throws SecretUnavailableException' );
} catch ( SecretUnavailableException $e ) {
	$runner->assert( true, 'encrypt without key throws SecretUnavailableException (no plaintext fallback)' );
}
try {
	$no_key->decrypt( $payload );
	$runner->assert( false, 'decrypt without key throws SecretUnavailableException' );
} catch ( SecretUnavailableException $e ) {
	$runner->assert( true, 'decrypt without key throws SecretUnavailableException' );
}

$bad_key = new SecretManager( 'short' );
$runner->assert( ! $bad_key->is_available(), 'invalid master key => unavailable' );
$runner->assert_same( 'invalid_master_key', $bad_key->unavailable_reason(), 'invalid key reason code' );
try {
	$bad_key->encrypt( $secret );
	$runner->assert( false, 'encrypt with invalid key throws' );
} catch ( SecretUnavailableException $e ) {
	$runner->assert( true, 'encrypt with invalid key throws (fail closed)' );
}
