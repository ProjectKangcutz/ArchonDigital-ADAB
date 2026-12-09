<?php
/**
 * Plugin capabilities. Authorization always checks capabilities via
 * current_user_can() — never role names — so site owners stay free to
 * compose roles. Stage 1 grants these to the administrator role only.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Security;

defined( 'ABSPATH' ) || exit;

final class Capabilities {

	public const MANAGE_SETTINGS = 'manage_adab_settings';
	public const MANAGE_CONTENT  = 'manage_adab_content';
	public const MANAGE_QUEUE    = 'manage_adab_queue';
	public const VIEW_LOGS       = 'view_adab_logs';

	/**
	 * @return string[]
	 */
	public static function all(): array {
		return array(
			self::MANAGE_SETTINGS,
			self::MANAGE_CONTENT,
			self::MANAGE_QUEUE,
			self::VIEW_LOGS,
		);
	}

	/**
	 * Grant all plugin capabilities to the administrator role.
	 * Idempotent; safe on every activation.
	 */
	public static function register(): void {
		$role = get_role( 'administrator' );
		if ( ! $role ) {
			return;
		}
		foreach ( self::all() as $cap ) {
			$role->add_cap( $cap );
		}
	}

	public static function can( string $capability ): bool {
		return current_user_can( $capability );
	}
}
