<?php
/**
 * Admin License Management screen (Stage 8 Tahap 1).
 *
 * Security invariants:
 * - Strictly requires `Capabilities::MANAGE_SETTINGS` (`manage_adab_settings`).
 * - Never renders raw license keys, consumer secrets, instance tokens, or private keys.
 * - Password input always renders empty (`value=""`).
 * - Uses PRG one-shot user transients for status feedback (no secrets in URLs).
 * - Displays entitlements resolved exclusively by FeatureManager/EntitlementResolver.
 * - Exposes only the two official client providers (`freemius` and `archondigital`);
 *   WooCommerce & FluentCart are payment channels on the ArchonDigital central server.
 * - Honestly surfaces missing `ADAB_MASTER_KEY` (never claims background validation
 *   is active without it), grace/offline windows, `deactivation_pending` state, and
 *   preserved read-only legacy WooCommerce notices.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Admin;

use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\FreemiusBootstrap;
use ArchonDigital\AutoBlog\License\FreemiusTrialService;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseSignatureVerifier;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\License\Providers\ArchonDigitalLicenseProvider;
use ArchonDigital\AutoBlog\License\Providers\FreemiusLicenseProvider;
use ArchonDigital\AutoBlog\License\UpdateGuard;
use ArchonDigital\AutoBlog\Security\Capabilities;
use ArchonDigital\AutoBlog\Security\SecretManager;

defined( 'ABSPATH' ) || exit;

final class LicensePage {

	/**
	 * WordPress admin submenu callback for the License & Edition screen.
	 *
	 * Accepts zero declared parameters so WordPress hook dispatch
	 * (`WP_Hook::do_action` passing `''`) never triggers a TypeError.
	 */
	public static function render(): void {
		self::render_with_dependencies();
	}

	/**
	 * Render the License & Edition management screen with optional test overrides.
	 *
	 * Dependency overrides are strictly restricted to CLI test execution.
	 */
	public static function render_with_dependencies(
		?FreemiusLicenseProvider $fm_override = null,
		?ArchonDigitalLicenseProvider $ad_override = null,
		?int $now_override = null,
		?SecretManager $secrets_override = null,
		?LicenseSignatureVerifier $verifier_override = null,
		?string $site_url_override = null,
		?FreemiusTrialService $trial_override = null,
		?string $channel_override = null
	): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_SETTINGS ) ) {
			echo '<div class="wrap"><p>'
				. esc_html__( 'You do not have permission to view this page.', 'archondigital-autoblog' )
				. '</p></div>';
			return;
		}

		$deps             = self::resolve_dependencies(
			$fm_override,
			$ad_override,
			$now_override,
			$secrets_override,
			$verifier_override,
			$site_url_override,
			$trial_override,
			$channel_override
		);
		$repo             = $deps['repo'];
		$state            = $deps['state'];
		$now_ts           = $deps['now_ts'];
		$secrets          = $deps['secrets'];
		$site_url         = $deps['site_url'];
		$features         = $deps['features'];
		$summary          = $deps['summary'];
		$fm_prov          = $deps['fm_prov'];
		$ad_prov          = $deps['ad_prov'];
		$trial_service    = $deps['trial_service'];
		$channel          = $deps['channel'];
		$raw_channel      = $deps['raw_channel'];
		$is_valid_channel = $deps['is_valid_channel'];
		$is_indonesia     = $is_valid_channel && ( $channel === UpdateGuard::CHANNEL_INDONESIA_PRO );
		$is_global_pro    = $is_valid_channel && ( $channel === UpdateGuard::CHANNEL_GLOBAL_PRO );
		$is_wp_org_free   = $is_valid_channel && ( $channel === UpdateGuard::CHANNEL_WP_ORG_FREE );
		$trial_status     = $is_global_pro ? $trial_service->get_status_summary() : array();

		$raw_provider   = (string) ( $state['provider'] ?? LicenseStatus::PROVIDER_NONE );
		$raw_status     = (string) ( $state['status'] ?? LicenseStatus::FREE );
		$status         = (string) ( $summary['status'] ?? $raw_status );
		$plan           = (string) ( $summary['plan'] ?? $state['plan'] ?? LicenseStatus::PLAN_FREE );
		$lic_type       = (string) ( $summary['license_type'] ?? $state['license_type'] ?? LicenseStatus::TYPE_FREE );
		$checkout_ch    = (string) ( $state['checkout_channel'] ?? '' );
		$expires_at     = $summary['expires_at'] ?? $state['expires_at'] ?? null;
		$grace_until    = $summary['grace_until'] ?? $state['grace_until'] ?? null;
		$offline_until  = $summary['offline_expires_at'] ?? null;
		$verified       = $summary['verified_at'] ?? $state['verified_at'] ?? null;
		$last_check     = $state['last_check_at'] ?? null;
		$last_err       = (string) ( $state['last_error_code'] ?? LicenseStatus::ERROR_NONE );
		$key_hint       = (string) ( $state['key_hint'] ?? '' );
		$act_used       = (int) ( $state['activation_used'] ?? 0 );
		$act_limit      = (int) ( $state['activation_limit'] ?? 0 );
		$legacy_wc      = isset( $state['legacy_woocommerce'] ) && is_array( $state['legacy_woocommerce'] ) ? $state['legacy_woocommerce'] : null;
		$is_legacy_wc   = ( $raw_provider === LicenseStatus::PROVIDER_WOOCOMMERCE ) || ( $legacy_wc !== null );
		$edition        = $features->edition();
		$is_premium     = $features->is_premium();

		$site_hash             = LicenseRepository::current_site_hash( $site_url );
		$master_key_ready      = $secrets->is_available();
		$has_encrypted_token   = $repo->has_encrypted_instance_token( $site_hash );
		$background_sync_ready = false;
		if ( $is_valid_channel ) {
			if ( $raw_provider === LicenseStatus::PROVIDER_ARCHONDIGITAL ) {
				$background_sync_ready = $master_key_ready && $has_encrypted_token;
			} elseif ( $raw_provider === LicenseStatus::PROVIDER_FREEMIUS && $is_global_pro ) {
				$background_sync_ready = $fm_prov->is_ready();
			}
		}

		$notice_key = Admin::license_notice_key();
		$notice     = function_exists( 'get_transient' ) ? get_transient( $notice_key ) : false;
		if ( is_array( $notice ) && function_exists( 'delete_transient' ) ) {
			delete_transient( $notice_key );
		}

		$provider_label = __( 'None (Free)', 'archondigital-autoblog' );
		if ( $raw_provider === LicenseStatus::PROVIDER_FREEMIUS ) {
			$provider_label = $fm_prov->label();
		} elseif ( $raw_provider === LicenseStatus::PROVIDER_ARCHONDIGITAL ) {
			$provider_label = $ad_prov->label();
		} elseif ( $raw_provider === LicenseStatus::PROVIDER_WOOCOMMERCE ) {
			$provider_label = __( 'Legacy WooCommerce LMFWC (Preserved Read-Only)', 'archondigital-autoblog' );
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
					$rem_minutes             = max( 1, (int) floor( $diff_seconds / 60 ) );
					$remaining_trial_display = sprintf(
						/* translators: %d: minutes remaining */
						__( '%d minutes remaining (verified UTC)', 'archondigital-autoblog' ),
						$rem_minutes
					);
				}
			}
		}

		$fm_ready          = $is_global_pro && $fm_prov->is_ready();
		$fm_registered     = $fm_ready && $fm_prov->is_sdk_registered();
		$fm_upgrade_url    = $fm_ready ? $fm_prov->get_upgrade_url() : '';
		$fm_activation_url = ( $fm_ready && ! $fm_registered ) ? $fm_prov->get_activation_url() : '';
		$fm_account_url    = ( $fm_ready && $fm_registered ) ? $fm_prov->get_account_url() : '';
		$fm_diag_reason    = ( $is_global_pro && ! $fm_ready ) ? $fm_prov->unavailable_diagnostic_reason() : '';
		$trial_ui          = $is_global_pro ? (string) ( $trial_status['ui_state'] ?? 'sdk_unavailable' ) : '';
		$fm_env_mode       = isset( $trial_status['environment_mode'] ) && is_string( $trial_status['environment_mode'] )
			? $trial_status['environment_mode']
			: FreemiusBootstrap::environment_mode();
		$fm_sdk_version    = isset( $trial_status['sdk_version'] ) && is_string( $trial_status['sdk_version'] ) && $trial_status['sdk_version'] !== ''
			? $trial_status['sdk_version']
			: FreemiusBootstrap::sdk_version();

		$can_refresh_fm    = $is_global_pro && $fm_ready && $raw_provider === LicenseStatus::PROVIDER_FREEMIUS;
		$can_deactivate_fm = $is_global_pro
			&& $raw_provider === LicenseStatus::PROVIDER_FREEMIUS
			&& ( LicenseStatus::is_entitling_status( $raw_status ) || $raw_status === LicenseStatus::DEACTIVATION_PENDING );

		$can_refresh_ad    = $is_indonesia && $raw_provider === LicenseStatus::PROVIDER_ARCHONDIGITAL;
		$can_deactivate_ad = $is_indonesia
			&& $raw_provider === LicenseStatus::PROVIDER_ARCHONDIGITAL
			&& ( LicenseStatus::is_entitling_status( $raw_status ) || $raw_status === LicenseStatus::DEACTIVATION_PENDING );

		$status_badge_label = self::format_status_label( $status, $lic_type, $is_premium, $last_err );
		$key_hint_is_trial  = ( $status === LicenseStatus::TRIAL_ACTIVE )
			|| ( $is_global_pro && $trial_ui === 'trial_active' );
		$key_hint_is_pend   = ( $status === LicenseStatus::PENDING )
			|| ( $is_global_pro && ( $trial_ui === 'pending_activation' || ! empty( $trial_status['is_pending_activation'] ) ) );
		$channel_display    = $is_valid_channel
			? $channel
			: ( $raw_channel !== '' ? $raw_channel . ' (invalid)' : 'invalid (empty)' );

		?>
		<div class="wrap adab-wrap">
			<?php
			Admin::render_hero(
				__( 'License & Edition', 'archondigital-autoblog' ),
				__( 'Dual-Channel Licensing · Global (Freemius USD) & Indonesia (ArchonDigital IDR)', 'archondigital-autoblog' ),
				Admin::LICENSE_SLUG
			);
			?>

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

			<?php if ( ! $is_valid_channel ) : ?>
				<div class="notice notice-error inline adab-notice adab-invalid-channel-notice">
					<p>
						<strong><?php echo esc_html__( 'Invalid Distribution Channel Configuration:', 'archondigital-autoblog' ); ?></strong>
						<?php
						printf(
							/* translators: %s: configured channel label */
							esc_html__( 'Configured channel "%s" is not valid. License activation, Freemius sync, ArchonDigital activation, cardless trials, and Pro entitlements are disabled until ADAB_DISTRIBUTION_CHANNEL is set to global_pro, indonesia_pro, or wp_org_free. Stored license records remain preserved.', 'archondigital-autoblog' ),
							esc_html( $raw_channel !== '' ? $raw_channel : __( '(empty)', 'archondigital-autoblog' ) )
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( $is_valid_channel && ! $is_wp_org_free && ! $master_key_ready ) : ?>
				<div class="notice notice-warning inline adab-notice">
					<p>
						<strong><?php echo esc_html__( 'Secure Key Storage Unavailable:', 'archondigital-autoblog' ); ?></strong>
						<?php echo esc_html__( 'The installation key could not be initialized or unlocked. Check that the standard WordPress security salts in wp-config.php are present and unchanged, and restore the matching wp-config.php backup if they were rotated. Existing installations with legacy encrypted data may require their original ADAB_MASTER_KEY. Plaintext credentials and tokens are never saved.', 'archondigital-autoblog' ); ?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( $status === LicenseStatus::GRACE && $is_premium ) : ?>
				<div class="notice notice-warning inline adab-notice">
					<p>
						<strong><?php echo esc_html__( 'License Grace Period Active:', 'archondigital-autoblog' ); ?></strong>
						<?php
						printf(
							/* translators: %s: UTC timestamp for grace period end */
							esc_html__( 'Your annual license expired and is currently within its bounded grace window until %s. Please renew to retain Premium features.', 'archondigital-autoblog' ),
							esc_html( is_string( $grace_until ) && $grace_until !== '' ? $grace_until . ' UTC' : __( 'soon', 'archondigital-autoblog' ) )
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( $raw_status === LicenseStatus::DEACTIVATION_PENDING ) : ?>
				<?php $show_ad_retry = $is_indonesia && $raw_provider === LicenseStatus::PROVIDER_ARCHONDIGITAL; ?>
				<div class="notice notice-warning inline adab-notice">
					<p>
						<strong><?php echo esc_html__( 'Server Deactivation Pending:', 'archondigital-autoblog' ); ?></strong>
						<?php if ( $show_ad_retry ) : ?>
							<?php echo esc_html__( 'Local Premium features have been disabled, and the plugin will automatically retry releasing this site slot on the ArchonDigital server (or click Retry Deactivation below).', 'archondigital-autoblog' ); ?>
						<?php else : ?>
							<?php echo esc_html__( 'Local Premium features have been disabled while remote license deactivation remains pending.', 'archondigital-autoblog' ); ?>
						<?php endif; ?>
					</p>
					<?php if ( $show_ad_retry ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form adab-license-form">
							<input type="hidden" name="action" value="adab_deactivate_license" />
							<?php wp_nonce_field( Admin::LICENSE_DEACTIVATE_NONCE ); ?>
							<button type="submit" class="button adab-btn-danger adab-submit-btn">
								<?php echo esc_html__( 'Retry Deactivation', 'archondigital-autoblog' ); ?>
							</button>
						</form>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php if ( $is_legacy_wc ) : ?>
				<div class="notice notice-warning inline adab-notice">
					<p>
						<strong><?php echo esc_html__( 'Legacy WooCommerce LMFWC License Preserved:', 'archondigital-autoblog' ); ?></strong>
						<?php echo esc_html__( 'A previous legacy WooCommerce license record was detected and preserved read-only for safety. Legacy WooCommerce states do not auto-migrate or grant automatic Premium entitlement; please activate or re-claim your key through the active license provider.', 'archondigital-autoblog' ); ?>
					</p>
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
								<?php echo esc_html( $status_badge_label ); ?>
							</span>
						</dd>
						<dt><?php echo esc_html__( 'Distribution Channel', 'archondigital-autoblog' ); ?></dt>
						<dd><code><?php echo esc_html( $channel_display ); ?></code></dd>
						<dt><?php echo esc_html__( 'Active Provider Channel', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo esc_html( $provider_label ); ?></dd>
						<?php if ( $checkout_ch !== '' ) : ?>
							<dt><?php echo esc_html__( 'Checkout Channel', 'archondigital-autoblog' ); ?></dt>
							<dd><code><?php echo esc_html( $checkout_ch ); ?></code></dd>
						<?php endif; ?>
						<dt><?php echo esc_html__( 'License Type', 'archondigital-autoblog' ); ?></dt>
						<dd><code><?php echo esc_html( $lic_type ); ?></code></dd>
						<dt><?php echo esc_html__( 'Canonical Plan', 'archondigital-autoblog' ); ?></dt>
						<dd><code><?php echo esc_html( $plan ); ?></code></dd>
						<dt><?php echo esc_html__( 'License Key Hint', 'archondigital-autoblog' ); ?></dt>
						<dd>
							<?php if ( $key_hint !== '' ) : ?>
								<code><?php echo esc_html( $key_hint ); ?></code>
							<?php elseif ( $key_hint_is_trial ) : ?>
								<span><?php echo esc_html__( 'License Key not required for cardless trial', 'archondigital-autoblog' ); ?></span>
							<?php elseif ( $key_hint_is_pend ) : ?>
								<span><?php echo esc_html__( 'Pending email confirmation / sync incomplete', 'archondigital-autoblog' ); ?></span>
							<?php else : ?>
								<code><?php echo esc_html__( 'None', 'archondigital-autoblog' ); ?></code>
							<?php endif; ?>
						</dd>
						<?php if ( $act_limit > 0 ) : ?>
							<dt><?php echo esc_html__( 'Site Activations', 'archondigital-autoblog' ); ?></dt>
							<dd><code><?php echo esc_html( $act_used . ' / ' . $act_limit ); ?></code></dd>
						<?php endif; ?>
					</dl>
				</section>

				<section class="adab-card">
					<h2><?php echo esc_html__( 'Verification & Validity', 'archondigital-autoblog' ); ?></h2>
					<dl>
						<dt><?php echo esc_html__( 'Expiration (UTC)', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo esc_html( $expiry_display ); ?></dd>
						<?php if ( is_string( $grace_until ) && $grace_until !== '' ) : ?>
							<dt><?php echo esc_html__( 'Grace Window Until', 'archondigital-autoblog' ); ?></dt>
							<dd><?php echo esc_html( $grace_until . ' UTC' ); ?></dd>
						<?php endif; ?>
						<?php if ( is_string( $offline_until ) && $offline_until !== '' ) : ?>
							<dt><?php echo esc_html__( 'Offline Cache Valid Until', 'archondigital-autoblog' ); ?></dt>
							<dd><?php echo esc_html( $offline_until . ' UTC' ); ?></dd>
						<?php endif; ?>
						<?php if ( $remaining_trial_display !== '' ) : ?>
							<dt><?php echo esc_html__( 'Remaining Trial', 'archondigital-autoblog' ); ?></dt>
							<dd><strong><?php echo esc_html( $remaining_trial_display ); ?></strong></dd>
						<?php endif; ?>
						<dt><?php echo esc_html__( 'Last Verified', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo is_string( $verified ) && $verified !== '' ? esc_html( $verified . ' UTC' ) : esc_html__( 'Never', 'archondigital-autoblog' ); ?></dd>
						<dt><?php echo esc_html__( 'Last Check', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo is_string( $last_check ) && $last_check !== '' ? esc_html( $last_check . ' UTC' ) : esc_html__( 'Never', 'archondigital-autoblog' ); ?></dd>
						<dt><?php echo esc_html__( 'Background Validation', 'archondigital-autoblog' ); ?></dt>
						<dd>
							<span class="adab-badge adab-badge--<?php echo $background_sync_ready ? 'ok' : 'warn'; ?>">
								<?php echo $background_sync_ready ? esc_html__( 'Active', 'archondigital-autoblog' ) : esc_html__( 'Inactive', 'archondigital-autoblog' ); ?>
							</span>
						</dd>
						<dt><?php echo esc_html__( 'Site Identity Hash', 'archondigital-autoblog' ); ?></dt>
						<dd><code><?php echo esc_html( substr( $site_hash, 0, 12 ) . '...' ); ?></code></dd>
						<dt><?php echo esc_html__( 'Last Error Category', 'archondigital-autoblog' ); ?></dt>
						<dd>
							<?php if ( $last_err !== '' ) : ?>
								<span class="adab-badge adab-badge--warn"><code><?php echo esc_html( $last_err ); ?></code></span>
							<?php else : ?>
								<span><?php echo esc_html__( 'None', 'archondigital-autoblog' ); ?></span>
							<?php endif; ?>
						</dd>
						<?php if ( $is_global_pro && $fm_ready ) : ?>
							<dt><?php echo esc_html__( 'Freemius Environment', 'archondigital-autoblog' ); ?></dt>
							<dd>
								<?php if ( $fm_env_mode === 'sandbox' ) : ?>
									<span class="adab-badge adab-badge--warn"><?php echo esc_html__( 'Sandbox', 'archondigital-autoblog' ); ?></span>
								<?php elseif ( $fm_env_mode === 'live' ) : ?>
									<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Live', 'archondigital-autoblog' ); ?></span>
								<?php else : ?>
									<span class="adab-badge adab-badge--warn"><?php echo esc_html__( 'Unverified', 'archondigital-autoblog' ); ?></span>
								<?php endif; ?>
							</dd>
							<dt><?php echo esc_html__( 'Freemius SDK Version', 'archondigital-autoblog' ); ?></dt>
							<dd><code><?php echo esc_html( $fm_sdk_version !== '' ? $fm_sdk_version : __( 'Unverified', 'archondigital-autoblog' ) ); ?></code></dd>
						<?php endif; ?>
					</dl>

					<?php if ( $is_global_pro && ( $fm_upgrade_url !== '' || $fm_account_url !== '' ) ) : ?>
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

			<?php if ( $is_global_pro ) : ?>
				<section class="adab-card adab-card--wide adab-trial-card">
					<h2><?php echo esc_html__( '30-Day Cardless Premium Trial (Freemius Global)', 'archondigital-autoblog' ); ?></h2>
					<?php if ( $trial_ui === 'trial_active' ) : ?>
						<p>
							<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Trial Active', 'archondigital-autoblog' ); ?></span>
							<?php
							printf(
								/* translators: 1: Freemius Premium plan ID, 2: UTC trial expiration timestamp */
								esc_html__( 'Your 30-day cardless Freemius trial (Plan %1$s) is active until %2$s.', 'archondigital-autoblog' ),
								esc_html( (string) ( $trial_status['trial_plan_id'] ?? FreemiusLicenseProvider::PREMIUM_PLAN_ID ) ),
								esc_html( (string) ( $trial_status['trial_ends'] ?? '' ) . ' UTC' )
							);
							?>
						</p>
						<p class="description">
							<?php echo esc_html__( 'License Key not required for cardless trial. All implemented Premium features are unlocked via your Freemius site trial.', 'archondigital-autoblog' ); ?>
						</p>
						<?php if ( ! empty( $trial_status['remaining_display'] ) ) : ?>
							<p><strong><?php echo esc_html( (string) $trial_status['remaining_display'] ); ?></strong></p>
						<?php endif; ?>
					<?php elseif ( $trial_ui === 'eligible' ) : ?>
						<p class="description">
							<?php echo esc_html__( 'Try all implemented Premium features free for 30 days via Freemius. No credit card, PayPal account, or license key is required.', 'archondigital-autoblog' ); ?>
						</p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-license-form">
							<input type="hidden" name="action" value="adab_start_trial" />
							<?php wp_nonce_field( Admin::LICENSE_START_TRIAL_NONCE ); ?>
							<p class="adab-save-row">
								<button type="submit" class="button button-primary adab-submit-btn">
									<?php echo esc_html__( 'Start 30-Day Premium Trial', 'archondigital-autoblog' ); ?>
								</button>
							</p>
						</form>
					<?php elseif ( $trial_ui === 'not_opted_in' ) : ?>
						<p class="description">
							<?php echo esc_html( (string) ( $trial_status['message'] ?? __( 'Complete Freemius Opt-In first before starting your 30-day cardless trial.', 'archondigital-autoblog' ) ) ); ?>
						</p>
						<?php if ( ! empty( $trial_status['activation_url'] ) ) : ?>
							<div class="adab-action-buttons">
								<a href="<?php echo esc_url( (string) $trial_status['activation_url'] ); ?>" class="button button-secondary">
									<?php echo esc_html__( 'Complete Freemius Opt-In', 'archondigital-autoblog' ); ?>
								</a>
							</div>
						<?php endif; ?>
					<?php elseif ( $trial_ui === 'pending_activation' ) : ?>
						<div class="notice notice-warning inline adab-notice">
							<p>
								<strong><?php echo esc_html__( 'Freemius Email Confirmation Pending:', 'archondigital-autoblog' ); ?></strong>
								<?php echo esc_html( (string) ( $trial_status['message'] ?? __( 'Please confirm your Freemius activation email before starting a trial or verifying paid entitlements.', 'archondigital-autoblog' ) ) ); ?>
							</p>
						</div>
						<?php if ( ! empty( $trial_status['activation_url'] ) ) : ?>
							<div class="adab-action-buttons">
								<a href="<?php echo esc_url( (string) $trial_status['activation_url'] ); ?>" class="button button-secondary">
									<?php echo esc_html__( 'Complete Freemius Opt-In', 'archondigital-autoblog' ); ?>
								</a>
							</div>
						<?php endif; ?>
					<?php elseif ( $trial_ui === 'paid_active' ) : ?>
						<p class="description">
							<?php echo esc_html( (string) ( $trial_status['message'] ?? __( 'An active paid license is already installed on this site. Trial enrollment is not needed.', 'archondigital-autoblog' ) ) ); ?>
						</p>
					<?php elseif ( $trial_ui === 'trial_expired' ) : ?>
						<p class="description">
							<?php echo esc_html( (string) ( $trial_status['message'] ?? __( 'The 30-day cardless trial has already been utilized or expired on this site.', 'archondigital-autoblog' ) ) ); ?>
						</p>
						<?php if ( ! empty( $trial_status['upgrade_url'] ) ) : ?>
							<div class="adab-action-buttons">
								<a href="<?php echo esc_url( (string) $trial_status['upgrade_url'] ); ?>" class="button button-secondary">
									<?php echo esc_html__( 'View Freemius Upgrade Options', 'archondigital-autoblog' ); ?>
								</a>
							</div>
						<?php endif; ?>
					<?php elseif ( $trial_ui === 'existing_provider_protected' || $trial_ui === 'remote_sync_unverified' ) : ?>
						<div class="notice notice-warning inline adab-notice">
							<p>
								<?php echo esc_html( (string) ( $trial_status['message'] ?? __( 'Trial start is unavailable because an existing license record is preserved or remote verification is incomplete.', 'archondigital-autoblog' ) ) ); ?>
							</p>
						</div>
					<?php elseif ( $trial_ui === 'sandbox_blocked' ) : ?>
						<div class="notice notice-warning inline adab-notice">
							<p>
								<strong><?php echo esc_html__( 'Sandbox Guard Active:', 'archondigital-autoblog' ); ?></strong>
								<?php echo esc_html( (string) ( $trial_status['message'] ?? __( 'Trial start is blocked because Freemius sandbox mode could not be verified.', 'archondigital-autoblog' ) ) ); ?>
							</p>
						</div>
					<?php elseif ( $trial_ui === 'in_progress' ) : ?>
						<p class="description">
							<?php echo esc_html( (string) ( $trial_status['message'] ?? __( 'A trial start request is already in progress. Please wait a moment and refresh.', 'archondigital-autoblog' ) ) ); ?>
						</p>
					<?php else : ?>
						<div class="notice notice-warning inline adab-notice">
							<p>
								<?php
								$trial_diag = ! empty( $trial_status['diagnostic_message'] )
									? (string) $trial_status['diagnostic_message']
									: (string) ( $trial_status['message'] ?? __( 'Freemius integration is unavailable because product SDK configuration is incomplete. Premium features remain locked.', 'archondigital-autoblog' ) );
								echo esc_html( $trial_diag );
								?>
							</p>
						</div>
					<?php endif; ?>
				</section>

				<section class="adab-card adab-card--wide adab-freemius-card">
					<h2><?php echo esc_html__( 'Freemius Global License Activation (Native SDK)', 'archondigital-autoblog' ); ?></h2>
					<p class="description">
						<?php echo esc_html__( 'Freemius Global Pro licenses are activated directly inside the native Freemius Connect / Account screen rather than pasting a raw key here. After activating or changing your license in Freemius, click Sync Freemius License Status.', 'archondigital-autoblog' ); ?>
					</p>

					<?php if ( ! $fm_ready ) : ?>
						<div class="notice notice-warning inline adab-notice">
							<p>
								<strong><?php echo esc_html__( 'Freemius SDK Unavailable:', 'archondigital-autoblog' ); ?></strong>
								<?php echo esc_html( $fm_diag_reason ); ?>
							</p>
						</div>
						<?php if ( $can_deactivate_fm ) : ?>
							<div class="adab-action-buttons">
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form adab-license-form">
									<input type="hidden" name="action" value="adab_deactivate_license" />
									<?php wp_nonce_field( Admin::LICENSE_DEACTIVATE_NONCE ); ?>
									<button
										type="submit"
										class="button adab-btn-danger adab-submit-btn"
										data-adab-confirm-title="<?php echo esc_attr__( 'Disconnect Freemius License', 'archondigital-autoblog' ); ?>"
										data-adab-confirm-body="<?php echo esc_attr__( 'This will disconnect the Freemius license on this site and revert Premium features back to the Free edition.', 'archondigital-autoblog' ); ?>"
										data-adab-confirm-label="<?php echo esc_attr__( 'Disconnect', 'archondigital-autoblog' ); ?>"
									>
										<?php echo esc_html__( 'Disconnect Freemius License', 'archondigital-autoblog' ); ?>
									</button>
								</form>
							</div>
						<?php endif; ?>
					<?php else : ?>
						<div class="adab-action-buttons">
							<?php if ( ! $fm_registered && $fm_activation_url !== '' ) : ?>
								<a href="<?php echo esc_url( $fm_activation_url ); ?>" class="button button-primary">
									<?php echo esc_html__( 'Freemius Connect', 'archondigital-autoblog' ); ?>
								</a>
							<?php elseif ( $fm_registered && $fm_account_url !== '' ) : ?>
								<a href="<?php echo esc_url( $fm_account_url ); ?>" class="button button-secondary">
									<?php echo esc_html__( 'Freemius Account', 'archondigital-autoblog' ); ?>
								</a>
							<?php endif; ?>

							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form adab-license-form">
								<input type="hidden" name="action" value="adab_activate_license" />
								<input type="hidden" name="provider" value="<?php echo esc_attr( LicenseStatus::PROVIDER_FREEMIUS ); ?>" />
								<?php wp_nonce_field( Admin::LICENSE_ACTIVATE_NONCE ); ?>
								<button type="submit" class="button button-primary adab-submit-btn">
									<?php echo esc_html__( 'Sync Freemius License Status', 'archondigital-autoblog' ); ?>
								</button>
							</form>

							<?php if ( $can_refresh_fm ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form adab-license-form">
									<input type="hidden" name="action" value="adab_refresh_license" />
									<?php wp_nonce_field( Admin::LICENSE_REFRESH_NONCE ); ?>
									<button type="submit" class="button button-secondary adab-submit-btn">
										<?php echo esc_html__( 'Refresh License Status', 'archondigital-autoblog' ); ?>
									</button>
								</form>
							<?php endif; ?>

							<?php if ( $can_deactivate_fm ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form adab-license-form">
									<input type="hidden" name="action" value="adab_deactivate_license" />
									<?php wp_nonce_field( Admin::LICENSE_DEACTIVATE_NONCE ); ?>
									<button
										type="submit"
										class="button adab-btn-danger adab-submit-btn"
										data-adab-confirm-title="<?php echo esc_attr__( 'Disconnect Freemius License', 'archondigital-autoblog' ); ?>"
										data-adab-confirm-body="<?php echo esc_attr__( 'This will disconnect the Freemius license on this site and revert Premium features back to the Free edition.', 'archondigital-autoblog' ); ?>"
										data-adab-confirm-label="<?php echo esc_attr__( 'Disconnect', 'archondigital-autoblog' ); ?>"
									>
										<?php echo esc_html__( 'Disconnect Freemius License', 'archondigital-autoblog' ); ?>
									</button>
								</form>
							<?php endif; ?>
						</div>
					<?php endif; ?>
				</section>
			<?php elseif ( $is_wp_org_free ) : ?>
				<section class="adab-card adab-card--wide adab-wporg-free-card">
					<h2><?php echo esc_html__( 'WordPress.org Free Edition', 'archondigital-autoblog' ); ?></h2>
					<p class="description">
						<?php echo esc_html__( 'You are running the WordPress.org Free Edition channel. Freemius Global Pro license activation, cardless trials, and ArchonDigital Indonesia Pro license keys are not active on this channel.', 'archondigital-autoblog' ); ?>
					</p>
				</section>
			<?php elseif ( $is_indonesia ) : ?>
				<section class="adab-card adab-card--wide adab-archondigital-card">
					<h2><?php echo esc_html__( 'ArchonDigital License Key Activation (Indonesia · IDR)', 'archondigital-autoblog' ); ?></h2>
					<p class="description">
						<?php echo esc_html__( 'Activate a site license issued by the ArchonDigital central license server (IDR — covering WooCommerce and FluentCart checkouts) with Ed25519 signature verification.', 'archondigital-autoblog' ); ?>
					</p>

					<?php if ( ! $ad_prov->is_configured() ) : ?>
						<div class="notice notice-warning inline adab-notice">
							<p>
								<strong><?php echo esc_html__( 'Indonesia Channel (ArchonDigital License Server):', 'archondigital-autoblog' ); ?></strong>
								<?php echo esc_html__( 'Requires ADAB_LICENSE_API_BASE_URL pointing to an approved ArchonDigital HTTPS license server and a configured Ed25519 public key. WooCommerce and FluentCart checkout flows run on the license server, never inside this plugin.', 'archondigital-autoblog' ); ?>
							</p>
						</div>
					<?php endif; ?>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-license-form">
						<input type="hidden" name="action" value="adab_activate_license" />
						<input type="hidden" name="provider" value="<?php echo esc_attr( LicenseStatus::PROVIDER_ARCHONDIGITAL ); ?>" />
						<?php wp_nonce_field( Admin::LICENSE_ACTIVATE_NONCE ); ?>

						<div class="adab-field">
							<label for="adab-license-key-input">
								<?php echo esc_html__( 'ArchonDigital License Key', 'archondigital-autoblog' ); ?>
							</label>
							<input
								type="password"
								id="adab-license-key-input"
								name="license_key"
								value=""
								autocomplete="new-password"
								class="regular-text"
								placeholder="<?php echo esc_attr__( 'Enter ArchonDigital license key (never echoed back after submission)', 'archondigital-autoblog' ); ?>"
							/>
							<p class="description">
								<?php echo esc_html__( 'Raw keys are never stored locally or displayed back in HTML, URLs, or logs; only a masked tail hint (****-XXXX) and encrypted site-bound instance token are retained.', 'archondigital-autoblog' ); ?>
							</p>
						</div>

						<p class="adab-save-row">
							<button type="submit" class="button button-primary adab-submit-btn">
								<?php echo esc_html__( 'Activate ArchonDigital License', 'archondigital-autoblog' ); ?>
							</button>
						</p>
					</form>

					<div class="adab-action-buttons">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form adab-license-form">
							<input type="hidden" name="action" value="adab_refresh_license" />
							<?php wp_nonce_field( Admin::LICENSE_REFRESH_NONCE ); ?>
							<button type="submit" class="button button-secondary adab-submit-btn" <?php disabled( ! $can_refresh_ad ); ?>>
								<?php echo esc_html__( 'Refresh License Status', 'archondigital-autoblog' ); ?>
							</button>
						</form>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form adab-license-form">
							<input type="hidden" name="action" value="adab_deactivate_license" />
							<?php wp_nonce_field( Admin::LICENSE_DEACTIVATE_NONCE ); ?>
							<button
								type="submit"
								class="button adab-btn-danger adab-submit-btn"
								<?php disabled( ! $can_deactivate_ad ); ?>
								<?php if ( $raw_status !== LicenseStatus::DEACTIVATION_PENDING ) : ?>
									data-adab-confirm-title="<?php echo esc_attr__( 'Deactivate License', 'archondigital-autoblog' ); ?>"
									data-adab-confirm-body="<?php echo esc_attr__( 'This will deactivate the ArchonDigital license for this site and disable Premium features until re-activated.', 'archondigital-autoblog' ); ?>"
									data-adab-confirm-label="<?php echo esc_attr__( 'Deactivate', 'archondigital-autoblog' ); ?>"
								<?php endif; ?>
							>
								<?php echo $raw_status === LicenseStatus::DEACTIVATION_PENDING ? esc_html__( 'Retry Deactivation', 'archondigital-autoblog' ) : esc_html__( 'Deactivate License', 'archondigital-autoblog' ); ?>
							</button>
						</form>
					</div>
				</section>
			<?php endif; ?>

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Resolved Feature Entitlements', 'archondigital-autoblog' ); ?></h2>
				<div class="adab-table-wrap">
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
				</div>
			</section>
		</div>
		<?php
	}

	private static function format_status_label( string $status, string $lic_type, bool $is_premium, string $last_err ): string {
		switch ( $status ) {
			case LicenseStatus::PENDING:
				return __( 'Pending Email Confirmation / Unverified', 'archondigital-autoblog' );
			case LicenseStatus::UNKNOWN:
				return __( 'Remote Sync Unverified', 'archondigital-autoblog' );
			case LicenseStatus::TRIAL_ACTIVE:
				return $is_premium
					? __( 'Cardless 30-Day Trial Active', 'archondigital-autoblog' )
					: __( 'Trial Unverified (Free)', 'archondigital-autoblog' );
			case LicenseStatus::TRIAL_EXPIRED:
				return __( 'Trial Expired', 'archondigital-autoblog' );
			case LicenseStatus::ACTIVE:
				if ( ! $is_premium ) {
					return __( 'Unverified (Free)', 'archondigital-autoblog' );
				}
				return $lic_type === LicenseStatus::TYPE_LIFETIME
					? __( 'Paid Lifetime Active', 'archondigital-autoblog' )
					: __( 'Paid Annual Active', 'archondigital-autoblog' );
			case LicenseStatus::GRACE:
				return __( 'Grace Period Active', 'archondigital-autoblog' );
			case LicenseStatus::EXPIRED:
				return __( 'Expired', 'archondigital-autoblog' );
			case LicenseStatus::REVOKED:
				return __( 'Revoked', 'archondigital-autoblog' );
			case LicenseStatus::SUSPENDED:
				return __( 'Suspended', 'archondigital-autoblog' );
			case LicenseStatus::DEACTIVATED:
				return __( 'Deactivated', 'archondigital-autoblog' );
			case LicenseStatus::DEACTIVATION_PENDING:
				return __( 'Deactivation Pending', 'archondigital-autoblog' );
			case LicenseStatus::FREE:
			default:
				if ( $last_err === LicenseStatus::ERROR_UNVERIFIED_ENTITLEMENT ) {
					return __( 'Remote Sync Unverified', 'archondigital-autoblog' );
				}
				return __( 'Verified Free', 'archondigital-autoblog' );
		}
	}

	/**
	 * Resolve production dependencies (or CLI-only test overrides) for the License screen.
	 *
	 * @return array{
	 *     repo: LicenseRepository,
	 *     state: array<string,mixed>,
	 *     now_ts: int,
	 *     secrets: SecretManager,
	 *     site_url: ?string,
	 *     features: FeatureManager,
	 *     summary: array<string,mixed>,
	 *     fm_prov: FreemiusLicenseProvider,
	 *     ad_prov: ArchonDigitalLicenseProvider,
	 *     trial_service: FreemiusTrialService,
	 *     channel: string,
	 *     raw_channel: string,
	 *     is_valid_channel: bool
	 * }
	 */
	private static function resolve_dependencies(
		?FreemiusLicenseProvider $fm_override = null,
		?ArchonDigitalLicenseProvider $ad_override = null,
		?int $now_override = null,
		?SecretManager $secrets_override = null,
		?LicenseSignatureVerifier $verifier_override = null,
		?string $site_url_override = null,
		?FreemiusTrialService $trial_override = null,
		?string $channel_override = null
	): array {
		$is_test_ctx        = EntitlementResolver::can_create_test_fixture();
		$repo               = new LicenseRepository();
		$state              = $repo->get();
		$now_ts             = ( $now_override !== null && $is_test_ctx ) ? $now_override : time();
		$secrets            = ( $secrets_override !== null && $is_test_ctx ) ? $secrets_override : SecretManager::from_config();
		$verifier           = ( $verifier_override !== null && $is_test_ctx ) ? $verifier_override : null;
		$site_url           = ( $site_url_override !== null && $is_test_ctx ) ? $site_url_override : null;
		$effective_chan_ovr = ( $channel_override !== null && $is_test_ctx ) ? $channel_override : null;
		$is_valid_channel   = UpdateGuard::is_valid_distribution_channel( $effective_chan_ovr );
		$raw_channel        = UpdateGuard::raw_distribution_channel( $effective_chan_ovr );
		$channel            = $is_valid_channel ? UpdateGuard::distribution_channel( $effective_chan_ovr ) : '';

		$resolver = ( $now_override !== null || $verifier !== null || $site_url !== null ) && $is_test_ctx
			? EntitlementResolver::for_testing_with_repository(
				$repo,
				static function () use ( $now_ts ): int {
					return $now_ts;
				},
				$verifier,
				$site_url
			)
			: null;

		$features = new FeatureManager( $resolver );

		$fm_prov = ( $fm_override !== null && $is_test_ctx )
			? $fm_override
			: ( $effective_chan_ovr !== null
				? new FreemiusLicenseProvider( null, array(), null, $effective_chan_ovr )
				: new FreemiusLicenseProvider() );

		$trial_service = ( $trial_override !== null && $is_test_ctx )
			? $trial_override
			: ( $effective_chan_ovr !== null
				? new FreemiusTrialService( null, null, null, null, $effective_chan_ovr )
				: new FreemiusTrialService() );

		return array(
			'repo'             => $repo,
			'state'            => $state,
			'now_ts'           => $now_ts,
			'secrets'          => $secrets,
			'site_url'         => $site_url,
			'features'         => $features,
			'summary'          => $features->entitlement_summary(),
			'fm_prov'          => $fm_prov,
			'ad_prov'          => ( $ad_override !== null && $is_test_ctx ) ? $ad_override : new ArchonDigitalLicenseProvider(),
			'trial_service'    => $trial_service,
			'channel'          => $channel,
			'raw_channel'      => $raw_channel,
			'is_valid_channel' => $is_valid_channel,
		);
	}
}
