<?php
/**
 * Admin Single-Article Generator & Draft Preview screen (Stage 3).
 *
 * Security invariants:
 * - Requires manage_adab_content capability.
 * - Never prints stored ciphertext, decrypted API keys, or raw unescaped model output.
 * - Renders article HTML exclusively through wp_kses_post() and metadata via esc_html().
 * - Always creates WordPress Drafts (post_status = 'draft') requiring human editorial review.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Admin;

use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\Generation\ArticleRepository;
use ArchonDigital\AutoBlog\Generation\GenerationRequest;
use ArchonDigital\AutoBlog\Generation\GenerationService;
use ArchonDigital\AutoBlog\PromptStudio\PromptRepository;
use ArchonDigital\AutoBlog\PromptStudio\PromptStudioRequest;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderRegistry;
use ArchonDigital\AutoBlog\Research\ResearchConfigRepository;
use ArchonDigital\AutoBlog\Research\ResearchProviderRegistry;
use ArchonDigital\AutoBlog\Research\ResearchRequest;
use ArchonDigital\AutoBlog\Research\ResearchSourceRepository;
use ArchonDigital\AutoBlog\Security\Capabilities;
use ArchonDigital\AutoBlog\Security\SecretManager;

defined( 'ABSPATH' ) || exit;

final class GeneratePage {

	public static function render(): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_CONTENT ) ) {
			echo '<div class="wrap"><p>'
				. esc_html__( 'You do not have permission to view this page.', 'archondigital-autoblog' )
				. '</p></div>';
			return;
		}

		$registry         = new ProviderRegistry();
		$repo             = new ProviderConfigRepository( $registry );
		$active_id        = $repo->get_active_provider();
		$active_adapter   = $active_id !== null ? $registry->get( $active_id ) : null;
		$active_cfg       = $active_id !== null ? $repo->get( $active_id ) : null;
		$has_key          = is_array( $active_cfg ) && ! empty( $active_cfg['has_key'] );
		$active_model     = ( is_array( $active_cfg ) && ! empty( $active_cfg['model'] ) )
			? (string) $active_cfg['model']
			: ( $active_adapter !== null ? $active_adapter->default_model() : '' );
		$features         = new FeatureManager();
		$feature_ready    = $features->is_available( 'article_generation' );
		$res_entitled     = $features->is_available( 'source_research' ) && $features->is_available( 'keyword_research' );
		$secrets_ready    = SecretManager::from_config()->is_available();
		$can_generate     = $feature_ready && $active_id !== null && $active_adapter !== null && $has_key && $secrets_ready;

		$res_registry     = new ResearchProviderRegistry();
		$res_repo         = new ResearchConfigRepository( $res_registry );
		$res_active_id    = $res_repo->get_active_provider();
		$res_adapter      = $res_active_id !== null ? $res_registry->get( $res_active_id ) : null;
		$res_cfg          = $res_active_id !== null ? $res_repo->get( $res_active_id ) : null;
		$res_has_key      = is_array( $res_cfg ) && ! empty( $res_cfg['has_key'] );
		$can_web_research = $can_generate && $res_entitled && $res_active_id !== null && $res_adapter !== null && $res_has_key;
		$default_depth    = is_array( $res_cfg ) && ! empty( $res_cfg['default_search_depth'] )
			? (string) $res_cfg['default_search_depth']
			: ResearchRequest::DEFAULT_SEARCH_DEPTH;
		$default_max      = is_array( $res_cfg ) && ! empty( $res_cfg['default_max_results'] )
			? (int) $res_cfg['default_max_results']
			: ResearchRequest::DEFAULT_MAX_RESULTS;

		$sources_repo    = new ResearchSourceRepository();
		$articles_repo   = new ArticleRepository( null, $sources_repo );
		$selected_id     = isset( $_GET['article_id'] ) ? absint( $_GET['article_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$preview_article = $selected_id > 0 ? $articles_repo->find_by_id( $selected_id ) : null;
		$preview_sources = ( is_array( $preview_article ) && $selected_id > 0 ) ? $sources_repo->find_by_article_id( $selected_id ) : array();
		$recent_articles = $articles_repo->recent( 10 );

		$user_id          = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$generation_token = GenerationService::issue_token( $user_id );

		$ps_scope_user    = Capabilities::can( Capabilities::MANAGE_SETTINGS ) ? null : max( 1, $user_id );
		$approved_prompts = ( new PromptRepository() )->list_approved_for_scope( PromptStudioRequest::SCOPE_SINGLE, $ps_scope_user, 30 );
		$prefill_pid      = isset( $_GET['prompt_id'] ) ? absint( $_GET['prompt_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$prefill_prompt   = null;
		foreach ( $approved_prompts as $ap ) {
			if ( (int) ( $ap['id'] ?? 0 ) === $prefill_pid ) {
				$prefill_prompt = $ap;
				break;
			}
		}

		$notice_key = Admin::generate_notice_key();
		$notice     = function_exists( 'get_transient' ) ? get_transient( $notice_key ) : false;
		if ( is_array( $notice ) && function_exists( 'delete_transient' ) ) {
			delete_transient( $notice_key );
		}

		?>
		<div class="wrap adab-wrap">
			<?php
			Admin::render_hero(
				__( 'Article Generator', 'archondigital-autoblog' ),
				__( 'Single WordPress Draft Generation · Stage 4 AI & Web Research Engine', 'archondigital-autoblog' ),
				Admin::GENERATE_SLUG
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

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Active AI Provider Status', 'archondigital-autoblog' ); ?></h2>
				<?php if ( $can_generate ) : ?>
					<p>
						<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Ready', 'archondigital-autoblog' ); ?></span>
						<strong><?php echo esc_html( $active_adapter->label() ); ?></strong>
						&middot;
						<code><?php echo esc_html( $active_model ); ?></code>
					</p>
					<p class="description">
						<?php echo esc_html__( 'Requests run once server-side without automatic retries or fallback to another provider.', 'archondigital-autoblog' ); ?>
					</p>
				<?php else : ?>
					<p>
						<span class="adab-badge adab-badge--warn"><?php echo esc_html__( 'Not Ready', 'archondigital-autoblog' ); ?></span>
						<?php
						if ( ! $feature_ready ) {
							echo esc_html__( 'Single-article generation is unavailable for the active edition or stage.', 'archondigital-autoblog' );
						} elseif ( ! $secrets_ready ) {
							echo esc_html__( 'Secret encryption (ADAB_MASTER_KEY) is unavailable on this host.', 'archondigital-autoblog' );
						} elseif ( $active_id === null || $active_adapter === null ) {
							echo esc_html__( 'No active AI provider is selected.', 'archondigital-autoblog' );
						} elseif ( ! $has_key ) {
							echo esc_html__( 'The active provider does not have a stored encrypted API key yet.', 'archondigital-autoblog' );
						}
						?>
					</p>
					<?php if ( Capabilities::can( Capabilities::MANAGE_SETTINGS ) ) : ?>
						<p>
							<a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::PROVIDERS_SLUG ) ); ?>">
								<?php echo esc_html__( 'Configure AI Providers', 'archondigital-autoblog' ); ?>
							</a>
						</p>
					<?php endif; ?>
				<?php endif; ?>

				<hr />
				<p>
					<strong><?php echo esc_html__( 'Web Research (Tavily):', 'archondigital-autoblog' ); ?></strong>
					<?php if ( $can_web_research ) : ?>
						<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Ready (Premium)', 'archondigital-autoblog' ); ?></span>
						<?php echo esc_html( $res_adapter->label() ); ?>
					<?php elseif ( ! $res_entitled ) : ?>
						<span class="adab-badge adab-badge--edition"><?php echo esc_html__( 'Premium Required', 'archondigital-autoblog' ); ?></span>
						<?php echo esc_html__( 'AI-Only mode works on Free; Web Research requires Premium.', 'archondigital-autoblog' ); ?>
					<?php else : ?>
						<span class="adab-badge adab-badge--warn"><?php echo esc_html__( 'Not Ready', 'archondigital-autoblog' ); ?></span>
						<?php echo esc_html__( 'Configure and activate a Tavily API key on the Providers screen to enable Web Research. AI-Only remains usable.', 'archondigital-autoblog' ); ?>
					<?php endif; ?>
				</p>
			</section>

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Generate Single Draft', 'archondigital-autoblog' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-generate-form">
					<input type="hidden" name="action" value="adab_generate_article" />
					<input type="hidden" name="generation_token" value="<?php echo esc_attr( $generation_token ); ?>" />
					<?php wp_nonce_field( Admin::GENERATE_NONCE ); ?>

					<?php if ( ! empty( $approved_prompts ) ) : ?>
						<div class="adab-field">
							<label for="adab-gen-approved-prompt">
								<?php echo esc_html__( 'Approved Prompt Studio Snapshot (Optional)', 'archondigital-autoblog' ); ?>
							</label>
							<select id="adab-gen-approved-prompt" name="approved_prompt_id">
								<option value=""><?php echo esc_html__( '— Use default built-in prompt —', 'archondigital-autoblog' ); ?></option>
								<?php foreach ( $approved_prompts as $ap ) : ?>
									<?php
									$ap_id = (int) ( $ap['id'] ?? 0 );
									$ap_v  = (int) ( $ap['approved_version'] ?? 1 );
									$ap_h  = (string) ( $ap['approved_snapshot_hash'] ?? '' );
									?>
									<option
										value="<?php echo esc_attr( (string) $ap_id ); ?>"
										<?php selected( $prefill_pid === $ap_id ); ?>
									>
										<?php
										echo esc_html(
											sprintf(
												'#%d · %s (v%d · %d–%dw · %s)',
												$ap_id,
												(string) ( $ap['title'] ?? '' ),
												$ap_v,
												(int) ( $ap['min_words'] ?? 0 ),
												(int) ( $ap['max_words'] ?? 0 ),
												substr( $ap_h, 0, 8 )
											)
										);
										?>
									</option>
								<?php endforeach; ?>
							</select>
							<?php if ( is_array( $prefill_prompt ) && ! empty( $prefill_prompt['approved_snapshot_hash'] ) ) : ?>
								<input type="hidden" name="approved_snapshot_hash" value="<?php echo esc_attr( (string) $prefill_prompt['approved_snapshot_hash'] ); ?>" />
							<?php endif; ?>
							<p class="description">
								<?php echo esc_html__( 'Only explicitly approved immutable snapshots appear here. Editing a prompt invalidates approval until re-approved.', 'archondigital-autoblog' ); ?>
							</p>
						</div>
					<?php endif; ?>

					<div class="adab-field">
						<label for="adab-gen-keyword">
							<?php echo esc_html__( 'Primary Keyword', 'archondigital-autoblog' ); ?>
						</label>
						<input
							type="text"
							id="adab-gen-keyword"
							name="keyword"
							value="<?php echo esc_attr( is_array( $prefill_prompt ) ? (string) ( $prefill_prompt['keyword'] ?? '' ) : '' ); ?>"
							minlength="<?php echo esc_attr( (string) GenerationRequest::MIN_KEYWORD_LEN ); ?>"
							maxlength="<?php echo esc_attr( (string) GenerationRequest::MAX_KEYWORD_LEN ); ?>"
							required
							class="regular-text"
							placeholder="<?php echo esc_attr__( 'e.g., core web vitals wordpress', 'archondigital-autoblog' ); ?>"
						/>
						<p class="description">
							<?php echo esc_html__( 'Required focus keyword (2–120 characters). Used naturally as the primary SEO focus of the draft.', 'archondigital-autoblog' ); ?>
						</p>
					</div>

					<div class="adab-field">
						<label for="adab-gen-topic">
							<?php echo esc_html__( 'Article Topic', 'archondigital-autoblog' ); ?>
						</label>
						<input
							type="text"
							id="adab-gen-topic"
							name="topic"
							value="<?php echo esc_attr( is_array( $prefill_prompt ) ? (string) ( $prefill_prompt['topic'] ?? '' ) : '' ); ?>"
							minlength="<?php echo esc_attr( (string) GenerationRequest::MIN_TOPIC_LEN ); ?>"
							maxlength="<?php echo esc_attr( (string) GenerationRequest::MAX_TOPIC_LEN ); ?>"
							required
							class="regular-text"
							placeholder="<?php echo esc_attr__( 'e.g., Practical Core Web Vitals optimization for editorial WordPress sites', 'archondigital-autoblog' ); ?>"
						/>
						<p class="description">
							<?php echo esc_html__( 'Enter a clear topic (3–200 characters). Generated drafts require human editorial review before publishing.', 'archondigital-autoblog' ); ?>
						</p>
					</div>

					<div class="adab-form-grid">
						<div class="adab-field">
							<label for="adab-gen-language">
								<?php echo esc_html__( 'Language', 'archondigital-autoblog' ); ?>
							</label>
							<select id="adab-gen-language" name="language">
								<option value="id"><?php echo esc_html__( 'Indonesian (id)', 'archondigital-autoblog' ); ?></option>
								<option value="en"><?php echo esc_html__( 'English (en)', 'archondigital-autoblog' ); ?></option>
							</select>
						</div>

						<div class="adab-field">
							<label for="adab-gen-length">
								<?php echo esc_html__( 'Target Length', 'archondigital-autoblog' ); ?>
							</label>
							<select id="adab-gen-length" name="length">
								<option value="short"><?php echo esc_html__( 'Short (brief guide · max 2000 output tokens)', 'archondigital-autoblog' ); ?></option>
								<option value="medium" selected="selected"><?php echo esc_html__( 'Medium (standard article · max 3500 output tokens)', 'archondigital-autoblog' ); ?></option>
								<option value="long"><?php echo esc_html__( 'Long (in-depth article · max 5500 output tokens)', 'archondigital-autoblog' ); ?></option>
							</select>
						</div>

						<div class="adab-field">
							<label for="adab-gen-style">
								<?php echo esc_html__( 'Writing Style', 'archondigital-autoblog' ); ?>
							</label>
							<select id="adab-gen-style" name="style">
								<option value="informative"><?php echo esc_html__( 'Informative', 'archondigital-autoblog' ); ?></option>
								<option value="editorial"><?php echo esc_html__( 'Editorial', 'archondigital-autoblog' ); ?></option>
								<option value="conversational"><?php echo esc_html__( 'Conversational', 'archondigital-autoblog' ); ?></option>
								<option value="technical"><?php echo esc_html__( 'Technical', 'archondigital-autoblog' ); ?></option>
							</select>
						</div>
					</div>

					<details class="adab-details">
						<summary><?php echo esc_html__( 'Advanced Options (Optional Target Audience)', 'archondigital-autoblog' ); ?></summary>
						<div class="adab-details-body">
							<div class="adab-field">
								<label for="adab-gen-audience">
									<?php echo esc_html__( 'Target Audience (optional)', 'archondigital-autoblog' ); ?>
								</label>
								<input
									type="text"
									id="adab-gen-audience"
									name="audience"
									value=""
									maxlength="<?php echo esc_attr( (string) GenerationRequest::MAX_AUDIENCE_LEN ); ?>"
									class="regular-text"
									placeholder="<?php echo esc_attr__( 'e.g., Technical leads and independent publishers', 'archondigital-autoblog' ); ?>"
								/>
							</div>
						</div>
					</details>

					<div class="adab-field">
						<label><?php echo esc_html__( 'Generation Mode', 'archondigital-autoblog' ); ?></label>
						<fieldset class="adab-radio-group">
							<label class="adab-radio-option">
								<input type="radio" name="generation_mode" value="ai_only" checked="checked" class="adab-gen-mode-radio" />
								<span><?php echo esc_html__( 'AI-Only (Free)', 'archondigital-autoblog' ); ?></span>
							</label>
							<label class="adab-radio-option">
								<input type="radio" name="generation_mode" value="web_research" class="adab-gen-mode-radio" <?php disabled( ! $can_web_research ); ?> />
								<span>
									<?php echo esc_html__( 'Web Research (Premium · Tavily)', 'archondigital-autoblog' ); ?>
									<?php if ( ! $res_entitled ) : ?>
										<span class="adab-badge adab-badge--edition"><?php echo esc_html__( 'Premium', 'archondigital-autoblog' ); ?></span>
									<?php elseif ( ! $can_web_research ) : ?>
										<span class="adab-badge adab-badge--warn"><?php echo esc_html__( 'Configure Tavily first', 'archondigital-autoblog' ); ?></span>
									<?php endif; ?>
								</span>
							</label>
						</fieldset>
					</div>

					<div class="adab-research-options" id="adab-research-options">
						<div class="adab-form-grid">
							<div class="adab-field">
								<label for="adab-gen-depth">
									<?php echo esc_html__( 'Search Depth', 'archondigital-autoblog' ); ?>
								</label>
								<select id="adab-gen-depth" name="search_depth" <?php disabled( ! $can_web_research ); ?>>
									<option value="basic" <?php selected( $default_depth === 'basic' ); ?>>
										<?php echo esc_html__( 'Basic (default · 1 credit)', 'archondigital-autoblog' ); ?>
									</option>
									<option value="advanced" <?php selected( $default_depth === 'advanced' ); ?>>
										<?php echo esc_html__( 'Advanced (2 credits)', 'archondigital-autoblog' ); ?>
									</option>
								</select>
							</div>

							<div class="adab-field">
								<label for="adab-gen-max-results">
									<?php echo esc_html__( 'Max Research Sources (1–8)', 'archondigital-autoblog' ); ?>
								</label>
								<input
									type="number"
									id="adab-gen-max-results"
									name="max_results"
									value="<?php echo esc_attr( (string) $default_max ); ?>"
									min="<?php echo esc_attr( (string) ResearchRequest::MIN_RESULTS ); ?>"
									max="<?php echo esc_attr( (string) ResearchRequest::MAX_RESULTS ); ?>"
									step="1"
									class="small-text"
									<?php disabled( ! $can_web_research ); ?>
								/>
							</div>

							<div class="adab-field">
								<label for="adab-gen-time-range">
									<?php echo esc_html__( 'Time Range (optional)', 'archondigital-autoblog' ); ?>
								</label>
								<select id="adab-gen-time-range" name="time_range" <?php disabled( ! $can_web_research ); ?>>
									<option value=""><?php echo esc_html__( 'Any time', 'archondigital-autoblog' ); ?></option>
									<option value="day"><?php echo esc_html__( 'Past 24 hours (day)', 'archondigital-autoblog' ); ?></option>
									<option value="week"><?php echo esc_html__( 'Past week (week)', 'archondigital-autoblog' ); ?></option>
									<option value="month"><?php echo esc_html__( 'Past month (month)', 'archondigital-autoblog' ); ?></option>
									<option value="year"><?php echo esc_html__( 'Past year (year)', 'archondigital-autoblog' ); ?></option>
								</select>
							</div>
						</div>
					</div>

					<p class="adab-save-row">
						<button type="submit" class="button button-primary adab-submit-btn" <?php disabled( ! $can_generate ); ?>>
							<?php echo esc_html__( 'Generate Draft', 'archondigital-autoblog' ); ?>
						</button>
					</p>
				</form>
			</section>

			<?php if ( is_array( $preview_article ) ) : ?>
				<?php
				$preview_post_id   = isset( $preview_article['public_post_id'] ) ? (int) $preview_article['public_post_id'] : 0;
				$preview_edit_link = ( $preview_post_id > 0 && function_exists( 'get_edit_post_link' ) )
					? get_edit_post_link( $preview_post_id, 'raw' )
					: null;
				?>
				<section class="adab-card adab-card--wide">
					<h2>
						<?php echo esc_html__( 'Draft Preview', 'archondigital-autoblog' ); ?>
						<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Draft', 'archondigital-autoblog' ); ?></span>
					</h2>

					<p class="description">
						<?php echo esc_html__( 'Saved strictly as a WordPress Draft. Review facts, tone, and formatting in the editor before publishing.', 'archondigital-autoblog' ); ?>
					</p>

					<?php
					$preview_categories = ( $preview_post_id > 0 && function_exists( 'get_the_category' ) )
						? get_the_category( $preview_post_id )
						: array();
					$preview_cat_names  = array();
					if ( is_array( $preview_categories ) ) {
						foreach ( $preview_categories as $cat_term ) {
							if ( is_object( $cat_term ) && isset( $cat_term->name ) ) {
								$preview_cat_names[] = (string) $cat_term->name;
							}
						}
					}
					$preview_tags      = ( $preview_post_id > 0 && function_exists( 'get_the_tags' ) )
						? get_the_tags( $preview_post_id )
						: false;
					$preview_tag_names = array();
					if ( is_array( $preview_tags ) ) {
						foreach ( $preview_tags as $tag_term ) {
							if ( is_object( $tag_term ) && isset( $tag_term->name ) ) {
								$preview_tag_names[] = (string) $tag_term->name;
							}
						}
					}
					?>
					<?php
					$preview_keyword = ArticleRepository::get_primary_keyword( $preview_post_id );
					$preview_mode    = ArticleRepository::get_research_mode( $preview_post_id );
					?>
					<dl>
						<dt><?php echo esc_html__( 'Title', 'archondigital-autoblog' ); ?></dt>
						<dd><strong><?php echo esc_html( (string) ( $preview_article['title'] ?? '' ) ); ?></strong></dd>

						<dt><?php echo esc_html__( 'Primary Keyword', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo $preview_keyword !== '' ? '<code>' . esc_html( $preview_keyword ) . '</code>' : '—'; ?></dd>

						<dt><?php echo esc_html__( 'Generation Mode', 'archondigital-autoblog' ); ?></dt>
						<dd>
							<span class="adab-badge adab-badge--edition">
								<?php echo esc_html( $preview_mode === GenerationRequest::MODE_WEB_RESEARCH ? __( 'Web Research', 'archondigital-autoblog' ) : __( 'AI-Only', 'archondigital-autoblog' ) ); ?>
							</span>
						</dd>

						<dt><?php echo esc_html__( 'Category', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo ! empty( $preview_cat_names ) ? esc_html( implode( ', ', $preview_cat_names ) ) : '—'; ?></dd>

						<dt><?php echo esc_html__( 'Tags', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo ! empty( $preview_tag_names ) ? esc_html( implode( ', ', $preview_tag_names ) ) : '—'; ?></dd>

						<dt><?php echo esc_html__( 'Excerpt', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo esc_html( (string) ( $preview_article['excerpt'] ?? '' ) ); ?></dd>

						<dt><?php echo esc_html__( 'SEO Title', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo esc_html( (string) ( $preview_article['seo_title'] ?? '' ) ); ?></dd>

						<dt><?php echo esc_html__( 'SEO Description', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo esc_html( (string) ( $preview_article['seo_description'] ?? '' ) ); ?></dd>

						<?php
						$length_meta = ( $preview_post_id > 0 && function_exists( 'get_post_meta' ) )
							? get_post_meta( $preview_post_id, '_adab_length_validation', true )
							: null;
						if ( is_array( $length_meta ) && isset( $length_meta['summary'] ) ) :
							?>
							<dt><?php echo esc_html__( 'Measured Length', 'archondigital-autoblog' ); ?></dt>
							<dd>
								<span class="adab-badge <?php echo ! empty( $length_meta['within_target'] ) ? 'adab-badge--ok' : 'adab-badge--warn'; ?>">
									<?php echo ! empty( $length_meta['within_target'] ) ? esc_html__( 'Within Target', 'archondigital-autoblog' ) : esc_html__( 'Outside Target', 'archondigital-autoblog' ); ?>
								</span>
								<?php echo esc_html( (string) $length_meta['summary'] ); ?>
							</dd>
						<?php endif; ?>
					</dl>

					<div class="adab-preview-body">
						<?php echo wp_kses_post( (string) ( $preview_article['content'] ?? '' ) ); ?>
					</div>

					<?php if ( ! empty( $preview_sources ) ) : ?>
						<div class="adab-preview-sources">
							<h3><?php echo esc_html__( 'Research Sources Used', 'archondigital-autoblog' ); ?></h3>
							<ul>
								<?php foreach ( $preview_sources as $src ) : ?>
									<?php
									$raw_src_url = isset( $src['source_url'] ) ? (string) $src['source_url'] : '';
									$safe_url    = esc_url( $raw_src_url, array( 'http', 'https' ) );
									$src_title   = isset( $src['title'] ) && trim( (string) $src['title'] ) !== ''
										? (string) $src['title']
										: (string) ( $src['domain'] ?? $raw_src_url );
									if ( $safe_url === '' ) {
										continue;
									}
									?>
									<li>
										<a href="<?php echo $safe_url; ?>" target="_blank" rel="noopener noreferrer">
											<?php echo esc_html( $src_title ); ?>
										</a>
										<?php if ( ! empty( $src['domain'] ) ) : ?>
											&mdash; <span><?php echo esc_html( (string) $src['domain'] ); ?></span>
										<?php endif; ?>
										<?php if ( ! empty( $src['published_date'] ) ) : ?>
											<span>(<?php echo esc_html( (string) $src['published_date'] ); ?>)</span>
										<?php endif; ?>
									</li>
								<?php endforeach; ?>
							</ul>
						</div>
					<?php endif; ?>

					<?php if ( is_string( $preview_edit_link ) && $preview_edit_link !== '' ) : ?>
						<p class="adab-preview-actions">
							<a class="button button-primary" href="<?php echo esc_url( $preview_edit_link ); ?>">
								<?php echo esc_html__( 'Edit Draft in WordPress', 'archondigital-autoblog' ); ?>
							</a>
							<?php if ( $features->is_available( 'publishing_workflow' ) && $features->is_available( 'scheduling_automation' ) ) : ?>
								<a class="button button-secondary" href="<?php echo esc_url( add_query_arg( array( 'page' => Admin::PUBLISHING_SLUG, 'article_id' => $selected_id ), admin_url( 'admin.php' ) ) ); ?>">
									<?php echo esc_html__( 'Schedule / Publish', 'archondigital-autoblog' ); ?>
								</a>
							<?php endif; ?>
							<?php if ( $preview_post_id > 0 && $features->is_available( 'basic_seo_analysis' ) ) : ?>
								<a class="button button-secondary" href="<?php echo esc_url( add_query_arg( array( 'page' => Admin::SEO_SLUG, 'post_id' => $preview_post_id ), admin_url( 'admin.php' ) ) ); ?>">
									<?php echo esc_html__( 'Analyze SEO', 'archondigital-autoblog' ); ?>
								</a>
							<?php endif; ?>
						</p>
					<?php endif; ?>
				</section>
			<?php endif; ?>

			<section class="adab-card adab-card--wide">
				<h2>
					<span><?php echo esc_html__( 'Recent Generated Drafts', 'archondigital-autoblog' ); ?></span>
					<a class="button button-small button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::ARTICLES_SLUG ) ); ?>">
						<?php echo esc_html__( 'Open Article Library', 'archondigital-autoblog' ); ?>
					</a>
				</h2>
				<?php if ( empty( $recent_articles ) ) : ?>
					<div class="adab-empty-state">
						<div class="adab-empty-state-icon">
							<?php echo Admin::svg_icon( 'sparkles' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</div>
						<h3><?php echo esc_html__( 'No articles have been generated yet.', 'archondigital-autoblog' ); ?></h3>
						<p><?php echo esc_html__( 'Fill out your primary keyword and topic above to create your first WordPress Draft.', 'archondigital-autoblog' ); ?></p>
					</div>
				<?php else : ?>
					<div class="adab-table-wrap">
						<table class="widefat striped adab-usage-table">
							<thead>
								<tr>
									<th><?php echo esc_html__( 'ID', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Title', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Primary Keyword', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Status', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Created (UTC)', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Actions', 'archondigital-autoblog' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $recent_articles as $row ) : ?>
									<?php
									$row_id      = isset( $row['id'] ) ? (int) $row['id'] : 0;
									$row_post_id = isset( $row['public_post_id'] ) ? (int) $row['public_post_id'] : 0;
									$row_keyword = ArticleRepository::get_primary_keyword( $row_post_id );
									$edit_url    = ( $row_post_id > 0 && function_exists( 'get_edit_post_link' ) )
										? get_edit_post_link( $row_post_id, 'raw' )
										: null;
									$preview_url = add_query_arg(
										array(
											'page'       => Admin::GENERATE_SLUG,
											'article_id' => $row_id,
										),
										admin_url( 'admin.php' )
									);
									?>
									<tr>
										<td class="adab-mono">#<?php echo esc_html( (string) $row_id ); ?></td>
										<td><strong><?php echo esc_html( (string) ( $row['title'] ?? '' ) ); ?></strong></td>
										<td><?php echo $row_keyword !== '' ? '<code>' . esc_html( $row_keyword ) . '</code>' : '—'; ?></td>
										<td>
											<span class="adab-badge adab-badge--ok">
												<?php echo esc_html( (string) ( $row['status'] ?? 'draft' ) ); ?>
											</span>
										</td>
										<td class="adab-mono"><?php echo esc_html( (string) ( $row['created_at'] ?? '' ) ); ?></td>
										<td>
											<div class="adab-row-actions">
												<a class="button button-small" href="<?php echo esc_url( $preview_url ); ?>">
													<?php echo esc_html__( 'Preview', 'archondigital-autoblog' ); ?>
												</a>
												<?php if ( is_string( $edit_url ) && $edit_url !== '' ) : ?>
													<a class="button button-small" href="<?php echo esc_url( $edit_url ); ?>">
														<?php echo esc_html__( 'Edit Draft', 'archondigital-autoblog' ); ?>
													</a>
												<?php endif; ?>
												<?php if ( $row_post_id > 0 && $features->is_available( 'basic_seo_analysis' ) ) : ?>
													<a class="button button-small" href="<?php echo esc_url( add_query_arg( array( 'page' => Admin::SEO_SLUG, 'post_id' => $row_post_id ), admin_url( 'admin.php' ) ) ); ?>">
														<?php echo esc_html__( 'Analyze SEO', 'archondigital-autoblog' ); ?>
													</a>
												<?php endif; ?>
											</div>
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
