<?php
/**
 * Thrown when no valid master key or AEAD algorithm is available; callers must fail closed.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Security;

defined( 'ABSPATH' ) || exit;

class SecretUnavailableException extends \RuntimeException {
}
