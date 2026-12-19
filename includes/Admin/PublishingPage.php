<?php
/**
 * Admin Publishing & Scheduling Engine screen (Stage 6).
 *
 * Sections:
 * 1. Single Article Publishing, Scheduling, Rescheduling, Cancellation & Quality Gate report.
 * 2. Bulk Scheduled Publishing (select completed Stage 5 jobs, preview sequential non-colliding
 *    timestamps + Quality Gate summary, then confirm scheduling).
 * 3. Settings (Auto-Publish toggle OFF by default, Quality Gate policies, WP-Cron / System Cron advisory)
 *    and Publication Audit Log (`adab_publication_events`).
 *
 * Security invariants:
 * - Requires `manage_adab_content` capability to view & manage articles/schedules.
 * - Requires `manage_adab_settings` capability to modify global Auto-Publish & Quality Gate settings.
 * - Requires Premium `publishing_workflow` + `scheduling_automation` entitlements.
 * - Zero state mutation via GET requests; all writes go through nonce-verified POST handlers.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Admin;

use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\Generation\ArticleRepository;
use ArchonDigital\AutoBlog\Publishing\PublicationEventRepository;
use ArchonDigital\AutoBlog\Publishing\PublishingService;
use ArchonDigital\AutoBlog\Publishing\PublishingSettings;
use ArchonDigital\AutoBlog\Publishing\QualityGate;
use ArchonDigital\AutoBlog\Publishing\ScheduleCalculator;
use ArchonDigital\AutoBlog\SEO\SEOService;
use ArchonDigital\AutoBlog\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

final class PublishingPage {

	/**
	 * Render the Publishing & Scheduling Engine screen.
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

		$features   = ( $features instanceof FeatureManager ) ? $features : new FeatureManager();
		$pub_active = $features->is_available( 'publishing_workflow' ) && $features->is_available( 'scheduling_automation' );

		if ( ! $pub_active ) {
			?>
			<div class="wrap adab-wrap">
				<?php
				Admin::render_hero(
					__( 'Publishing & Scheduling Engine', 'archondigital-autoblog' ),
					__( 'Stage 6 Premium Feature · Manual WordPress Draft remains default on Free', 'archondigital-autoblog' ),
					Admin::PUBLISHING_SLUG
				);
				?>
				<section class="adab-card adab-card--wide">
					<h2>
						<?php echo esc_html__( 'Premium Feature Locked', 'archondigital-autoblog' ); ?>
						<span class="adab-badge adab-badge--edition"><?php echo esc_html__( 'Premium Required', 'archondigital-autoblog' ); ?></span>
					</h2>
					<p>
						<?php echo esc_html__( 'Quality Gate checks, native WordPress scheduling, sequential bulk scheduling, and optional auto-publish require the Premium edition. All generated articles continue to save safely as WordPress Drafts for manual review and publishing.', 'archondigital-autoblog' ); ?>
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

		$user_id       = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$can_settings  = Capabilities::can( Capabilities::MANAGE_SETTINGS );
		$service       = new PublishingService( null, null, null, $features );
		$events_repo   = new PublicationEventRepository();
		$quality_gate  = new QualityGate();
		$settings      = PublishingSettings::get();
		$cron_diag     = $service->get_cron_diagnostics();
		$wp_tz         = ScheduleCalculator::wp_timezone();
		$default_start = ( new \DateTimeImmutable( 'now', $wp_tz ) )->modify( '+1 hour' )->format( 'Y-m-d\TH:i' );

		$notice_key = Admin::publishing_notice_key();
		$notice     = function_exists( 'get_transient' ) ? get_transient( $notice_key ) : false;
		if ( is_array( $notice ) && function_exists( 'delete_transient' ) ) {
			delete_transient( $notice_key );
		}

		$preview_key   = Admin::publishing_preview_key();
		$bulk_preview  = function_exists( 'get_transient' ) ? get_transient( $preview_key ) : false;
		if ( is_array( $bulk_preview ) && function_exists( 'delete_transient' ) ) {
			delete_transient( $preview_key );
		}

		$bulk_res_key  = Admin::publishing_bulk_results_key();
		$bulk_results  = function_exists( 'get_transient' ) ? get_transient( $bulk_res_key ) : false;
		if ( is_array( $bulk_results ) && function_exists( 'delete_transient' ) ) {
			delete_transient( $bulk_res_key );
		}

		$articles       = $service->list_manageable_articles( $user_id, 40 );
		$selected_aid   = isset( $_GET['article_id'] ) ? absint( $_GET['article_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $selected_aid <= 0 && ! empty( $articles[0]['id'] ) ) {
			$selected_aid = (int) $articles[0]['id'];
		}

		$selected_article = null;
		$selected_qg      = null;
		$selected_post    = null;
		$selected_auth    = null;
		if ( $selected_aid > 0 ) {
			$selected_auth = $service->authorize_article_access( $selected_aid, $user_id );
			if ( $selected_auth === null ) {
				$selected_article = ( new ArticleRepository() )->find_by_id( $selected_aid );
				if ( is_array( $selected_article ) && ! empty( $selected_article['public_post_id'] ) ) {
					$selected_post = get_post( (int) $selected_article['public_post_id'] );
					$allow_fut     = is_object( $selected_post ) && (string) ( $selected_post->post_status ?? '' ) === 'future';
					$selected_qg   = $quality_gate->evaluate( $selected_aid, null, $allow_fut );
				}
			}
		}

		$completed_jobs = $service->list_completed_bulk_jobs_for_scheduling( $user_id, 60 );
		$events_page    = isset( $_GET['epage'] ) ? max( 1, absint( $_GET['epage'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$event_scope_id = $can_settings ? null : max( 1, $user_id );
		$events         = $events_repo->paginate( $event_scope_id, $events_page, 20 );

		?>
		<div class="wrap adab-wrap">
			<?php
			Admin::render_hero(
				__( 'Publishing & Scheduling Engine', 'archondigital-autoblog' ),
				sprintf(
					/* translators: 1: policy version, 2: active WordPress timezone */
					__( 'Stage 6 · Native WordPress Status & Scheduling · Quality Gate Policy v%1$s · Timezone: %2$s', 'archondigital-autoblog' ),
					(string) $settings['policy_version'],
					$cron_diag['timezone']
				),
				Admin::PUBLISHING_SLUG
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

			<?php if ( ! empty( $cron_diag['wp_cron_disabled'] ) || (int) $cron_diag['overdue_future_count'] > 0 ) : ?>
				<div class="notice notice-warning adab-notice">
					<p>
						<strong><?php echo esc_html__( 'WordPress Cron Advisory:', 'archondigital-autoblog' ); ?></strong>
						<?php if ( ! empty( $cron_diag['wp_cron_disabled'] ) ) : ?>
							<?php echo esc_html__( 'DISABLE_WP_CRON is enabled. Scheduled posts require a server System Cron hitting wp-cron.php?doing_wp_cron on a regular interval to publish on time.', 'archondigital-autoblog' ); ?>
						<?php endif; ?>
						<?php if ( (int) $cron_diag['overdue_future_count'] > 0 ) : ?>
							<?php
							printf(
								/* translators: %d: number of overdue scheduled posts */
								esc_html__( ' %d scheduled post(s) have passed their target publication time and are waiting for WP-Cron execution.', 'archondigital-autoblog' ),
								(int) $cron_diag['overdue_future_count']
							);
							?>
						<?php endif; ?>
					</p>
				</div>
			<?php endif; ?>

			<section class="adab-card adab-card--wide">
				<h2>
					<?php echo esc_html__( 'Single Article Publishing & Quality Gate', 'archondigital-autoblog' ); ?>
					<span class="adab-badge adab-badge--edition">
						<?php echo ! empty( $settings['auto_publish_enabled'] ) ? esc_html__( 'Auto-Publish: ON', 'archondigital-autoblog' ) : esc_html__( 'Default: Manual Draft', 'archondigital-autoblog' ); ?>
					</span>
				</h2>

				<?php if ( empty( $articles ) ) : ?>
					<div class="adab-empty-state">
						<p class="description">
							<?php echo esc_html__( 'No AutoBlog articles found yet. Generate a draft first on Generate Article or Bulk Generate.', 'archondigital-autoblog' ); ?>
						</p>
						<p>
							<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::GENERATE_SLUG ) ); ?>">
								<?php echo esc_html__( 'Go to Generate Article', 'archondigital-autoblog' ); ?>
							</a>
						</p>
					</div>
				<?php else : ?>
					<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="adab-inline-form">
						<input type="hidden" name="page" value="<?php echo esc_attr( Admin::PUBLISHING_SLUG ); ?>" />
						<label for="adab-pub-article-select"><strong><?php echo esc_html__( 'Select Article:', 'archondigital-autoblog' ); ?></strong></label>
						<select id="adab-pub-article-select" name="article_id">
							<?php foreach ( $articles as $row ) : ?>
								<?php
								$rid     = (int) $row['id'];
								$rstatus = (string) ( $row['wp_status'] ?? $row['status'] ?? 'draft' );
								?>
								<option value="<?php echo esc_attr( (string) $rid ); ?>" <?php selected( $rid === $selected_aid ); ?>>
									<?php echo esc_html( sprintf( '#%d [%s] %s', $rid, $rstatus, (string) $row['title'] ) ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<button type="submit" class="button button-secondary"><?php echo esc_html__( 'Load Article', 'archondigital-autoblog' ); ?></button>
					</form>

					<?php if ( is_array( $selected_auth ) ) : ?>
						<div class="notice notice-error">
							<p><?php echo esc_html( (string) ( $selected_auth['message'] ?? __( 'Forbidden.', 'archondigital-autoblog' ) ) ); ?></p>
						</div>
					<?php elseif ( is_array( $selected_article ) && is_object( $selected_post ) ) : ?>
						<?php
						$wp_status   = (string) ( $selected_post->post_status ?? 'draft' );
						$post_id     = (int) $selected_post->ID;
						$sched_local = $wp_status === 'future' ? (string) ( $selected_post->post_date ?? '' ) : $default_start;
						$input_val   = $wp_status === 'future' && strlen( $sched_local ) >= 16
							? str_replace( ' ', 'T', substr( $sched_local, 0, 16 ) )
							: $default_start;
						?>
						<dl>
							<dt><?php echo esc_html__( 'Title', 'archondigital-autoblog' ); ?></dt>
							<dd><strong><?php echo esc_html( (string) $selected_post->post_title ); ?></strong></dd>

							<dt><?php echo esc_html__( 'Publication Status', 'archondigital-autoblog' ); ?></dt>
							<dd>
								<span class="adab-badge <?php echo esc_attr( self::status_badge_class( $wp_status ) ); ?>">
									<?php echo esc_html( ucfirst( $wp_status ) ); ?>
								</span>
								<?php if ( $wp_status === 'future' ) : ?>
									&mdash;
									<?php
									printf(
										/* translators: 1: local date/time, 2: timezone, 3: UTC date/time */
										esc_html__( 'Scheduled for %1$s (%2$s / %3$s UTC)', 'archondigital-autoblog' ),
										esc_html( (string) $selected_post->post_date ),
										esc_html( $cron_diag['timezone'] ),
										esc_html( (string) $selected_post->post_date_gmt )
									);
									?>
								<?php endif; ?>
							</dd>

							<dt><?php echo esc_html__( 'Quality Gate', 'archondigital-autoblog' ); ?></dt>
							<dd>
								<?php if ( $selected_qg !== null && $selected_qg->passed ) : ?>
									<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Passed', 'archondigital-autoblog' ); ?></span>
									<?php echo esc_html__( 'Technical and editorial policy checks passed (not external fact-checking).', 'archondigital-autoblog' ); ?>
								<?php elseif ( $selected_qg !== null ) : ?>
									<span class="adab-badge adab-badge--warn"><?php echo esc_html__( 'Blocked', 'archondigital-autoblog' ); ?></span>
									<ul class="adab-qg-list">
										<?php foreach ( $selected_qg->failed_checks as $fc ) : ?>
											<li><code><?php echo esc_html( (string) $fc['code'] ); ?></code> <?php echo esc_html( (string) $fc['message'] ); ?></li>
										<?php endforeach; ?>
									</ul>
								<?php endif; ?>
								<?php if ( $selected_qg !== null && ! empty( $selected_qg->warnings ) ) : ?>
									<p class="description">
										<?php
										$warn_texts = array();
										foreach ( $selected_qg->warnings as $w ) {
											$warn_texts[] = (string) $w['message'];
										}
										echo esc_html__( 'Warnings: ', 'archondigital-autoblog' ) . esc_html( implode( ' ', $warn_texts ) );
										?>
									</p>
								<?php endif; ?>
							</dd>

							<dt><?php echo esc_html__( 'SEO Intelligence (Non-Blocking)', 'archondigital-autoblog' ); ?></dt>
							<dd>
								<?php
								$seo_summary = $features->is_available( 'basic_seo_analysis' )
									? ( new SEOService( $features ) )->get_latest_summary_for_post( $post_id )
									: null;
								$seo_url = add_query_arg(
									array(
										'page'    => Admin::SEO_SLUG,
										'post_id' => $post_id,
									),
									admin_url( 'admin.php' )
								);
								?>
								<?php if ( is_array( $seo_summary ) ) : ?>
									<span class="adab-badge adab-badge--edition">
										<?php
										echo esc_html(
											$seo_summary['overall_score'] !== null
												? number_format( (float) $seo_summary['overall_score'], 1 ) . ' / 100 · ' . (string) $seo_summary['classification']
												: (string) $seo_summary['classification']
										);
										?>
									</span>
									<?php if ( ! empty( $seo_summary['critical_count'] ) ) : ?>
										<span class="adab-badge adab-badge--quarantined">
											<?php echo esc_html( sprintf( __( '%d Critical', 'archondigital-autoblog' ), (int) $seo_summary['critical_count'] ) ); ?>
										</span>
									<?php endif; ?>
									<?php if ( ! empty( $seo_summary['is_stale'] ) ) : ?>
										<span class="adab-badge adab-badge--warn"><?php echo esc_html__( 'Stale', 'archondigital-autoblog' ); ?></span>
									<?php endif; ?>
									<a class="button button-small" href="<?php echo esc_url( $seo_url ); ?>">
										<?php echo esc_html__( 'View / Re-run SEO', 'archondigital-autoblog' ); ?>
									</a>
								<?php else : ?>
									<span class="description"><?php echo esc_html__( 'Not analyzed yet.', 'archondigital-autoblog' ); ?></span>
									<a class="button button-small" href="<?php echo esc_url( $seo_url ); ?>">
										<?php echo esc_html__( 'Run SEO Analysis', 'archondigital-autoblog' ); ?>
									</a>
								<?php endif; ?>
							</dd>
						</dl>

						<?php if ( in_array( $wp_status, array( 'draft', 'future' ), true ) ) : ?>
							<div class="adab-form-grid">
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-publishing-form">
									<input type="hidden" name="action" value="adab_publish_single" />
									<input type="hidden" name="article_id" value="<?php echo esc_attr( (string) $selected_aid ); ?>" />
									<input type="hidden" name="pub_action" value="<?php echo $wp_status === 'future' ? 'reschedule' : 'schedule'; ?>" />
									<?php wp_nonce_field( Admin::PUBLISHING_SINGLE_NONCE ); ?>

									<div class="adab-field">
										<label for="adab-single-schedule-dt">
											<?php
											printf(
												/* translators: %s: WordPress timezone */
												esc_html__( 'Publish Date & Time (%s)', 'archondigital-autoblog' ),
												esc_html( $cron_diag['timezone'] )
											);
											?>
										</label>
										<input
											type="datetime-local"
											id="adab-single-schedule-dt"
											name="scheduled_at"
											value="<?php echo esc_attr( $input_val ); ?>"
											required
										/>
									</div>
									<p>
										<button type="submit" class="button button-primary">
											<?php echo $wp_status === 'future' ? esc_html__( 'Reschedule', 'archondigital-autoblog' ) : esc_html__( 'Schedule Article', 'archondigital-autoblog' ); ?>
										</button>
									</p>
								</form>

								<div>
									<?php if ( $wp_status === 'future' ) : ?>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-inline-form">
											<input type="hidden" name="action" value="adab_publish_single" />
											<input type="hidden" name="article_id" value="<?php echo esc_attr( (string) $selected_aid ); ?>" />
											<input type="hidden" name="pub_action" value="cancel_schedule" />
											<?php wp_nonce_field( Admin::PUBLISHING_SINGLE_NONCE ); ?>
											<button
												type="submit"
												class="button button-secondary"
												data-adab-confirm-title="<?php echo esc_attr__( 'Cancel Schedule', 'archondigital-autoblog' ); ?>"
												data-adab-confirm-body="<?php echo esc_attr__( 'This will cancel the scheduled publication time and revert the article back to a WordPress Draft.', 'archondigital-autoblog' ); ?>"
												data-adab-confirm-label="<?php echo esc_attr__( 'Revert to Draft', 'archondigital-autoblog' ); ?>"
											>
												<?php echo esc_html__( 'Cancel Schedule (Revert to Draft)', 'archondigital-autoblog' ); ?>
											</button>
										</form>
									<?php endif; ?>

									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-publish-now-form">
										<input type="hidden" name="action" value="adab_publish_single" />
										<input type="hidden" name="article_id" value="<?php echo esc_attr( (string) $selected_aid ); ?>" />
										<input type="hidden" name="pub_action" value="publish_now" />
										<?php wp_nonce_field( Admin::PUBLISHING_SINGLE_NONCE ); ?>
										<p>
											<label class="adab-checkbox-label">
												<input type="checkbox" name="confirm_publish_now" value="1" required />
												<span><?php echo esc_html__( 'Confirm immediate WordPress publication (Quality Gate enforced)', 'archondigital-autoblog' ); ?></span>
											</label>
										</p>
										<p>
											<button
												type="submit"
												class="button button-secondary adab-publish-now-btn"
												data-adab-confirm-title="<?php echo esc_attr__( 'Publish Article Now', 'archondigital-autoblog' ); ?>"
												data-adab-confirm-body="<?php echo esc_attr__( 'This will immediately publish the article on your WordPress site if all Quality Gate checks pass.', 'archondigital-autoblog' ); ?>"
												data-adab-confirm-label="<?php echo esc_attr__( 'Publish Immediately', 'archondigital-autoblog' ); ?>"
											>
												<?php echo esc_html__( 'Publish Now', 'archondigital-autoblog' ); ?>
											</button>
											<?php $edit_url = function_exists( 'get_edit_post_link' ) ? get_edit_post_link( $post_id, 'raw' ) : ''; ?>
											<?php if ( is_string( $edit_url ) && $edit_url !== '' ) : ?>
												<a class="button" href="<?php echo esc_url( $edit_url ); ?>">
													<?php echo esc_html__( 'Open in WP Editor', 'archondigital-autoblog' ); ?>
												</a>
											<?php endif; ?>
										</p>
									</form>
								</div>
							</div>
						<?php else : ?>
							<p class="description">
								<?php echo esc_html__( 'This article is already published.', 'archondigital-autoblog' ); ?>
							</p>
						<?php endif; ?>
					<?php endif; ?>
				<?php endif; ?>
			</section>

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Bulk Scheduled Publishing (Completed Stage 5 Articles)', 'archondigital-autoblog' ); ?></h2>

				<?php if ( empty( $completed_jobs ) ) : ?>
					<p class="description">
						<?php echo esc_html__( 'No completed Draft/Scheduled Stage 5 bulk articles are waiting for bulk scheduling.', 'archondigital-autoblog' ); ?>
					</p>
				<?php else : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-bulk-schedule-form">
						<input type="hidden" name="action" value="adab_publish_bulk" />
						<?php wp_nonce_field( Admin::PUBLISHING_BULK_NONCE ); ?>

						<div class="adab-form-grid">
							<div class="adab-field">
								<label for="adab-bulk-sched-start">
									<?php
									printf(
										/* translators: %s: WordPress timezone */
										esc_html__( 'Start Date & Time (%s)', 'archondigital-autoblog' ),
										esc_html( $cron_diag['timezone'] )
									);
									?>
								</label>
								<input
									type="datetime-local"
									id="adab-bulk-sched-start"
									name="start_at"
									value="<?php echo esc_attr( $default_start ); ?>"
									required
								/>
							</div>

							<div class="adab-field">
								<label for="adab-bulk-sched-interval">
									<?php echo esc_html__( 'Interval Between Articles (minutes, 5–10080)', 'archondigital-autoblog' ); ?>
								</label>
								<input
									type="number"
									id="adab-bulk-sched-interval"
									name="interval_minutes"
									value="<?php echo esc_attr( (string) (int) $settings['default_bulk_interval_minutes'] ); ?>"
									min="<?php echo esc_attr( (string) PublishingSettings::MIN_INTERVAL_MINS ); ?>"
									max="<?php echo esc_attr( (string) PublishingSettings::MAX_INTERVAL_MINS ); ?>"
									step="1"
									class="small-text"
									required
								/>
							</div>
						</div>

						<div class="adab-table-wrap">
							<table class="widefat striped adab-usage-table">
								<thead>
									<tr>
										<th><?php echo esc_html__( 'Select', 'archondigital-autoblog' ); ?></th>
										<th><?php echo esc_html__( 'Job / Batch', 'archondigital-autoblog' ); ?></th>
										<th><?php echo esc_html__( 'Article Title', 'archondigital-autoblog' ); ?></th>
										<th><?php echo esc_html__( 'Current WP Status', 'archondigital-autoblog' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $completed_jobs as $jrow ) : ?>
										<?php
										$jid = (int) $jrow['job_id'];
										$ws  = (string) $jrow['wp_status'];
										?>
										<tr>
											<td>
												<input type="checkbox" name="job_ids[]" value="<?php echo esc_attr( (string) $jid ); ?>" <?php checked( $ws === 'draft' ); ?> />
											</td>
											<td>
												#<?php echo esc_html( (string) $jid ); ?>
												&middot;
												<?php echo esc_html( (string) $jrow['batch_name'] ); ?>
											</td>
											<td><?php echo esc_html( (string) $jrow['article_title'] ); ?></td>
											<td>
												<span class="adab-badge <?php echo esc_attr( self::status_badge_class( $ws ) ); ?>">
													<?php echo esc_html( ucfirst( $ws ) ); ?>
												</span>
											</td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						</div>

						<p class="adab-save-row">
							<button type="submit" name="bulk_mode" value="preview" class="button button-secondary">
								<?php echo esc_html__( 'Preview Schedule', 'archondigital-autoblog' ); ?>
							</button>
							<button type="submit" name="bulk_mode" value="schedule" class="button button-primary">
								<?php echo esc_html__( 'Schedule Selected Articles', 'archondigital-autoblog' ); ?>
							</button>
						</p>
					</form>
				<?php endif; ?>

				<?php if ( is_array( $bulk_preview ) && ! empty( $bulk_preview['items'] ) ) : ?>
					<h3><?php echo esc_html__( 'Schedule Preview Summary', 'archondigital-autoblog' ); ?></h3>
					<p class="description">
						<?php
						printf(
							/* translators: 1: ready count, 2: blocked count, 3: timezone */
							esc_html__( 'Passed Quality Gate: %1$d · Blocked/Skipped: %2$d · Timezone: %3$s', 'archondigital-autoblog' ),
							(int) ( $bulk_preview['ready_count'] ?? 0 ),
							(int) ( $bulk_preview['blocked_count'] ?? 0 ),
							esc_html( (string) ( $bulk_preview['timezone'] ?? $cron_diag['timezone'] ) )
						);
						?>
					</p>
					<div class="adab-table-wrap">
						<table class="widefat striped adab-usage-table">
							<thead>
								<tr>
									<th><?php echo esc_html__( 'Job', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Article', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Quality Gate', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Planned Publish Time', 'archondigital-autoblog' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $bulk_preview['items'] as $pitem ) : ?>
									<tr>
										<td>#<?php echo esc_html( (string) (int) ( $pitem['job_id'] ?? 0 ) ); ?></td>
										<td><?php echo esc_html( (string) ( $pitem['title'] ?? '' ) ); ?></td>
										<td>
											<?php if ( ! empty( $pitem['eligible'] ) ) : ?>
												<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Passed', 'archondigital-autoblog' ); ?></span>
											<?php else : ?>
												<span class="adab-badge adab-badge--warn"><?php echo esc_html__( 'Blocked', 'archondigital-autoblog' ); ?></span>
												<?php echo esc_html( (string) ( $pitem['message'] ?? '' ) ); ?>
											<?php endif; ?>
										</td>
										<td>
											<?php echo ! empty( $pitem['scheduled_loc'] ) ? esc_html( (string) $pitem['scheduled_loc'] . ' (' . (string) ( $pitem['scheduled_utc'] ?? '' ) . ' UTC)' ) : '—'; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>

				<?php if ( is_array( $bulk_results ) && ! empty( $bulk_results['results'] ) ) : ?>
					<h3><?php echo esc_html__( 'Last Bulk Scheduling Run', 'archondigital-autoblog' ); ?></h3>
					<div class="adab-table-wrap">
						<table class="widefat striped adab-usage-table">
							<thead>
								<tr>
									<th><?php echo esc_html__( 'Job', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Article', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Result', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Details', 'archondigital-autoblog' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $bulk_results['results'] as $ritem ) : ?>
									<tr>
										<td>#<?php echo esc_html( (string) (int) ( $ritem['job_id'] ?? 0 ) ); ?></td>
										<td><?php echo esc_html( (string) ( $ritem['title'] ?? '' ) ); ?></td>
										<td>
											<span class="adab-badge <?php echo ! empty( $ritem['ok'] ) ? 'adab-badge--ok' : 'adab-badge--warn'; ?>">
												<?php echo ! empty( $ritem['ok'] ) ? esc_html__( 'Scheduled', 'archondigital-autoblog' ) : esc_html__( 'Blocked', 'archondigital-autoblog' ); ?>
											</span>
										</td>
										<td><?php echo esc_html( (string) ( $ritem['message'] ?? '' ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
			</section>

			<?php if ( $can_settings ) : ?>
				<section class="adab-card adab-card--wide">
					<h2><?php echo esc_html__( 'Publishing & Quality Gate Settings', 'archondigital-autoblog' ); ?></h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-pub-settings-form">
						<input type="hidden" name="action" value="adab_save_publishing_settings" />
						<?php wp_nonce_field( Admin::PUBLISHING_SETTINGS_NONCE ); ?>

						<div class="adab-field">
							<label class="adab-checkbox-label">
								<input type="checkbox" name="auto_publish_enabled" value="1" <?php checked( ! empty( $settings['auto_publish_enabled'] ) ); ?> />
								<strong><?php echo esc_html__( 'Enable Auto-Publish (Default OFF)', 'archondigital-autoblog' ); ?></strong>
							</label>
							<p class="description">
								<?php echo esc_html__( 'When enabled, newly generated articles are published immediately ONLY if every Quality Gate check passes. Articles failing Quality Gate always remain WordPress Drafts.', 'archondigital-autoblog' ); ?>
							</p>
						</div>

						<div class="adab-form-grid">
							<div class="adab-field">
								<label class="adab-checkbox-label">
									<input type="checkbox" name="require_excerpt" value="1" <?php checked( ! empty( $settings['require_excerpt'] ) ); ?> />
									<span><?php echo esc_html__( 'Require non-empty excerpt', 'archondigital-autoblog' ); ?></span>
								</label>
								<label class="adab-checkbox-label">
									<input type="checkbox" name="require_seo_meta" value="1" <?php checked( ! empty( $settings['require_seo_meta'] ) ); ?> />
									<span><?php echo esc_html__( 'Require SEO title & description', 'archondigital-autoblog' ); ?></span>
								</label>
								<label class="adab-checkbox-label">
									<input type="checkbox" name="require_category" value="1" <?php checked( ! empty( $settings['require_category'] ) ); ?> />
									<span><?php echo esc_html__( 'Require valid WordPress category', 'archondigital-autoblog' ); ?></span>
								</label>
								<label class="adab-checkbox-label">
									<input type="checkbox" name="require_research_sources" value="1" <?php checked( ! empty( $settings['require_research_sources'] ) ); ?> />
									<span><?php echo esc_html__( 'Require linked research sources for Web Research mode', 'archondigital-autoblog' ); ?></span>
								</label>
							</div>

							<div class="adab-field">
								<label for="adab-pub-min-words"><?php echo esc_html__( 'Minimum Word Count', 'archondigital-autoblog' ); ?></label>
								<input type="number" id="adab-pub-min-words" name="min_content_words" value="<?php echo esc_attr( (string) (int) $settings['min_content_words'] ); ?>" min="0" max="2000" class="small-text" />

								<label for="adab-pub-min-title"><?php echo esc_html__( 'Minimum Title Characters', 'archondigital-autoblog' ); ?></label>
								<input type="number" id="adab-pub-min-title" name="min_title_length" value="<?php echo esc_attr( (string) (int) $settings['min_title_length'] ); ?>" min="3" max="150" class="small-text" />

								<label for="adab-pub-def-interval"><?php echo esc_html__( 'Default Bulk Interval (minutes)', 'archondigital-autoblog' ); ?></label>
								<input type="number" id="adab-pub-def-interval" name="default_bulk_interval_minutes" value="<?php echo esc_attr( (string) (int) $settings['default_bulk_interval_minutes'] ); ?>" min="5" max="10080" class="small-text" />
							</div>
						</div>

						<p class="adab-save-row">
							<button type="submit" class="button button-primary">
								<?php echo esc_html__( 'Save Publishing Settings', 'archondigital-autoblog' ); ?>
							</button>
						</p>
					</form>
				</section>
			<?php endif; ?>

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Publication Audit Log', 'archondigital-autoblog' ); ?></h2>
				<?php if ( empty( $events['items'] ) ) : ?>
					<div class="adab-empty-state">
						<p class="description"><?php echo esc_html__( 'No publication or scheduling events have been recorded yet.', 'archondigital-autoblog' ); ?></p>
					</div>
				<?php else : ?>
					<div class="adab-table-wrap">
						<table class="widefat striped adab-usage-table">
							<thead>
								<tr>
									<th><?php echo esc_html__( 'Article', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Event', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Transition', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Scheduled (UTC)', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Result', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Created (UTC)', 'archondigital-autoblog' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $events['items'] as $ev ) : ?>
									<tr>
										<td>
											#<?php echo esc_html( (string) (int) $ev['article_id'] ); ?>
											<?php if ( ! empty( $ev['article_title'] ) ) : ?>
												&middot; <?php echo esc_html( (string) $ev['article_title'] ); ?>
											<?php endif; ?>
										</td>
										<td><code><?php echo esc_html( (string) $ev['event_type'] ); ?></code></td>
										<td><?php echo esc_html( (string) $ev['previous_status'] . ' -> ' . (string) $ev['new_status'] ); ?></td>
										<td><?php echo ! empty( $ev['scheduled_at'] ) ? esc_html( (string) $ev['scheduled_at'] ) : '—'; ?></td>
										<td>
											<span class="adab-badge <?php echo ( (string) $ev['result'] === 'success' ) ? 'adab-badge--ok' : 'adab-badge--warn'; ?>">
												<?php echo esc_html( (string) $ev['result'] ); ?>
											</span>
											<?php if ( ! empty( $ev['error_message'] ) ) : ?>
												<br /><small><?php echo esc_html( (string) $ev['error_message'] ); ?></small>
											<?php endif; ?>
										</td>
										<td><?php echo esc_html( (string) $ev['created_at'] ); ?></td>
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
		switch ( $status ) {
			case 'publish':
				return 'adab-badge--ok';
			case 'future':
				return 'adab-badge--processing';
			default:
				return 'adab-badge--edition';
		}
	}
}
