<?php
/**
 * Plugin status dashboard: Cinematic Tech Precision overview of real plugin
 * foundation, BYOK providers, content counts, workflow readiness, and diagnostics.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Admin;

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Database\MigrationManager;
use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderRegistry;
use ArchonDigital\AutoBlog\Publishing\PublishingSettings;
use ArchonDigital\AutoBlog\Research\ResearchConfigRepository;
use ArchonDigital\AutoBlog\Research\ResearchProviderRegistry;
use ArchonDigital\AutoBlog\SEO\SEOAnalysisRepository;
use ArchonDigital\AutoBlog\SEO\SEOService;
use ArchonDigital\AutoBlog\Security\Capabilities;
use ArchonDigital\AutoBlog\Security\SecretManager;

defined( 'ABSPATH' ) || exit;

final class Dashboard {

	public static function render(): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_SETTINGS ) ) {
			echo '<div class="wrap"><p>'
				. esc_html__( 'You do not have permission to view this page.', 'archondigital-autoblog' )
				. '</p></div>';
			return;
		}

		$existing         = Database::existing_tables();
		$missing          = array_diff( Database::TABLES, $existing );
		$schema_ok        = ! MigrationManager::needs_migration();
		$secrets          = SecretManager::from_config();
		$secrets_ready    = $secrets->is_available();
		$features         = new FeatureManager();
		$edition          = $features->edition();
		$provider_reg     = new ProviderRegistry();
		$provider_repo    = new ProviderConfigRepository( $provider_reg );
		$provider_configs = $provider_repo->get_all();
		$active_provider  = $provider_repo->get_active_provider();
		$active_cfg       = ( $active_provider !== null && isset( $provider_configs[ $active_provider ] ) )
			? $provider_configs[ $active_provider ]
			: null;
		$active_ready     = is_array( $active_cfg ) && ! empty( $active_cfg['has_key'] );
		$configured_count = 0;
		foreach ( $provider_configs as $cfg ) {
			if ( ! empty( $cfg['has_key'] ) ) {
				$configured_count++;
			}
		}

		$res_reg         = new ResearchProviderRegistry();
		$res_repo        = new ResearchConfigRepository( $res_reg );
		$res_active      = $res_repo->get_active_provider();
		$res_cfg         = $res_active !== null ? $res_repo->get( $res_active ) : null;
		$res_ready       = is_array( $res_cfg ) && ! empty( $res_cfg['has_key'] );
		$res_entitled    = $features->is_available( 'source_research' );
		$bulk_entitled   = $features->is_available( 'bulk_generation' ) && $features->is_available( 'batch_processing' );
		$pub_entitled    = $features->is_available( 'publishing_workflow' ) && $features->is_available( 'scheduling_automation' );
		$auto_publish_on = PublishingSettings::is_auto_publish_enabled();
		$seo_service     = new SEOService( $features );
		$seo_integration = $seo_service->get_plugin_integration_status();
		$seo_ai_entitled = $features->is_available( 'ai_seo_recommendations' );
		$seo_hist_count  = ( new SEOAnalysisRepository() )->count_all();
		$article_counts  = self::fetch_article_counts();

		?>
		<div class="wrap adab-wrap">
			<?php
			Admin::render_hero(
				__( 'ArchonDigital AutoBlog', 'archondigital-autoblog' ),
				sprintf(
					/* translators: %s: plugin version */
					__( 'AI, Web Research, Bulk, Publishing & SEO Intelligence Engine (Stage 7) · Version %s', 'archondigital-autoblog' ),
					ADAB_VERSION
				),
				Admin::MENU_SLUG
			);
			?>

			<div class="notice adab-notice">
				<p>
					<strong><?php echo esc_html__( 'Stage 7 active:', 'archondigital-autoblog' ); ?></strong>
					<?php echo esc_html__( 'Single-article draft generation, deterministic SEO & readability intelligence, and safe Yoast/Rank Math metadata integration work across editions. Web Research, Bulk Generation, Quality Gate Publishing & Scheduling, AI SEO recommendations, internal linking discovery, and persistent SEO history are enabled on Premium.', 'archondigital-autoblog' ); ?>
				</p>
			</div>

			<div class="adab-kpi-grid" aria-label="<?php echo esc_attr__( 'Workspace Metrics', 'archondigital-autoblog' ); ?>">
				<div class="adab-kpi-card">
					<span class="adab-kpi-label"><?php echo esc_html__( 'Generated Articles', 'archondigital-autoblog' ); ?></span>
					<span class="adab-kpi-value"><?php echo esc_html( (string) $article_counts['total'] ); ?></span>
					<span class="adab-kpi-meta">
						<?php
						printf(
							/* translators: 1: draft count, 2: scheduled count, 3: published count */
							esc_html__( '%1$d draft · %2$d scheduled · %3$d published', 'archondigital-autoblog' ),
							(int) $article_counts['draft'],
							(int) $article_counts['future'],
							(int) $article_counts['publish']
						);
						?>
					</span>
				</div>
				<div class="adab-kpi-card">
					<span class="adab-kpi-label"><?php echo esc_html__( 'AI Providers Ready', 'archondigital-autoblog' ); ?></span>
					<span class="adab-kpi-value"><?php echo esc_html( $configured_count . ' / 2' ); ?></span>
					<span class="adab-kpi-meta">
						<?php echo $active_ready ? esc_html__( 'Active provider configured', 'archondigital-autoblog' ) : esc_html__( 'Setup required before generating', 'archondigital-autoblog' ); ?>
					</span>
				</div>
				<div class="adab-kpi-card">
					<span class="adab-kpi-label"><?php echo esc_html__( 'SEO Snapshots', 'archondigital-autoblog' ); ?></span>
					<span class="adab-kpi-value"><?php echo esc_html( (string) $seo_hist_count ); ?></span>
					<span class="adab-kpi-meta">
						<?php echo esc_html( (string) $seo_integration['resolved_target'] ); ?>
					</span>
				</div>
				<div class="adab-kpi-card">
					<span class="adab-kpi-label"><?php echo esc_html__( 'Active Edition', 'archondigital-autoblog' ); ?></span>
					<span class="adab-kpi-value"><?php echo esc_html( strtoupper( $edition ) ); ?></span>
					<span class="adab-kpi-meta">
						<?php echo esc_html( ucwords( str_replace( '_', ' ', $features->license_status() ) ) ); ?>
					</span>
				</div>
			</div>

			<div class="adab-quick-actions" aria-label="<?php echo esc_attr__( 'Quick Actions', 'archondigital-autoblog' ); ?>">
				<a class="adab-quick-action" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::GENERATE_SLUG ) ); ?>">
					<span class="adab-quick-action-icon"><?php echo Admin::svg_icon( 'sparkles' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
					<div>
						<strong><?php echo esc_html__( 'Generate Article', 'archondigital-autoblog' ); ?></strong>
						<span><?php echo esc_html__( 'Create a single WordPress draft', 'archondigital-autoblog' ); ?></span>
					</div>
				</a>
				<a class="adab-quick-action" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::BULK_SLUG ) ); ?>">
					<span class="adab-quick-action-icon"><?php echo Admin::svg_icon( 'layers' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
					<div>
						<strong><?php echo esc_html__( 'Bulk Generate', 'archondigital-autoblog' ); ?></strong>
						<span><?php echo esc_html__( 'Queue up to 50 unique keywords', 'archondigital-autoblog' ); ?></span>
					</div>
				</a>
				<a class="adab-quick-action" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::ARTICLES_SLUG ) ); ?>">
					<span class="adab-quick-action-icon"><?php echo Admin::svg_icon( 'file' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
					<div>
						<strong><?php echo esc_html__( 'Article Library', 'archondigital-autoblog' ); ?></strong>
						<span><?php echo esc_html__( 'Browse, filter & inspect articles', 'archondigital-autoblog' ); ?></span>
					</div>
				</a>
				<a class="adab-quick-action" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::SEO_SLUG ) ); ?>">
					<span class="adab-quick-action-icon"><?php echo Admin::svg_icon( 'search' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
					<div>
						<strong><?php echo esc_html__( 'SEO Intelligence', 'archondigital-autoblog' ); ?></strong>
						<span><?php echo esc_html__( 'Analyze scores & readability', 'archondigital-autoblog' ); ?></span>
					</div>
				</a>
			</div>

			<?php if ( ! $secrets_ready || ! $active_ready || $article_counts['total'] === 0 ) : ?>
				<section class="adab-card adab-card--wide">
					<h2>
						<span><?php echo esc_html__( 'Getting Started Checklist', 'archondigital-autoblog' ); ?></span>
						<span class="adab-badge adab-badge--queued"><?php echo esc_html__( 'Guided Setup', 'archondigital-autoblog' ); ?></span>
					</h2>
					<ol class="adab-stepper">
						<li class="adab-step<?php echo $secrets_ready ? ' is-done' : ''; ?>">
							<span class="adab-step-num"><?php echo $secrets_ready ? '&#10003;' : '1'; ?></span>
							<div class="adab-step-body">
								<strong><?php echo esc_html__( 'Encryption Ready', 'archondigital-autoblog' ); ?></strong>
								<p><?php echo $secrets_ready ? esc_html__( 'ADAB_MASTER_KEY is active.', 'archondigital-autoblog' ) : esc_html__( 'Configure ADAB_MASTER_KEY in wp-config.php.', 'archondigital-autoblog' ); ?></p>
							</div>
						</li>
						<li class="adab-step<?php echo $active_ready ? ' is-done' : ''; ?>">
							<span class="adab-step-num"><?php echo $active_ready ? '&#10003;' : '2'; ?></span>
							<div class="adab-step-body">
								<strong><?php echo esc_html__( 'Connect AI Provider', 'archondigital-autoblog' ); ?></strong>
								<p><?php echo $active_ready ? esc_html__( 'Active BYOK provider key stored.', 'archondigital-autoblog' ) : esc_html__( 'Add a Gemini or OpenAI API key.', 'archondigital-autoblog' ); ?></p>
								<?php if ( ! $active_ready ) : ?>
									<a class="button button-small" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::PROVIDERS_SLUG ) ); ?>"><?php echo esc_html__( 'Open Providers', 'archondigital-autoblog' ); ?></a>
								<?php endif; ?>
							</div>
						</li>
						<li class="adab-step<?php echo $article_counts['total'] > 0 ? ' is-done' : ''; ?>">
							<span class="adab-step-num"><?php echo $article_counts['total'] > 0 ? '&#10003;' : '3'; ?></span>
							<div class="adab-step-body">
								<strong><?php echo esc_html__( 'Create First Draft', 'archondigital-autoblog' ); ?></strong>
								<p><?php echo $article_counts['total'] > 0 ? esc_html__( 'Drafts are ready in Article Library.', 'archondigital-autoblog' ) : esc_html__( 'Generate a safe draft for review.', 'archondigital-autoblog' ); ?></p>
								<?php if ( $article_counts['total'] === 0 ) : ?>
									<a class="button button-small" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::GENERATE_SLUG ) ); ?>"><?php echo esc_html__( 'Generate Draft', 'archondigital-autoblog' ); ?></a>
								<?php endif; ?>
							</div>
						</li>
						<li class="adab-step<?php echo $seo_hist_count > 0 ? ' is-done' : ''; ?>">
							<span class="adab-step-num"><?php echo $seo_hist_count > 0 ? '&#10003;' : '4'; ?></span>
							<div class="adab-step-body">
								<strong><?php echo esc_html__( 'Review SEO & Publish', 'archondigital-autoblog' ); ?></strong>
								<p><?php echo esc_html__( 'Check deterministic SEO before scheduling.', 'archondigital-autoblog' ); ?></p>
								<a class="button button-small" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::SEO_SLUG ) ); ?>"><?php echo esc_html__( 'Open SEO', 'archondigital-autoblog' ); ?></a>
							</div>
						</li>
					</ol>
				</section>
			<?php endif; ?>

			<div class="adab-grid">
				<section class="adab-card">
					<h2>
						<span><?php echo esc_html__( 'Plugin Foundation', 'archondigital-autoblog' ); ?></span>
						<span class="adab-badge adab-badge--edition"><?php echo esc_html( strtoupper( $edition ) ); ?></span>
					</h2>
					<dl>
						<dt><?php echo esc_html__( 'Plugin version', 'archondigital-autoblog' ); ?></dt>
						<dd class="adab-mono"><?php echo esc_html( ADAB_VERSION ); ?></dd>
						<dt><?php echo esc_html__( 'Schema version', 'archondigital-autoblog' ); ?></dt>
						<dd>
							<span class="adab-mono">
								<?php
								printf(
									/* translators: 1: current schema version, 2: target schema version */
									esc_html__( '%1$s / %2$s', 'archondigital-autoblog' ),
									esc_html( (string) MigrationManager::current_version() ),
									esc_html( (string) MigrationManager::target_version() )
								);
								?>
							</span>
							<span class="adab-badge adab-badge--<?php echo $schema_ok ? 'ok' : 'warn'; ?>">
								<?php echo $schema_ok ? esc_html__( 'Up to date', 'archondigital-autoblog' ) : esc_html__( 'Migration pending', 'archondigital-autoblog' ); ?>
							</span>
						</dd>
						<dt><?php echo esc_html__( 'Edition & License', 'archondigital-autoblog' ); ?></dt>
						<dd>
							<span class="adab-badge adab-badge--edition"><?php echo esc_html( strtoupper( $edition ) ); ?></span>
							<span class="adab-badge adab-badge--<?php echo $features->is_premium() ? 'ok' : 'edition'; ?>">
								<?php echo esc_html( str_replace( '_', ' ', $features->license_status() ) ); ?>
							</span>
						</dd>
						<dt><?php echo esc_html__( 'Author & Website', 'archondigital-autoblog' ); ?></dt>
						<dd>
							<a href="<?php echo esc_url( Admin::website_url() ); ?>" target="_blank" rel="noopener noreferrer">
								<?php echo esc_html__( 'ArchonDigital', 'archondigital-autoblog' ); ?>
							</a>
							·
							<a href="<?php echo esc_url( Admin::documentation_url() ); ?>" target="_blank" rel="noopener noreferrer">
								<?php echo esc_html__( 'Documentation', 'archondigital-autoblog' ); ?>
							</a>
							·
							<a href="<?php echo esc_url( Admin::support_url() ); ?>" target="_blank" rel="noopener noreferrer">
								<?php echo esc_html__( 'Support', 'archondigital-autoblog' ); ?>
							</a>
						</dd>
					</dl>
					<p class="adab-action-buttons">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::LICENSE_SLUG ) ); ?>" class="button button-secondary">
							<?php echo esc_html__( 'Manage License', 'archondigital-autoblog' ); ?>
						</a>
					</p>
				</section>

				<section class="adab-card">
					<h2>
						<span><?php echo esc_html__( 'Database', 'archondigital-autoblog' ); ?></span>
						<span class="adab-badge adab-badge--<?php echo empty( $missing ) ? 'ok' : 'warn'; ?>">
							<?php echo empty( $missing ) ? esc_html__( 'Healthy', 'archondigital-autoblog' ) : esc_html__( 'Incomplete', 'archondigital-autoblog' ); ?>
						</span>
					</h2>
					<dl>
						<dt><?php echo esc_html__( 'Tables', 'archondigital-autoblog' ); ?></dt>
						<dd class="adab-mono">
							<?php
							printf(
								/* translators: 1: existing tables, 2: expected tables */
								esc_html__( '%1$s of %2$s present', 'archondigital-autoblog' ),
								esc_html( (string) count( $existing ) ),
								esc_html( (string) count( Database::TABLES ) )
							);
							?>
						</dd>
						<dt><?php echo esc_html__( 'Missing', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo $missing ? esc_html( implode( ', ', $missing ) ) : esc_html__( 'None', 'archondigital-autoblog' ); ?></dd>
					</dl>
				</section>

				<section class="adab-card">
					<h2>
						<span><?php echo esc_html__( 'Secret Manager', 'archondigital-autoblog' ); ?></span>
						<span class="adab-badge adab-badge--<?php echo $secrets_ready ? 'ok' : 'warn'; ?>">
							<?php echo $secrets_ready ? esc_html__( 'Ready', 'archondigital-autoblog' ) : esc_html__( 'Unavailable', 'archondigital-autoblog' ); ?>
						</span>
					</h2>
					<?php if ( $secrets_ready ) : ?>
						<p>
							<?php echo esc_html__( 'Master key configured. Preferred algorithm:', 'archondigital-autoblog' ); ?>
							<code><?php echo esc_html( SecretManager::available_algorithms()[0] ); ?></code>
						</p>
					<?php else : ?>
						<p>
							<?php echo esc_html__( 'No valid master key is configured. See docs/SECURITY.md.', 'archondigital-autoblog' ); ?>
							<code><?php echo esc_html( $secrets->unavailable_reason() ); ?></code>
						</p>
					<?php endif; ?>
				</section>

				<section class="adab-card">
					<h2>
						<span><?php echo esc_html__( 'Providers', 'archondigital-autoblog' ); ?></span>
						<?php if ( $active_ready ) : ?>
							<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Active', 'archondigital-autoblog' ); ?></span>
						<?php else : ?>
							<span class="adab-badge adab-badge--edition"><?php echo esc_html__( 'Not configured', 'archondigital-autoblog' ); ?></span>
						<?php endif; ?>
					</h2>
					<?php if ( $active_ready ) : ?>
						<?php
						$active_adapter = $provider_reg->get( (string) $active_provider );
						?>
						<p>
							<strong><?php echo esc_html( $active_adapter ? $active_adapter->label() : (string) $active_provider ); ?></strong>
							· <code><?php echo esc_html( (string) $active_cfg['model'] ); ?></code>
						</p>
						<p>
							<?php
							printf(
								/* translators: %d: number of configured providers */
								esc_html__( 'Encrypted API keys stored: %d of 2.', 'archondigital-autoblog' ),
								(int) $configured_count
							);
							?>
						</p>
					<?php else : ?>
						<p>
							<?php
							if ( $active_provider !== null && is_array( $active_cfg ) ) {
								$active_adapter = $provider_reg->get( $active_provider );
								printf(
									/* translators: %s: active provider display name */
									esc_html__( 'Active provider (%s) has no API key stored yet.', 'archondigital-autoblog' ),
									esc_html( $active_adapter ? $active_adapter->label() : $active_provider )
								);
							} elseif ( $configured_count > 0 ) {
								printf(
									/* translators: %d: number of configured providers */
									esc_html__( 'No active provider selected (%d encrypted key stored).', 'archondigital-autoblog' ),
									(int) $configured_count
								);
							} else {
								echo esc_html__( 'Configure Gemini or OpenAI BYOK keys in the Providers screen.', 'archondigital-autoblog' );
							}
							?>
						</p>
					<?php endif; ?>
					<p class="adab-action-buttons">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::PROVIDERS_SLUG ) ); ?>" class="button button-secondary">
							<?php echo esc_html__( 'Manage Providers', 'archondigital-autoblog' ); ?>
						</a>
					</p>
				</section>

				<section class="adab-card">
					<h2>
						<span><?php echo esc_html__( 'Web Research (Stage 4)', 'archondigital-autoblog' ); ?></span>
						<span class="adab-badge adab-badge--edition">
							<?php echo $res_entitled ? esc_html__( 'Premium Active', 'archondigital-autoblog' ) : esc_html__( 'Premium Feature', 'archondigital-autoblog' ); ?>
						</span>
					</h2>
					<?php if ( $res_ready ) : ?>
						<?php $res_adapter = $res_reg->get( (string) $res_active ); ?>
						<p>
							<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Research Ready', 'archondigital-autoblog' ); ?></span>
							<?php echo esc_html( $res_adapter ? $res_adapter->label() : (string) $res_active ); ?>
						</p>
					<?php else : ?>
						<p>
							<span class="adab-badge adab-badge--edition"><?php echo esc_html__( 'Research Not Configured', 'archondigital-autoblog' ); ?></span>
							<?php echo esc_html__( 'Configure Tavily BYOK on Providers to enable Web Research. AI-only mode remains usable without Tavily.', 'archondigital-autoblog' ); ?>
						</p>
					<?php endif; ?>
				</section>

				<section class="adab-card">
					<h2>
						<span><?php echo esc_html__( 'Bulk Generation (Stage 5)', 'archondigital-autoblog' ); ?></span>
						<span class="adab-badge adab-badge--edition">
							<?php echo $bulk_entitled ? esc_html__( 'Premium Active', 'archondigital-autoblog' ) : esc_html__( 'Premium Feature', 'archondigital-autoblog' ); ?>
						</span>
					</h2>
					<p>
						<?php
						echo $bulk_entitled
							? esc_html__( 'Bulk keyword batches run one queued job per cron/manual step and save WordPress Drafts only.', 'archondigital-autoblog' )
							: esc_html__( 'Bulk generation requires the Premium edition. Single-article AI-only drafts remain available.', 'archondigital-autoblog' );
						?>
					</p>
					<p class="adab-action-buttons">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::BULK_SLUG ) ); ?>" class="button button-secondary">
							<?php echo esc_html__( 'Open Bulk Generate', 'archondigital-autoblog' ); ?>
						</a>
					</p>
				</section>

				<section class="adab-card">
					<h2>
						<span><?php echo esc_html__( 'Publishing & Scheduling (Stage 6)', 'archondigital-autoblog' ); ?></span>
						<span class="adab-badge adab-badge--edition">
							<?php echo $pub_entitled ? esc_html__( 'Premium Active', 'archondigital-autoblog' ) : esc_html__( 'Premium Feature', 'archondigital-autoblog' ); ?>
						</span>
					</h2>
					<p>
						<span class="adab-badge <?php echo $auto_publish_on ? 'adab-badge--warn' : 'adab-badge--ok'; ?>">
							<?php echo $auto_publish_on ? esc_html__( 'Auto-Publish: ON', 'archondigital-autoblog' ) : esc_html__( 'Default: Manual Draft', 'archondigital-autoblog' ); ?>
						</span>
					</p>
					<p>
						<?php
						echo $pub_entitled
							? esc_html__( 'Native WordPress scheduling, sequential bulk scheduling, and mandatory Quality Gate checks are active.', 'archondigital-autoblog' )
							: esc_html__( 'Scheduled and automated publishing require Premium. Manual WordPress Draft remains default.', 'archondigital-autoblog' );
						?>
					</p>
					<p class="adab-action-buttons">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::PUBLISHING_SLUG ) ); ?>" class="button button-secondary">
							<?php echo esc_html__( 'Open Publishing & Scheduling', 'archondigital-autoblog' ); ?>
						</a>
					</p>
				</section>

				<section class="adab-card">
					<h2>
						<span><?php echo esc_html__( 'SEO Intelligence (Stage 7)', 'archondigital-autoblog' ); ?></span>
						<span class="adab-badge adab-badge--edition">
							<?php echo $seo_ai_entitled ? esc_html__( 'AI + History Active', 'archondigital-autoblog' ) : esc_html__( 'Free Core Active', 'archondigital-autoblog' ); ?>
						</span>
					</h2>
					<dl>
						<dt><?php echo esc_html__( 'Detected SEO Plugin Target', 'archondigital-autoblog' ); ?></dt>
						<dd><code><?php echo esc_html( (string) $seo_integration['resolved_target'] ); ?></code></dd>
						<dt><?php echo esc_html__( 'Stored Analysis Snapshots', 'archondigital-autoblog' ); ?></dt>
						<dd class="adab-mono"><?php echo esc_html( (string) $seo_hist_count ); ?></dd>
					</dl>
					<p class="adab-action-buttons">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::SEO_SLUG ) ); ?>" class="button button-secondary">
							<?php echo esc_html__( 'Open SEO Intelligence', 'archondigital-autoblog' ); ?>
						</a>
					</p>
				</section>
			</div>

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Diagnostics', 'archondigital-autoblog' ); ?></h2>
				<p><?php echo esc_html__( 'Re-checks database tables, schema version, and Secret Manager status, and records the outcome in the plugin log.', 'archondigital-autoblog' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-diag-form">
					<input type="hidden" name="action" value="adab_run_diagnostics" />
					<?php wp_nonce_field( Admin::NONCE_ACTION ); ?>
					<button type="submit" class="button button-primary adab-diag-btn">
						<?php echo esc_html__( 'Run diagnostics', 'archondigital-autoblog' ); ?>
					</button>
				</form>
			</section>
		</div>
		<?php
	}

	/**
	 * Fetch real article counts from `adab_articles` linked to `wp_posts`.
	 *
	 * @return array{total:int,draft:int,future:int,publish:int}
	 */
	private static function fetch_article_counts(): array {
		global $wpdb;
		$counts = array(
			'total'   => 0,
			'draft'   => 0,
			'future'  => 0,
			'publish' => 0,
		);
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! Database::table_exists( 'articles' ) ) {
			return $counts;
		}
		$articles_table = Database::table_name( 'articles' );
		$posts_table    = isset( $wpdb->posts ) ? $wpdb->posts : '';
		if ( $posts_table === '' ) {
			$counts['total'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$articles_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return $counts;
		}

		$rows = $wpdb->get_results(
			"SELECT COALESCE(p.post_status, a.status) AS st, COUNT(*) AS cnt
			 FROM {$articles_table} a
			 LEFT JOIN {$posts_table} p ON p.ID = a.public_post_id
			 WHERE (p.post_status IS NULL OR p.post_status != 'trash')
			 GROUP BY st", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$st  = (string) ( $row['st'] ?? '' );
				$cnt = (int) ( $row['cnt'] ?? 0 );
				$counts['total'] += $cnt;
				if ( isset( $counts[ $st ] ) ) {
					$counts[ $st ] += $cnt;
				}
			}
		}
		return $counts;
	}
}
