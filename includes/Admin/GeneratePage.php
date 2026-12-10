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
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderRegistry;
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

		$registry       = new ProviderRegistry();
		$repo           = new ProviderConfigRepository( $registry );
		$active_id      = $repo->get_active_provider();
		$active_adapter = $active_id !== null ? $registry->get( $active_id ) : null;
		$active_cfg     = $active_id !== null ? $repo->get( $active_id ) : null;
		$has_key        = is_array( $active_cfg ) && ! empty( $active_cfg['has_key'] );
		$active_model   = ( is_array( $active_cfg ) && ! empty( $active_cfg['model'] ) )
			? (string) $active_cfg['model']
			: ( $active_adapter !== null ? $active_adapter->default_model() : '' );
		$features       = new FeatureManager();
		$feature_ready  = $features->is_available( 'article_generation' );
		$secrets_ready  = SecretManager::from_config()->is_available();
		$can_generate   = $feature_ready && $active_id !== null && $active_adapter !== null && $has_key && $secrets_ready;

		$articles_repo   = new ArticleRepository();
		$selected_id     = isset( $_GET['article_id'] ) ? absint( $_GET['article_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$preview_article = $selected_id > 0 ? $articles_repo->find_by_id( $selected_id ) : null;
		$recent_articles = $articles_repo->recent( 10 );

		$user_id          = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$generation_token = GenerationService::issue_token( $user_id );

		$notice_key = Admin::generate_notice_key();
		$notice     = function_exists( 'get_transient' ) ? get_transient( $notice_key ) : false;
		if ( is_array( $notice ) && function_exists( 'delete_transient' ) ) {
			delete_transient( $notice_key );
		}

		?>
		<div class="wrap adab-wrap">
			<header class="adab-hero">
				<h1><?php echo esc_html__( 'Article Generator', 'archondigital-autoblog' ); ?></h1>
				<p class="adab-hero-sub">
					<?php echo esc_html__( 'Single WordPress Draft Generation · Stage 3 AI Engine', 'archondigital-autoblog' ); ?>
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
			</section>

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Generate Single Draft', 'archondigital-autoblog' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-generate-form">
					<input type="hidden" name="action" value="adab_generate_article" />
					<input type="hidden" name="generation_token" value="<?php echo esc_attr( $generation_token ); ?>" />
					<?php wp_nonce_field( Admin::GENERATE_NONCE ); ?>

					<div class="adab-field">
						<label for="adab-gen-keyword">
							<?php echo esc_html__( 'Primary Keyword', 'archondigital-autoblog' ); ?>
						</label>
						<input
							type="text"
							id="adab-gen-keyword"
							name="keyword"
							value=""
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
							value=""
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
					?>
					<dl>
						<dt><?php echo esc_html__( 'Title', 'archondigital-autoblog' ); ?></dt>
						<dd><strong><?php echo esc_html( (string) ( $preview_article['title'] ?? '' ) ); ?></strong></dd>

						<dt><?php echo esc_html__( 'Primary Keyword', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo $preview_keyword !== '' ? '<code>' . esc_html( $preview_keyword ) . '</code>' : '—'; ?></dd>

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
					</dl>

					<div class="adab-preview-body">
						<?php echo wp_kses_post( (string) ( $preview_article['content'] ?? '' ) ); ?>
					</div>

					<?php if ( is_string( $preview_edit_link ) && $preview_edit_link !== '' ) : ?>
						<p class="adab-preview-actions">
							<a class="button button-primary" href="<?php echo esc_url( $preview_edit_link ); ?>">
								<?php echo esc_html__( 'Edit Draft in WordPress', 'archondigital-autoblog' ); ?>
							</a>
						</p>
					<?php endif; ?>
				</section>
			<?php endif; ?>

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Recent Generated Drafts', 'archondigital-autoblog' ); ?></h2>
				<?php if ( empty( $recent_articles ) ) : ?>
					<p class="description">
						<?php echo esc_html__( 'No articles have been generated yet.', 'archondigital-autoblog' ); ?>
					</p>
				<?php else : ?>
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
									<td><?php echo esc_html( (string) $row_id ); ?></td>
									<td><?php echo esc_html( (string) ( $row['title'] ?? '' ) ); ?></td>
									<td><?php echo $row_keyword !== '' ? '<code>' . esc_html( $row_keyword ) . '</code>' : '—'; ?></td>
									<td>
										<span class="adab-badge adab-badge--ok">
											<?php echo esc_html( (string) ( $row['status'] ?? 'draft' ) ); ?>
										</span>
									</td>
									<td><?php echo esc_html( (string) ( $row['created_at'] ?? '' ) ); ?></td>
									<td>
										<a class="button button-small" href="<?php echo esc_url( $preview_url ); ?>">
											<?php echo esc_html__( 'Preview', 'archondigital-autoblog' ); ?>
										</a>
										<?php if ( is_string( $edit_url ) && $edit_url !== '' ) : ?>
											<a class="button button-small" href="<?php echo esc_url( $edit_url ); ?>">
												<?php echo esc_html__( 'Edit Draft', 'archondigital-autoblog' ); ?>
											</a>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}
}
