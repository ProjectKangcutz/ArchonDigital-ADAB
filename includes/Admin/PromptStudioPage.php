<?php
/**
 * Admin Prompt Studio & Approval Workflow screen (Stage 9.10).
 *
 * Security invariants:
 * - Requires manage_adab_content capability.
 * - Every state-changing action posts to admin-post.php with dedicated nonce.
 * - Never prints unescaped prompt content or credentials.
 * - Never auto-approves or auto-publishes generated content.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Admin;

use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\Generation\GenerationRequest;
use ArchonDigital\AutoBlog\PromptStudio\LengthController;
use ArchonDigital\AutoBlog\PromptStudio\PromptRepository;
use ArchonDigital\AutoBlog\PromptStudio\PromptStudioRequest;
use ArchonDigital\AutoBlog\PromptStudio\PromptStudioService;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderRegistry;
use ArchonDigital\AutoBlog\Security\Capabilities;
use ArchonDigital\AutoBlog\Security\SecretManager;

defined( 'ABSPATH' ) || exit;

final class PromptStudioPage {

	public static function render(): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_CONTENT ) ) {
			echo '<div class="wrap"><p>'
				. esc_html__( 'You do not have permission to view this page.', 'archondigital-autoblog' )
				. '</p></div>';
			return;
		}

		$features       = new FeatureManager();
		$can_bulk       = $features->is_available( 'bulk_generation' ) && $features->is_available( 'batch_processing' );
		$can_research   = $features->is_available( 'source_research' ) && $features->is_available( 'keyword_research' );
		$registry       = new ProviderRegistry();
		$prov_repo      = new ProviderConfigRepository( $registry );
		$active_id      = $prov_repo->get_active_provider();
		$active_cfg     = $active_id !== null ? $prov_repo->get( $active_id ) : null;
		$ai_ready       = $active_id !== null
			&& is_array( $active_cfg )
			&& ! empty( $active_cfg['has_key'] )
			&& SecretManager::from_config()->is_available();

		$user_id       = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$scope_user_id = Capabilities::can( Capabilities::MANAGE_SETTINGS ) ? null : max( 1, $user_id );
		$repo          = new PromptRepository();
		$service       = new PromptStudioService( $repo, $features, $registry, $prov_repo );

		$filter_scope  = isset( $_GET['scope'] ) ? sanitize_key( (string) wp_unslash( $_GET['scope'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filter_status = isset( $_GET['status'] ) ? sanitize_key( (string) wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page          = isset( $_GET['ppage'] ) ? max( 1, absint( $_GET['ppage'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$list = $repo->list_prompts(
			$scope_user_id,
			in_array( $filter_scope, PromptStudioRequest::SCOPES, true ) ? $filter_scope : null,
			in_array( $filter_status, PromptRepository::ALL_STATUSES, true ) ? $filter_status : null,
			$page,
			15
		);

		$selected_id       = isset( $_GET['prompt_id'] ) ? absint( $_GET['prompt_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$selected_prompt   = null;
		$selected_versions = array();
		$latest_version    = null;
		$selected_auth_err = '';
		if ( $selected_id > 0 ) {
			$auth = $service->authorize_access( $selected_id, $user_id );
			if ( $auth['ok'] ) {
				$selected_prompt   = $auth['prompt'];
				$selected_versions = $repo->list_versions( $selected_id );
				$latest_version    = ! empty( $selected_versions ) ? $selected_versions[0] : null;
			} else {
				$selected_auth_err = $auth['message'];
			}
		}

		$notice_key = Admin::prompt_studio_notice_key();
		$notice     = function_exists( 'get_transient' ) ? get_transient( $notice_key ) : false;
		if ( is_array( $notice ) && function_exists( 'delete_transient' ) ) {
			delete_transient( $notice_key );
		}
		?>
		<div class="wrap adab-wrap">
			<?php
			Admin::render_hero(
				__( 'Prompt Studio', 'archondigital-autoblog' ),
				__( 'Stage 9.10 Prompt Engineering, Explicit Approval & Immutable Snapshot Control · Draft-Only Default', 'archondigital-autoblog' ),
				Admin::PROMPT_STUDIO_SLUG
			);
			?>

			<?php if ( is_array( $notice ) && ! empty( $notice['message'] ) ) : ?>
				<?php
				$notice_type = isset( $notice['type'] ) ? (string) $notice['type'] : 'info';
				$wp_notice   = $notice_type === 'success' ? 'notice-success' : ( $notice_type === 'error' ? 'notice-error' : 'notice-info' );
				?>
				<div class="notice <?php echo esc_attr( $wp_notice ); ?> is-dismissible">
					<p><?php echo esc_html( (string) $notice['message'] ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $selected_auth_err !== '' ) : ?>
				<div class="notice notice-error">
					<p><?php echo esc_html( $selected_auth_err ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( is_array( $selected_prompt ) && is_array( $latest_version ) ) : ?>
				<?php
				$pid            = (int) $selected_prompt['id'];
				$pstatus        = (string) $selected_prompt['status'];
				$pscope         = (string) $selected_prompt['workflow_scope'];
				$pcur_ver       = (int) $selected_prompt['current_version'];
				$papp_ver       = isset( $selected_prompt['approved_version'] ) && $selected_prompt['approved_version'] !== null ? (int) $selected_prompt['approved_version'] : null;
				$papp_hash      = (string) ( $selected_prompt['approved_snapshot_hash'] ?? '' );
				$is_approved    = in_array( $pstatus, array( PromptRepository::STATUS_APPROVED, PromptRepository::STATUS_USED ), true ) && $papp_hash !== '';
				$is_archived    = $pstatus === PromptRepository::STATUS_ARCHIVED;
				$status_badge   = self::status_badge_class( $pstatus );
				$handoff_single = add_query_arg(
					array(
						'page'      => Admin::GENERATE_SLUG,
						'prompt_id' => $pid,
					),
					admin_url( 'admin.php' )
				);
				$handoff_bulk   = add_query_arg(
					array(
						'page'      => Admin::BULK_SLUG,
						'prompt_id' => $pid,
					),
					admin_url( 'admin.php' )
				);
				?>
				<section class="adab-card adab-card--wide">
					<h2>
						<span>
							<?php
							printf(
								/* translators: 1: prompt ID, 2: prompt title */
								esc_html__( 'Prompt #%1$d — %2$s', 'archondigital-autoblog' ),
								$pid,
								esc_html( (string) $selected_prompt['title'] )
							);
							?>
						</span>
						<span class="<?php echo esc_attr( $status_badge ); ?>"><?php echo esc_html( ucfirst( $pstatus ) ); ?></span>
					</h2>

					<dl>
						<dt><?php echo esc_html__( 'Workflow Scope', 'archondigital-autoblog' ); ?></dt>
						<dd><code><?php echo esc_html( $pscope ); ?></code></dd>

						<dt><?php echo esc_html__( 'Current Version', 'archondigital-autoblog' ); ?></dt>
						<dd>v<?php echo esc_html( (string) $pcur_ver ); ?> (<?php echo esc_html( (string) ( $latest_version['source'] ?? 'deterministic' ) ); ?>)</dd>

						<dt><?php echo esc_html__( 'Target Length', 'archondigital-autoblog' ); ?></dt>
						<dd>
							<?php
							echo esc_html(
								sprintf(
									'%d–%d words (%s)%s',
									(int) $selected_prompt['min_words'],
									(int) $selected_prompt['max_words'],
									(string) $selected_prompt['length_preset'],
									( ! empty( $selected_prompt['min_chars'] ) || ! empty( $selected_prompt['max_chars'] ) )
										? sprintf(
											' · %s–%s chars',
											! empty( $selected_prompt['min_chars'] ) ? (string) (int) $selected_prompt['min_chars'] : 'any',
											! empty( $selected_prompt['max_chars'] ) ? (string) (int) $selected_prompt['max_chars'] : 'any'
										)
										: ''
								)
							);
							?>
						</dd>

						<dt><?php echo esc_html__( 'Approved Snapshot', 'archondigital-autoblog' ); ?></dt>
						<dd>
							<?php if ( $is_approved ) : ?>
								<strong>v<?php echo esc_html( (string) $papp_ver ); ?></strong>
								&middot;
								<code><?php echo esc_html( substr( $papp_hash, 0, 16 ) . '…' ); ?></code>
								&middot;
								<span><?php echo esc_html( (string) ( $selected_prompt['approved_at'] ?? '' ) . ' UTC' ); ?></span>
							<?php else : ?>
								<span class="adab-badge adab-badge--warn"><?php echo esc_html__( 'Not Approved — Generation Blocked', 'archondigital-autoblog' ); ?></span>
							<?php endif; ?>
						</dd>
					</dl>

					<div class="adab-action-buttons">
						<?php if ( ! $is_archived ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form">
								<input type="hidden" name="action" value="adab_prompt_approve" />
								<input type="hidden" name="prompt_id" value="<?php echo esc_attr( (string) $pid ); ?>" />
								<input type="hidden" name="version_number" value="<?php echo esc_attr( (string) $pcur_ver ); ?>" />
								<?php wp_nonce_field( Admin::PROMPT_STUDIO_APPROVE_NONCE ); ?>
								<button type="submit" class="button button-primary">
									<?php echo esc_html( sprintf( __( 'Approve v%d Snapshot', 'archondigital-autoblog' ), $pcur_ver ) ); ?>
								</button>
							</form>

							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form">
								<input type="hidden" name="action" value="adab_prompt_regenerate" />
								<input type="hidden" name="prompt_id" value="<?php echo esc_attr( (string) $pid ); ?>" />
								<input type="hidden" name="generation_method" value="deterministic" />
								<?php wp_nonce_field( Admin::PROMPT_STUDIO_REGEN_NONCE ); ?>
								<button type="submit" class="button button-secondary">
									<?php echo esc_html__( 'Regenerate (Structured)', 'archondigital-autoblog' ); ?>
								</button>
							</form>

							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form">
								<input type="hidden" name="action" value="adab_prompt_regenerate" />
								<input type="hidden" name="prompt_id" value="<?php echo esc_attr( (string) $pid ); ?>" />
								<input type="hidden" name="generation_method" value="ai" />
								<?php wp_nonce_field( Admin::PROMPT_STUDIO_REGEN_NONCE ); ?>
								<button type="submit" class="button button-secondary" <?php disabled( ! $ai_ready ); ?>>
									<?php echo esc_html__( 'Regenerate with AI', 'archondigital-autoblog' ); ?>
								</button>
							</form>

							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form">
								<input type="hidden" name="action" value="adab_prompt_archive" />
								<input type="hidden" name="prompt_id" value="<?php echo esc_attr( (string) $pid ); ?>" />
								<?php wp_nonce_field( Admin::PROMPT_STUDIO_ARCHIVE_NONCE ); ?>
								<button type="submit" class="button adab-btn-danger">
									<?php echo esc_html__( 'Archive', 'archondigital-autoblog' ); ?>
								</button>
							</form>
						<?php endif; ?>

						<?php if ( $is_approved && $pscope === PromptStudioRequest::SCOPE_SINGLE ) : ?>
							<a class="button button-primary" href="<?php echo esc_url( $handoff_single ); ?>">
								<?php echo esc_html__( 'Use in Single Article Generator', 'archondigital-autoblog' ); ?>
							</a>
						<?php elseif ( $is_approved && $pscope === PromptStudioRequest::SCOPE_BULK && $can_bulk ) : ?>
							<a class="button button-primary" href="<?php echo esc_url( $handoff_bulk ); ?>">
								<?php echo esc_html__( 'Use in Bulk Generator', 'archondigital-autoblog' ); ?>
							</a>
						<?php endif; ?>
					</div>

					<?php if ( ! $is_archived ) : ?>
						<hr />
						<h3><?php echo esc_html__( 'Review & Edit Current Prompt (Saving Invalidates Prior Approval)', 'archondigital-autoblog' ); ?></h3>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="adab_prompt_edit" />
							<input type="hidden" name="prompt_id" value="<?php echo esc_attr( (string) $pid ); ?>" />
							<?php wp_nonce_field( Admin::PROMPT_STUDIO_EDIT_NONCE ); ?>

							<div class="adab-field">
								<label for="adab-ps-system"><?php echo esc_html__( 'System Prompt', 'archondigital-autoblog' ); ?></label>
								<textarea id="adab-ps-system" name="system_prompt" rows="10" class="large-text code" required><?php echo esc_textarea( (string) ( $latest_version['system_prompt'] ?? '' ) ); ?></textarea>
							</div>

							<div class="adab-field">
								<label for="adab-ps-user"><?php echo esc_html__( 'User Prompt', 'archondigital-autoblog' ); ?></label>
								<textarea id="adab-ps-user" name="user_prompt" rows="10" class="large-text code" required><?php echo esc_textarea( (string) ( $latest_version['user_prompt'] ?? '' ) ); ?></textarea>
								<?php if ( $pscope === PromptStudioRequest::SCOPE_BULK ) : ?>
									<p class="description">
										<?php echo esc_html__( 'Keep {{keyword}} and {{topic}} placeholders in the user prompt so every queued bulk job receives its own keyword safely.', 'archondigital-autoblog' ); ?>
									</p>
								<?php endif; ?>
							</div>

							<div class="adab-field">
								<label for="adab-ps-note"><?php echo esc_html__( 'Change Note (optional)', 'archondigital-autoblog' ); ?></label>
								<input type="text" id="adab-ps-note" name="change_note" class="regular-text" maxlength="255" placeholder="<?php echo esc_attr__( 'e.g., Tightened intro and added FAQ instruction', 'archondigital-autoblog' ); ?>" />
							</div>

							<p class="adab-save-row">
								<button type="submit" class="button button-secondary">
									<?php echo esc_html__( 'Save New Draft Version', 'archondigital-autoblog' ); ?>
								</button>
							</p>
						</form>
					<?php endif; ?>

					<hr />
					<h3><?php echo esc_html__( 'Version History', 'archondigital-autoblog' ); ?></h3>
					<div class="adab-table-wrap">
						<table class="widefat striped adab-usage-table">
							<thead>
								<tr>
									<th><?php echo esc_html__( 'Version', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Source', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Snapshot Hash', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Note', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Created (UTC)', 'archondigital-autoblog' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $selected_versions as $ver ) : ?>
									<tr>
										<td class="adab-mono">
											v<?php echo esc_html( (string) ( $ver['version_number'] ?? 1 ) ); ?>
											<?php if ( ! empty( $ver['is_approved_snapshot'] ) ) : ?>
												<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Approved', 'archondigital-autoblog' ); ?></span>
											<?php endif; ?>
										</td>
										<td><code><?php echo esc_html( (string) ( $ver['source'] ?? 'deterministic' ) ); ?></code></td>
										<td class="adab-mono"><code><?php echo esc_html( substr( (string) ( $ver['content_hash'] ?? '' ), 0, 14 ) . '…' ); ?></code></td>
										<td><?php echo esc_html( (string) ( $ver['change_note'] ?? '' ) ); ?></td>
										<td class="adab-mono"><?php echo esc_html( (string) ( $ver['created_at'] ?? '' ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</section>
			<?php endif; ?>

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Create New Prompt Draft', 'archondigital-autoblog' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="adab_prompt_create" />
					<?php wp_nonce_field( Admin::PROMPT_STUDIO_CREATE_NONCE ); ?>

					<div class="adab-form-grid">
						<div class="adab-field">
							<label for="adab-ps-scope"><?php echo esc_html__( 'Workflow Scope', 'archondigital-autoblog' ); ?></label>
							<select id="adab-ps-scope" name="workflow_scope">
								<option value="single"><?php echo esc_html__( 'Single Article (Free)', 'archondigital-autoblog' ); ?></option>
								<option value="bulk" <?php disabled( ! $can_bulk ); ?>>
									<?php echo esc_html( $can_bulk ? __( 'Bulk Batch Template (Premium)', 'archondigital-autoblog' ) : __( 'Bulk Batch Template (Premium Required)', 'archondigital-autoblog' ) ); ?>
								</option>
							</select>
						</div>

						<div class="adab-field">
							<label for="adab-ps-method"><?php echo esc_html__( 'Prompt Generation Method', 'archondigital-autoblog' ); ?></label>
							<select id="adab-ps-method" name="generation_method">
								<option value="deterministic"><?php echo esc_html__( 'Structured Local Engine (Instant · Free)', 'archondigital-autoblog' ); ?></option>
								<option value="ai" <?php disabled( ! $ai_ready ); ?>>
									<?php echo esc_html( $ai_ready ? __( 'AI-Assisted Refinement (Active BYOK Provider)', 'archondigital-autoblog' ) : __( 'AI-Assisted (Configure AI Provider First)', 'archondigital-autoblog' ) ); ?>
								</option>
							</select>
						</div>

						<div class="adab-field">
							<label for="adab-ps-title"><?php echo esc_html__( 'Prompt Label (optional)', 'archondigital-autoblog' ); ?></label>
							<input type="text" id="adab-ps-title" name="title" class="regular-text" maxlength="191" placeholder="<?php echo esc_attr__( 'e.g., Technical SEO Deep Guide Brief', 'archondigital-autoblog' ); ?>" />
						</div>
					</div>

					<div class="adab-form-grid">
						<div class="adab-field">
							<label for="adab-ps-keyword"><?php echo esc_html__( 'Primary Keyword (or {{keyword}} for Bulk)', 'archondigital-autoblog' ); ?></label>
							<input type="text" id="adab-ps-keyword" name="keyword" class="regular-text" maxlength="120" placeholder="<?php echo esc_attr__( 'e.g., core web vitals wordpress', 'archondigital-autoblog' ); ?>" />
						</div>

						<div class="adab-field">
							<label for="adab-ps-topic"><?php echo esc_html__( 'Article Topic (or {{topic}} for Bulk)', 'archondigital-autoblog' ); ?></label>
							<input type="text" id="adab-ps-topic" name="topic" class="regular-text" maxlength="200" placeholder="<?php echo esc_attr__( 'e.g., Practical Core Web Vitals tuning for WordPress', 'archondigital-autoblog' ); ?>" />
						</div>
					</div>

					<div class="adab-form-grid">
						<div class="adab-field">
							<label for="adab-ps-lang"><?php echo esc_html__( 'Language', 'archondigital-autoblog' ); ?></label>
							<select id="adab-ps-lang" name="language">
								<option value="id"><?php echo esc_html__( 'Indonesian (id)', 'archondigital-autoblog' ); ?></option>
								<option value="en"><?php echo esc_html__( 'English (en)', 'archondigital-autoblog' ); ?></option>
							</select>
						</div>

						<div class="adab-field">
							<label for="adab-ps-style"><?php echo esc_html__( 'Writing Style', 'archondigital-autoblog' ); ?></label>
							<select id="adab-ps-style" name="style">
								<option value="informative"><?php echo esc_html__( 'Informative', 'archondigital-autoblog' ); ?></option>
								<option value="editorial"><?php echo esc_html__( 'Editorial', 'archondigital-autoblog' ); ?></option>
								<option value="conversational"><?php echo esc_html__( 'Conversational', 'archondigital-autoblog' ); ?></option>
								<option value="technical"><?php echo esc_html__( 'Technical', 'archondigital-autoblog' ); ?></option>
							</select>
						</div>

						<div class="adab-field">
							<label for="adab-ps-intent"><?php echo esc_html__( 'Search Intent', 'archondigital-autoblog' ); ?></label>
							<select id="adab-ps-intent" name="search_intent">
								<?php foreach ( PromptStudioRequest::INTENTS as $intent ) : ?>
									<option value="<?php echo esc_attr( $intent ); ?>"><?php echo esc_html( ucfirst( $intent ) ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>

						<div class="adab-field">
							<label for="adab-ps-mode"><?php echo esc_html__( 'Generation Mode', 'archondigital-autoblog' ); ?></label>
							<select id="adab-ps-mode" name="generation_mode">
								<option value="<?php echo esc_attr( GenerationRequest::MODE_AI_ONLY ); ?>"><?php echo esc_html__( 'AI-Only', 'archondigital-autoblog' ); ?></option>
								<option value="<?php echo esc_attr( GenerationRequest::MODE_WEB_RESEARCH ); ?>" <?php disabled( ! $can_research ); ?>>
									<?php echo esc_html__( 'Web Research (Premium)', 'archondigital-autoblog' ); ?>
								</option>
							</select>
						</div>
					</div>

					<div class="adab-form-grid">
						<div class="adab-field">
							<label for="adab-ps-preset"><?php echo esc_html__( 'Length Preset', 'archondigital-autoblog' ); ?></label>
							<select id="adab-ps-preset" name="length_preset">
								<option value="short"><?php echo esc_html__( 'Short (500–700 words)', 'archondigital-autoblog' ); ?></option>
								<option value="medium" selected="selected"><?php echo esc_html__( 'Medium (900–1200 words)', 'archondigital-autoblog' ); ?></option>
								<option value="long"><?php echo esc_html__( 'Long (1400–1800 words)', 'archondigital-autoblog' ); ?></option>
								<option value="custom"><?php echo esc_html__( 'Custom Word / Char Range', 'archondigital-autoblog' ); ?></option>
							</select>
						</div>

						<div class="adab-field">
							<label for="adab-ps-minw"><?php echo esc_html__( 'Min Words', 'archondigital-autoblog' ); ?></label>
							<input type="number" id="adab-ps-minw" name="min_words" min="150" max="6000" step="10" placeholder="900" class="small-text" />
						</div>

						<div class="adab-field">
							<label for="adab-ps-maxw"><?php echo esc_html__( 'Max Words', 'archondigital-autoblog' ); ?></label>
							<input type="number" id="adab-ps-maxw" name="max_words" min="150" max="6000" step="10" placeholder="1200" class="small-text" />
						</div>

						<div class="adab-field">
							<label for="adab-ps-minc"><?php echo esc_html__( 'Min Chars (optional)', 'archondigital-autoblog' ); ?></label>
							<input type="number" id="adab-ps-minc" name="min_chars" min="800" max="50000" step="100" class="small-text" />
						</div>

						<div class="adab-field">
							<label for="adab-ps-maxc"><?php echo esc_html__( 'Max Chars (optional)', 'archondigital-autoblog' ); ?></label>
							<input type="number" id="adab-ps-maxc" name="max_chars" min="800" max="50000" step="100" class="small-text" />
						</div>
					</div>

					<div class="adab-field">
						<label for="adab-ps-audience"><?php echo esc_html__( 'Target Audience (optional)', 'archondigital-autoblog' ); ?></label>
						<input type="text" id="adab-ps-audience" name="audience" class="regular-text" maxlength="120" placeholder="<?php echo esc_attr__( 'e.g., WordPress site owners and technical editors', 'archondigital-autoblog' ); ?>" />
					</div>

					<fieldset class="adab-radio-group">
						<label class="adab-radio-option">
							<input type="checkbox" name="seo_strict" value="1" checked="checked" />
							<span><?php echo esc_html__( 'Strict SEO Metadata Guidance', 'archondigital-autoblog' ); ?></span>
						</label>
						<label class="adab-radio-option">
							<input type="checkbox" name="readability_focus" value="1" checked="checked" />
							<span><?php echo esc_html__( 'Readability Focus', 'archondigital-autoblog' ); ?></span>
						</label>
						<label class="adab-radio-option">
							<input type="checkbox" name="include_faq" value="1" />
							<span><?php echo esc_html__( 'Include FAQ Section', 'archondigital-autoblog' ); ?></span>
						</label>
						<label class="adab-radio-option">
							<input type="checkbox" name="include_image_briefs" value="1" />
							<span><?php echo esc_html__( 'Image Placement Notes (No Invented URLs)', 'archondigital-autoblog' ); ?></span>
						</label>
						<label class="adab-radio-option">
							<input type="checkbox" name="auto_expand_once" value="1" />
							<span><?php echo esc_html__( 'Allow 1 Bounded Expansion Pass if Short', 'archondigital-autoblog' ); ?></span>
						</label>
					</fieldset>

					<details class="adab-details">
						<summary><?php echo esc_html__( 'Brand Constraints, Internal Linking & Forbidden Claims (Optional)', 'archondigital-autoblog' ); ?></summary>
						<div class="adab-details-body">
							<div class="adab-field">
								<label for="adab-ps-brand"><?php echo esc_html__( 'Brand Voice / Editorial Constraints', 'archondigital-autoblog' ); ?></label>
								<textarea id="adab-ps-brand" name="brand_constraints" rows="3" class="large-text"></textarea>
							</div>
							<div class="adab-field">
								<label for="adab-ps-links"><?php echo esc_html__( 'Internal Linking Guidance', 'archondigital-autoblog' ); ?></label>
								<textarea id="adab-ps-links" name="internal_linking_notes" rows="2" class="large-text"></textarea>
							</div>
							<div class="adab-field">
								<label for="adab-ps-forbidden"><?php echo esc_html__( 'Forbidden Claims / Disclaimers', 'archondigital-autoblog' ); ?></label>
								<textarea id="adab-ps-forbidden" name="forbidden_claims" rows="2" class="large-text"></textarea>
							</div>
							<div class="adab-field">
								<label for="adab-ps-notes"><?php echo esc_html__( 'Additional Editorial Notes', 'archondigital-autoblog' ); ?></label>
								<textarea id="adab-ps-notes" name="custom_notes" rows="3" class="large-text"></textarea>
							</div>
						</div>
					</details>

					<p class="adab-save-row">
						<button type="submit" class="button button-primary">
							<?php echo esc_html__( 'Generate Prompt Draft', 'archondigital-autoblog' ); ?>
						</button>
					</p>
				</form>
			</section>

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Saved Prompts Library', 'archondigital-autoblog' ); ?></h2>
				<?php if ( empty( $list['items'] ) ) : ?>
					<p class="description"><?php echo esc_html__( 'No prompts created yet. Use the form above to draft your first prompt.', 'archondigital-autoblog' ); ?></p>
				<?php else : ?>
					<div class="adab-table-wrap">
						<table class="widefat striped adab-usage-table">
							<thead>
								<tr>
									<th><?php echo esc_html__( 'ID', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Title', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Scope', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Length Target', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Version', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Status', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Actions', 'archondigital-autoblog' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $list['items'] as $row ) : ?>
									<?php
									$rid    = (int) $row['id'];
									$rstat  = (string) ( $row['status'] ?? PromptRepository::STATUS_DRAFT );
									$rscope = (string) ( $row['workflow_scope'] ?? PromptStudioRequest::SCOPE_SINGLE );
									$open   = add_query_arg( array( 'page' => Admin::PROMPT_STUDIO_SLUG, 'prompt_id' => $rid ), admin_url( 'admin.php' ) );
									?>
									<tr>
										<td class="adab-mono">#<?php echo esc_html( (string) $rid ); ?></td>
										<td><strong><?php echo esc_html( (string) ( $row['title'] ?? '' ) ); ?></strong></td>
										<td><code><?php echo esc_html( $rscope ); ?></code></td>
										<td class="adab-mono"><?php echo esc_html( (int) $row['min_words'] . '–' . (int) $row['max_words'] . 'w' ); ?></td>
										<td class="adab-mono">v<?php echo esc_html( (string) ( $row['current_version'] ?? 1 ) ); ?></td>
										<td><span class="<?php echo esc_attr( self::status_badge_class( $rstat ) ); ?>"><?php echo esc_html( ucfirst( $rstat ) ); ?></span></td>
										<td>
											<a class="button button-small" href="<?php echo esc_url( $open ); ?>">
												<?php echo esc_html__( 'Review / Edit', 'archondigital-autoblog' ); ?>
											</a>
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

	private static function status_badge_class( string $status ): string {
		if ( $status === PromptRepository::STATUS_APPROVED || $status === PromptRepository::STATUS_USED ) {
			return 'adab-badge adab-badge--ok';
		}
		if ( $status === PromptRepository::STATUS_ARCHIVED ) {
			return 'adab-badge adab-badge--cancelled';
		}
		return 'adab-badge adab-badge--warn';
	}
}
