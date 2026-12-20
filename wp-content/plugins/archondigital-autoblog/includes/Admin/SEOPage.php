<?php
/**
 * Admin SEO Optimization & Content Intelligence screen (Stage 7).
 *
 * Sections:
 * 1. Analyze WordPress Post/Page form (Free: deterministic SEO, readability, scoring;
 *    Premium: optional AI recommendations + internal link suggestions).
 * 2. Score & Classification Overview, Critical Failures Callout, Category Breakdown,
 *    Detailed Check Results, and Readability Metrics (EN Flesch vs ID Structural).
 * 3. Prioritized Recommendations + Explicit Safe SEO Metadata Apply (Yoast / Rank Math).
 * 4. Internal Link Suggestions (Premium `advanced_internal_linking`).
 * 5. SEO Analysis History (Premium `seo_analysis_history`, 20/page).
 * 6. SEO Plugin Integration Settings (`manage_adab_settings` required to mutate).
 *
 * Security invariants:
 * - Requires `manage_adab_content` capability.
 * - Requires `manage_adab_settings` to save global SEO integration settings or inspect others' posts/history.
 * - Zero state mutation via GET requests; all writes go through nonce-verified POST handlers.
 * - Never auto-publishes, never auto-rewrites post content, never silently overwrites SEO plugin metadata.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Admin;

use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\SEO\SEOAnalysisRepository;
use ArchonDigital\AutoBlog\SEO\SEOAnalysisRequest;
use ArchonDigital\AutoBlog\SEO\SEOAnalysisResult;
use ArchonDigital\AutoBlog\SEO\SEOAnalyzer;
use ArchonDigital\AutoBlog\SEO\SEOCheckResult;
use ArchonDigital\AutoBlog\SEO\SEOService;
use ArchonDigital\AutoBlog\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

final class SEOPage {

	public static function render(): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_CONTENT ) ) {
			echo '<div class="wrap"><p>'
				. esc_html__( 'You do not have permission to view this page.', 'archondigital-autoblog' )
				. '</p></div>';
			return;
		}

		$user_id       = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$can_settings  = Capabilities::can( Capabilities::MANAGE_SETTINGS );
		$features      = new FeatureManager();
		$service       = new SEOService( $features );
		$analysis_repo = new SEOAnalysisRepository();

		$ai_entitled      = $features->is_available( 'ai_seo_recommendations' );
		$links_entitled   = $features->is_available( 'advanced_internal_linking' );
		$history_entitled = $features->is_available( 'seo_analysis_history' );
		$meta_entitled    = $features->is_available( 'seo_metadata_integration' );

		$notice_key = Admin::seo_notice_key();
		$notice     = function_exists( 'get_transient' ) ? get_transient( $notice_key ) : false;
		if ( is_array( $notice ) && function_exists( 'delete_transient' ) ) {
			delete_transient( $notice_key );
		}

		$posts            = $service->list_analyzable_posts( $user_id, 60 );
		$requested_aid    = isset( $_GET['analysis_id'] ) ? absint( $_GET['analysis_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$requested_pid    = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$selected_post_id = $requested_pid > 0 ? $requested_pid : ( ! empty( $posts[0]['ID'] ) ? (int) $posts[0]['ID'] : 0 );

		$active_result     = null;
		$active_auth_error = null;
		$active_is_stale   = false;

		if ( $requested_aid > 0 && $history_entitled ) {
			$record = $analysis_repo->find_by_id( $requested_aid );
			if ( is_array( $record ) ) {
				$rec_post_id = (int) $record['post_id'];
				$rec_user_id = (int) $record['user_id'];
				$post_auth   = $service->authorize_post_access( $rec_post_id, $user_id, 'read' );
				$owner_ok    = $can_settings || ( $rec_user_id > 0 && $rec_user_id === $user_id );

				if ( $post_auth === null || ( ( $post_auth['error_code'] ?? '' ) === 'post_not_found' && $owner_ok ) ) {
					$selected_post_id = $rec_post_id;
					$active_result    = self::hydrate_record_for_view( $record );
					$live_snapshot    = $service->build_post_snapshot(
						$rec_post_id,
						(string) ( $active_result['target_keyword'] ?? '' ),
						(string) ( $active_result['language'] ?? 'en' )
					);
					$active_is_stale  = $live_snapshot !== null
						? SEOAnalysisRepository::is_record_stale( $record, $live_snapshot )
						: true;
				} else {
					$active_auth_error = __( 'You do not have permission to view this SEO analysis snapshot.', 'archondigital-autoblog' );
				}
			} else {
				$active_auth_error = __( 'Requested SEO analysis snapshot was not found.', 'archondigital-autoblog' );
			}
		}

		if ( $active_result === null && $active_auth_error === null ) {
			$last_transient = function_exists( 'get_transient' ) ? get_transient( Admin::seo_last_result_key() ) : false;
			if ( is_array( $last_transient ) && isset( $last_transient['post_id'] ) ) {
				$t_pid = (int) $last_transient['post_id'];
				if ( $requested_pid === 0 || $t_pid === $requested_pid ) {
					if ( $service->authorize_post_access( $t_pid, $user_id, 'read' ) === null ) {
						$selected_post_id = $t_pid;
						$active_result    = $last_transient;
						$live_snapshot    = $service->build_post_snapshot(
							$t_pid,
							(string) ( $active_result['target_keyword'] ?? '' ),
							(string) ( $active_result['language'] ?? 'en' )
						);
						$active_is_stale  = $live_snapshot !== null
							? SEOAnalysisRepository::is_record_stale( $active_result, $live_snapshot )
							: true;
					}
				}
			}
		}

		if ( $active_result === null && $active_auth_error === null && $requested_pid > 0 && $history_entitled ) {
			if ( $service->authorize_post_access( $requested_pid, $user_id, 'read' ) === null ) {
				$latest_rec = $analysis_repo->find_latest_for_post( $requested_pid );
				if ( is_array( $latest_rec ) ) {
					$active_result   = self::hydrate_record_for_view( $latest_rec );
					$live_snapshot   = $service->build_post_snapshot(
						$requested_pid,
						(string) ( $active_result['target_keyword'] ?? '' ),
						(string) ( $active_result['language'] ?? 'en' )
					);
					$active_is_stale = $live_snapshot !== null
						? SEOAnalysisRepository::is_record_stale( $latest_rec, $live_snapshot )
						: true;
				}
			}
		}

		$integration   = $service->get_plugin_integration_status();
		$seo_settings  = SEOService::get_settings();
		$default_lang  = SEOAnalysisRequest::default_site_language();
		$exec_token    = SEOAnalysisRepository::issue_execution_token( $user_id, max( 0, $selected_post_id ) );
		$history_page  = isset( $_GET['hpage'] ) ? max( 1, absint( $_GET['hpage'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$history_res   = $history_entitled ? $service->get_history( $user_id, $history_page ) : null;
		$selected_snap = $selected_post_id > 0 && $service->authorize_post_access( $selected_post_id, $user_id, 'read' ) === null
			? $service->build_post_snapshot( $selected_post_id, '', $default_lang )
			: null;

		?>
		<div class="wrap adab-wrap">
			<?php
			Admin::render_hero(
				__( 'SEO Optimization & Content Intelligence', 'archondigital-autoblog' ),
				__( 'Stage 7 · Deterministic SEO Checks, Language-Aware Readability, Weighted Scoring & Safe Metadata Integration', 'archondigital-autoblog' ),
				Admin::SEO_SLUG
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

			<?php if ( $active_auth_error !== null ) : ?>
				<div class="notice notice-error adab-notice">
					<p><?php echo esc_html( $active_auth_error ); ?></p>
				</div>
			<?php endif; ?>

			<section class="adab-card adab-card--wide">
				<h2>
					<?php echo esc_html__( 'Run SEO & Readability Analysis', 'archondigital-autoblog' ); ?>
					<span class="adab-badge adab-badge--edition"><?php echo esc_html( strtoupper( $features->edition() ) ); ?></span>
				</h2>

				<?php if ( empty( $posts ) ) : ?>
					<p class="description">
						<?php echo esc_html__( 'No WordPress posts or pages (Draft, Scheduled, or Published) are available for your account.', 'archondigital-autoblog' ); ?>
					</p>
				<?php else : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-seo-analyze-form">
						<input type="hidden" name="action" value="adab_seo_analyze" />
						<input type="hidden" name="execution_token" value="<?php echo esc_attr( $exec_token ); ?>" />
						<?php wp_nonce_field( Admin::SEO_ANALYZE_NONCE ); ?>

						<div class="adab-form-grid">
							<div class="adab-field">
								<label for="adab-seo-post-id"><?php echo esc_html__( 'WordPress Post or Page', 'archondigital-autoblog' ); ?></label>
								<select id="adab-seo-post-id" name="post_id" required>
									<?php foreach ( $posts as $post_row ) : ?>
										<?php
										$pid    = (int) $post_row['ID'];
										$pstatus = (string) ( $post_row['post_status'] ?? 'draft' );
										$ptype  = (string) ( $post_row['post_type'] ?? 'post' );
										$ptitle = trim( (string) ( $post_row['post_title'] ?? '' ) );
										if ( $ptitle === '' ) {
											$ptitle = __( '(Untitled)', 'archondigital-autoblog' );
										}
										?>
										<option value="<?php echo esc_attr( (string) $pid ); ?>" <?php selected( $pid === $selected_post_id ); ?>>
											<?php echo esc_html( sprintf( '#%d [%s · %s] %s', $pid, $ptype, $pstatus, $ptitle ) ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</div>

							<div class="adab-field">
								<label for="adab-seo-keyword"><?php echo esc_html__( 'Target Keyword Override (optional)', 'archondigital-autoblog' ); ?></label>
								<input
									type="text"
									id="adab-seo-keyword"
									name="target_keyword"
									value="<?php echo esc_attr( is_array( $selected_snap ) ? (string) $selected_snap['target_keyword'] : '' ); ?>"
									maxlength="<?php echo esc_attr( (string) SEOAnalysisRequest::MAX_KEYWORD_LEN ); ?>"
									placeholder="<?php echo esc_attr__( 'Leave blank to use stored SEO plugin or AutoBlog focus keyword', 'archondigital-autoblog' ); ?>"
								/>
							</div>

							<div class="adab-field">
								<label for="adab-seo-language"><?php echo esc_html__( 'Analysis Language', 'archondigital-autoblog' ); ?></label>
								<select id="adab-seo-language" name="language">
									<?php $sel_lang = is_array( $active_result ) ? (string) ( $active_result['language'] ?? $default_lang ) : $default_lang; ?>
									<option value="en" <?php selected( $sel_lang === 'en' ); ?>>
										<?php echo esc_html__( 'English (en — Flesch + Structural)', 'archondigital-autoblog' ); ?>
									</option>
									<option value="id" <?php selected( $sel_lang === 'id' ); ?>>
										<?php echo esc_html__( 'Indonesian (id — Structural Readability)', 'archondigital-autoblog' ); ?>
									</option>
								</select>
							</div>
						</div>

						<div class="adab-field">
							<label class="adab-checkbox-label">
								<input
									type="checkbox"
									name="include_ai_recommendations"
									value="1"
									<?php disabled( ! $ai_entitled ); ?>
								/>
								<span>
									<?php echo esc_html__( 'Include AI SEO Recommendations (advisory, uses active LLM provider)', 'archondigital-autoblog' ); ?>
									<?php if ( ! $ai_entitled ) : ?>
										<span class="adab-badge adab-badge--edition"><?php echo esc_html__( 'Premium Required', 'archondigital-autoblog' ); ?></span>
									<?php endif; ?>
								</span>
							</label>

							<label class="adab-checkbox-label">
								<input
									type="checkbox"
									name="include_internal_links"
									value="1"
									<?php checked( $links_entitled ); ?>
									<?php disabled( ! $links_entitled ); ?>
								/>
								<span>
									<?php echo esc_html__( 'Discover Internal Link Suggestions (published posts & pages only, max 20)', 'archondigital-autoblog' ); ?>
									<?php if ( ! $links_entitled ) : ?>
										<span class="adab-badge adab-badge--edition"><?php echo esc_html__( 'Premium Required', 'archondigital-autoblog' ); ?></span>
									<?php endif; ?>
								</span>
							</label>
						</div>

						<p class="adab-save-row">
							<button type="submit" class="button button-primary adab-submit-btn">
								<?php echo esc_html__( 'Analyze Content Now', 'archondigital-autoblog' ); ?>
							</button>
						</p>
					</form>
				<?php endif; ?>
			</section>

			<?php if ( is_array( $active_result ) ) : ?>
				<?php
				$res_score       = isset( $active_result['overall_score'] ) && $active_result['overall_score'] !== null
					? (float) $active_result['overall_score']
					: null;
				$res_class       = (string) ( $active_result['classification'] ?? 'Unavailable' );
				$res_cats        = is_array( $active_result['category_scores'] ?? null ) ? $active_result['category_scores'] : array();
				$res_checks      = is_array( $active_result['checks'] ?? null ) ? $active_result['checks'] : array();
				$res_critical    = is_array( $active_result['critical_failures'] ?? null ) ? $active_result['critical_failures'] : array();
				$res_readability = is_array( $active_result['readability'] ?? null ) ? $active_result['readability'] : array();
				$res_recs        = is_array( $active_result['recommendations'] ?? null ) ? $active_result['recommendations'] : array();
				$res_links       = is_array( $active_result['internal_links'] ?? null ) ? $active_result['internal_links'] : array();
				$res_meta_snap   = is_array( $active_result['metadata_snapshot'] ?? null ) ? $active_result['metadata_snapshot'] : array();
				$res_notices     = is_array( $active_result['notices'] ?? null ) ? $active_result['notices'] : array();
				$res_lang        = (string) ( $active_result['language'] ?? 'en' );
				$res_post_id     = (int) ( $active_result['post_id'] ?? 0 );
				$res_hash        = (string) ( $active_result['content_hash'] ?? '' );
				?>

				<section class="adab-card adab-card--wide">
					<h2>
						<?php
						printf(
							/* translators: %s: analyzed post title */
							esc_html__( 'Content Intelligence Report — %s', 'archondigital-autoblog' ),
							esc_html( (string) ( $active_result['post_title'] ?? __( '(Untitled)', 'archondigital-autoblog' ) ) )
						);
						?>
					</h2>

					<?php if ( $active_is_stale ) : ?>
						<div class="notice notice-warning inline">
							<p>
								<strong><?php echo esc_html__( 'Stale Snapshot Warning:', 'archondigital-autoblog' ); ?></strong>
								<?php echo esc_html__( 'Post content or SEO metadata has changed since this snapshot was captured. Re-run analysis before applying metadata changes.', 'archondigital-autoblog' ); ?>
							</p>
						</div>
					<?php endif; ?>

					<?php if ( ! empty( $res_notices ) ) : ?>
						<div class="notice notice-info inline">
							<?php foreach ( $res_notices as $n_msg ) : ?>
								<p><?php echo esc_html( (string) $n_msg ); ?></p>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>

					<div class="adab-seo-summary-row">
						<div class="adab-seo-score-box">
							<div class="adab-seo-score-value">
								<?php echo $res_score !== null ? esc_html( number_format( $res_score, 1 ) . ' / 100' ) : esc_html__( 'N/A', 'archondigital-autoblog' ); ?>
							</div>
							<div class="adab-seo-score-label">
								<span class="adab-badge <?php echo esc_attr( self::classification_badge_class( $res_class ) ); ?>">
									<?php echo esc_html( $res_class ); ?>
								</span>
							</div>
						</div>

						<div class="adab-seo-meta-box">
							<dl>
								<dt><?php echo esc_html__( 'Target Keyword', 'archondigital-autoblog' ); ?></dt>
								<dd>
									<?php $kw_val = (string) ( $active_result['target_keyword'] ?? '' ); ?>
									<?php echo $kw_val !== '' ? '<code>' . esc_html( $kw_val ) . '</code>' : esc_html__( 'None detected', 'archondigital-autoblog' ); ?>
								</dd>
								<dt><?php echo esc_html__( 'Language & Model', 'archondigital-autoblog' ); ?></dt>
								<dd>
									<code><?php echo esc_html( $res_lang ); ?></code>
									&middot;
									<?php echo esc_html( (string) ( $res_readability['metric_model'] ?? 'en_flesch_structural' ) ); ?>
								</dd>
								<dt><?php echo esc_html__( 'Snapshot Captured (UTC)', 'archondigital-autoblog' ); ?></dt>
								<dd><?php echo esc_html( (string) ( $active_result['created_at'] ?? '' ) ); ?></dd>
							</dl>
						</div>
					</div>

					<p class="description">
						<?php echo esc_html( (string) ( $active_result['disclaimer'] ?? SEOAnalysisResult::DISCLAIMER ) ); ?>
					</p>

					<?php if ( ! empty( $res_critical ) ) : ?>
						<div class="adab-seo-critical-box">
							<h3><?php echo esc_html__( 'Critical SEO Failures Detected (Independent of Score)', 'archondigital-autoblog' ); ?></h3>
							<ul>
								<?php foreach ( $res_critical as $cf ) : ?>
									<li>
										<strong><?php echo esc_html( (string) ( $cf['label'] ?? $cf['check_id'] ?? '' ) ); ?>:</strong>
										<?php echo esc_html( (string) ( $cf['message'] ?? '' ) ); ?>
										<?php if ( ! empty( $cf['recommendation'] ) ) : ?>
											<em>(<?php echo esc_html( (string) $cf['recommendation'] ); ?>)</em>
										<?php endif; ?>
									</li>
								<?php endforeach; ?>
							</ul>
						</div>
					<?php endif; ?>

					<h3><?php echo esc_html__( 'Category Score Breakdown', 'archondigital-autoblog' ); ?></h3>
					<div class="adab-seo-category-grid">
						<?php foreach ( $res_cats as $cat_key => $cat_data ) : ?>
							<?php
							$is_avail = ! empty( $cat_data['available'] );
							$cat_pct  = $is_avail && isset( $cat_data['percentage'] ) && $cat_data['percentage'] !== null
								? number_format( (float) $cat_data['percentage'], 1 ) . '%'
								: __( 'Unavailable', 'archondigital-autoblog' );
							$cat_wt   = isset( $cat_data['weight'] ) ? (int) $cat_data['weight'] : 0;
							?>
							<div class="adab-action-box">
								<h3><?php echo esc_html( self::format_category_label( (string) $cat_key ) ); ?></h3>
								<p>
									<span class="adab-badge <?php echo $is_avail ? 'adab-badge--ok' : 'adab-badge--cancelled'; ?>">
										<?php echo esc_html( $cat_pct ); ?>
									</span>
									<small><?php echo esc_html( sprintf( __( 'Weight: %d%%', 'archondigital-autoblog' ), $cat_wt ) ); ?></small>
								</p>
							</div>
						<?php endforeach; ?>
					</div>
				</section>

				<section class="adab-card adab-card--wide">
					<h2><?php echo esc_html__( 'Deterministic SEO & Readability Checks', 'archondigital-autoblog' ); ?></h2>
					<div class="adab-table-wrap">
						<table class="widefat striped adab-usage-table">
							<thead>
								<tr>
									<th><?php echo esc_html__( 'Check', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Category', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Status', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Points', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Details', 'archondigital-autoblog' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $res_checks as $chk ) : ?>
									<?php
									$chk_arr    = is_array( $chk ) ? $chk : ( $chk instanceof SEOCheckResult ? $chk->to_array() : array() );
									$chk_status = (string) ( $chk_arr['status'] ?? '' );
									$chk_score  = isset( $chk_arr['score'] ) ? (float) $chk_arr['score'] : 0.0;
									$chk_max    = isset( $chk_arr['max_score'] ) ? (float) $chk_arr['max_score'] : 0.0;
									?>
									<tr>
										<td>
											<strong><?php echo esc_html( (string) ( $chk_arr['label'] ?? '' ) ); ?></strong>
											<?php if ( ! empty( $chk_arr['critical'] ) && $chk_status === SEOCheckResult::STATUS_FAIL ) : ?>
												<span class="adab-badge adab-badge--quarantined"><?php echo esc_html__( 'Critical', 'archondigital-autoblog' ); ?></span>
											<?php endif; ?>
										</td>
										<td><?php echo esc_html( self::format_category_label( (string) ( $chk_arr['category'] ?? '' ) ) ); ?></td>
										<td>
											<span class="adab-badge <?php echo esc_attr( self::check_badge_class( $chk_status ) ); ?>">
												<?php echo esc_html( ucwords( str_replace( '_', ' ', $chk_status ) ) ); ?>
											</span>
										</td>
										<td>
											<?php
											echo $chk_status === SEOCheckResult::STATUS_NOT_APPLICABLE
												? esc_html__( 'N/A', 'archondigital-autoblog' )
												: esc_html( number_format( $chk_score, 1 ) . ' / ' . number_format( $chk_max, 1 ) );
											?>
										</td>
										<td><?php echo esc_html( (string) ( $chk_arr['message'] ?? '' ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</section>

				<section class="adab-card adab-card--wide">
					<h2><?php echo esc_html__( 'Readability Metrics', 'archondigital-autoblog' ); ?></h2>
					<div class="adab-form-grid">
						<dl>
							<dt><?php echo esc_html__( 'Word Count', 'archondigital-autoblog' ); ?></dt>
							<dd><?php echo esc_html( (string) (int) ( $res_readability['word_count'] ?? 0 ) ); ?></dd>
							<dt><?php echo esc_html__( 'Sentence Count', 'archondigital-autoblog' ); ?></dt>
							<dd><?php echo esc_html( (string) (int) ( $res_readability['sentence_count'] ?? 0 ) ); ?></dd>
							<dt><?php echo esc_html__( 'Average Sentence Length', 'archondigital-autoblog' ); ?></dt>
							<dd><?php echo esc_html( number_format( (float) ( $res_readability['avg_sentence_length'] ?? 0.0 ), 2 ) . ' ' . __( 'words', 'archondigital-autoblog' ) ); ?></dd>
						</dl>
						<dl>
							<dt><?php echo esc_html__( 'Paragraphs / Long Paragraphs (>120 words)', 'archondigital-autoblog' ); ?></dt>
							<dd>
								<?php
								echo esc_html(
									sprintf(
										'%d / %d',
										(int) ( $res_readability['paragraph_count'] ?? 0 ),
										(int) ( $res_readability['long_paragraph_count'] ?? 0 )
									)
								);
								?>
							</dd>
							<dt><?php echo esc_html__( 'Headings / Lists', 'archondigital-autoblog' ); ?></dt>
							<dd>
								<?php
								echo esc_html(
									sprintf(
										'%d / %d',
										(int) ( $res_readability['heading_count'] ?? 0 ),
										(int) ( $res_readability['list_count'] ?? 0 )
									)
								);
								?>
							</dd>
							<dt><?php echo esc_html__( 'English Flesch Reading Ease', 'archondigital-autoblog' ); ?></dt>
							<dd>
								<?php if ( ! empty( $res_readability['flesch_applicable'] ) && isset( $res_readability['english_flesch_ease'] ) ) : ?>
									<code><?php echo esc_html( number_format( (float) $res_readability['english_flesch_ease'], 2 ) ); ?></code>
								<?php else : ?>
									<span class="description">
										<?php
										echo $res_lang === 'id'
											? esc_html__( 'Not Applicable (Indonesian mode uses structural readability metrics)', 'archondigital-autoblog' )
											: esc_html__( 'Not Applicable (requires >= 20 English words)', 'archondigital-autoblog' );
										?>
									</span>
								<?php endif; ?>
							</dd>
						</dl>
					</div>
				</section>

				<section class="adab-card adab-card--wide">
					<h2><?php echo esc_html__( 'Prioritized Recommendations & Metadata Integration', 'archondigital-autoblog' ); ?></h2>

					<?php if ( empty( $res_recs ) ) : ?>
						<p class="description"><?php echo esc_html__( 'No actionable recommendations required — all deterministic checks look strong.', 'archondigital-autoblog' ); ?></p>
					<?php else : ?>
						<div class="adab-table-wrap">
							<table class="widefat striped adab-usage-table">
								<thead>
									<tr>
										<th><?php echo esc_html__( 'Priority', 'archondigital-autoblog' ); ?></th>
										<th><?php echo esc_html__( 'Source', 'archondigital-autoblog' ); ?></th>
										<th><?php echo esc_html__( 'Issue', 'archondigital-autoblog' ); ?></th>
										<th><?php echo esc_html__( 'Actionable Suggestion', 'archondigital-autoblog' ); ?></th>
										<th><?php echo esc_html__( 'Reason', 'archondigital-autoblog' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $res_recs as $rec ) : ?>
										<?php $priority = (string) ( $rec['priority'] ?? 'medium' ); ?>
										<tr>
											<td>
												<span class="adab-badge <?php echo esc_attr( self::priority_badge_class( $priority ) ); ?>">
													<?php echo esc_html( ucfirst( $priority ) ); ?>
												</span>
											</td>
											<td>
												<code><?php echo esc_html( (string) ( $rec['source'] ?? 'local' ) ); ?></code>
											</td>
											<td><strong><?php echo esc_html( (string) ( $rec['issue'] ?? '' ) ); ?></strong></td>
											<td><?php echo esc_html( (string) ( $rec['suggestion'] ?? '' ) ); ?></td>
											<td><?php echo esc_html( (string) ( $rec['reason'] ?? '' ) ); ?></td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						</div>
					<?php endif; ?>

					<h3><?php echo esc_html__( 'Apply Recommended SEO Metadata (Explicit Action)', 'archondigital-autoblog' ); ?></h3>
					<?php
					$can_apply_meta = $meta_entitled
						&& ! $active_is_stale
						&& empty( $integration['requires_explicit_selection'] )
						&& $integration['active_adapter'] !== null;
					?>
					<?php if ( ! empty( $integration['requires_explicit_selection'] ) ) : ?>
						<div class="notice notice-warning inline">
							<p><?php echo esc_html__( 'Both Yoast SEO and Rank Math are active. Choose one target SEO plugin under SEO Integration Settings below before applying metadata.', 'archondigital-autoblog' ); ?></p>
						</div>
					<?php elseif ( $integration['active_adapter'] === null ) : ?>
						<p class="description">
							<?php echo esc_html__( 'No active Yoast SEO or Rank Math plugin is selected/active. External SEO plugin metadata writeback is inactive; no metadata will be guessed or silently created.', 'archondigital-autoblog' ); ?>
						</p>
					<?php endif; ?>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-seo-meta-form">
						<input type="hidden" name="action" value="adab_seo_apply_meta" />
						<input type="hidden" name="post_id" value="<?php echo esc_attr( (string) $res_post_id ); ?>" />
						<input type="hidden" name="expected_content_hash" value="<?php echo esc_attr( $res_hash ); ?>" />
						<input type="hidden" name="language" value="<?php echo esc_attr( $res_lang ); ?>" />
						<input type="hidden" name="target_keyword" value="<?php echo esc_attr( (string) ( $active_result['target_keyword'] ?? '' ) ); ?>" />
						<?php wp_nonce_field( Admin::SEO_APPLY_META_NONCE ); ?>

						<div class="adab-form-grid">
							<div class="adab-field">
								<label for="adab-apply-seo-title"><?php echo esc_html__( 'SEO Title', 'archondigital-autoblog' ); ?></label>
								<input
									type="text"
									id="adab-apply-seo-title"
									name="seo_title"
									maxlength="160"
									value="<?php echo esc_attr( (string) ( $res_meta_snap['seo_title'] ?? '' ) ); ?>"
								/>
								<div class="adab-counter-row">
									<span class="adab-char-counter" data-adab-count-for="adab-apply-seo-title" data-adab-rec="60" data-adab-max="160">0 / 60 (max 160)</span>
								</div>
							</div>

							<div class="adab-field">
								<label for="adab-apply-focus-kw"><?php echo esc_html__( 'Focus Keyword', 'archondigital-autoblog' ); ?></label>
								<input
									type="text"
									id="adab-apply-focus-kw"
									name="focus_keyword"
									maxlength="120"
									value="<?php echo esc_attr( (string) ( $active_result['target_keyword'] ?? '' ) ); ?>"
								/>
							</div>
						</div>

						<div class="adab-field">
							<label for="adab-apply-seo-desc"><?php echo esc_html__( 'Meta Description', 'archondigital-autoblog' ); ?></label>
							<textarea
								id="adab-apply-seo-desc"
								name="seo_description"
								rows="3"
								maxlength="320"
							><?php echo esc_textarea( (string) ( $res_meta_snap['seo_description'] ?? '' ) ); ?></textarea>
							<div class="adab-counter-row">
								<span class="adab-char-counter" data-adab-count-for="adab-apply-seo-desc" data-adab-rec="160" data-adab-max="320">0 / 160 (max 320)</span>
							</div>
						</div>

						<div class="adab-field">
							<label class="adab-checkbox-label">
								<input type="checkbox" name="confirm_overwrite" value="1" />
								<span><?php echo esc_html__( 'Confirm overwriting existing SEO plugin metadata if present (required when target plugin already has non-empty fields).', 'archondigital-autoblog' ); ?></span>
							</label>
						</div>

						<p class="adab-save-row">
							<button type="submit" class="button button-primary adab-submit-btn" <?php disabled( ! $can_apply_meta ); ?>>
								<?php echo esc_html__( 'Apply Metadata to Active SEO Plugin', 'archondigital-autoblog' ); ?>
							</button>
						</p>
					</form>
				</section>

				<section class="adab-card adab-card--wide">
					<h2>
						<?php echo esc_html__( 'Internal Link Suggestions', 'archondigital-autoblog' ); ?>
						<?php if ( ! $links_entitled ) : ?>
							<span class="adab-badge adab-badge--edition"><?php echo esc_html__( 'Premium Required', 'archondigital-autoblog' ); ?></span>
						<?php endif; ?>
					</h2>

					<?php if ( ! $links_entitled ) : ?>
						<p class="description">
							<?php echo esc_html__( 'Advanced contextual internal link discovery across published posts and pages is a Premium feature. Manual internal linking remains available in the WordPress editor.', 'archondigital-autoblog' ); ?>
						</p>
					<?php elseif ( empty( $res_links ) ) : ?>
						<p class="description">
							<?php echo esc_html__( 'No qualifying internal link candidates found (only published posts/pages above relevance threshold not already linked are suggested).', 'archondigital-autoblog' ); ?>
						</p>
					<?php else : ?>
						<p class="description">
							<?php echo esc_html__( 'Suggestions only — links are never inserted automatically into your WordPress content.', 'archondigital-autoblog' ); ?>
						</p>
						<div class="adab-table-wrap">
							<table class="widefat striped adab-usage-table">
								<thead>
									<tr>
										<th><?php echo esc_html__( 'Target Post', 'archondigital-autoblog' ); ?></th>
										<th><?php echo esc_html__( 'Score', 'archondigital-autoblog' ); ?></th>
										<th><?php echo esc_html__( 'Suggested Anchor Text', 'archondigital-autoblog' ); ?></th>
										<th><?php echo esc_html__( 'Relevance Reason', 'archondigital-autoblog' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $res_links as $lnk ) : ?>
										<?php
										$lnk_url = esc_url( (string) ( $lnk['url'] ?? '' ), array( 'http', 'https' ) );
										?>
										<tr>
											<td>
												<?php if ( $lnk_url !== '' ) : ?>
													<a href="<?php echo $lnk_url; ?>" target="_blank" rel="noopener noreferrer">
														<?php echo esc_html( (string) ( $lnk['title'] ?? '' ) ); ?>
													</a>
												<?php else : ?>
													<?php echo esc_html( (string) ( $lnk['title'] ?? '' ) ); ?>
												<?php endif; ?>
											</td>
											<td><strong><?php echo esc_html( (string) (int) ( $lnk['internal_score'] ?? 0 ) ); ?> / 100</strong></td>
											<td><code><?php echo esc_html( (string) ( $lnk['suggested_anchor_text'] ?? '' ) ); ?></code></td>
											<td><?php echo esc_html( (string) ( $lnk['relevance_reason'] ?? '' ) ); ?></td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						</div>
					<?php endif; ?>
				</section>
			<?php endif; ?>

			<section class="adab-card adab-card--wide">
				<h2>
					<?php echo esc_html__( 'SEO Analysis History', 'archondigital-autoblog' ); ?>
					<?php if ( ! $history_entitled ) : ?>
						<span class="adab-badge adab-badge--edition"><?php echo esc_html__( 'Premium Required', 'archondigital-autoblog' ); ?></span>
					<?php endif; ?>
				</h2>

				<?php if ( ! $history_entitled ) : ?>
					<p class="description">
						<?php echo esc_html__( 'Persistent SEO analysis snapshot history is a Premium feature. Live SEO & Readability analysis works on Free without storing historical snapshots (any previously saved history remains intact).', 'archondigital-autoblog' ); ?>
					</p>
				<?php elseif ( ! is_array( $history_res ) || empty( $history_res['ok'] ) || empty( $history_res['data']['items'] ) ) : ?>
					<p class="description">
						<?php echo esc_html__( 'No historical SEO analysis snapshots recorded yet.', 'archondigital-autoblog' ); ?>
					</p>
				<?php else : ?>
					<?php $hdata = $history_res['data']; ?>
					<div class="adab-table-wrap">
						<table class="widefat striped adab-usage-table">
							<thead>
								<tr>
									<th><?php echo esc_html__( 'ID', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Post', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Keyword', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Lang', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Score', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Classification', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Created (UTC)', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Action', 'archondigital-autoblog' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $hdata['items'] as $hrow ) : ?>
									<?php
									$hid         = (int) $hrow['id'];
									$hscore      = $hrow['overall_score'] !== null ? number_format( (float) $hrow['overall_score'], 1 ) : 'N/A';
									$hclass      = (string) ( $hrow['classification'] ?? 'Unavailable' );
									$inspect_url = add_query_arg(
										array(
											'page'        => Admin::SEO_SLUG,
											'analysis_id' => $hid,
										),
										admin_url( 'admin.php' )
									);
									?>
									<tr>
										<td>#<?php echo esc_html( (string) $hid ); ?></td>
										<td>
											<?php echo esc_html( (string) $hrow['post_title'] ); ?>
											<?php if ( empty( $hrow['post_exists'] ) ) : ?>
												<span class="adab-badge adab-badge--cancelled"><?php echo esc_html__( 'Deleted Post', 'archondigital-autoblog' ); ?></span>
											<?php endif; ?>
										</td>
										<td>
											<?php $hkw = (string) ( $hrow['target_keyword'] ?? '' ); ?>
											<?php echo $hkw !== '' ? '<code>' . esc_html( $hkw ) . '</code>' : '—'; ?>
										</td>
										<td><code><?php echo esc_html( (string) ( $hrow['language'] ?? 'en' ) ); ?></code></td>
										<td><strong><?php echo esc_html( $hscore ); ?></strong></td>
										<td>
											<span class="adab-badge <?php echo esc_attr( self::classification_badge_class( $hclass ) ); ?>">
												<?php echo esc_html( $hclass ); ?>
											</span>
										</td>
										<td><?php echo esc_html( (string) $hrow['created_at'] ); ?></td>
										<td>
											<a class="button button-small" href="<?php echo esc_url( $inspect_url ); ?>">
												<?php echo esc_html__( 'Inspect', 'archondigital-autoblog' ); ?>
											</a>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>

					<?php if ( (int) $hdata['total_pages'] > 1 ) : ?>
						<p class="adab-pagination">
							<?php
							for ( $p = 1; $p <= (int) $hdata['total_pages']; $p++ ) {
								$page_url = add_query_arg(
									array(
										'page'  => Admin::SEO_SLUG,
										'hpage' => $p,
									),
									admin_url( 'admin.php' )
								);
								if ( $p === (int) $hdata['page'] ) {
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

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'SEO Plugin Integration Settings', 'archondigital-autoblog' ); ?></h2>
				<div class="adab-form-grid">
					<p>
						<strong><?php echo esc_html__( 'Yoast SEO:', 'archondigital-autoblog' ); ?></strong>
						<span class="adab-badge <?php echo ! empty( $integration['yoast_installed'] ) ? 'adab-badge--ok' : 'adab-badge--cancelled'; ?>">
							<?php echo ! empty( $integration['yoast_installed'] ) ? esc_html__( 'Detected', 'archondigital-autoblog' ) : esc_html__( 'Not Active', 'archondigital-autoblog' ); ?>
						</span>
					</p>
					<p>
						<strong><?php echo esc_html__( 'Rank Math SEO:', 'archondigital-autoblog' ); ?></strong>
						<span class="adab-badge <?php echo ! empty( $integration['rank_math_installed'] ) ? 'adab-badge--ok' : 'adab-badge--cancelled'; ?>">
							<?php echo ! empty( $integration['rank_math_installed'] ) ? esc_html__( 'Detected', 'archondigital-autoblog' ) : esc_html__( 'Not Active', 'archondigital-autoblog' ); ?>
						</span>
					</p>
				</div>

				<?php if ( ! empty( $integration['both_installed'] ) ) : ?>
					<div class="notice notice-warning inline">
						<p><?php echo esc_html__( 'Both Yoast SEO and Rank Math are currently active. AutoBlog will never write to both plugins automatically or guess your preference. Explicitly select a single target plugin below.', 'archondigital-autoblog' ); ?></p>
					</div>
				<?php endif; ?>

				<?php if ( $can_settings ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-seo-settings-form">
						<input type="hidden" name="action" value="adab_save_seo_settings" />
						<?php wp_nonce_field( Admin::SEO_SETTINGS_NONCE ); ?>

						<div class="adab-field">
							<label for="adab-seo-target-plugin"><?php echo esc_html__( 'Target SEO Plugin for Metadata Sync', 'archondigital-autoblog' ); ?></label>
							<select id="adab-seo-target-plugin" name="target_plugin">
								<option value="auto" <?php selected( $seo_settings['target_plugin'] === 'auto' ); ?>>
									<?php echo esc_html__( 'Auto-detect single active plugin (safe refusal if both active)', 'archondigital-autoblog' ); ?>
								</option>
								<option value="yoast" <?php selected( $seo_settings['target_plugin'] === 'yoast' ); ?>>
									<?php echo esc_html__( 'Yoast SEO only', 'archondigital-autoblog' ); ?>
								</option>
								<option value="rank_math" <?php selected( $seo_settings['target_plugin'] === 'rank_math' ); ?>>
									<?php echo esc_html__( 'Rank Math SEO only', 'archondigital-autoblog' ); ?>
								</option>
								<option value="none" <?php selected( $seo_settings['target_plugin'] === 'none' ); ?>>
									<?php echo esc_html__( 'Disabled (read AutoBlog & WordPress fields only)', 'archondigital-autoblog' ); ?>
								</option>
							</select>
						</div>

						<p class="adab-save-row">
							<button type="submit" class="button button-primary adab-submit-btn">
								<?php echo esc_html__( 'Save SEO Integration Settings', 'archondigital-autoblog' ); ?>
							</button>
						</p>
					</form>
				<?php else : ?>
					<p class="description">
						<?php echo esc_html__( 'SEO plugin integration target can only be modified by administrators with Settings permissions.', 'archondigital-autoblog' ); ?>
					</p>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}

	/**
	 * @param array<string,mixed> $record
	 * @return array<string,mixed>
	 */
	private static function hydrate_record_for_view( array $record ): array {
		$results = is_array( $record['results'] ?? null ) ? $record['results'] : array();
		return array(
			'analysis_id'       => (int) ( $record['id'] ?? 0 ),
			'post_id'           => (int) ( $record['post_id'] ?? 0 ),
			'post_title'        => (string) ( $results['post_title'] ?? '' ),
			'post_type'         => (string) ( $results['post_type'] ?? 'post' ),
			'post_status'       => (string) ( $results['post_status'] ?? 'draft' ),
			'content_hash'      => (string) ( $record['content_hash'] ?? '' ),
			'language'          => (string) ( $results['language'] ?? 'en' ),
			'target_keyword'    => (string) ( $results['target_keyword'] ?? '' ),
			'overall_score'     => $record['overall_score'] ?? ( $results['overall_score'] ?? null ),
			'classification'    => (string) ( $results['classification'] ?? 'Unavailable' ),
			'disclaimer'        => (string) ( $results['disclaimer'] ?? SEOAnalysisResult::DISCLAIMER ),
			'category_scores'   => is_array( $results['category_scores'] ?? null ) ? $results['category_scores'] : array(),
			'checks'            => is_array( $results['checks'] ?? null ) ? $results['checks'] : array(),
			'critical_failures' => is_array( $results['critical_failures'] ?? null ) ? $results['critical_failures'] : array(),
			'readability'       => is_array( $results['readability'] ?? null ) ? $results['readability'] : array(),
			'recommendations'   => is_array( $record['recommendations'] ?? null ) ? $record['recommendations'] : array(),
			'internal_links'    => is_array( $results['internal_links'] ?? null ) ? $results['internal_links'] : array(),
			'metadata_snapshot' => is_array( $results['metadata_snapshot'] ?? null ) ? $results['metadata_snapshot'] : array(),
			'notices'           => is_array( $results['notices'] ?? null ) ? $results['notices'] : array(),
			'created_at'        => (string) ( $record['created_at'] ?? '' ),
		);
	}

	private static function classification_badge_class( string $classification ): string {
		switch ( $classification ) {
			case 'Excellent':
			case 'Good':
				return 'adab-badge--ok';
			case 'Needs Improvement':
				return 'adab-badge--warn';
			case 'Poor':
				return 'adab-badge--quarantined';
			default:
				return 'adab-badge--cancelled';
		}
	}

	private static function check_badge_class( string $status ): string {
		switch ( $status ) {
			case SEOCheckResult::STATUS_PASS:
				return 'adab-badge--ok';
			case SEOCheckResult::STATUS_WARNING:
				return 'adab-badge--warn';
			case SEOCheckResult::STATUS_FAIL:
				return 'adab-badge--quarantined';
			default:
				return 'adab-badge--cancelled';
		}
	}

	private static function priority_badge_class( string $priority ): string {
		switch ( strtolower( $priority ) ) {
			case 'critical':
				return 'adab-badge--quarantined';
			case 'high':
				return 'adab-badge--warn';
			case 'medium':
				return 'adab-badge--processing';
			default:
				return 'adab-badge--queued';
		}
	}

	private static function format_category_label( string $category ): string {
		switch ( $category ) {
			case SEOAnalyzer::CAT_ON_PAGE_SEO:
				return __( 'On-Page SEO', 'archondigital-autoblog' );
			case SEOAnalyzer::CAT_CONTENT_STRUCTURE:
				return __( 'Content Structure', 'archondigital-autoblog' );
			case SEOAnalyzer::CAT_READABILITY:
				return __( 'Readability', 'archondigital-autoblog' );
			case SEOAnalyzer::CAT_CONTENT_COMPLETENESS:
				return __( 'Content Completeness', 'archondigital-autoblog' );
			case SEOAnalyzer::CAT_INTERNAL_LINKING:
				return __( 'Internal Linking', 'archondigital-autoblog' );
			default:
				return ucwords( str_replace( '_', ' ', $category ) );
		}
	}
}
