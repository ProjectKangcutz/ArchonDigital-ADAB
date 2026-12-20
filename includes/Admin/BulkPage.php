<?php
/**
 * Admin Bulk Generation & Batch Processing screen (Stage 5).
 *
 * Security invariants:
 * - Requires `manage_adab_content` capability.
 * - Requires Premium `bulk_generation` + `batch_processing` entitlements.
 * - Scopes batch list/detail visibility to batch owner unless user holds `manage_adab_settings`.
 * - Never prints stored ciphertext, decrypted API keys, or unescaped user/AI content.
 * - Always produces WordPress Drafts (`post_status = 'draft'`); manual retry only on failed jobs.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Admin;

use ArchonDigital\AutoBlog\Bulk\BatchCronDispatcher;
use ArchonDigital\AutoBlog\Bulk\BatchRepository;
use ArchonDigital\AutoBlog\Bulk\BatchService;
use ArchonDigital\AutoBlog\Bulk\BulkRequest;
use ArchonDigital\AutoBlog\Bulk\JobRepository;
use ArchonDigital\AutoBlog\Bulk\PreflightChecker;
use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\Generation\GenerationRequest;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderRegistry;
use ArchonDigital\AutoBlog\Research\ResearchConfigRepository;
use ArchonDigital\AutoBlog\Research\ResearchProviderRegistry;
use ArchonDigital\AutoBlog\Research\ResearchRequest;
use ArchonDigital\AutoBlog\Security\Capabilities;
use ArchonDigital\AutoBlog\Security\SecretManager;

defined( 'ABSPATH' ) || exit;

final class BulkPage {

	/**
	 * Render the Bulk Generation & Batch Processing screen.
	 *
	 * Accepts an untyped optional parameter so WordPress hook dispatch
	 * (`WP_Hook::do_action` passing `''` as Argument #1) never triggers a
	 * PHP 8+ TypeError, while preserving test-only `FeatureManager` injection.
	 *
	 * @param FeatureManager|mixed|null $features Optional FeatureManager override for tests.
	 */
	public static function render( $features = null ): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_CONTENT ) ) {
			echo '<div class="wrap"><p>'
				. esc_html__( 'You do not have permission to view this page.', 'archondigital-autoblog' )
				. '</p></div>';
			return;
		}

		$features     = ( $features instanceof FeatureManager ) ? $features : new FeatureManager();
		$bulk_enabled = $features->is_available( 'bulk_generation' ) && $features->is_available( 'batch_processing' );

		if ( ! $bulk_enabled ) {
			?>
			<div class="wrap adab-wrap">
				<?php
				Admin::render_hero(
					__( 'Bulk Generation & Batch Processing', 'archondigital-autoblog' ),
					__( 'Stage 5 Premium Feature · Draft-Only Queue Engine', 'archondigital-autoblog' ),
					Admin::BULK_SLUG
				);
				?>
				<section class="adab-card adab-card--wide">
					<h2>
						<?php echo esc_html__( 'Premium Feature Locked', 'archondigital-autoblog' ); ?>
						<span class="adab-badge adab-badge--edition"><?php echo esc_html__( 'Premium Required', 'archondigital-autoblog' ); ?></span>
					</h2>
					<p>
						<?php echo esc_html__( 'Bulk keyword batch generation and background queue processing are available exclusively on the Premium edition. Single-article WordPress draft generation remains available on the Generate Article screen.', 'archondigital-autoblog' ); ?>
					</p>
					<p>
						<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::GENERATE_SLUG ) ); ?>">
							<?php echo esc_html__( 'Go to Generate Article', 'archondigital-autoblog' ); ?>
						</a>
					</p>
				</section>
			</div>
			<?php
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
		$llm_timeout    = is_array( $active_cfg ) && isset( $active_cfg['timeout_seconds'] )
			? (int) $active_cfg['timeout_seconds']
			: ProviderConfigRepository::DEFAULT_TIMEOUT_SECONDS;

		$res_entitled   = $features->is_available( 'source_research' ) && $features->is_available( 'keyword_research' );
		$secrets_ready  = SecretManager::from_config()->is_available();
		$can_create     = $active_id !== null && $active_adapter !== null && $has_key && $secrets_ready;

		$res_registry   = new ResearchProviderRegistry();
		$res_repo       = new ResearchConfigRepository( $res_registry );
		$res_active_id  = $res_repo->get_active_provider();
		$res_adapter    = $res_active_id !== null ? $res_registry->get( $res_active_id ) : null;
		$res_cfg        = $res_active_id !== null ? $res_repo->get( $res_active_id ) : null;
		$res_has_key    = is_array( $res_cfg ) && ! empty( $res_cfg['has_key'] );
		$res_timeout    = is_array( $res_cfg ) && isset( $res_cfg['timeout_seconds'] )
			? (int) $res_cfg['timeout_seconds']
			: ResearchConfigRepository::DEFAULT_TIMEOUT_SECONDS;
		$can_web_mode   = $can_create && $res_entitled && $res_active_id !== null && $res_adapter !== null && $res_has_key;
		$default_depth  = is_array( $res_cfg ) && ! empty( $res_cfg['default_search_depth'] )
			? (string) $res_cfg['default_search_depth']
			: ResearchRequest::DEFAULT_SEARCH_DEPTH;
		$default_max    = is_array( $res_cfg ) && ! empty( $res_cfg['default_max_results'] )
			? (int) $res_cfg['default_max_results']
			: ResearchRequest::DEFAULT_MAX_RESULTS;

		$preflight = PreflightChecker::evaluate_preflight(
			array(
				'generation_mode'  => $can_web_mode ? GenerationRequest::MODE_WEB_RESEARCH : GenerationRequest::MODE_AI_ONLY,
				'llm_timeout'      => $llm_timeout,
				'research_timeout' => $res_timeout,
			)
		);
		$cron_disabled = BatchCronDispatcher::is_wp_cron_disabled();

		$user_id       = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$batch_token   = BatchService::issue_batch_token( $user_id );
		$batch_repo    = new BatchRepository();
		$job_repo      = new JobRepository();
		$batch_service = new BatchService( $batch_repo, $job_repo, null, $features );

		$scope_user_id         = Capabilities::can( Capabilities::MANAGE_SETTINGS ) ? null : max( 1, $user_id );
		$approved_bulk_prompts = ( new \ArchonDigital\AutoBlog\PromptStudio\PromptRepository() )->list_approved_for_scope( \ArchonDigital\AutoBlog\PromptStudio\PromptStudioRequest::SCOPE_BULK, $scope_user_id, 30 );
		$prefill_bulk_pid      = isset( $_GET['prompt_id'] ) ? absint( $_GET['prompt_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$prefill_bulk_prompt   = null;
		foreach ( $approved_bulk_prompts as $bp ) {
			if ( (int) ( $bp['id'] ?? 0 ) === $prefill_bulk_pid ) {
				$prefill_bulk_prompt = $bp;
				break;
			}
		}
		$history_page  = isset( $_GET['bpage'] ) ? max( 1, absint( $_GET['bpage'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$history       = $batch_repo->paginate( $scope_user_id, $history_page, 15 );

		$selected_batch_id = isset( $_GET['batch_id'] ) ? absint( $_GET['batch_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$selected_batch    = null;
		$selected_jobs     = null;
		$selected_auth_err = null;
		if ( $selected_batch_id > 0 ) {
			$selected_auth_err = $batch_service->authorize_batch_access( $selected_batch_id, $user_id );
			if ( $selected_auth_err === null ) {
				$selected_batch = $batch_repo->find_by_id( $selected_batch_id );
				$jobs_page      = isset( $_GET['jpage'] ) ? max( 1, absint( $_GET['jpage'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$selected_jobs  = $job_repo->list_for_batch( $selected_batch_id, $jobs_page, 25 );
			}
		}

		$notice_key = Admin::bulk_notice_key();
		$notice     = function_exists( 'get_transient' ) ? get_transient( $notice_key ) : false;
		if ( is_array( $notice ) && function_exists( 'delete_transient' ) ) {
			delete_transient( $notice_key );
		}

		$ajax_url   = function_exists( 'admin_url' ) ? admin_url( 'admin-ajax.php' ) : '';
		$ajax_nonce = function_exists( 'wp_create_nonce' ) ? wp_create_nonce( Admin::BULK_AJAX_NONCE ) : '';

		?>
		<div class="wrap adab-wrap">
			<?php
			Admin::render_hero(
				__( 'Bulk Generation & Batch Queue', 'archondigital-autoblog' ),
				__( 'Stage 5 Premium Batch Engine · Draft-Only · 0 Auto-Retries · InnoDB Transaction Safety', 'archondigital-autoblog' ),
				Admin::BULK_SLUG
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

			<?php if ( $cron_disabled ) : ?>
				<div class="notice notice-warning adab-notice">
					<p>
						<strong><?php echo esc_html__( 'WP-Cron disabled (`DISABLE_WP_CRON`):', 'archondigital-autoblog' ); ?></strong>
						<?php echo esc_html__( 'Background WP-Cron scheduling is paused because DISABLE_WP_CRON is enabled. Keep a batch detail screen open or click "Process Next Job Now" (or run system cron) to advance queued jobs.', 'archondigital-autoblog' ); ?>
					</p>
				</div>
			<?php endif; ?>

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Provider & Execution Runtime Preflight', 'archondigital-autoblog' ); ?></h2>
				<div class="adab-form-grid">
					<div>
						<p>
							<strong><?php echo esc_html__( 'AI Provider:', 'archondigital-autoblog' ); ?></strong>
							<?php if ( $can_create ) : ?>
								<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Ready', 'archondigital-autoblog' ); ?></span>
								<?php echo esc_html( $active_adapter->label() ); ?> · <code><?php echo esc_html( $active_model ); ?></code>
							<?php else : ?>
								<span class="adab-badge adab-badge--warn"><?php echo esc_html__( 'Not Ready', 'archondigital-autoblog' ); ?></span>
								<?php echo esc_html__( 'Configure ADAB_MASTER_KEY and an active AI provider key first.', 'archondigital-autoblog' ); ?>
							<?php endif; ?>
						</p>
						<p>
							<strong><?php echo esc_html__( 'Web Research (Tavily):', 'archondigital-autoblog' ); ?></strong>
							<?php if ( $can_web_mode ) : ?>
								<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Ready', 'archondigital-autoblog' ); ?></span>
								<?php echo esc_html( $res_adapter->label() ); ?>
							<?php else : ?>
								<span class="adab-badge adab-badge--edition"><?php echo esc_html__( 'AI-Only Available', 'archondigital-autoblog' ); ?></span>
								<?php echo esc_html__( 'Tavily not active; AI-Only bulk batches remain ready.', 'archondigital-autoblog' ); ?>
							<?php endif; ?>
						</p>
					</div>
					<div>
						<p>
							<strong><?php echo esc_html__( 'Runtime Budget (K-07):', 'archondigital-autoblog' ); ?></strong>
							<span class="adab-badge <?php echo $preflight['ok'] ? 'adab-badge--ok' : 'adab-badge--warn'; ?>">
								<?php echo esc_html( $preflight['verdict'] ); ?>
							</span>
						</p>
						<p class="description">
							<?php
							printf(
								/* translators: 1: max_execution_time, 2: required window, 3: effective stale threshold */
								esc_html__( 'PHP max_execution_time=%1$ds · Required window=%2$ds · Effective stale recovery=%3$ds', 'archondigital-autoblog' ),
								(int) $preflight['max_execution_time'],
								(int) $preflight['required_window_seconds'],
								(int) $preflight['effective_stale_threshold']
							);
							?>
						</p>
					</div>
				</div>
			</section>

			<?php if ( is_array( $selected_auth_err ) ) : ?>
				<div class="notice notice-error">
					<p><?php echo esc_html( (string) ( $selected_auth_err['message'] ?? __( 'Batch unavailable.', 'archondigital-autoblog' ) ) ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( is_array( $selected_batch ) && is_array( $selected_jobs ) ) : ?>
				<?php
				$bid           = (int) $selected_batch['id'];
				$bstatus       = (string) $selected_batch['status'];
				$total_jobs    = max( 0, (int) $selected_batch['total_jobs'] );
				$completed_cnt = max( 0, (int) $selected_batch['completed_jobs'] );
				$failed_cnt    = max( 0, (int) $selected_batch['failed_jobs'] );
				$cancelled_cnt = max( 0, (int) $selected_batch['cancelled_jobs'] );
				$done_cnt      = $completed_cnt + $failed_cnt + $cancelled_cnt;
				$pct           = $total_jobs > 0 ? min( 100, (int) round( ( $done_cnt / $total_jobs ) * 100 ) ) : 0;
				$job_counts    = is_array( $selected_jobs['counts'] ?? null ) ? $selected_jobs['counts'] : array();
				$queued_cnt    = (int) ( $job_counts[ JobRepository::STATUS_QUEUED ] ?? 0 );
				$proc_cnt      = (int) ( $job_counts[ JobRepository::STATUS_PROCESSING ] ?? 0 );
				$quar_cnt      = (int) ( $job_counts[ JobRepository::STATUS_QUARANTINED ] ?? 0 );
				$is_active_run = in_array( $bstatus, array( BatchRepository::STATUS_PENDING, BatchRepository::STATUS_RUNNING ), true );
				$is_paused     = $bstatus === BatchRepository::STATUS_PAUSED;
				$is_cancelling = $bstatus === BatchRepository::STATUS_CANCELLING;
				$is_terminal   = in_array( $bstatus, BatchRepository::TERMINAL_STATUSES, true );
				$bsettings     = json_decode( (string) ( $selected_batch['settings_json'] ?? '{}' ), true );
				$bmode         = is_array( $bsettings ) && isset( $bsettings['generation_mode'] ) ? (string) $bsettings['generation_mode'] : GenerationRequest::MODE_AI_ONLY;
				?>
				<section
					class="adab-card adab-card--wide adab-bulk-monitor"
					id="adab-bulk-monitor"
					data-batch-id="<?php echo esc_attr( (string) $bid ); ?>"
					data-batch-status="<?php echo esc_attr( $bstatus ); ?>"
					data-queued-count="<?php echo esc_attr( (string) $queued_cnt ); ?>"
					data-processing-count="<?php echo esc_attr( (string) $proc_cnt ); ?>"
					data-ajax-url="<?php echo esc_url( $ajax_url ); ?>"
					data-ajax-nonce="<?php echo esc_attr( $ajax_nonce ); ?>"
					data-wp-cron-disabled="<?php echo $cron_disabled ? '1' : '0'; ?>"
				>
					<h2>
						<?php
						printf(
							/* translators: 1: batch ID, 2: batch name */
							esc_html__( 'Batch #%1$d — %2$s', 'archondigital-autoblog' ),
							$bid,
							esc_html( (string) $selected_batch['name'] )
						);
						?>
						<span class="<?php echo esc_attr( self::batch_badge_class( $bstatus ) ); ?>" id="adab-batch-status-badge">
							<?php echo esc_html( self::format_status_label( $bstatus ) ); ?>
						</span>
					</h2>

					<p class="description">
						<?php
						printf(
							/* translators: 1: mode, 2: progress percentage, 3: done count, 4: total count */
							esc_html__( 'Mode: %1$s · Progress: %2$d%% (%3$d / %4$d processed)', 'archondigital-autoblog' ),
							esc_html( $bmode === GenerationRequest::MODE_WEB_RESEARCH ? __( 'Web Research', 'archondigital-autoblog' ) : __( 'AI-Only', 'archondigital-autoblog' ) ),
							$pct,
							$done_cnt,
							$total_jobs
						);
						?>
					</p>

					<div class="adab-progress-track" aria-hidden="true">
						<div class="adab-progress-fill" id="adab-batch-progress-fill" data-progress="<?php echo esc_attr( (string) $pct ); ?>"></div>
					</div>

					<p class="adab-bulk-counters" id="adab-bulk-counters">
						<span class="adab-badge adab-badge--edition"><?php echo esc_html( sprintf( __( 'Total: %d', 'archondigital-autoblog' ), $total_jobs ) ); ?></span>
						<span class="adab-badge adab-badge--queued"><?php echo esc_html( sprintf( __( 'Queued: %d', 'archondigital-autoblog' ), $queued_cnt ) ); ?></span>
						<span class="adab-badge adab-badge--processing"><?php echo esc_html( sprintf( __( 'Processing: %d', 'archondigital-autoblog' ), $proc_cnt ) ); ?></span>
						<span class="adab-badge adab-badge--ok"><?php echo esc_html( sprintf( __( 'Completed: %d', 'archondigital-autoblog' ), $completed_cnt ) ); ?></span>
						<span class="adab-badge adab-badge--warn"><?php echo esc_html( sprintf( __( 'Failed: %d', 'archondigital-autoblog' ), max( 0, $failed_cnt - $quar_cnt ) ) ); ?></span>
						<span class="adab-badge adab-badge--quarantined"><?php echo esc_html( sprintf( __( 'Quarantined: %d', 'archondigital-autoblog' ), $quar_cnt ) ); ?></span>
						<span class="adab-badge adab-badge--cancelled"><?php echo esc_html( sprintf( __( 'Cancelled: %d', 'archondigital-autoblog' ), $cancelled_cnt ) ); ?></span>
					</p>

					<div class="adab-action-buttons">
						<?php if ( $is_active_run ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form">
								<input type="hidden" name="action" value="adab_batch_action" />
								<input type="hidden" name="batch_id" value="<?php echo esc_attr( (string) $bid ); ?>" />
								<input type="hidden" name="batch_action" value="pause" />
								<?php wp_nonce_field( Admin::BULK_ACTION_NONCE ); ?>
								<button type="submit" class="button button-secondary">
									<?php echo esc_html__( 'Pause Batch', 'archondigital-autoblog' ); ?>
								</button>
							</form>
						<?php endif; ?>

						<?php if ( $is_paused ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form">
								<input type="hidden" name="action" value="adab_batch_action" />
								<input type="hidden" name="batch_id" value="<?php echo esc_attr( (string) $bid ); ?>" />
								<input type="hidden" name="batch_action" value="resume" />
								<?php wp_nonce_field( Admin::BULK_ACTION_NONCE ); ?>
								<button type="submit" class="button button-primary">
									<?php echo esc_html__( 'Resume Batch', 'archondigital-autoblog' ); ?>
								</button>
							</form>
						<?php endif; ?>

						<?php if ( ! $is_terminal ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form">
								<input type="hidden" name="action" value="adab_batch_action" />
								<input type="hidden" name="batch_id" value="<?php echo esc_attr( (string) $bid ); ?>" />
								<input type="hidden" name="batch_action" value="cancel" />
								<?php wp_nonce_field( Admin::BULK_ACTION_NONCE ); ?>
								<button
									type="submit"
									class="button adab-btn-danger"
									data-adab-confirm-title="<?php echo esc_attr__( 'Cancel Batch?', 'archondigital-autoblog' ); ?>"
									data-adab-confirm-body="<?php echo esc_attr__( 'Queued jobs in this batch will be cancelled. Already completed WordPress Drafts remain intact.', 'archondigital-autoblog' ); ?>"
									data-adab-confirm-label="<?php echo esc_attr__( 'Cancel Batch', 'archondigital-autoblog' ); ?>"
								>
									<?php echo esc_html__( 'Cancel Batch', 'archondigital-autoblog' ); ?>
								</button>
							</form>
						<?php endif; ?>

						<?php if ( $is_active_run && $queued_cnt > 0 ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form">
								<input type="hidden" name="action" value="adab_batch_action" />
								<input type="hidden" name="batch_id" value="<?php echo esc_attr( (string) $bid ); ?>" />
								<input type="hidden" name="batch_action" value="step_now" />
								<?php wp_nonce_field( Admin::BULK_ACTION_NONCE ); ?>
								<button type="submit" class="button button-primary" id="adab-process-next-job-btn">
									<?php echo esc_html__( 'Process Next Job Now', 'archondigital-autoblog' ); ?>
								</button>
							</form>
						<?php endif; ?>

						<a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::BULK_SLUG . '&batch_id=' . $bid ) ); ?>">
							<?php echo esc_html__( 'Refresh Batch View', 'archondigital-autoblog' ); ?>
						</a>
						<?php if ( $completed_cnt > 0 && $features->is_available( 'publishing_workflow' ) && $features->is_available( 'scheduling_automation' ) ) : ?>
							<a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::PUBLISHING_SLUG ) ); ?>">
								<?php echo esc_html__( 'Schedule Completed Articles', 'archondigital-autoblog' ); ?>
							</a>
						<?php endif; ?>
					</div>

					<p class="description adab-live-status" id="adab-live-status" aria-live="polite"></p>

					<div class="adab-table-wrap">
					<table class="widefat striped adab-usage-table">
						<thead>
							<tr>
								<th><?php echo esc_html__( 'Job', 'archondigital-autoblog' ); ?></th>
								<th><?php echo esc_html__( 'Primary Keyword', 'archondigital-autoblog' ); ?></th>
								<th><?php echo esc_html__( 'Status', 'archondigital-autoblog' ); ?></th>
								<th><?php echo esc_html__( 'Attempts', 'archondigital-autoblog' ); ?></th>
								<th><?php echo esc_html__( 'Result / Error', 'archondigital-autoblog' ); ?></th>
								<th><?php echo esc_html__( 'Actions', 'archondigital-autoblog' ); ?></th>
							</tr>
						</thead>
						<tbody id="adab-jobs-tbody">
							<?php foreach ( $selected_jobs['items'] as $job ) : ?>
								<?php
								$jid          = (int) $job['id'];
								$jstatus      = (string) $job['status'];
								$jattempts    = (int) $job['attempts'];
								$jmax         = (int) $job['max_attempts'];
								$jpayload     = json_decode( (string) ( $job['payload_json'] ?? '{}' ), true );
								$jkeyword     = is_array( $jpayload ) && isset( $jpayload['keyword'] ) ? (string) $jpayload['keyword'] : '';
								$jpost_id     = isset( $job['article_post_id'] ) ? (int) $job['article_post_id'] : 0;
								$jtitle       = isset( $job['article_title'] ) ? (string) $job['article_title'] : '';
								$jedit_link   = ( $jpost_id > 0 && function_exists( 'get_edit_post_link' ) ) ? get_edit_post_link( $jpost_id, 'raw' ) : null;
								$jerr_code    = isset( $job['error_code'] ) ? (string) $job['error_code'] : '';
								$jlast_err    = isset( $job['last_error'] ) ? (string) $job['last_error'] : '';
								$can_retry    = $jstatus === JobRepository::STATUS_FAILED
									&& $jattempts < $jmax
									&& ! $is_cancelling
									&& $bstatus !== BatchRepository::STATUS_CANCELLED;
								?>
								<tr>
									<td>#<?php echo esc_html( (string) $jid ); ?></td>
									<td><code><?php echo esc_html( $jkeyword ); ?></code></td>
									<td>
										<span class="<?php echo esc_attr( self::job_badge_class( $jstatus ) ); ?>">
											<?php echo esc_html( self::format_status_label( $jstatus ) ); ?>
										</span>
									</td>
									<td><?php echo esc_html( $jattempts . ' / ' . $jmax ); ?></td>
									<td>
										<?php if ( $jstatus === JobRepository::STATUS_COMPLETED && $jtitle !== '' ) : ?>
											<?php echo esc_html( $jtitle ); ?>
										<?php elseif ( $jlast_err !== '' ) : ?>
											<?php if ( $jerr_code !== '' ) : ?>
												<code><?php echo esc_html( $jerr_code ); ?></code>
											<?php endif; ?>
											<span><?php echo esc_html( $jlast_err ); ?></span>
										<?php else : ?>
											—
										<?php endif; ?>
									</td>
									<td>
										<?php if ( is_string( $jedit_link ) && $jedit_link !== '' ) : ?>
											<a class="button button-small" href="<?php echo esc_url( $jedit_link ); ?>">
												<?php echo esc_html__( 'Edit Draft', 'archondigital-autoblog' ); ?>
											</a>
										<?php endif; ?>
										<?php if ( $jpost_id > 0 && $jstatus === JobRepository::STATUS_COMPLETED && $features->is_available( 'basic_seo_analysis' ) ) : ?>
											<a class="button button-small" href="<?php echo esc_url( add_query_arg( array( 'page' => Admin::SEO_SLUG, 'post_id' => $jpost_id ), admin_url( 'admin.php' ) ) ); ?>">
												<?php echo esc_html__( 'Analyze SEO', 'archondigital-autoblog' ); ?>
											</a>
										<?php endif; ?>
										<?php if ( $can_retry ) : ?>
											<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form">
												<input type="hidden" name="action" value="adab_batch_action" />
												<input type="hidden" name="batch_id" value="<?php echo esc_attr( (string) $bid ); ?>" />
												<input type="hidden" name="job_id" value="<?php echo esc_attr( (string) $jid ); ?>" />
												<input type="hidden" name="batch_action" value="retry_job" />
												<?php wp_nonce_field( Admin::BULK_ACTION_NONCE ); ?>
												<button type="submit" class="button button-small">
													<?php echo esc_html__( 'Retry Job', 'archondigital-autoblog' ); ?>
												</button>
											</form>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					</div>

					<?php if ( (int) $selected_jobs['total_pages'] > 1 ) : ?>
						<p class="adab-pagination">
							<?php
							for ( $p = 1; $p <= (int) $selected_jobs['total_pages']; $p++ ) {
								$page_url = add_query_arg(
									array(
										'page'     => Admin::BULK_SLUG,
										'batch_id' => $bid,
										'jpage'    => $p,
									),
									admin_url( 'admin.php' )
								);
								if ( $p === (int) $selected_jobs['page'] ) {
									echo '<span class="button button-small button-disabled">' . esc_html( (string) $p ) . '</span> ';
								} else {
									echo '<a class="button button-small" href="' . esc_url( $page_url ) . '">' . esc_html( (string) $p ) . '</a> ';
								}
							}
							?>
						</p>
					<?php endif; ?>
				</section>
			<?php endif; ?>

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Create Bulk Draft Batch', 'archondigital-autoblog' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-bulk-create-form">
					<input type="hidden" name="action" value="adab_create_batch" />
					<input type="hidden" name="batch_token" value="<?php echo esc_attr( $batch_token ); ?>" />
					<?php wp_nonce_field( Admin::BULK_CREATE_NONCE ); ?>

					<?php if ( ! empty( $approved_bulk_prompts ) ) : ?>
						<div class="adab-field">
							<label for="adab-bulk-approved-prompt">
								<?php echo esc_html__( 'Shared Approved Bulk Prompt Snapshot (Optional)', 'archondigital-autoblog' ); ?>
							</label>
							<select id="adab-bulk-approved-prompt" name="approved_prompt_id">
								<option value=""><?php echo esc_html__( '— Use default built-in prompt —', 'archondigital-autoblog' ); ?></option>
								<?php foreach ( $approved_bulk_prompts as $bp ) : ?>
									<?php
									$bp_id = (int) ( $bp['id'] ?? 0 );
									$bp_v  = (int) ( $bp['approved_version'] ?? 1 );
									$bp_h  = (string) ( $bp['approved_snapshot_hash'] ?? '' );
									?>
									<option value="<?php echo esc_attr( (string) $bp_id ); ?>" <?php selected( $prefill_bulk_pid === $bp_id ); ?>>
										<?php
										echo esc_html(
											sprintf(
												'#%d · %s (v%d · %d–%dw · %s)',
												$bp_id,
												(string) ( $bp['title'] ?? '' ),
												$bp_v,
												(int) ( $bp['min_words'] ?? 0 ),
												(int) ( $bp['max_words'] ?? 0 ),
												substr( $bp_h, 0, 8 )
											)
										);
										?>
									</option>
								<?php endforeach; ?>
							</select>
							<?php if ( is_array( $prefill_bulk_prompt ) && ! empty( $prefill_bulk_prompt['approved_snapshot_hash'] ) ) : ?>
								<input type="hidden" name="approved_snapshot_hash" value="<?php echo esc_attr( (string) $prefill_bulk_prompt['approved_snapshot_hash'] ); ?>" />
							<?php endif; ?>
							<p class="description">
								<?php echo esc_html__( 'Frozen into every queued job at batch creation so Pause/Resume always uses the exact same approved snapshot.', 'archondigital-autoblog' ); ?>
							</p>
						</div>
					<?php endif; ?>

					<div class="adab-field">
						<label for="adab-bulk-name">
							<?php echo esc_html__( 'Batch Name (optional)', 'archondigital-autoblog' ); ?>
						</label>
						<input
							type="text"
							id="adab-bulk-name"
							name="batch_name"
							value=""
							maxlength="<?php echo esc_attr( (string) BulkRequest::MAX_BATCH_NAME_LEN ); ?>"
							class="regular-text"
							placeholder="<?php echo esc_attr__( 'e.g., Q2 Technical SEO Guides', 'archondigital-autoblog' ); ?>"
						/>
					</div>

					<div class="adab-field">
						<label for="adab-bulk-keywords">
							<?php echo esc_html__( 'Primary Keywords (one per line, max 50 unique)', 'archondigital-autoblog' ); ?>
						</label>
						<textarea
							id="adab-bulk-keywords"
							name="keywords"
							rows="8"
							required
							class="large-text code"
							placeholder="<?php echo esc_attr__( "core web vitals wordpress\ninternally linking strategy\nschema markup faq", 'archondigital-autoblog' ); ?>"
						></textarea>
						<div class="adab-counter-row">
							<span id="adab-bulk-keyword-counter" class="adab-char-counter">0 / 50 unique</span>
							<button type="button" id="adab-bulk-dedupe-btn" class="button button-small button-secondary" disabled>
								<?php echo esc_html__( 'Remove Duplicates', 'archondigital-autoblog' ); ?>
							</button>
						</div>
						<p class="description">
							<?php echo esc_html__( 'Each line must be 2–120 characters. Duplicate keywords are deduplicated via normalized SHA-256 hash; any invalid line rejects the entire submission safely.', 'archondigital-autoblog' ); ?>
						</p>
					</div>

					<div class="adab-form-grid">
						<div class="adab-field">
							<label for="adab-bulk-language"><?php echo esc_html__( 'Language', 'archondigital-autoblog' ); ?></label>
							<select id="adab-bulk-language" name="language">
								<option value="id"><?php echo esc_html__( 'Indonesian (id)', 'archondigital-autoblog' ); ?></option>
								<option value="en"><?php echo esc_html__( 'English (en)', 'archondigital-autoblog' ); ?></option>
							</select>
						</div>

						<div class="adab-field">
							<label for="adab-bulk-length"><?php echo esc_html__( 'Target Length', 'archondigital-autoblog' ); ?></label>
							<select id="adab-bulk-length" name="length">
								<option value="short"><?php echo esc_html__( 'Short (brief guide)', 'archondigital-autoblog' ); ?></option>
								<option value="medium" selected="selected"><?php echo esc_html__( 'Medium (standard article)', 'archondigital-autoblog' ); ?></option>
								<option value="long"><?php echo esc_html__( 'Long (in-depth article)', 'archondigital-autoblog' ); ?></option>
							</select>
						</div>

						<div class="adab-field">
							<label for="adab-bulk-style"><?php echo esc_html__( 'Writing Style', 'archondigital-autoblog' ); ?></label>
							<select id="adab-bulk-style" name="style">
								<option value="informative"><?php echo esc_html__( 'Informative', 'archondigital-autoblog' ); ?></option>
								<option value="editorial"><?php echo esc_html__( 'Editorial', 'archondigital-autoblog' ); ?></option>
								<option value="conversational"><?php echo esc_html__( 'Conversational', 'archondigital-autoblog' ); ?></option>
								<option value="technical"><?php echo esc_html__( 'Technical', 'archondigital-autoblog' ); ?></option>
							</select>
						</div>
					</div>

					<div class="adab-field">
						<label for="adab-bulk-audience"><?php echo esc_html__( 'Target Audience (optional)', 'archondigital-autoblog' ); ?></label>
						<input
							type="text"
							id="adab-bulk-audience"
							name="audience"
							value=""
							maxlength="<?php echo esc_attr( (string) GenerationRequest::MAX_AUDIENCE_LEN ); ?>"
							class="regular-text"
							placeholder="<?php echo esc_attr__( 'e.g., WordPress site owners and editors', 'archondigital-autoblog' ); ?>"
						/>
					</div>

					<div class="adab-field">
						<label><?php echo esc_html__( 'Generation Mode', 'archondigital-autoblog' ); ?></label>
						<fieldset class="adab-radio-group">
							<label class="adab-radio-option">
								<input type="radio" name="generation_mode" value="ai_only" checked="checked" class="adab-gen-mode-radio" />
								<span><?php echo esc_html__( 'AI-Only', 'archondigital-autoblog' ); ?></span>
							</label>
							<label class="adab-radio-option">
								<input type="radio" name="generation_mode" value="web_research" class="adab-gen-mode-radio" <?php disabled( ! $can_web_mode ); ?> />
								<span>
									<?php echo esc_html__( 'Web Research (Tavily)', 'archondigital-autoblog' ); ?>
									<?php if ( ! $can_web_mode ) : ?>
										<span class="adab-badge adab-badge--warn"><?php echo esc_html__( 'Configure Tavily first', 'archondigital-autoblog' ); ?></span>
									<?php endif; ?>
								</span>
							</label>
						</fieldset>
					</div>

					<div class="adab-research-options" id="adab-research-options">
						<div class="adab-form-grid">
							<div class="adab-field">
								<label for="adab-bulk-depth"><?php echo esc_html__( 'Search Depth', 'archondigital-autoblog' ); ?></label>
								<select id="adab-bulk-depth" name="search_depth" <?php disabled( ! $can_web_mode ); ?>>
									<option value="basic" <?php selected( $default_depth === 'basic' ); ?>>
										<?php echo esc_html__( 'Basic (1 credit/job)', 'archondigital-autoblog' ); ?>
									</option>
									<option value="advanced" <?php selected( $default_depth === 'advanced' ); ?>>
										<?php echo esc_html__( 'Advanced (2 credits/job)', 'archondigital-autoblog' ); ?>
									</option>
								</select>
							</div>

							<div class="adab-field">
								<label for="adab-bulk-max-results"><?php echo esc_html__( 'Max Research Sources (1–8)', 'archondigital-autoblog' ); ?></label>
								<input
									type="number"
									id="adab-bulk-max-results"
									name="max_results"
									value="<?php echo esc_attr( (string) $default_max ); ?>"
									min="<?php echo esc_attr( (string) ResearchRequest::MIN_RESULTS ); ?>"
									max="<?php echo esc_attr( (string) ResearchRequest::MAX_RESULTS ); ?>"
									step="1"
									class="small-text"
									<?php disabled( ! $can_web_mode ); ?>
								/>
							</div>

							<div class="adab-field">
								<label for="adab-bulk-time-range"><?php echo esc_html__( 'Time Range (optional)', 'archondigital-autoblog' ); ?></label>
								<select id="adab-bulk-time-range" name="time_range" <?php disabled( ! $can_web_mode ); ?>>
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
						<button type="submit" class="button button-primary adab-submit-btn" <?php disabled( ! $can_create ); ?>>
							<?php echo esc_html__( 'Create Batch & Queue Jobs', 'archondigital-autoblog' ); ?>
						</button>
					</p>
				</form>
			</section>

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Batch History', 'archondigital-autoblog' ); ?></h2>
				<?php if ( empty( $history['items'] ) ) : ?>
					<div class="adab-empty-state">
						<div class="adab-empty-state-icon">
							<?php echo Admin::svg_icon( 'layers' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</div>
						<h3><?php echo esc_html__( 'No bulk batches have been created yet.', 'archondigital-autoblog' ); ?></h3>
						<p><?php echo esc_html__( 'Paste up to 50 unique keywords above to create your first draft-only batch queue.', 'archondigital-autoblog' ); ?></p>
					</div>
				<?php else : ?>
					<div class="adab-table-wrap">
					<table class="widefat striped adab-usage-table">
						<thead>
							<tr>
								<th><?php echo esc_html__( 'Batch', 'archondigital-autoblog' ); ?></th>
								<th><?php echo esc_html__( 'Status', 'archondigital-autoblog' ); ?></th>
								<th><?php echo esc_html__( 'Total', 'archondigital-autoblog' ); ?></th>
								<th><?php echo esc_html__( 'Completed', 'archondigital-autoblog' ); ?></th>
								<th><?php echo esc_html__( 'Failed / Quarantined', 'archondigital-autoblog' ); ?></th>
								<th><?php echo esc_html__( 'Cancelled', 'archondigital-autoblog' ); ?></th>
								<th><?php echo esc_html__( 'Updated (UTC)', 'archondigital-autoblog' ); ?></th>
								<th><?php echo esc_html__( 'Actions', 'archondigital-autoblog' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $history['items'] as $row ) : ?>
								<?php
								$row_bid     = (int) $row['id'];
								$row_status  = (string) $row['status'];
								$view_url    = add_query_arg(
									array(
										'page'     => Admin::BULK_SLUG,
										'batch_id' => $row_bid,
									),
									admin_url( 'admin.php' )
								);
								?>
								<tr>
									<td>
										<strong>#<?php echo esc_html( (string) $row_bid ); ?></strong>
										<?php echo esc_html( (string) $row['name'] ); ?>
									</td>
									<td>
										<span class="<?php echo esc_attr( self::batch_badge_class( $row_status ) ); ?>">
											<?php echo esc_html( self::format_status_label( $row_status ) ); ?>
										</span>
									</td>
									<td><?php echo esc_html( (string) (int) $row['total_jobs'] ); ?></td>
									<td><?php echo esc_html( (string) (int) $row['completed_jobs'] ); ?></td>
									<td><?php echo esc_html( (string) (int) $row['failed_jobs'] ); ?></td>
									<td><?php echo esc_html( (string) (int) $row['cancelled_jobs'] ); ?></td>
									<td><?php echo esc_html( (string) ( $row['updated_at'] ?? '' ) ); ?></td>
									<td>
										<a class="button button-small" href="<?php echo esc_url( $view_url ); ?>">
											<?php echo esc_html__( 'Inspect', 'archondigital-autoblog' ); ?>
										</a>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					</div>

					<?php if ( (int) $history['total_pages'] > 1 ) : ?>
						<p class="adab-pagination">
							<?php
							for ( $p = 1; $p <= (int) $history['total_pages']; $p++ ) {
								$page_url = add_query_arg(
									array(
										'page'  => Admin::BULK_SLUG,
										'bpage' => $p,
									),
									admin_url( 'admin.php' )
								);
								if ( $p === (int) $history['page'] ) {
									echo '<span class="button button-small button-disabled">' . esc_html( (string) $p ) . '</span> ';
								} else {
									echo '<a class="button button-small" href="' . esc_url( $page_url ) . '">' . esc_html( (string) $p ) . '</a> ';
								}
							}
							?>
						</p>
					<?php endif; ?>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}

	private static function batch_badge_class( string $status ): string {
		switch ( $status ) {
			case BatchRepository::STATUS_COMPLETED:
				return 'adab-badge adab-badge--ok';
			case BatchRepository::STATUS_COMPLETED_WITH_ERRORS:
				return 'adab-badge adab-badge--warn';
			case BatchRepository::STATUS_RUNNING:
			case BatchRepository::STATUS_PENDING:
				return 'adab-badge adab-badge--processing';
			case BatchRepository::STATUS_PAUSED:
				return 'adab-badge adab-badge--paused';
			case BatchRepository::STATUS_CANCELLING:
			case BatchRepository::STATUS_CANCELLED:
				return 'adab-badge adab-badge--cancelled';
			default:
				return 'adab-badge adab-badge--edition';
		}
	}

	private static function job_badge_class( string $status ): string {
		switch ( $status ) {
			case JobRepository::STATUS_COMPLETED:
				return 'adab-badge adab-badge--ok';
			case JobRepository::STATUS_FAILED:
				return 'adab-badge adab-badge--warn';
			case JobRepository::STATUS_QUARANTINED:
				return 'adab-badge adab-badge--quarantined';
			case JobRepository::STATUS_PROCESSING:
				return 'adab-badge adab-badge--processing';
			case JobRepository::STATUS_CANCELLED:
				return 'adab-badge adab-badge--cancelled';
			case JobRepository::STATUS_QUEUED:
			default:
				return 'adab-badge adab-badge--queued';
		}
	}

	private static function format_status_label( string $status ): string {
		return ucwords( str_replace( '_', ' ', $status ) );
	}
}
