<?php
/**
 * Admin License Management screen (Stage 8B Dual-Channel Integration).
 *
 * Security invariants:
 * - Strictly requires `Capabilities::MANAGE_SETTINGS` (`manage_adab_settings`).
 * - Never renders raw license keys, consumer secrets, tokens, or fingerprints.
 * - Password input always renders empty (`value=""`).
 * - Uses PRG one-shot user transients for status feedback (no secrets in URLs).
 * - Displays entitlements resolved exclusively by FeatureManager/EntitlementResolver.
 * - Displays remaining trial time solely from verified server-issued UTC `expires_at`
 *   (read-only UI telemetry; never grants entitlement).
 * - Renders official Freemius `get_upgrade_url()` / `get_account_url()` links when active.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Admin;

use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider;
use ArchonDigital\AutoBlog\License\Providers\WooCommerceLicenseProvider;
use ArchonDigital\AutoBlog\License\UpdateGuard;
use ArchonDigital\AutoBlog\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

final class LicensePage {

	/**
	 * Render the License & Edition management screen.
	 * Optional dependency overrides are strictly restricted to CLI test execution.
	 */
	public static function render(
		?FreemiusLicenseProvider $fm_override = null,
		?WooCommerceLicenseProvider $wc_override = null,
		?int $now_override = null
	): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_SETTINGS ) ) {
			echo '<div class="wrap"><p>'
				. esc_html__( 'You do not have permission to view this page.', 'archondigital-autoblog' )
				. '</p></div>';
			return;
		}

		$is_test_ctx = EntitlementResolver::can_create_test_fixture();
		$repo        = new LicenseRepository();
		$state       = $repo->get();
		$now_ts      = ( $now_override !== null && $is_test_ctx ) ? $now_override : time();
		$resolver    = ( $now_override !== null && $is_test_ctx )
			? EntitlementResolver::for_testing_with_repository(
				$repo,
				static function () use ( $now_ts ): int {
					return $now_ts;
				}
			)
			: null;
		$features    = new FeatureManager( $resolver );
		$summary     = $features->entitlement_summary();
		$fm_prov     = ( $fm_override !== null && $is_test_ctx ) ? $fm_override : new FreemiusLicenseProvider();
		$wc_prov     = ( $wc_override !== null && $is_test_ctx ) ? $wc_override : new WooCommerceLicenseProvider();

		$provider    = (string) ( $state['provider'] ?? LicenseStatus::PROVIDER_NONE );
		$status      = (string) ( $summary['status'] ?? $state['status'] ?? LicenseStatus::FREE );
		$plan        = (string) ( $summary['plan'] ?? $state['plan'] ?? LicenseStatus::PLAN_FREE );
		$lic_type    = (string) ( $summary['license_type'] ?? $state['license_type'] ?? LicenseStatus::TYPE_FREE );
		$expires_at  = $summary['expires_at'] ?? $state['expires_at'] ?? null;
		$verified    = $summary['verified_at'] ?? $state['verified_at'] ?? null;
		$last_check  = $state['last_check_at'] ?? null;
		$last_err    = (string) ( $state['last_error_code'] ?? LicenseStatus::ERROR_NONE );
		$key_hint    = (string) ( $state['key_hint'] ?? '' );
		$edition     = $features->edition();
		$is_premium  = $features->is_premium();
		$channel     = UpdateGuard::distribution_channel();

		$selected_provider = in_array( $provider, LicenseStatus::ACTIVE_PROVIDERS, true )
			? $provider
			: LicenseStatus::PROVIDER_WOOCOMMERCE;

		$notice_key = Admin::license_notice_key();
		$notice     = function_exists( 'get_transient' ) ? get_transient( $notice_key ) : false;
		if ( is_array( $notice ) && function_exists( 'delete_transient' ) ) {
			delete_transient( $notice_key );
		}

		$provider_label = __( 'None (Free)', 'archondigital-autoblog' );
		if ( $provider === LicenseStatus::PROVIDER_FREEMIUS ) {
			$provider_label = $fm_prov->label();
		} elseif ( $provider === LicenseStatus::PROVIDER_WOOCOMMERCE ) {
			$provider_label = $wc_prov->label();
		}

		$expiry_display = __( 'None', 'archondigital-autoblog' );
		if ( $lic_type === LicenseStatus::TYPE_LIFETIME && $is_premium ) {
			$expiry_display = __( 'Lifetime (No Expiration)', 'archondigital-autoblog' );
		} elseif ( is_string( $expires_at ) && $expires_at !== '' ) {
			$expiry_display = $expires_at . ' UTC';
		}

		$remaining_trial_display = '';
		if ( $status === LicenseStatus::TRIAL_ACTIVE && $is_premium && is_string( $expires_at ) && $expires_at !== '' ) {
			$exp_ts = LicenseRepository::parse_utc_timestamp( $expires_at );
			if ( $exp_ts !== null && $exp_ts > $now_ts ) {
				$diff_seconds = $exp_ts - $now_ts;
				$rem_days     = (int) floor( $diff_seconds / 86400 );
				$rem_hours    = (int) floor( ( $diff_seconds % 86400 ) / 3600 );
				if ( $rem_days > 0 || $rem_hours > 0 ) {
					$remaining_trial_display = sprintf(
						/* translators: 1: days remaining, 2: hours remaining */
						__( '%1$d days, %2$d hours remaining (verified UTC)', 'archondigital-autoblog' ),
						$rem_days,
						$rem_hours
					);
				} else {
					$rem_minutes = max( 1, (int) floor( $diff_seconds / 60 ) );
					$remaining_trial_display = sprintf(
						/* translators: %d: minutes remaining */
						__( '%d minutes remaining (verified UTC)', 'archondigital-autoblog' ),
						$rem_minutes
					);
				}
			}
		}

		$fm_upgrade_url = $fm_prov->get_upgrade_url();
		$fm_account_url = $fm_prov->get_account_url();

		?>
		<div class="wrap adab-wrap">
			<header class="adab-hero">
				<h1><?php echo esc_html__( 'License & Edition', 'archondigital-autoblog' ); ?></h1>
				<p class="adab-hero-sub">
					<?php echo esc_html__( 'Dual-Channel Licensing · Global (Freemius USD) & Indonesia (WooCommerce IDR)', 'archondigital-autoblog' ); ?>
				</p>
			</header>

			<?php if ( is_array( $notice ) && ! empty( $notice['message'] ) ) : ?>
				<?php
				$notice_type = isset( $notice['type'] ) ? (string) $notice['type'] : 'info';
				$wp_notice   = 'notice-info';
				if ( $notice_type === 'success' ) {
					$wp_notice = 'notice-success';
				} elseif ( $notice_type === 'warning' ) {
					$wp_notice = 'notice-warning';
				} elseif ( $notice_type === 'error' ) {
					$wp_notice = 'notice-error';
				}
				?>
				<div class="notice <?php echo esc_attr( $wp_notice ); ?> is-dismissible">
					<p><?php echo esc_html( (string) $notice['message'] ); ?></p>
				</div>
			<?php endif; ?>

			<div class="adab-grid">
				<section class="adab-card">
					<h2><?php echo esc_html__( 'Current License Status', 'archondigital-autoblog' ); ?></h2>
					<dl>
						<dt><?php echo esc_html__( 'Resolved Edition', 'archondigital-autoblog' ); ?></dt>
						<dd>
							<span class="adab-badge adab-badge--edition"><?php echo esc_html( strtoupper( $edition ) ); ?></span>
							<span class="adab-badge adab-badge--<?php echo $is_premium ? 'ok' : 'warn'; ?>">
								<?php echo esc_html( str_replace( '_', ' ', $status ) ); ?>
							</span>
						</dd>
						<dt><?php echo esc_html__( 'Distribution Channel', 'archondigital-autoblog' ); ?></dt>
						<dd><code><?php echo esc_html( $channel ); ?></code></dd>
						<dt><?php echo esc_html__( 'Active Provider Channel', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo esc_html( $provider_label ); ?></dd>
						<dt><?php echo esc_html__( 'License Type', 'archondigital-autoblog' ); ?></dt>
						<dd><code><?php echo esc_html( $lic_type ); ?></code></dd>
						<dt><?php echo esc_html__( 'Canonical Plan', 'archondigital-autoblog' ); ?></dt>
						<dd><code><?php echo esc_html( $plan ); ?></code></dd>
						<dt><?php echo esc_html__( 'License Key Hint', 'archondigital-autoblog' ); ?></dt>
						<dd><code><?php echo $key_hint !== '' ? esc_html( $key_hint ) : esc_html__( 'None', 'archondigital-autoblog' ); ?></code></dd>
					</dl>
				</section>

				<section class="adab-card">
					<h2><?php echo esc_html__( 'Verification & Validity', 'archondigital-autoblog' ); ?></h2>
					<dl>
						<dt><?php echo esc_html__( 'Expiration (UTC)', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo esc_html( $expiry_display ); ?></dd>
						<?php if ( $remaining_trial_display !== '' ) : ?>
							<dt><?php echo esc_html__( 'Remaining Trial', 'archondigital-autoblog' ); ?></dt>
							<dd><strong><?php echo esc_html( $remaining_trial_display ); ?></strong></dd>
						<?php endif; ?>
						<dt><?php echo esc_html__( 'Last Verified', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo is_string( $verified ) && $verified !== '' ? esc_html( $verified . ' UTC' ) : esc_html__( 'Never', 'archondigital-autoblog' ); ?></dd>
						<dt><?php echo esc_html__( 'Last Check', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo is_string( $last_check ) && $last_check !== '' ? esc_html( $last_check . ' UTC' ) : esc_html__( 'Never', 'archondigital-autoblog' ); ?></dd>
						<dt><?php echo esc_html__( 'Last Error Category', 'archondigital-autoblog' ); ?></dt>
						<dd>
							<?php if ( $last_err !== '' ) : ?>
								<span class="adab-badge adab-badge--warn"><code><?php echo esc_html( $last_err ); ?></code></span>
							<?php else : ?>
								<span><?php echo esc_html__( 'None', 'archondigital-autoblog' ); ?></span>
							<?php endif; ?>
						</dd>
					</dl>

					<?php if ( $fm_upgrade_url !== '' || $fm_account_url !== '' ) : ?>
						<div class="adab-action-buttons">
							<?php if ( $fm_upgrade_url !== '' ) : ?>
								<a href="<?php echo esc_url( $fm_upgrade_url ); ?>" class="button button-primary">
									<?php echo esc_html__( 'Freemius Upgrade / Trial (Global USD)', 'archondigital-autoblog' ); ?>
								</a>
							<?php endif; ?>
							<?php if ( $fm_account_url !== '' ) : ?>
								<a href="<?php echo esc_url( $fm_account_url ); ?>" class="button button-secondary">
									<?php echo esc_html__( 'Freemius Account', 'archondigital-autoblog' ); ?>
								</a>
							<?php endif; ?>
						</div>
					<?php endif; ?>
				</section>
			</div>

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Activate or Switch License Provider', 'archondigital-autoblog' ); ?></h2>
				<p class="description">
					<?php echo esc_html__( 'Free features remain usable without a license. Global Pro uses Freemius SDK checkout/account (USD), while Indonesia Pro uses a WooCommerce + Midtrans order key verified through License Manager for WooCommerce (IDR). Switching verifies the target license before deactivating the previous provider.', 'archondigital-autoblog' ); ?>
				</p>

				<?php if ( ! $fm_prov->is_ready() || ! $wc_prov->is_broker_configured() ) : ?>
					<div class="notice notice-warning inline adab-notice">
						<?php if ( ! $fm_prov->is_ready() ) : ?>
							<p>
								<strong><?php echo esc_html__( 'Global Channel (Freemius):', 'archondigital-autoblog' ); ?></strong>
								<?php echo esc_html__( 'Freemius SDK or product credentials (ADAB_FREEMIUS_PRODUCT_ID / ADAB_FREEMIUS_PUBLIC_KEY) are not configured in this build.', 'archondigital-autoblog' ); ?>
							</p>
						<?php endif; ?>
						<?php if ( ! $wc_prov->is_broker_configured() ) : ?>
							<p>
								<strong><?php echo esc_html__( 'Indonesia Channel (WooCommerce):', 'archondigital-autoblog' ); ?></strong>
								<?php echo esc_html__( 'Requires an approved server-side Broker bridge and server-side 30-day trial verification endpoint. WooCommerce REST Consumer Secrets are never stored inside the plugin, and local client-clock trials are disabled.', 'archondigital-autoblog' ); ?>
							</p>
						<?php endif; ?>
					</div>
				<?php endif; ?>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-license-form">
					<input type="hidden" name="action" value="adab_activate_license" />
					<?php wp_nonce_field( Admin::LICENSE_ACTIVATE_NONCE ); ?>

					<div class="adab-field">
						<label><?php echo esc_html__( 'License Provider Channel', 'archondigital-autoblog' ); ?></label>
						<fieldset class="adab-radio-group">
							<label class="adab-radio-option">
								<input type="radio" name="provider" value="<?php echo esc_attr( LicenseStatus::PROVIDER_FREEMIUS ); ?>" <?php checked( $selected_provider === LicenseStatus::PROVIDER_FREEMIUS ); ?> />
								<span><?php echo esc_html__( 'Freemius (Global · USD · Freemius SDK)', 'archondigital-autoblog' ); ?></span>
							</label>
							<label class="adab-radio-option">
								<input type="radio" name="provider" value="<?php echo esc_attr( LicenseStatus::PROVIDER_WOOCOMMERCE ); ?>" <?php checked( $selected_provider === LicenseStatus::PROVIDER_WOOCOMMERCE ); ?> />
								<span><?php echo esc_html__( 'WooCommerce License Manager (Indonesia · IDR)', 'archondigital-autoblog' ); ?></span>
							</label>
						</fieldset>
					</div>

					<div class="adab-field">
						<label for="adab-license-key-input">
							<?php echo esc_html__( 'License Key', 'archondigital-autoblog' ); ?>
						</label>
						<input
							type="password"
							id="adab-license-key-input"
							name="license_key"
							value=""
							autocomplete="new-password"
							class="regular-text"
							placeholder="<?php echo esc_attr__( 'Enter license key (never echoed back after submission)', 'archondigital-autoblog' ); ?>"
						/>
						<p class="description">
							<?php echo esc_html__( 'Raw keys are never stored locally or displayed back in HTML, URLs, or logs; only a masked tail hint (****-XXXX) is retained.', 'archondigital-autoblog' ); ?>
						</p>
					</div>

					<p class="adab-save-row">
						<button type="submit" class="button button-primary adab-submit-btn">
							<?php echo esc_html__( 'Activate / Switch License', 'archondigital-autoblog' ); ?>
						</button>
					</p>
				</form>

				<div class="adab-action-buttons">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form adab-license-form">
						<input type="hidden" name="action" value="adab_refresh_license" />
						<?php wp_nonce_field( Admin::LICENSE_REFRESH_NONCE ); ?>
						<button type="submit" class="button button-secondary adab-submit-btn" <?php disabled( $provider === LicenseStatus::PROVIDER_NONE ); ?>>
							<?php echo esc_html__( 'Refresh License Status', 'archondigital-autoblog' ); ?>
						</button>
					</form>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form adab-license-form">
						<input type="hidden" name="action" value="adab_deactivate_license" />
						<?php wp_nonce_field( Admin::LICENSE_DEACTIVATE_NONCE ); ?>
						<button type="submit" class="button adab-btn-danger adab-submit-btn" <?php disabled( $provider === LicenseStatus::PROVIDER_NONE ); ?>>
							<?php echo esc_html__( 'Deactivate License', 'archondigital-autoblog' ); ?>
						</button>
					</form>
				</div>
			</section>

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Resolved Feature Entitlements', 'archondigital-autoblog' ); ?></h2>
				<table class="widefat striped adab-usage-table">
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Feature', 'archondigital-autoblog' ); ?></th>
							<th><?php echo esc_html__( 'Minimum Edition', 'archondigital-autoblog' ); ?></th>
							<th><?php echo esc_html__( 'Stage', 'archondigital-autoblog' ); ?></th>
							<th><?php echo esc_html__( 'Runtime Status', 'archondigital-autoblog' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( FeatureManager::registry() as $feature_key => $meta ) : ?>
							<?php
							$available   = $features->is_available( $feature_key );
							$implemented = $features->is_implemented( $feature_key );
							?>
							<tr>
								<td><code><?php echo esc_html( $feature_key ); ?></code></td>
								<td><?php echo esc_html( strtoupper( $meta['min'] ) ); ?></td>
								<td><?php echo esc_html( (string) $meta['stage'] ); ?></td>
								<td>
									<?php if ( ! $implemented ) : ?>
										<span class="adab-badge adab-badge--cancelled"><?php echo esc_html__( 'Unimplemented', 'archondigital-autoblog' ); ?></span>
									<?php elseif ( $available ) : ?>
										<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Enabled', 'archondigital-autoblog' ); ?></span>
									<?php else : ?>
										<span class="adab-badge adab-badge--warn"><?php echo esc_html__( 'Locked (Premium Required)', 'archondigital-autoblog' ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</section>
		</div>
		<?php
	}
}
