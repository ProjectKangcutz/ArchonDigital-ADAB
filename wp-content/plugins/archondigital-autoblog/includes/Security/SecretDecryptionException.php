<?php
/**
 * Thrown on any authentication, integrity, or format failure during secret decryption.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Security;

defined( 'ABSPATH' ) || exit;

class SecretDecryptionException extends \RuntimeException {
}
