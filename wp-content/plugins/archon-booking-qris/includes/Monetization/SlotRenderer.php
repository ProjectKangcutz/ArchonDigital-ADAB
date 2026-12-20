<?php
/**
 * Safe HTML renderer for automatic non-transactional AdSense slots.
 *
 * @package ArchonDigital\BookingQris\Monetization
 */

namespace ArchonDigital\BookingQris\Monetization;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders responsive Google AdSense units strictly outside transactional booking/QRIS/ticket areas.
 */
final class SlotRenderer {

	/**
	 * Runtime lock preventing any ad from rendering inside booking form, QRIS payment, confirmation, or ticket blocks.
	 *
	 * @var bool
	 */
	private static bool $in_transactional_zone = false;

	/**
	 * Enter protected transactional zone (booking form, QRIS payment, confirmation, digital ticket).
	 *
	 * @return void
	 */
	public static function enter_transactional_zone(): void {
		self::$in_transactional_zone = true;
	}

	/**
	 * Leave protected transactional zone.
	 *
	 * @return void
	 */
	public static function leave_transactional_zone(): void {
		self::$in_transactional_zone = false;
	}

	/**
	 * Render an automatic AdSense unit for a whitelisted non-transactional placement.
	 *
	 * @param string $placement Placement identifier.
	 * @return string Escaped HTML markup or empty string when blocked/disallowed.
	 */
	public static function render( string $placement ): string {
		if ( self::$in_transactional_zone || ! MonetizationManager::is_enabled() ) {
			return '';
		}

		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'is_feed' ) && is_feed() ) ) {
			return '';
		}

		$placement = sanitize_key( $placement );
		if ( ! MonetizationManager::is_valid_placement( $placement ) ) {
			return '';
		}

		$is_admin_slot = 'admin_dashboard_bottom' === $placement;
		if ( $is_admin_slot && ( ! is_admin() || ! current_user_can( 'manage_options' ) ) ) {
			return '';
		}

		if ( ! $is_admin_slot && is_admin() ) {
			return '';
		}

		MonetizationManager::enqueue_adsense_script();

		$wrap_class = $is_admin_slot
			? 'abq-admin-ad-slot abq-admin-ad-slot--' . $placement
			: 'abq-ad-slot abq-ad-slot--' . $placement;

		$unit_class = $is_admin_slot ? 'abq-admin-ad-unit' : 'abq-ad-unit';

		ob_start();
		?>
		<aside class="<?php echo esc_attr( $wrap_class ); ?>" aria-label="<?php esc_attr_e( 'Iklan', 'archon-booking-qris' ); ?>">
			<div class="<?php echo esc_attr( $unit_class ); ?>">
				<ins
					class="adsbygoogle"
					style="display:block"
					data-ad-client="<?php echo esc_attr( MonetizationManager::ADSENSE_CLIENT_ID ); ?>"
					data-ad-slot="<?php echo esc_attr( MonetizationManager::ADSENSE_SLOT_ID ); ?>"
					data-ad-format="auto"
					data-full-width-responsive="true"
				></ins>
				<script>(adsbygoogle = window.adsbygoogle || []).push({});</script>
			</div>
		</aside>
		<?php
		return (string) ob_get_clean();
	}
}
