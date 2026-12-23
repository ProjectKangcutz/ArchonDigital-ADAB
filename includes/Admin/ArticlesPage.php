<?php
/**
 * Admin Article Library screen (8th admin page).
 *
 * Read-only view unifying WordPress Posts linked to AutoBlog (`adab_articles` +
 * `wp_posts`) without creating any duplicate article storage table.
 *
 * Security invariants:
 * - Requires `manage_adab_content` capability.
 * - Scopes rows to the current author unless user holds `manage_adab_settings`
 *   or `edit_others_posts`.
 * - Pure read-only GET filters (search, status, generation mode, month, pagination).
 * - Zero fake SEO scores or dummy articles.
 * - All output strictly escaped via `esc_html()` / `esc_attr()` / `esc_url()`.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Admin;

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\Generation\ArticleRepository;
use ArchonDigital\AutoBlog\Generation\GenerationRequest;
use ArchonDigital\AutoBlog\SEO\SEOAnalysisRepository;
use ArchonDigital\AutoBlog\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

final class ArticlesPage {

	private const PER_PAGE = 15;

	public static function render(): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_CONTENT ) ) {
			echo '<div class="wrap"><p>'
				. esc_html__( 'You do not have permission to view this page.', 'archondigital-autoblog' )
				. '</p></div>';
			return;
		}

		$user_id      = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$can_all      = Capabilities::can( Capabilities::MANAGE_SETTINGS )
			|| ( $user_id > 0 && function_exists( 'user_can' ) && user_can( $user_id, 'edit_others_posts' ) );
		$features     = new FeatureManager();
		$pub_entitled = $features->is_available( 'publishing_workflow' ) && $features->is_available( 'scheduling_automation' );
		$seo_entitled = $features->is_available( 'basic_seo_analysis' );
		$seo_repo     = new SEOAnalysisRepository();

		// Sanitized read-only GET filters.
		$search = isset( $_GET['s'] ) ? trim( sanitize_text_field( (string) wp_unslash( $_GET['s'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['post_status'] ) ? sanitize_key( (string) wp_unslash( $_GET['post_status'] ) ) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $status, array( 'all', 'draft', 'future', 'publish' ), true ) ) {
			$status = 'all';
		}
		$mode = isset( $_GET['mode'] ) ? sanitize_key( (string) wp_unslash( $_GET['mode'] ) ) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $mode, array( 'all', GenerationRequest::MODE_AI_ONLY, GenerationRequest::MODE_WEB_RESEARCH ), true ) ) {
			$mode = 'all';
		}
		$month = isset( $_GET['month'] ) ? trim( sanitize_text_field( (string) wp_unslash( $_GET['month'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) ) {
			$month = '';
		}
		$page = isset( $_GET['apage'] ) ? max( 1, absint( $_GET['apage'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$counts  = self::fetch_status_counts( $user_id, $can_all );
		$listing = self::query_articles(
			array(
				'user_id' => $user_id,
				'can_all' => $can_all,
				'search'  => $search,
				'status'  => $status,
				'mode'    => $mode,
				'month'   => $month,
				'page'    => $page,
				'per'     => self::PER_PAGE,
			)
		);
		$items       = $listing['items'];
		$total       = $listing['total'];
		$total_pages = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$has_filters = ( $search !== '' || $status !== 'all' || $mode !== 'all' || $month !== '' );

		?>
		<div class="wrap adab-wrap">
			<?php
			Admin::render_hero(
				__( 'Article Library', 'archondigital-autoblog' ),
				__( 'Unified view of WordPress Draft, Scheduled, and Published articles managed by ArchonDigital AutoBlog', 'archondigital-autoblog' ),
				Admin::ARTICLES_SLUG
			);
			?>

			<div class="adab-kpi-grid" aria-label="<?php echo esc_attr__( 'Article Status Summary', 'archondigital-autoblog' ); ?>">
				<div class="adab-kpi-card">
					<span class="adab-kpi-label"><?php echo esc_html__( 'Total Articles', 'archondigital-autoblog' ); ?></span>
					<span class="adab-kpi-value"><?php echo esc_html( (string) $counts['total'] ); ?></span>
					<span class="adab-kpi-meta"><?php echo esc_html__( 'Linked to WordPress Posts', 'archondigital-autoblog' ); ?></span>
				</div>
				<div class="adab-kpi-card">
					<span class="adab-kpi-label"><?php echo esc_html__( 'Draft', 'archondigital-autoblog' ); ?></span>
					<span class="adab-kpi-value"><?php echo esc_html( (string) $counts['draft'] ); ?></span>
					<span class="adab-kpi-meta"><?php echo esc_html__( 'Ready for editorial review', 'archondigital-autoblog' ); ?></span>
				</div>
				<div class="adab-kpi-card">
					<span class="adab-kpi-label"><?php echo esc_html__( 'Scheduled', 'archondigital-autoblog' ); ?></span>
					<span class="adab-kpi-value"><?php echo esc_html( (string) $counts['future'] ); ?></span>
					<span class="adab-kpi-meta"><?php echo esc_html__( 'Queued in WP-Cron', 'archondigital-autoblog' ); ?></span>
				</div>
				<div class="adab-kpi-card">
					<span class="adab-kpi-label"><?php echo esc_html__( 'Published', 'archondigital-autoblog' ); ?></span>
					<span class="adab-kpi-value"><?php echo esc_html( (string) $counts['publish'] ); ?></span>
					<span class="adab-kpi-meta"><?php echo esc_html__( 'Live on your site', 'archondigital-autoblog' ); ?></span>
				</div>
			</div>

			<section class="adab-card adab-card--wide">
				<h2>
					<span><?php echo esc_html__( 'Generated Articles', 'archondigital-autoblog' ); ?></span>
					<span class="adab-action-buttons" style="margin-top:0;">
						<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::GENERATE_SLUG ) ); ?>">
							<?php echo esc_html__( 'Generate Article', 'archondigital-autoblog' ); ?>
						</a>
						<a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::BULK_SLUG ) ); ?>">
							<?php echo esc_html__( 'Bulk Generate', 'archondigital-autoblog' ); ?>
						</a>
					</span>
				</h2>

				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="adab-filter-bar" role="search">
					<input type="hidden" name="page" value="<?php echo esc_attr( Admin::ARTICLES_SLUG ); ?>" />

					<div class="adab-filter-item adab-filter-item--search">
						<label for="adab-lib-search"><?php echo esc_html__( 'Search Title or Keyword', 'archondigital-autoblog' ); ?></label>
						<input
							type="search"
							id="adab-lib-search"
							name="s"
							value="<?php echo esc_attr( $search ); ?>"
							placeholder="<?php echo esc_attr__( 'e.g., core web vitals', 'archondigital-autoblog' ); ?>"
						/>
					</div>

					<div class="adab-filter-item">
						<label for="adab-lib-status"><?php echo esc_html__( 'WP Status', 'archondigital-autoblog' ); ?></label>
						<select id="adab-lib-status" name="post_status">
							<option value="all" <?php selected( $status === 'all' ); ?>><?php echo esc_html__( 'All Statuses', 'archondigital-autoblog' ); ?></option>
							<option value="draft" <?php selected( $status === 'draft' ); ?>><?php echo esc_html__( 'Draft', 'archondigital-autoblog' ); ?></option>
							<option value="future" <?php selected( $status === 'future' ); ?>><?php echo esc_html__( 'Scheduled', 'archondigital-autoblog' ); ?></option>
							<option value="publish" <?php selected( $status === 'publish' ); ?>><?php echo esc_html__( 'Published', 'archondigital-autoblog' ); ?></option>
						</select>
					</div>

					<div class="adab-filter-item">
						<label for="adab-lib-mode"><?php echo esc_html__( 'Mode', 'archondigital-autoblog' ); ?></label>
						<select id="adab-lib-mode" name="mode">
							<option value="all" <?php selected( $mode === 'all' ); ?>><?php echo esc_html__( 'All Modes', 'archondigital-autoblog' ); ?></option>
							<option value="<?php echo esc_attr( GenerationRequest::MODE_AI_ONLY ); ?>" <?php selected( $mode === GenerationRequest::MODE_AI_ONLY ); ?>><?php echo esc_html__( 'AI-Only', 'archondigital-autoblog' ); ?></option>
							<option value="<?php echo esc_attr( GenerationRequest::MODE_WEB_RESEARCH ); ?>" <?php selected( $mode === GenerationRequest::MODE_WEB_RESEARCH ); ?>><?php echo esc_html__( 'Web Research', 'archondigital-autoblog' ); ?></option>
						</select>
					</div>

					<div class="adab-filter-item">
						<label for="adab-lib-month"><?php echo esc_html__( 'Created Month', 'archondigital-autoblog' ); ?></label>
						<input
							type="month"
							id="adab-lib-month"
							name="month"
							value="<?php echo esc_attr( $month ); ?>"
						/>
					</div>

					<div class="adab-filter-actions">
						<button type="submit" class="button button-primary">
							<?php echo esc_html__( 'Filter', 'archondigital-autoblog' ); ?>
						</button>
						<?php if ( $has_filters ) : ?>
							<a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::ARTICLES_SLUG ) ); ?>">
								<?php echo esc_html__( 'Reset', 'archondigital-autoblog' ); ?>
							</a>
						<?php endif; ?>
					</div>
				</form>

				<?php if ( empty( $items ) ) : ?>
					<div class="adab-empty-state">
						<div class="adab-empty-state-icon">
							<?php echo Admin::svg_icon( 'file' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</div>
						<h3>
							<?php
							echo $has_filters
								? esc_html__( 'No articles match your filters', 'archondigital-autoblog' )
								: esc_html__( 'No generated articles yet', 'archondigital-autoblog' );
							?>
						</h3>
						<p>
							<?php
							echo $has_filters
								? esc_html__( 'Try clearing your search or status filter to view all WordPress posts managed by AutoBlog.', 'archondigital-autoblog' )
								: esc_html__( 'Create your first WordPress draft with AI Article Generator or queue up to 50 keywords in Bulk Generate.', 'archondigital-autoblog' );
							?>
						</p>
						<?php if ( $has_filters ) : ?>
							<a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::ARTICLES_SLUG ) ); ?>">
								<?php echo esc_html__( 'Reset Filters', 'archondigital-autoblog' ); ?>
							</a>
						<?php else : ?>
							<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::GENERATE_SLUG ) ); ?>">
								<?php echo esc_html__( 'Create First Draft', 'archondigital-autoblog' ); ?>
							</a>
						<?php endif; ?>
					</div>
				<?php else : ?>
					<p class="description">
						<?php
						printf(
							/* translators: 1: shown count, 2: total matching count, 3: page number, 4: total pages */
							esc_html__( 'Showing %1$d of %2$d article(s) · Page %3$d of %4$d', 'archondigital-autoblog' ),
							count( $items ),
							$total,
							$page,
							$total_pages
						);
						?>
					</p>
					<div class="adab-table-wrap">
						<table class="widefat striped adab-usage-table">
							<thead>
								<tr>
									<th><?php echo esc_html__( 'ID', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Title', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Primary Keyword', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Mode', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'WP Status', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'SEO Score', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Updated (UTC)', 'archondigital-autoblog' ); ?></th>
									<th><?php echo esc_html__( 'Actions', 'archondigital-autoblog' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $items as $row ) : ?>
									<?php
									$aid        = (int) ( $row['id'] ?? 0 );
									$pid        = (int) ( $row['public_post_id'] ?? 0 );
									$wp_status  = (string) ( $row['wp_status'] ?? $row['status'] ?? 'draft' );
									$title      = trim( (string) ( $row['title'] ?? '' ) );
									if ( $title === '' ) {
										$title = __( '(Untitled)', 'archondigital-autoblog' );
									}
									$keyword    = $pid > 0 ? ArticleRepository::get_primary_keyword( $pid ) : '';
									$row_mode   = $pid > 0 ? ArticleRepository::get_research_mode( $pid ) : GenerationRequest::MODE_AI_ONLY;
									$seo_latest = $pid > 0 ? $seo_repo->find_latest_for_post( $pid ) : null;
									$edit_url   = ( $pid > 0 && function_exists( 'get_edit_post_link' ) ) ? get_edit_post_link( $pid, 'raw' ) : null;
									$view_url   = ( $pid > 0 && $wp_status === 'publish' && function_exists( 'get_permalink' ) ) ? get_permalink( $pid ) : null;
									$prev_url   = add_query_arg(
										array(
											'page'       => Admin::GENERATE_SLUG,
											'article_id' => $aid,
										),
										admin_url( 'admin.php' )
									);
									$seo_url = add_query_arg(
										array(
											'page'    => Admin::SEO_SLUG,
											'post_id' => $pid,
										),
										admin_url( 'admin.php' )
									);
									$pub_url = add_query_arg(
										array(
											'page'       => Admin::PUBLISHING_SLUG,
											'article_id' => $aid,
										),
										admin_url( 'admin.php' )
									);
									?>
									<tr>
										<td class="adab-mono">#<?php echo esc_html( (string) $aid ); ?></td>
										<td>
											<strong><?php echo esc_html( $title ); ?></strong>
											<?php if ( $pid > 0 ) : ?>
												<br /><small class="adab-mono"><?php echo esc_html( sprintf( __( 'Post #%d', 'archondigital-autoblog' ), $pid ) ); ?></small>
											<?php endif; ?>
										</td>
										<td>
											<?php echo $keyword !== '' ? '<code>' . esc_html( $keyword ) . '</code>' : '—'; ?>
										</td>
										<td>
											<span class="adab-badge <?php echo $row_mode === GenerationRequest::MODE_WEB_RESEARCH ? 'adab-badge--processing' : 'adab-badge--queued'; ?>">
												<?php echo $row_mode === GenerationRequest::MODE_WEB_RESEARCH ? esc_html__( 'Web Research', 'archondigital-autoblog' ) : esc_html__( 'AI-Only', 'archondigital-autoblog' ); ?>
											</span>
										</td>
										<td>
											<span class="adab-badge <?php echo esc_attr( self::status_badge_class( $wp_status ) ); ?>">
												<?php echo esc_html( self::format_status_label( $wp_status ) ); ?>
											</span>
										</td>
										<td class="adab-mono">
											<?php if ( is_array( $seo_latest ) && $seo_latest['overall_score'] !== null ) : ?>
												<?php
												$sc = (float) $seo_latest['overall_score'];
												$sc_badge = $sc >= 75 ? 'adab-badge--ok' : ( $sc >= 50 ? 'adab-badge--warn' : 'adab-badge--quarantined' );
												?>
												<span class="adab-badge <?php echo esc_attr( $sc_badge ); ?>">
													<?php echo esc_html( number_format( $sc, 1 ) . ' / 100' ); ?>
												</span>
											<?php else : ?>
												<span class="description"><?php echo esc_html__( 'Not analyzed', 'archondigital-autoblog' ); ?></span>
											<?php endif; ?>
										</td>
										<td class="adab-mono"><?php echo esc_html( (string) ( $row['updated_at'] ?? $row['created_at'] ?? '' ) ); ?></td>
										<td>
											<div class="adab-row-actions">
												<a class="button button-small" href="<?php echo esc_url( $prev_url ); ?>">
													<?php echo esc_html__( 'Preview', 'archondigital-autoblog' ); ?>
												</a>
												<?php if ( is_string( $edit_url ) && $edit_url !== '' ) : ?>
													<a class="button button-small" href="<?php echo esc_url( $edit_url ); ?>">
														<?php echo esc_html__( 'Edit', 'archondigital-autoblog' ); ?>
													</a>
												<?php endif; ?>
												<?php if ( is_string( $view_url ) && $view_url !== '' ) : ?>
													<a class="button button-small" href="<?php echo esc_url( $view_url ); ?>" target="_blank" rel="noopener noreferrer">
														<?php echo esc_html__( 'View', 'archondigital-autoblog' ); ?>
													</a>
												<?php endif; ?>
												<?php if ( $pid > 0 && $seo_entitled ) : ?>
													<a class="button button-small" href="<?php echo esc_url( $seo_url ); ?>">
														<?php echo esc_html__( 'SEO', 'archondigital-autoblog' ); ?>
													</a>
												<?php endif; ?>
												<?php if ( $aid > 0 && $pub_entitled && $wp_status !== 'publish' ) : ?>
													<a class="button button-small" href="<?php echo esc_url( $pub_url ); ?>">
														<?php echo esc_html__( 'Publish', 'archondigital-autoblog' ); ?>
													</a>
												<?php endif; ?>
											</div>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>

					<?php if ( $total_pages > 1 ) : ?>
						<nav class="adab-pagination" aria-label="<?php echo esc_attr__( 'Article Library Pagination', 'archondigital-autoblog' ); ?>">
							<?php
							for ( $p = 1; $p <= $total_pages; $p++ ) {
								$args = array(
									'page'  => Admin::ARTICLES_SLUG,
									'apage' => $p,
								);
								if ( $search !== '' ) {
									$args['s'] = $search;
								}
								if ( $status !== 'all' ) {
									$args['post_status'] = $status;
								}
								if ( $mode !== 'all' ) {
									$args['mode'] = $mode;
								}
								if ( $month !== '' ) {
									$args['month'] = $month;
								}
								$url = add_query_arg( $args, admin_url( 'admin.php' ) );
								if ( $p === $page ) {
									echo '<span class="button button-small button-disabled" aria-current="page">' . esc_html( (string) $p ) . '</span>';
								} else {
									echo '<a class="button button-small" href="' . esc_url( $url ) . '">' . esc_html( (string) $p ) . '</a>';
								}
							}
							?>
						</nav>
					<?php endif; ?>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}

	/**
	 * @return array{total:int,draft:int,future:int,publish:int}
	 */
	private static function fetch_status_counts( int $user_id, bool $can_all ): array {
		global $wpdb;
		$defaults = array(
			'total'   => 0,
			'draft'   => 0,
			'future'  => 0,
			'publish' => 0,
		);
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! Database::table_exists( 'articles' ) ) {
			return $defaults;
		}
		$articles_table = Database::table_name( 'articles' );
		$posts_table    = isset( $wpdb->posts ) ? $wpdb->posts : '';
		if ( $posts_table === '' ) {
			return $defaults;
		}

		if ( $can_all ) {
			$rows = $wpdb->get_results(
				"SELECT COALESCE(p.post_status, a.status) AS st, COUNT(*) AS cnt
				 FROM {$articles_table} a
				 LEFT JOIN {$posts_table} p ON p.ID = a.public_post_id
				 WHERE (p.post_status IS NULL OR p.post_status != 'trash')
				 GROUP BY st", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.post_status AS st, COUNT(*) AS cnt
					 FROM {$articles_table} a
					 INNER JOIN {$posts_table} p ON p.ID = a.public_post_id
					 WHERE p.post_author = %d AND p.post_status != 'trash'
					 GROUP BY p.post_status", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					max( 1, $user_id )
				),
				ARRAY_A
			);
		}

		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$st  = (string) ( $r['st'] ?? '' );
				$cnt = (int) ( $r['cnt'] ?? 0 );
				$defaults['total'] += $cnt;
				if ( isset( $defaults[ $st ] ) ) {
					$defaults[ $st ] += $cnt;
				}
			}
		}
		return $defaults;
	}

	/**
	 * @param array{user_id:int,can_all:bool,search:string,status:string,mode:string,month:string,page:int,per:int} $args
	 * @return array{items:array<int,array<string,mixed>>,total:int}
	 */
	private static function query_articles( array $args ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! Database::table_exists( 'articles' ) ) {
			return array( 'items' => array(), 'total' => 0 );
		}

		$articles_table = Database::table_name( 'articles' );
		$posts_table    = isset( $wpdb->posts ) ? $wpdb->posts : '';
		$meta_table     = isset( $wpdb->postmeta ) ? $wpdb->postmeta : '';
		if ( $posts_table === '' ) {
			return array( 'items' => array(), 'total' => 0 );
		}

		$where  = array();
		$params = array();

		if ( $args['can_all'] ) {
			$join_type = 'LEFT JOIN';
			$where[]   = "(p.post_status IS NULL OR p.post_status != 'trash')";
		} else {
			$join_type = 'INNER JOIN';
			$where[]   = 'p.post_author = %d';
			$params[]  = max( 1, $args['user_id'] );
			$where[]   = "p.post_status != 'trash'";
		}

		if ( $args['status'] !== 'all' ) {
			$where[]  = 'COALESCE(p.post_status, a.status) = %s';
			$params[] = $args['status'];
		}

		if ( $args['month'] !== '' ) {
			$where[]  = 'a.created_at LIKE %s';
			$params[] = $wpdb->esc_like( $args['month'] ) . '-%';
		}

		$joins = "{$join_type} {$posts_table} p ON p.ID = a.public_post_id";
		if ( $meta_table !== '' && $args['mode'] !== 'all' ) {
			$joins   .= $wpdb->prepare(
				" LEFT JOIN {$meta_table} pm_mode ON (pm_mode.post_id = p.ID AND pm_mode.meta_key = %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ArticleRepository::META_RESEARCH_MODE
			);
			if ( $args['mode'] === GenerationRequest::MODE_WEB_RESEARCH ) {
				$where[] = 'pm_mode.meta_value = %s';
				$params[] = GenerationRequest::MODE_WEB_RESEARCH;
			} else {
				$where[] = '(pm_mode.meta_value IS NULL OR pm_mode.meta_value = %s)';
				$params[] = GenerationRequest::MODE_AI_ONLY;
			}
		}

		if ( $args['search'] !== '' ) {
			$like = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			if ( $meta_table !== '' ) {
				$joins .= $wpdb->prepare(
					" LEFT JOIN {$meta_table} pm_kw ON (pm_kw.post_id = p.ID AND pm_kw.meta_key = %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					ArticleRepository::META_KEYWORD
				);
				$where[]  = '(a.title LIKE %s OR p.post_title LIKE %s OR pm_kw.meta_value LIKE %s)';
				$params[] = $like;
				$params[] = $like;
				$params[] = $like;
			} else {
				$where[]  = '(a.title LIKE %s OR p.post_title LIKE %s)';
				$params[] = $like;
				$params[] = $like;
			}
		}

		$where_sql = ! empty( $where ) ? 'WHERE ' . implode( ' AND ', $where ) : '';
		$count_sql = "SELECT COUNT(DISTINCT a.id) FROM {$articles_table} a {$joins} {$where_sql}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total     = ! empty( $params )
			? (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			: (int) $wpdb->get_var( $count_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$offset     = ( max( 1, $args['page'] ) - 1 ) * $args['per'];
		$data_sql   = "SELECT DISTINCT a.id, a.title, a.status, a.public_post_id, a.created_at, a.updated_at,
		                      p.post_status AS wp_status, p.post_author
		               FROM {$articles_table} a
		               {$joins}
		               {$where_sql}
		               ORDER BY a.id DESC
		               LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$data_params = array_merge( $params, array( $args['per'], $offset ) );
		$rows        = $wpdb->get_results( $wpdb->prepare( $data_sql, $data_params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return array(
			'items' => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	private static function status_badge_class( string $status ): string {
		switch ( $status ) {
			case 'publish':
				return 'adab-badge--ok';
			case 'future':
				return 'adab-badge--processing';
			default:
				return 'adab-badge--queued';
		}
	}

	private static function format_status_label( string $status ): string {
		switch ( $status ) {
			case 'publish':
				return __( 'Published', 'archondigital-autoblog' );
			case 'future':
				return __( 'Scheduled', 'archondigital-autoblog' );
			default:
				return __( 'Draft', 'archondigital-autoblog' );
		}
	}
}
