<?php
/**
 * Admin BYOK Providers screen (Stage 2).
 *
 * Security invariants:
 * - Requires manage_adab_settings capability.
 * - Never renders stored ciphertext or decrypted API keys into HTML/JS.
 * - Password inputs always render empty (value="").
 * - Uses PRG one-shot user transients for status feedback (no secrets).
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Admin;

use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderRegistry;
use ArchonDigital\AutoBlog\Research\ResearchConfigRepository;
use ArchonDigital\AutoBlog\Research\ResearchProviderRegistry;
use ArchonDigital\AutoBlog\Research\ResearchRequest;
use ArchonDigital\AutoBlog\Security\Capabilities;
use ArchonDigital\AutoBlog\Security\SecretManager;
use ArchonDigital\AutoBlog\Usage\UsageLogger;

defined( 'ABSPATH' ) || exit;

final class ProvidersPage {

	public static function render(): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_SETTINGS ) ) {
			echo '<div class="wrap"><p>'
				. esc_html__( 'You do not have permission to view this page.', 'archondigital-autoblog' )
				. '</p></div>';
			return;
		}

		$registry      = new ProviderRegistry();
		$repo          = new ProviderConfigRepository( $registry );
		$configs       = $repo->get_all();
		$active_id     = $repo->get_active_provider();
		$res_registry  = new ResearchProviderRegistry();
		$res_repo      = new ResearchConfigRepository( $res_registry );
		$res_configs   = $res_repo->get_all();
		$res_active_id = $res_repo->get_active_provider();
		$features      = new FeatureManager();
		$res_entitled  = $features->is_available( 'source_research' );
		$secrets       = SecretManager::from_config();
		$secrets_ready = $secrets->is_available();
		$recent_logs   = UsageLogger::recent( 10 );

		$notice_key = Admin::providers_notice_key();
		$notice     = function_exists( 'get_transient' ) ? get_transient( $notice_key ) : false;
		if ( is_array( $notice ) && function_exists( 'delete_transient' ) ) {
			delete_transient( $notice_key );
		}

		?>
		<div class="wrap adab-wrap">
			<?php
			Admin::render_hero(
				__( 'AI Providers (BYOK)', 'archondigital-autoblog' ),
				__( 'Server-side Bring Your Own Key configuration · Stage 2 Foundation', 'archondigital-autoblog' ),
				Admin::PROVIDERS_SLUG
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

			<?php if ( ! $secrets_ready ) : ?>
				<div class="notice notice-warning adab-notice">
					<p>
						<strong><?php echo esc_html__( 'Secret encryption unavailable:', 'archondigital-autoblog' ); ?></strong>
						<?php echo esc_html__( 'Configure ADAB_MASTER_KEY in wp-config.php or the server environment before saving API keys (see docs/SECURITY.md). Reason:', 'archondigital-autoblog' ); ?>
						<code><?php echo esc_html( $secrets->unavailable_reason() ); ?></code>
					</p>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-providers-form">
				<input type="hidden" name="action" value="adab_save_providers" />
				<?php wp_nonce_field( Admin::PROVIDERS_SAVE_NONCE ); ?>

				<section class="adab-card adab-card--wide">
					<h2><?php echo esc_html__( 'Active Provider Selection', 'archondigital-autoblog' ); ?></h2>
					<p class="description">
						<?php echo esc_html__( 'Both providers can store independent configurations and encrypted keys, but at most one provider may be active at a time.', 'archondigital-autoblog' ); ?>
					</p>
					<fieldset class="adab-radio-group">
						<label class="adab-radio-option">
							<input type="radio" name="active_provider" value="none" <?php checked( $active_id === null ); ?> />
							<span><?php echo esc_html__( 'None (no active provider)', 'archondigital-autoblog' ); ?></span>
						</label>
						<?php foreach ( $registry->all() as $id => $adapter ) : ?>
							<label class="adab-radio-option">
								<input type="radio" name="active_provider" value="<?php echo esc_attr( $id ); ?>" <?php checked( $active_id === $id ); ?> />
								<span><?php echo esc_html( $adapter->label() ); ?></span>
							</label>
						<?php endforeach; ?>
					</fieldset>
				</section>

				<div class="adab-grid">
					<?php foreach ( $registry->all() as $id => $adapter ) : ?>
						<?php
						$cfg          = $configs[ $id ] ?? array();
						$model        = isset( $cfg['model'] ) ? (string) $cfg['model'] : $adapter->default_model();
						$timeout      = isset( $cfg['timeout_seconds'] ) ? (int) $cfg['timeout_seconds'] : ProviderConfigRepository::DEFAULT_TIMEOUT_SECONDS;
						$has_key      = ! empty( $cfg['has_key'] );
						$is_active    = ! empty( $cfg['is_active'] );
						$presets      = $adapter->preset_models();
						$is_preset    = in_array( $model, $presets, true );
						$preset_value = $is_preset ? $model : '__custom__';
						$custom_value = $is_preset ? '' : $model;
						?>
						<section class="adab-card">
							<h2>
								<?php echo esc_html( $adapter->label() ); ?>
								<?php if ( $is_active ) : ?>
									<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Active', 'archondigital-autoblog' ); ?></span>
								<?php endif; ?>
							</h2>

							<p>
								<?php if ( $has_key ) : ?>
									<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Configured (encrypted)', 'archondigital-autoblog' ); ?></span>
									<span class="adab-secret-mask" aria-label="<?php echo esc_attr__( 'Stored key hidden', 'archondigital-autoblog' ); ?>">••••••••</span>
									<?php if ( ! empty( $cfg['key_alg'] ) ) : ?>
										<code><?php echo esc_html( (string) $cfg['key_alg'] ); ?></code>
									<?php endif; ?>
								<?php else : ?>
									<span class="adab-badge adab-badge--warn"><?php echo esc_html__( 'Not configured', 'archondigital-autoblog' ); ?></span>
								<?php endif; ?>
							</p>

							<div class="adab-field">
								<label for="adab-preset-<?php echo esc_attr( $id ); ?>">
									<?php echo esc_html__( 'Model preset', 'archondigital-autoblog' ); ?>
								</label>
								<select
									id="adab-preset-<?php echo esc_attr( $id ); ?>"
									name="providers[<?php echo esc_attr( $id ); ?>][model_preset]"
									class="adab-model-preset"
									data-provider="<?php echo esc_attr( $id ); ?>"
								>
									<?php foreach ( $presets as $preset ) : ?>
										<option value="<?php echo esc_attr( $preset ); ?>" <?php selected( $preset_value === $preset ); ?>>
											<?php
											echo esc_html(
												$preset === $adapter->default_model()
													? sprintf( '%s (%s)', $preset, __( 'default', 'archondigital-autoblog' ) )
													: $preset
											);
											?>
										</option>
									<?php endforeach; ?>
									<option value="__custom__" <?php selected( $preset_value === '__custom__' ); ?>>
										<?php echo esc_html__( 'Custom model ID…', 'archondigital-autoblog' ); ?>
									</option>
								</select>
							</div>

							<div class="adab-field">
								<label for="adab-custom-<?php echo esc_attr( $id ); ?>">
									<?php echo esc_html__( 'Custom model ID (optional)', 'archondigital-autoblog' ); ?>
								</label>
								<input
									type="text"
									id="adab-custom-<?php echo esc_attr( $id ); ?>"
									name="providers[<?php echo esc_attr( $id ); ?>][model_custom]"
									value="<?php echo esc_attr( $custom_value ); ?>"
									placeholder="<?php echo esc_attr( $adapter->default_model() ); ?>"
									class="regular-text adab-custom-model-input"
									data-provider="<?php echo esc_attr( $id ); ?>"
								/>
								<p class="description">
									<?php echo esc_html__( 'Select "Custom model ID…" above to use a custom model. Access depends on your provider account.', 'archondigital-autoblog' ); ?>
								</p>
							</div>

							<div class="adab-field">
								<label for="adab-key-<?php echo esc_attr( $id ); ?>">
									<?php echo esc_html__( 'API Key', 'archondigital-autoblog' ); ?>
								</label>
								<input
									type="password"
									id="adab-key-<?php echo esc_attr( $id ); ?>"
									name="providers[<?php echo esc_attr( $id ); ?>][api_key]"
									value=""
									autocomplete="new-password"
									class="regular-text"
									placeholder="<?php echo $has_key ? esc_attr__( 'Leave blank to keep stored key', 'archondigital-autoblog' ) : esc_attr__( 'Enter API key', 'archondigital-autoblog' ); ?>"
								/>
								<p class="description">
									<?php
									echo $has_key
										? esc_html__( 'An encrypted key is stored on the server. Leave blank to keep it unchanged.', 'archondigital-autoblog' )
										: esc_html__( 'Keys are encrypted on the server and never sent back to the browser.', 'archondigital-autoblog' );
									?>
								</p>
							</div>

							<div class="adab-field">
								<label for="adab-timeout-<?php echo esc_attr( $id ); ?>">
									<?php echo esc_html__( 'Request timeout (seconds)', 'archondigital-autoblog' ); ?>
								</label>
								<input
									type="number"
									id="adab-timeout-<?php echo esc_attr( $id ); ?>"
									name="providers[<?php echo esc_attr( $id ); ?>][timeout_seconds]"
									value="<?php echo esc_attr( (string) $timeout ); ?>"
									min="<?php echo esc_attr( (string) ProviderConfigRepository::MIN_TIMEOUT_SECONDS ); ?>"
									max="<?php echo esc_attr( (string) ProviderConfigRepository::MAX_TIMEOUT_SECONDS ); ?>"
									step="1"
									class="small-text"
								/>
								<p class="description">
									<?php
									printf(
										/* translators: 1: min timeout, 2: max timeout, 3: max test timeout */
										esc_html__( 'Allowed %1$d–%2$ds. Connection tests are capped at %3$ds with 0 retries.', 'archondigital-autoblog' ),
										(int) ProviderConfigRepository::MIN_TIMEOUT_SECONDS,
										(int) ProviderConfigRepository::MAX_TIMEOUT_SECONDS,
										(int) ProviderConfigRepository::CONNECTION_TEST_MAX_TIMEOUT
									);
									?>
								</p>
							</div>
						</section>
					<?php endforeach; ?>
				</div>

				<p class="adab-save-row">
					<button type="submit" class="button button-primary adab-submit-btn">
						<?php echo esc_html__( 'Save Provider Settings', 'archondigital-autoblog' ); ?>
					</button>
				</p>
			</form>

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Server-Side Connection Tests & Key Actions', 'archondigital-autoblog' ); ?></h2>
				<p class="description">
					<?php echo esc_html__( 'Connection tests decrypt the stored API key strictly on the server and request model metadata from the provider API. Generation, billing status, and quota availability are not verified by this check.', 'archondigital-autoblog' ); ?>
				</p>
				<div class="adab-actions-grid">
					<?php foreach ( $registry->all() as $id => $adapter ) : ?>
						<?php
						$cfg     = $configs[ $id ] ?? array();
						$has_key = ! empty( $cfg['has_key'] );
						$model   = isset( $cfg['model'] ) ? (string) $cfg['model'] : $adapter->default_model();
						?>
						<div class="adab-action-box">
							<h3><?php echo esc_html( $adapter->label() ); ?></h3>
							<p>
								<?php echo esc_html__( 'Saved model:', 'archondigital-autoblog' ); ?>
								<code><?php echo esc_html( $model ); ?></code>
							</p>
							<div class="adab-action-buttons">
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form">
									<input type="hidden" name="action" value="adab_test_provider" />
									<input type="hidden" name="provider" value="<?php echo esc_attr( $id ); ?>" />
									<?php wp_nonce_field( Admin::PROVIDERS_TEST_NONCE ); ?>
									<button type="submit" class="button button-secondary adab-submit-btn" <?php disabled( ! $has_key || ! $secrets_ready ); ?>>
										<?php echo esc_html__( 'Test Connection', 'archondigital-autoblog' ); ?>
									</button>
								</form>

								<?php if ( $has_key ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form">
										<input type="hidden" name="action" value="adab_clear_provider_key" />
										<input type="hidden" name="provider" value="<?php echo esc_attr( $id ); ?>" />
										<?php wp_nonce_field( Admin::PROVIDERS_CLEAR_NONCE ); ?>
										<button
											type="submit"
											class="button adab-btn-danger adab-submit-btn"
											data-adab-confirm-title="<?php echo esc_attr__( 'Clear Stored API Key', 'archondigital-autoblog' ); ?>"
											data-adab-confirm-body="<?php echo esc_attr( sprintf( __( 'This will permanently delete the encrypted API key stored for %s. You will need to enter a new key to generate articles with this provider.', 'archondigital-autoblog' ), $adapter->label() ) ); ?>"
											data-adab-confirm-label="<?php echo esc_attr__( 'Clear Key', 'archondigital-autoblog' ); ?>"
										>
											<?php echo esc_html__( 'Clear Stored Key', 'archondigital-autoblog' ); ?>
										</button>
									</form>
								<?php endif; ?>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			</section>

			<section class="adab-card adab-card--wide">
				<h2>
					<?php echo esc_html__( 'Web Research Providers (BYOK · Stage 4)', 'archondigital-autoblog' ); ?>
					<span class="adab-badge adab-badge--edition">
						<?php echo $res_entitled ? esc_html__( 'Premium Active', 'archondigital-autoblog' ) : esc_html__( 'Premium Feature', 'archondigital-autoblog' ); ?>
					</span>
				</h2>
				<p class="description">
					<?php echo esc_html__( 'Isolated Web Research provider settings stored separately from Gemini/OpenAI LLM credentials. AI-only generation continues to work without configuring a research key.', 'archondigital-autoblog' ); ?>
				</p>

				<?php foreach ( $res_registry->all() as $res_id => $res_adapter ) : ?>
					<?php
					$res_cfg     = $res_configs[ $res_id ] ?? array();
					$res_has_key = ! empty( $res_cfg['has_key'] );
					$res_active  = ! empty( $res_cfg['is_active'] ) || $res_active_id === $res_id;
					$res_depth   = isset( $res_cfg['default_search_depth'] ) ? (string) $res_cfg['default_search_depth'] : ResearchRequest::DEFAULT_SEARCH_DEPTH;
					$res_max     = isset( $res_cfg['default_max_results'] ) ? (int) $res_cfg['default_max_results'] : ResearchRequest::DEFAULT_MAX_RESULTS;
					$res_timeout = isset( $res_cfg['timeout_seconds'] ) ? (int) $res_cfg['timeout_seconds'] : ResearchConfigRepository::DEFAULT_TIMEOUT_SECONDS;
					?>
					<div class="adab-research-provider-box">
						<h3>
							<?php echo esc_html( $res_adapter->label() ); ?>
							<?php if ( $res_active ) : ?>
								<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Active', 'archondigital-autoblog' ); ?></span>
							<?php endif; ?>
							<?php if ( $res_has_key ) : ?>
								<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Configured (encrypted)', 'archondigital-autoblog' ); ?></span>
								<span class="adab-secret-mask" aria-label="<?php echo esc_attr__( 'Stored key hidden', 'archondigital-autoblog' ); ?>">••••••••</span>
								<?php if ( ! empty( $res_cfg['key_alg'] ) ) : ?>
									<code><?php echo esc_html( (string) $res_cfg['key_alg'] ); ?></code>
								<?php endif; ?>
							<?php else : ?>
								<span class="adab-badge adab-badge--warn"><?php echo esc_html__( 'Not configured', 'archondigital-autoblog' ); ?></span>
							<?php endif; ?>
						</h3>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-providers-form">
							<input type="hidden" name="action" value="adab_save_research_provider" />
							<input type="hidden" name="research_provider" value="<?php echo esc_attr( $res_id ); ?>" />
							<?php wp_nonce_field( Admin::RESEARCH_SAVE_NONCE ); ?>

							<div class="adab-field">
								<label class="adab-radio-option">
									<input type="checkbox" name="research_is_active" value="1" <?php checked( $res_active ); ?> />
									<span><?php echo esc_html__( 'Enable as active Web Research provider', 'archondigital-autoblog' ); ?></span>
								</label>
							</div>

							<div class="adab-field">
								<label for="adab-research-key-<?php echo esc_attr( $res_id ); ?>">
									<?php echo esc_html__( 'Tavily API Key', 'archondigital-autoblog' ); ?>
								</label>
								<input
									type="password"
									id="adab-research-key-<?php echo esc_attr( $res_id ); ?>"
									name="research_api_key"
									value=""
									autocomplete="new-password"
									class="regular-text"
									placeholder="<?php echo $res_has_key ? esc_attr__( 'Leave blank to keep stored key', 'archondigital-autoblog' ) : esc_attr__( 'Enter Tavily API key (tvly-...)', 'archondigital-autoblog' ); ?>"
								/>
								<p class="description">
									<?php
									echo $res_has_key
										? esc_html__( 'An encrypted research key is stored on the server. Leave blank to keep it unchanged.', 'archondigital-autoblog' )
										: esc_html__( 'Encrypted on the server via SecretManager; never printed in HTML, URLs, or logs.', 'archondigital-autoblog' );
									?>
								</p>
							</div>

							<div class="adab-form-grid">
								<div class="adab-field">
									<label for="adab-research-depth-<?php echo esc_attr( $res_id ); ?>">
										<?php echo esc_html__( 'Default Search Depth', 'archondigital-autoblog' ); ?>
									</label>
									<select id="adab-research-depth-<?php echo esc_attr( $res_id ); ?>" name="default_search_depth">
										<option value="basic" <?php selected( $res_depth === 'basic' ); ?>>
											<?php echo esc_html__( 'Basic (default · 1 credit/search)', 'archondigital-autoblog' ); ?>
										</option>
										<option value="advanced" <?php selected( $res_depth === 'advanced' ); ?>>
											<?php echo esc_html__( 'Advanced (higher depth · 2 credits/search)', 'archondigital-autoblog' ); ?>
										</option>
									</select>
								</div>

								<div class="adab-field">
									<label for="adab-research-max-<?php echo esc_attr( $res_id ); ?>">
										<?php echo esc_html__( 'Default Max Results (1–8)', 'archondigital-autoblog' ); ?>
									</label>
									<input
										type="number"
										id="adab-research-max-<?php echo esc_attr( $res_id ); ?>"
										name="default_max_results"
										value="<?php echo esc_attr( (string) $res_max ); ?>"
										min="<?php echo esc_attr( (string) ResearchRequest::MIN_RESULTS ); ?>"
										max="<?php echo esc_attr( (string) ResearchRequest::MAX_RESULTS ); ?>"
										step="1"
										class="small-text"
									/>
								</div>

								<div class="adab-field">
									<label for="adab-research-timeout-<?php echo esc_attr( $res_id ); ?>">
										<?php echo esc_html__( 'Research Timeout (seconds)', 'archondigital-autoblog' ); ?>
									</label>
									<input
										type="number"
										id="adab-research-timeout-<?php echo esc_attr( $res_id ); ?>"
										name="research_timeout_seconds"
										value="<?php echo esc_attr( (string) $res_timeout ); ?>"
										min="<?php echo esc_attr( (string) ResearchConfigRepository::MIN_TIMEOUT_SECONDS ); ?>"
										max="<?php echo esc_attr( (string) ResearchConfigRepository::MAX_TIMEOUT_SECONDS ); ?>"
										step="1"
										class="small-text"
									/>
									<p class="description">
										<?php echo esc_html__( 'Allowed 5–60s (connection test capped at 30s, 0 retries).', 'archondigital-autoblog' ); ?>
									</p>
								</div>
							</div>

							<p class="adab-save-row">
								<button type="submit" class="button button-primary adab-submit-btn">
									<?php echo esc_html__( 'Save Research Settings', 'archondigital-autoblog' ); ?>
								</button>
							</p>
						</form>

						<div class="adab-action-buttons">
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form">
								<input type="hidden" name="action" value="adab_test_research_provider" />
								<input type="hidden" name="research_provider" value="<?php echo esc_attr( $res_id ); ?>" />
								<?php wp_nonce_field( Admin::RESEARCH_TEST_NONCE ); ?>
								<button type="submit" class="button button-secondary adab-submit-btn" <?php disabled( ! $res_has_key || ! $secrets_ready ); ?>>
									<?php echo esc_html__( 'Test Research Connection', 'archondigital-autoblog' ); ?>
								</button>
							</form>

							<?php if ( $res_has_key ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form">
									<input type="hidden" name="action" value="adab_clear_research_key" />
									<input type="hidden" name="research_provider" value="<?php echo esc_attr( $res_id ); ?>" />
									<?php wp_nonce_field( Admin::RESEARCH_CLEAR_NONCE ); ?>
									<button
										type="submit"
										class="button adab-btn-danger adab-submit-btn"
										data-adab-confirm-title="<?php echo esc_attr__( 'Clear Research API Key', 'archondigital-autoblog' ); ?>"
										data-adab-confirm-body="<?php echo esc_attr( sprintf( __( 'This will permanently delete the encrypted research API key stored for %s.', 'archondigital-autoblog' ), $res_adapter->label() ) ); ?>"
										data-adab-confirm-label="<?php echo esc_attr__( 'Clear Key', 'archondigital-autoblog' ); ?>"
									>
										<?php echo esc_html__( 'Clear Research Key', 'archondigital-autoblog' ); ?>
									</button>
								</form>
							<?php endif; ?>
						</div>
					</div>
				<?php endforeach; ?>
			</section>

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Recent Connection Tests & Usage', 'archondigital-autoblog' ); ?></h2>
				<?php if ( empty( $recent_logs ) ) : ?>
					<div class="adab-empty-state">
						<p class="description">
							<?php echo esc_html__( 'No provider requests have been recorded yet.', 'archondigital-autoblog' ); ?>
						</p>
					</div>
				<?php else : ?>
					<div class="adab-table-wrap">
						<table class="widefat striped adab-usage-table">
							<thead>
								<tr>
									<th><?php echo esc_html__( 'Time (UTC)', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Provider', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Model', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Operation', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Status', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Duration', 'archondigital-autoblog' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $recent_logs as $row ) : ?>
									<tr>
										<td><?php echo esc_html( (string) ( $row['created_at'] ?? '' ) ); ?></td>
										<td><?php echo esc_html( (string) ( $row['provider'] ?? '' ) ); ?></td>
										<td><code><?php echo esc_html( isset( $row['model'] ) && $row['model'] !== null ? (string) $row['model'] : '—' ); ?></code></td>
										<td><?php echo esc_html( (string) ( $row['operation'] ?? '' ) ); ?></td>
										<td>
											<?php $is_ok = isset( $row['status'] ) && $row['status'] === 'success'; ?>
											<span class="adab-badge adab-badge--<?php echo $is_ok ? 'ok' : 'warn'; ?>">
												<?php echo esc_html( (string) ( $row['status'] ?? '' ) ); ?>
											</span>
										</td>
										<td>
											<?php
											echo isset( $row['duration_ms'] ) && $row['duration_ms'] !== null
												? esc_html( (string) (int) $row['duration_ms'] . ' ms' )
												: '—';
											?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}
}
