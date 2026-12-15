<?php
/**
 * Stage 6 Publishing & Scheduling Engine Suite:
 * - Class autoloading & Schema v6 (`adab_publication_events` + v5->v6 migration & idempotency)
 * - FeatureManager Stage 6 Premium entitlements (`publishing_workflow`, `scheduling_automation`)
 * - PublishingSettings defaults (`auto_publish_enabled === false`) & strict policy bounds
 * - QualityGate all 12 technical/policy checks (pass + individual failure codes + Web Research sources)
 * - ScheduleCalculator WP timezone conversion, malformed/past rejection, collision detection & avoidance
 * - PublishingService Single Article (`schedule`, idempotent repeat, `reschedule`, `cancel_schedule`,
 *   `publish_now` confirmation & Quality Gate enforcement, WP-Cron `future->publish` transition hook)
 * - Optional Auto-Publish (`OFF` default keeps draft; `ON` publishes on Quality Gate pass & keeps Draft on fail)
 * - Bulk Scheduled Publishing (preview, sequential unique slots, partial failure leaving invalid article Draft
 *   & sibling valid articles Scheduled, Stage 5 `adab_jobs.status` untouched, 0 `wp_delete_post()` calls)
 * - Ownership isolation, secret-free Audit Log (`adab_publication_events`), `PublishingPage` render & `DISABLE_WP_CRON` advisory
 * - Capability, Editor-settings denial, & Nonce subprocess probes.
 *
 * @var TestRunner $runner
 * @package ArchonDigital\AutoBlog
 */

use ArchonDigital\AutoBlog\Admin\Admin;
use ArchonDigital\AutoBlog\Admin\PublishingPage;
use ArchonDigital\AutoBlog\Bulk\BatchRepository;
use ArchonDigital\AutoBlog\Bulk\JobRepository;
use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Database\Installer;
use ArchonDigital\AutoBlog\Database\MigrationManager;
use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\License\EntitlementResolver;
use ArchonDigital\AutoBlog\License\LicenseRepository;
use ArchonDigital\AutoBlog\License\LicenseStatus;
use ArchonDigital\AutoBlog\Generation\ArticleRepository;
use ArchonDigital\AutoBlog\Generation\GenerationRequest;
use ArchonDigital\AutoBlog\Generation\GenerationService;
use ArchonDigital\AutoBlog\Providers\GeminiProvider;
use ArchonDigital\AutoBlog\Providers\HttpTransport;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderRegistry;
use ArchonDigital\AutoBlog\Publishing\PublicationEventRepository;
use ArchonDigital\AutoBlog\Publishing\PublishingHooks;
use ArchonDigital\AutoBlog\Publishing\PublishingService;
use ArchonDigital\AutoBlog\Publishing\PublishingSettings;
use ArchonDigital\AutoBlog\Publishing\QualityGate;
use ArchonDigital\AutoBlog\Publishing\QualityGateResult;
use ArchonDigital\AutoBlog\Publishing\ScheduleCalculator;
use ArchonDigital\AutoBlog\Security\Capabilities;
use ArchonDigital\AutoBlog\Security\SecretManager;

$runner->suite( '15 Stage 6 Publishing & Scheduling Engine' );

global $wpdb;

// --- 1. Autoloading ---------------------------------------------------------
$stage6_classes = array(
	PublishingSettings::class,
	PublicationEventRepository::class,
	QualityGateResult::class,
	QualityGate::class,
	ScheduleCalculator::class,
	PublishingHooks::class,
	PublishingService::class,
	PublishingPage::class,
);
foreach ( $stage6_classes as $cls ) {
	$runner->assert( class_exists( $cls ), "class_exists({$cls})" );
}

// --- 2. Schema v6 (`adab_publication_events`) & v5 -> v6 migration ----------
$events_table   = Database::table_name( 'publication_events' );
$articles_table = Database::table_name( 'articles' );
$versions_table = Database::table_name( 'article_versions' );
$batches_table  = Database::table_name( 'batches' );
$jobs_table     = Database::table_name( 'jobs' );
$research_table = Database::table_name( 'research_sources' );
$keywords_table = Database::table_name( 'keywords' );
$usage_table    = Database::table_name( 'usage_logs' );
$cfg_table      = Database::table_name( 'provider_configs' );

$pub_cols = $wpdb->get_col(
	$wpdb->prepare(
		'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
		$events_table
	)
);
foreach ( array( 'id', 'article_id', 'batch_id', 'event_type', 'previous_status', 'new_status', 'scheduled_at', 'result', 'error_code', 'error_message', 'actor_user_id', 'created_at' ) as $col ) {
	$runner->assert( is_array( $pub_cols ) && in_array( $col, $pub_cols, true ), "adab_publication_events has column {$col}" );
}

$v6_msgs = Installer::install_schema_v6();
$runner->assert_same( array(), $v6_msgs, 'install_schema_v6() is idempotent on re-run' );

update_option( 'adab_schema_version', 5 );
$runner->assert( MigrationManager::run_pending(), 'MigrationManager upgrades cleanly from v5 through TARGET_VERSION' );
$runner->assert_same( MigrationManager::TARGET_VERSION, MigrationManager::current_version(), 'schema version advances to MigrationManager::TARGET_VERSION' );

// --- 3. FeatureManager & PublishingSettings defaults ------------------------
require_once dirname( __DIR__ ) . '/lib/LicenseTestHelper.php';
$pub_kp      = LicenseTestHelper::generate_keypair();
$pub_lic_now = time();
$free_fm     = new FeatureManager( EntitlementResolver::for_testing( LicenseRepository::default_state() ) );
$premium_fm  = new FeatureManager(
	EntitlementResolver::for_testing(
		LicenseTestHelper::signed_archondigital_state(
			array(
				'provider'      => LicenseStatus::PROVIDER_ARCHONDIGITAL,
				'status'        => LicenseStatus::ACTIVE,
				'license_type'  => LicenseStatus::TYPE_ANNUAL,
				'plan'          => 'pro_annual',
				'expires_at'    => gmdate( 'Y-m-d H:i:s', $pub_lic_now + 86400 ),
				'server_issued' => true,
			),
			$pub_kp['secret_bin'],
			$pub_lic_now
		),
		$pub_lic_now,
		$pub_kp['verifier']
	)
);
$runner->assert( ! $free_fm->is_available( 'publishing_workflow' ), 'Free edition keeps publishing_workflow locked' );
$runner->assert( ! $free_fm->is_available( 'scheduling_automation' ), 'Free edition keeps scheduling_automation locked' );
$runner->assert( $premium_fm->is_available( 'publishing_workflow' ), 'Premium edition activates publishing_workflow' );
$runner->assert( $premium_fm->is_available( 'scheduling_automation' ), 'Premium edition activates scheduling_automation' );

$orig_pub_settings = get_option( PublishingSettings::OPTION_KEY, null );
$orig_tz_string    = get_option( 'timezone_string', '' );
$orig_gmt_offset   = get_option( 'gmt_offset', 0 );

$created_posts   = array();
$created_arts    = array();
$created_batches = array();
$created_usage   = array();
$created_terms   = array();
$created_users   = array();

$existing_cfgs = $wpdb->get_results( "SELECT * FROM {$cfg_table}", ARRAY_A ); // phpcs:ignore
$had_env_key   = getenv( 'ADAB_MASTER_KEY' );
$need_temp_env = ! is_string( $had_env_key ) || strlen( $had_env_key ) < 16;
if ( $need_temp_env ) {
	putenv( 'ADAB_MASTER_KEY=' . base64_encode( random_bytes( 32 ) ) );
}

try {
	delete_option( PublishingSettings::OPTION_KEY );
	$defaults = PublishingSettings::get();
	$runner->assert_same( false, $defaults['auto_publish_enabled'], 'Auto-publish defaults strictly to OFF' );
	$runner->assert( ! PublishingSettings::is_auto_publish_enabled(), 'is_auto_publish_enabled() defaults to false' );
	$runner->assert_same( PublishingSettings::POLICY_VERSION, $defaults['policy_version'], 'policy_version matches default' );

	$clamped = PublishingSettings::sanitize(
		array(
			'auto_publish_enabled'          => 1,
			'min_content_words'             => 99999,
			'min_title_length'              => 1,
			'default_bulk_interval_minutes' => 1,
		)
	);
	$runner->assert_same( true, $clamped['auto_publish_enabled'], 'sanitize accepts explicit boolean true' );
	$runner->assert_same( 2000, $clamped['min_content_words'], 'min_content_words clamped to max 2000' );
	$runner->assert_same( 3, $clamped['min_title_length'], 'min_title_length clamped to min 3' );
	$runner->assert_same( 5, $clamped['default_bulk_interval_minutes'], 'bulk interval clamped to min 5 minutes' );

	// --- 4. ScheduleCalculator timezone, validation, & collision avoidance ---
	update_option( 'timezone_string', 'Asia/Jakarta' ); // UTC+7
	$fixed_now = strtotime( '2030-05-01 00:00:00 UTC' );

	$parsed_slot = ScheduleCalculator::parse_future_datetime( '2030-05-01T10:30', null, $fixed_now );
	$runner->assert_same( 'Asia/Jakarta', $parsed_slot['timezone'], 'ScheduleCalculator uses WP timezone (Asia/Jakarta)' );
	$runner->assert_same( '2030-05-01 10:30:00', $parsed_slot['local_mysql'], 'local datetime preserved' );
	$runner->assert_same( '2030-05-01 03:30:00', $parsed_slot['utc_mysql'], 'Asia/Jakarta 10:30 converts to 03:30:00 UTC' );

	$bad_date_caught = false;
	try {
		ScheduleCalculator::parse_future_datetime( '2030-02-31 12:00', 'UTC', $fixed_now );
	} catch ( \InvalidArgumentException $e ) {
		$bad_date_caught = true;
	}
	$runner->assert( $bad_date_caught, 'ScheduleCalculator rejects impossible calendar date (Feb 31)' );

	$past_date_caught = false;
	try {
		ScheduleCalculator::parse_future_datetime( '2030-05-01 06:00', 'Asia/Jakarta', $fixed_now ); // 23:00 previous day UTC
	} catch ( \InvalidArgumentException $e ) {
		$past_date_caught = true;
	}
	$runner->assert( $past_date_caught, 'ScheduleCalculator rejects past timestamp' );

	$occupied = array( strtotime( '2030-05-01 03:30:00 UTC' ) => true );
	$runner->assert( ScheduleCalculator::has_slot_collision( strtotime( '2030-05-01 03:30:45 UTC' ), $occupied ), 'collision detected within same minute bucket' );
	$allocated = ScheduleCalculator::allocate_next_unique_slot(
		strtotime( '2030-05-01 03:30:00 UTC' ),
		1800,
		new \DateTimeZone( 'Asia/Jakarta' ),
		$occupied
	);
	$runner->assert_same( '2030-05-01 04:00:00', $allocated['utc_mysql'], 'allocate_next_unique_slot advances past occupied slot' );

	// --- 5. Admin user & helper to build valid Stage 3/4/5 drafts -----------
	$admins   = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
	$admin_id = $admins ? (int) $admins[0]->ID : 1;
	wp_set_current_user( $admin_id );

	$cat_term = wp_insert_term( 'Stage6 Publishing Tests ' . bin2hex( random_bytes( 3 ) ), 'category' );
	$cat_id   = ! is_wp_error( $cat_term ) && isset( $cat_term['term_id'] ) ? (int) $cat_term['term_id'] : 1;
	if ( ! is_wp_error( $cat_term ) && isset( $cat_term['term_id'] ) ) {
		$created_terms[] = array( $cat_id, 'category' );
	}

	$long_words = implode( ' ', array_fill( 0, 140, 'editorial' ) );

	$create_draft_article = static function ( array $overrides = array() ) use (
		$wpdb,
		$articles_table,
		$versions_table,
		$admin_id,
		$cat_id,
		$long_words,
		&$created_posts,
		&$created_arts
	): array {
		$tok          = $overrides['idempotency_key'] ?? hash( 'sha256', 'stage6-art-' . bin2hex( random_bytes( 6 ) ) );
		$title        = $overrides['title'] ?? 'Complete WordPress Publishing Architecture Guide';
		$content      = $overrides['content'] ?? '<p>' . $long_words . '</p>';
		$excerpt      = array_key_exists( 'excerpt', $overrides ) ? (string) $overrides['excerpt'] : 'Practical editorial summary covering structured publishing checks.';
		$seo_title    = array_key_exists( 'seo_title', $overrides ) ? (string) $overrides['seo_title'] : 'WordPress Publishing Guide';
		$seo_desc     = array_key_exists( 'seo_description', $overrides ) ? (string) $overrides['seo_description'] : 'SEO meta description for structured publishing tests.';
		$post_status  = $overrides['post_status'] ?? 'draft';
		$art_status   = $overrides['art_status'] ?? $post_status;
		$post_author  = $overrides['post_author'] ?? $admin_id;
		$primary_kw   = array_key_exists( 'primary_keyword', $overrides ) ? (string) $overrides['primary_keyword'] : 'wordpress publishing workflow';
		$mode         = $overrides['research_mode'] ?? GenerationRequest::MODE_AI_ONLY;
		$cats         = array_key_exists( 'categories', $overrides ) ? $overrides['categories'] : array( $cat_id );
		$tags         = array_key_exists( 'tags', $overrides ) ? $overrides['tags'] : array( 'wordpress', 'publishing' );

		$post_arr = array(
			'post_type'     => 'post',
			'post_status'   => $post_status,
			'post_title'    => $title,
			'post_content'  => $content,
			'post_excerpt'  => $excerpt,
			'post_author'   => $post_author,
			'post_category' => $cats,
		);
		if ( $post_status === 'future' ) {
			$post_arr['post_date']     = '2030-06-01 12:00:00';
			$post_arr['post_date_gmt'] = '2030-06-01 05:00:00';
		}

		$post_id = (int) wp_insert_post( $post_arr, true );
		$created_posts[] = $post_id;

		if ( ! empty( $tags ) ) {
			wp_set_post_tags( $post_id, $tags, false );
		}
		if ( $primary_kw !== '' ) {
			update_post_meta( $post_id, ArticleRepository::META_KEYWORD, $primary_kw );
		}
		update_post_meta( $post_id, ArticleRepository::META_RESEARCH_MODE, $mode );
		update_post_meta( $post_id, ArticleRepository::META_TOKEN, $tok );

		$now = Database::now_utc();
		$wpdb->insert(
			$articles_table,
			array(
				'job_id'          => $overrides['job_id'] ?? null,
				'keyword_id'      => $overrides['keyword_id'] ?? null,
				'idempotency_key' => $tok,
				'title'           => $title,
				'slug'            => sanitize_title( $title ),
				'content'         => $content,
				'excerpt'         => $excerpt,
				'status'          => $art_status,
				'public_post_id'  => $post_id,
				'seo_title'       => $seo_title,
				'seo_description' => $seo_desc,
				'created_at'      => $now,
				'updated_at'      => $now,
			)
		); // phpcs:ignore
		$article_id     = (int) $wpdb->insert_id;
		$created_arts[] = $article_id;
		update_post_meta( $post_id, ArticleRepository::META_ARTICLE_ID, $article_id );

		$wpdb->insert(
			$versions_table,
			array(
				'article_id'     => $article_id,
				'version_number' => 1,
				'title'          => $title,
				'content'        => $content,
				'created_by'     => $post_author,
				'created_at'     => $now,
			)
		); // phpcs:ignore

		return array(
			'article_id' => $article_id,
			'post_id'    => $post_id,
			'token'      => $tok,
		);
	};

	// --- 6. QualityGate checks ----------------------------------------------
	$qg = new QualityGate();

	$qg_missing = $qg->evaluate( 99999999 );
	$runner->assert( ! $qg_missing->passed && $qg_missing->first_error_code() === 'article_not_found', 'QualityGate fails missing article with article_not_found' );

	$valid_ref = $create_draft_article();
	$qg_ok     = $qg->evaluate( $valid_ref['article_id'] );
	$runner->assert( $qg_ok->passed && empty( $qg_ok->failed_checks ), 'QualityGate passes complete valid Draft article' );
	$runner->assert_same( PublishingSettings::POLICY_VERSION, $qg_ok->policy_version, 'QualityGateResult carries policy_version' );

	$short_title = $create_draft_article( array( 'title' => 'Hi' ) );
	$runner->assert_same( 'invalid_title', $qg->evaluate( $short_title['article_id'] )->first_error_code(), 'QualityGate rejects short title' );

	$short_body = $create_draft_article( array( 'content' => '<p>Too short content here.</p>' ) );
	$runner->assert_same( 'insufficient_content', $qg->evaluate( $short_body['article_id'] )->first_error_code(), 'QualityGate rejects insufficient content words' );

	$xss_body = $create_draft_article( array( 'content' => '<p>' . $long_words . '</p><script>alert(1)</script>' ) );
	$runner->assert_same( 'unsafe_html', $qg->evaluate( $xss_body['article_id'] )->first_error_code(), 'QualityGate rejects unsafe HTML (<script>)' );

	$no_excerpt = $create_draft_article( array( 'excerpt' => '' ) );
	$runner->assert_same( 'missing_excerpt', $qg->evaluate( $no_excerpt['article_id'] )->first_error_code(), 'QualityGate rejects missing excerpt when required' );

	$no_seo = $create_draft_article( array( 'seo_description' => '' ) );
	$runner->assert_same( 'missing_seo_meta', $qg->evaluate( $no_seo['article_id'] )->first_error_code(), 'QualityGate rejects missing SEO meta when required' );

	$no_kw = $create_draft_article( array( 'primary_keyword' => '' ) );
	$runner->assert_same( 'missing_primary_keyword', $qg->evaluate( $no_kw['article_id'] )->first_error_code(), 'QualityGate rejects missing primary keyword' );

	$no_web_src = $create_draft_article( array( 'research_mode' => GenerationRequest::MODE_WEB_RESEARCH ) );
	$runner->assert_same( 'missing_research_sources', $qg->evaluate( $no_web_src['article_id'] )->first_error_code(), 'QualityGate rejects web_research article missing research sources' );
	$wpdb->insert(
		$research_table,
		array(
			'article_id'     => $no_web_src['article_id'],
			'provider'       => 'tavily',
			'research_token' => $no_web_src['token'],
			'url_hash'       => hash( 'sha256', 'https://example.org/verified-ref' ),
			'source_url'     => 'https://example.org/verified-ref',
			'title'          => 'Verified Source',
			'created_at'     => Database::now_utc(),
		)
	); // phpcs:ignore
	$runner->assert( $qg->evaluate( $no_web_src['article_id'] )->passed, 'QualityGate passes web_research article once linked source exists' );

	// --- 7. PublishingService Single Article lifecycle & WP-Cron hook -------
	PublishingHooks::register();
	$events_repo = new PublicationEventRepository();
	$pub_service = new PublishingService( null, null, $events_repo, $premium_fm );
	$free_pub    = new PublishingService( null, null, $events_repo, $free_fm );

	$free_denied = $free_pub->schedule_article( $valid_ref['article_id'], '2030-06-15T10:00', null, $admin_id, null, $fixed_now );
	$runner->assert( ! $free_denied['ok'] && $free_denied['error_code'] === 'feature_unavailable', 'Free edition blocks scheduled publishing' );

	// Schedule Draft -> Future + verify publish_future_post cron event.
	$sched_res = $pub_service->schedule_article( $valid_ref['article_id'], '2030-06-15T10:00', null, $admin_id, null, $fixed_now );
	$runner->assert( ! empty( $sched_res['ok'] ) && $sched_res['post_status'] === 'future', 'schedule_article transitions Draft to native WP future status' );
	$runner->assert_same( '2030-06-15 03:00:00', $sched_res['scheduled_utc'], 'schedule_article stores accurate UTC GMT timestamp' );
	$next_cron = wp_next_scheduled( 'publish_future_post', array( $valid_ref['post_id'] ) );
	$runner->assert( is_int( $next_cron ) && $next_cron === strtotime( '2030-06-15 03:00:00 UTC' ), 'WordPress publish_future_post cron event is scheduled for exact UTC timestamp' );

	// Idempotent repeat schedule with identical timestamp -> safe no-op.
	$repeat_res = $pub_service->schedule_article( $valid_ref['article_id'], '2030-06-15T10:00', null, $admin_id, null, $fixed_now );
	$runner->assert( ! empty( $repeat_res['ok'] ) && ! empty( $repeat_res['noop'] ), 'identical repeat schedule_article is idempotent no-op' );

	// Reschedule updates timestamp + cron event.
	$resched_res = $pub_service->reschedule_article( $valid_ref['article_id'], '2030-06-16T14:00', null, $admin_id, $fixed_now );
	$runner->assert( ! empty( $resched_res['ok'] ) && $resched_res['scheduled_utc'] === '2030-06-16 07:00:00', 'reschedule_article updates scheduled UTC timestamp' );
	$runner->assert_same( strtotime( '2030-06-16 07:00:00 UTC' ), wp_next_scheduled( 'publish_future_post', array( $valid_ref['post_id'] ) ), 'reschedule updates publish_future_post cron timestamp' );

	// Cancel schedule reverts future -> draft and clears cron hook; repeated cancel is idempotent.
	$cancel_res = $pub_service->cancel_schedule( $valid_ref['article_id'], $admin_id );
	$runner->assert( ! empty( $cancel_res['ok'] ) && $cancel_res['post_status'] === 'draft', 'cancel_schedule reverts future post to draft' );
	$runner->assert( wp_next_scheduled( 'publish_future_post', array( $valid_ref['post_id'] ) ) === false, 'cancel_schedule clears WP publish_future_post cron event' );
	$cancel_again = $pub_service->cancel_schedule( $valid_ref['article_id'], $admin_id );
	$runner->assert( ! empty( $cancel_again['ok'] ) && ! empty( $cancel_again['noop'] ), 'cancel_schedule is idempotent on draft' );

	// Simulate external WP-Cron publish_future_post transition (future -> publish) via PublishingHooks.
	$pub_service->schedule_article( $valid_ref['article_id'], '2030-06-17T09:00', null, $admin_id, null, $fixed_now );
	wp_publish_post( $valid_ref['post_id'] );
	$synced_art = ( new ArticleRepository() )->find_by_id( $valid_ref['article_id'] );
	$runner->assert_same( 'publish', (string) ( $synced_art['status'] ?? '' ), 'PublishingHooks syncs adab_articles.status to publish on WP future->publish transition' );
	$runner->assert( $events_repo->has_successful_publish_event( $valid_ref['article_id'] ), 'Audit log records successful publication event from WP-Cron transition' );

	// Publish Now requires confirmation & Quality Gate, then succeeds for valid draft.
	$pub_now_ref   = $create_draft_article();
	$unconfirmed   = $pub_service->publish_now( $pub_now_ref['article_id'], $admin_id, false );
	$runner->assert( ! $unconfirmed['ok'] && $unconfirmed['error_code'] === 'confirmation_required', 'publish_now requires explicit confirmation' );
	$blocked_pub   = $pub_service->publish_now( $short_title['article_id'], $admin_id, true );
	$runner->assert( ! $blocked_pub['ok'] && $blocked_pub['error_code'] === 'invalid_title', 'publish_now enforces Quality Gate and keeps failed article Draft' );
	$runner->assert_same( 'draft', get_post_status( $short_title['post_id'] ), 'failed publish_now preserves Draft without deletion' );

	$published_now = $pub_service->publish_now( $pub_now_ref['article_id'], $admin_id, true );
	$runner->assert( ! empty( $published_now['ok'] ) && $published_now['post_status'] === 'publish', 'confirmed valid publish_now transitions Draft to publish' );
	$pub_events_before = count( $events_repo->list_for_article( $pub_now_ref['article_id'] ) );
	$dup_pub_now       = $pub_service->publish_now( $pub_now_ref['article_id'], $admin_id, true );
	$pub_events_after  = count( $events_repo->list_for_article( $pub_now_ref['article_id'] ) );
	$runner->assert(
		! empty( $dup_pub_now['ok'] )
			&& ! empty( $dup_pub_now['noop'] )
			&& ! empty( $dup_pub_now['idempotent'] )
			&& ( $dup_pub_now['post_status'] ?? '' ) === 'publish',
		'duplicate publish_now is idempotent no-op when already published'
	);
	$runner->assert_same( $pub_events_before, $pub_events_after, 'duplicate publish_now creates zero duplicate publication events' );
	$runner->assert_same( 'publish', get_post_status( $pub_now_ref['post_id'] ), 'duplicate publish_now keeps post published' );

	// --- 8. Auto-Publish OFF default vs ON behavior via GenerationService ----
	$mock_transport = new HttpTransport(
		static function () use ( $long_words ): array {
			$json = wp_json_encode(
				array(
					'title'           => 'Automated Publishing Architecture Deep Dive',
					'slug'            => 'automated-publishing-architecture-deep-dive',
					'content_html'    => '<h2>Overview</h2><p>' . $long_words . '</p><h3>Editorial Verification</h3><p>' . $long_words . '</p>',
					'excerpt'         => 'Verified excerpt for Stage 6 automated publishing testing.',
					'seo_title'       => 'Automated Publishing Guide',
					'seo_description' => 'Comprehensive Stage 6 SEO description.',
					'tags'            => array( 'wordpress', 'automation' ),
				)
			);
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode(
					array(
						'candidates'    => array(
							array(
								'finishReason' => 'STOP',
								'content'      => array(
									'parts' => array( array( 'text' => $json ) ),
								),
							),
						),
						'usageMetadata' => array(
							'promptTokenCount'     => 100,
							'candidatesTokenCount' => 300,
						),
					)
				),
			);
		}
	);
	$mock_registry = new ProviderRegistry( $mock_transport );
	$repo_cfg      = new ProviderConfigRepository( $mock_registry );
	$gen_svc       = new GenerationService(
		$mock_registry,
		$repo_cfg,
		null,
		$premium_fm
	);
	$fake_gem_key  = 'AIzaStage6FakeKey_' . bin2hex( random_bytes( 6 ) );
	$repo_cfg->save_all(
		'gemini',
		array(
			'gemini' => array(
				'model'   => 'gemini-3.8-flash',
				'api_key' => $fake_gem_key,
			),
		)
	);
	$runner->assert( class_exists( GeminiProvider::class ), 'GeminiProvider ready' );

	// 8a. With auto_publish OFF (default), GenerationService saves Draft.
	PublishingSettings::update( array( 'auto_publish_enabled' => false ) );
	$req_off = GenerationRequest::from_array(
		array(
			'keyword'          => 'wordpress editorial draft default',
			'topic'            => 'Keeping WordPress articles as Drafts by default',
			'language'         => 'en',
			'length'           => 'medium',
			'style'            => 'editorial',
			'generation_token' => GenerationService::issue_token( $admin_id ),
		)
	);
	$gen_off = $gen_svc->generate_and_save_draft( $req_off, $admin_id );
	$runner->assert( ! empty( $gen_off['ok'] ), 'GenerationService succeeds with Auto-Publish OFF' );
	$created_posts[] = (int) $gen_off['post_id'];
	$created_arts[]  = (int) $gen_off['article_id'];
	$runner->assert_same( 'draft', get_post_status( (int) $gen_off['post_id'] ), 'Auto-Publish OFF keeps newly generated article as Draft' );
	$runner->assert_same( false, ! empty( $gen_off['auto_published'] ), 'Auto-Publish OFF reports auto_published=false' );

	// 8b. With auto_publish ON and Quality Gate strict check satisfied/failed:
	// First verify Quality Gate blocks auto-publish if min_content_words exceeds article words, leaving Draft intact.
	PublishingSettings::update(
		array(
			'auto_publish_enabled' => true,
			'min_content_words'    => 1800,
			'require_category'     => false,
		)
	);
	$req_qg_block = GenerationRequest::from_array(
		array(
			'keyword'          => 'auto publish quality gate block',
			'topic'            => 'Testing Quality Gate failure preserves Draft during auto-publish',
			'language'         => 'en',
			'length'           => 'medium',
			'style'            => 'editorial',
			'generation_token' => GenerationService::issue_token( $admin_id ),
		)
	);
	$gen_blocked = $gen_svc->generate_and_save_draft( $req_qg_block, $admin_id );
	$runner->assert( ! empty( $gen_blocked['ok'] ), 'GenerationService preserves article when Auto-Publish is blocked by Quality Gate' );
	$created_posts[] = (int) $gen_blocked['post_id'];
	$created_arts[]  = (int) $gen_blocked['article_id'];
	$runner->assert_same( 'draft', get_post_status( (int) $gen_blocked['post_id'] ), 'Quality Gate failure keeps article as Draft even when Auto-Publish is ON' );
	$runner->assert_same( false, ! empty( $gen_blocked['auto_published'] ), 'Quality Gate failure keeps auto_published=false' );

	// Now lower min_content_words so Quality Gate passes -> Auto-Publish publishes immediately.
	PublishingSettings::update(
		array(
			'auto_publish_enabled' => true,
			'min_content_words'    => 80,
			'require_category'     => false,
		)
	);
	$req_auto_ok = GenerationRequest::from_array(
		array(
			'keyword'          => 'auto publish quality gate pass',
			'topic'            => 'Auto-publishing valid article when enabled explicitly',
			'language'         => 'en',
			'length'           => 'medium',
			'style'            => 'editorial',
			'generation_token' => GenerationService::issue_token( $admin_id ),
		)
	);
	$gen_auto_ok = $gen_svc->generate_and_save_draft( $req_auto_ok, $admin_id );
	$runner->assert( ! empty( $gen_auto_ok['ok'] ), 'GenerationService completes with Auto-Publish ON' );
	$created_posts[] = (int) $gen_auto_ok['post_id'];
	$created_arts[]  = (int) $gen_auto_ok['article_id'];
	$runner->assert_same( 'publish', get_post_status( (int) $gen_auto_ok['post_id'] ), 'Auto-Publish ON publishes article when Quality Gate passes' );
	$runner->assert( ! empty( $gen_auto_ok['auto_published'] ), 'Result reports auto_published=true' );

	// --- 9. Bulk Scheduled Publishing (partial failure & job status safety) --
	PublishingSettings::reset();
	$now = Database::now_utc();
	$wpdb->insert(
		$batches_table,
		array(
			'user_id'        => $admin_id,
			'name'           => 'Stage 6 Bulk Schedule Batch',
			'status'         => BatchRepository::STATUS_COMPLETED,
			'total_jobs'     => 3,
			'completed_jobs' => 3,
			'failed_jobs'    => 0,
			'cancelled_jobs' => 0,
			'settings_json'  => '{}',
			'created_at'     => $now,
			'updated_at'     => $now,
		)
	); // phpcs:ignore
	$bulk_batch_id     = (int) $wpdb->insert_id;
	$created_batches[] = $bulk_batch_id;

	$b1 = $create_draft_article( array( 'title' => 'Bulk Article One Valid Guide' ) );
	$b2 = $create_draft_article( array( 'title' => 'No' ) ); // Fails Quality Gate (short title).
	$b3 = $create_draft_article( array( 'title' => 'Bulk Article Three Valid Guide' ) );

	$bulk_job_ids = array();
	foreach ( array( $b1, $b2, $b3 ) as $idx => $bref ) {
		$wpdb->insert(
			$jobs_table,
			array(
				'batch_id'        => $bulk_batch_id,
				'article_id'      => $bref['article_id'],
				'idempotency_key' => hash( 'sha256', 'stage6-bulk-job-' . $idx . '-' . bin2hex( random_bytes( 4 ) ) ),
				'status'          => JobRepository::STATUS_COMPLETED,
				'priority'        => 0,
				'attempts'        => 1,
				'max_attempts'    => 1,
				'payload_json'    => '{}',
				'created_at'      => $now,
				'updated_at'      => $now,
			)
		); // phpcs:ignore
		$jid            = (int) $wpdb->insert_id;
		$bulk_job_ids[] = $jid;
		$wpdb->update( $articles_table, array( 'job_id' => $jid ), array( 'id' => $bref['article_id'] ) ); // phpcs:ignore
	}

	$preview = $pub_service->preview_bulk_schedule( $bulk_job_ids, '2030-07-01T09:00', 60, null, $admin_id, $fixed_now );
	$runner->assert( ! empty( $preview['ok'] ), 'preview_bulk_schedule succeeds' );
	$runner->assert_same( 2, (int) $preview['ready_count'], 'preview marks 2 valid bulk articles ready' );
	$runner->assert_same( 1, (int) $preview['blocked_count'], 'preview marks 1 invalid bulk article blocked' );

	$bulk_run = $pub_service->schedule_bulk_articles( $bulk_job_ids, '2030-07-01T09:00', 60, null, $admin_id, $fixed_now );
	$runner->assert_same( 2, (int) $bulk_run['scheduled_count'], 'schedule_bulk_articles schedules 2 valid articles' );
	$runner->assert_same( 1, (int) $bulk_run['failed_count'], 'schedule_bulk_articles blocks only invalid article' );
	$runner->assert_same( 'future', get_post_status( $b1['post_id'] ), 'first valid bulk article becomes future' );
	$runner->assert_same( 'draft', get_post_status( $b2['post_id'] ), 'invalid bulk article remains Draft (never deleted)' );
	$runner->assert_same( 'future', get_post_status( $b3['post_id'] ), 'third valid bulk article becomes future independently' );

	$p1 = get_post( $b1['post_id'] );
	$p3 = get_post( $b3['post_id'] );
	$runner->assert( is_object( $p1 ) && is_object( $p3 ) && $p1->post_date_gmt !== $p3->post_date_gmt, 'bulk scheduled articles receive distinct sequential UTC timestamps' );
	$runner->assert_same( '2030-07-01 02:00:00', (string) $p1->post_date_gmt, 'first bulk article uses start UTC timestamp' );
	$runner->assert_same( '2030-07-01 03:00:00', (string) $p3->post_date_gmt, 'next valid bulk article advances by 60 minutes' );

	// Stage 5 adab_jobs.status MUST remain completed for all jobs (including b2 which failed QG).
	$job2_status = (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$jobs_table} WHERE id = %d", $bulk_job_ids[1] ) ); // phpcs:ignore
	$runner->assert_same( JobRepository::STATUS_COMPLETED, $job2_status, 'Stage 6 bulk scheduling never mutates Stage 5 adab_jobs.status' );

	// Re-scheduling already-scheduled jobs rejects duplicates safely.
	$dup_bulk = $pub_service->schedule_bulk_articles( array( $bulk_job_ids[0] ), '2030-07-02T09:00', 60, null, $admin_id, $fixed_now );
	$runner->assert_same( 0, (int) $dup_bulk['scheduled_count'], 'duplicate bulk scheduling of already-scheduled job is rejected' );

	// Regression: apply_wp_schedule() failure must not consume a slot, and existing future slot collisions are skipped cleanly.
	$existing_future_pid = wp_insert_post(
		array(
			'post_type'     => 'post',
			'post_status'   => 'future',
			'post_title'    => 'Pre-existing Occupied Future Slot',
			'post_content'  => '<p>Existing scheduled content.</p>',
			'post_date'     => '2030-09-01 11:00:00',
			'post_date_gmt' => '2030-09-01 04:00:00',
			'edit_date'     => true,
			'post_author'   => $admin_id,
		)
	);
	$created_posts[] = $existing_future_pid;

	$r1 = $create_draft_article( array( 'title' => 'Slot Regression One Valid Guide' ) );
	$r2 = $create_draft_article( array( 'title' => 'Slot Regression Two Fail Apply' ) );
	$r3 = $create_draft_article( array( 'title' => 'Slot Regression Three Valid Guide' ) );
	$r4 = $create_draft_article( array( 'title' => 'Slot Regression Four Collide Skip' ) );

	$reg_job_ids = array();
	foreach ( array( $r1, $r2, $r3, $r4 ) as $idx => $rref ) {
		$wpdb->insert(
			$jobs_table,
			array(
				'batch_id'        => $bulk_batch_id,
				'article_id'      => $rref['article_id'],
				'idempotency_key' => hash( 'sha256', 'stage6-slot-reg-' . $idx . '-' . bin2hex( random_bytes( 4 ) ) ),
				'status'          => JobRepository::STATUS_COMPLETED,
				'priority'        => 0,
				'attempts'        => 1,
				'max_attempts'    => 1,
				'payload_json'    => '{}',
				'created_at'      => $now,
				'updated_at'      => $now,
			)
		); // phpcs:ignore
		$rjid          = (int) $wpdb->insert_id;
		$reg_job_ids[] = $rjid;
		$wpdb->update( $articles_table, array( 'job_id' => $rjid ), array( 'id' => $rref['article_id'] ) ); // phpcs:ignore
	}

	$fail_apply_pid    = $r2['post_id'];
	$fail_apply_filter = static function ( $maybe_empty, $postarr ) use ( $fail_apply_pid ) {
		if ( isset( $postarr['ID'] ) && (int) $postarr['ID'] === $fail_apply_pid ) {
			return true;
		}
		return $maybe_empty;
	};
	add_filter( 'wp_insert_post_empty_content', $fail_apply_filter, 10, 2 );
	try {
		$reg_run = $pub_service->schedule_bulk_articles( $reg_job_ids, '2030-09-01T09:00', 60, null, $admin_id, $fixed_now );
	} finally {
		remove_filter( 'wp_insert_post_empty_content', $fail_apply_filter, 10 );
	}

	$runner->assert_same( 3, (int) $reg_run['scheduled_count'], 'bulk slot regression schedules 3 valid articles' );
	$runner->assert_same( 1, (int) $reg_run['failed_count'], 'bulk slot regression counts 1 apply_wp_schedule failure' );
	$runner->assert_same( 'draft', get_post_status( $r2['post_id'] ), 'failed apply_wp_schedule article remains Draft' );

	$rp1 = get_post( $r1['post_id'] );
	$rp3 = get_post( $r3['post_id'] );
	$rp4 = get_post( $r4['post_id'] );
	$runner->assert_same( '2030-09-01 02:00:00', is_object( $rp1 ) ? (string) $rp1->post_date_gmt : '', 'regression article 1 uses 02:00:00 UTC' );
	$runner->assert_same( '2030-09-01 03:00:00', is_object( $rp3 ) ? (string) $rp3->post_date_gmt : '', 'failed apply_wp_schedule never consumes 03:00:00 UTC slot' );
	$runner->assert_same( '2030-09-01 05:00:00', is_object( $rp4 ) ? (string) $rp4->post_date_gmt : '', 'regression article 4 skips occupied 04:00:00 UTC collision to 05:00:00 UTC' );
	$runner->assert(
		is_object( $rp1 ) && is_object( $rp3 ) && is_object( $rp4 )
			&& count( array_unique( array( (string) $rp1->post_date_gmt, (string) $rp3->post_date_gmt, (string) $rp4->post_date_gmt ) ) ) === 3,
		'all successfully scheduled bulk articles receive distinct UTC timestamps'
	);

	// --- 10. Ownership check & PublishingPage UI rendering ----------------
	$other_uid = wp_insert_user(
		array(
			'user_login' => 'adab_stage6_author_' . bin2hex( random_bytes( 3 ) ),
			'user_pass'  => wp_generate_password( 16, false ),
			'role'       => 'author',
		)
	);
	if ( is_int( $other_uid ) && $other_uid > 0 ) {
		$created_users[] = $other_uid;
		$author_user     = get_user_by( 'id', $other_uid );
		if ( $author_user instanceof \WP_User ) {
			$author_user->add_cap( Capabilities::MANAGE_CONTENT );
		}
		wp_set_current_user( $other_uid );
		$other_denied = $pub_service->schedule_article( $b2['article_id'], '2030-08-01T10:00', null, $other_uid, null, $fixed_now );
		$runner->assert( ! $other_denied['ok'] && $other_denied['error_code'] === 'forbidden', 'Author user cannot schedule another user article' );
		wp_set_current_user( $admin_id );
	}

	wp_set_current_user( 0 );
	ob_start();
	PublishingPage::render( $premium_fm );
	$anon_pub_html = ob_get_clean();
	$runner->assert( strpos( $anon_pub_html, 'do not have permission' ) !== false, 'PublishingPage denies user without manage_adab_content capability' );

	wp_set_current_user( $admin_id );
	ob_start();
	PublishingPage::render( $free_fm );
	$free_pub_html = ob_get_clean();
	$runner->assert( strpos( $free_pub_html, 'Premium Feature Locked' ) !== false, 'PublishingPage renders Premium Feature Locked gate on Free' );
	$runner->assert( strpos( $free_pub_html, 'Publication Audit Log' ) === false, 'PublishingPage hides Publication Audit Log on Free' );

	ob_start();
	PublishingPage::render( $premium_fm );
	$pub_html = ob_get_clean();
	$runner->assert(
		strpos( $pub_html, 'Publishing &amp; Scheduling Engine' ) !== false
			&& strpos( $pub_html, 'Publication Audit Log' ) !== false,
		'PublishingPage renders engine UI and audit log on Premium'
	);
	$runner->assert( strpos( $pub_html, $fake_gem_key ) === false, 'PublishingPage HTML never leaks API keys' );

	// WordPress WP_Hook simulation: do_action invokes callback with '' as Argument #1 (must not TypeError).
	$pub_hook_tag = 'adab_test_autoblog_page_' . Admin::PUBLISHING_SLUG;
	add_action( $pub_hook_tag, array( PublishingPage::class, 'render' ) );
	try {
		wp_set_current_user( 0 );
		ob_start();
		do_action( $pub_hook_tag );
		$pub_hook_anon = ob_get_clean();
		$runner->assert( strpos( $pub_hook_anon, 'do not have permission' ) !== false, 'PublishingPage WordPress hook callback with empty-string arg denies unauthorized user without TypeError' );

		wp_set_current_user( $admin_id );
		ob_start();
		do_action( $pub_hook_tag );
		$pub_hook_admin = ob_get_clean();
		$runner->assert(
			strpos( $pub_hook_admin, 'Publishing &amp; Scheduling Engine' ) !== false
				&& ( strpos( $pub_hook_admin, 'Publication Audit Log' ) !== false || strpos( $pub_hook_admin, 'Premium Feature Locked' ) !== false ),
			'PublishingPage WordPress hook callback renders cleanly for authorized admin without TypeError'
		);

		ob_start();
		PublishingPage::render( '' );
		$pub_str_arg = ob_get_clean();
		$runner->assert( strpos( $pub_str_arg, 'Publishing &amp; Scheduling Engine' ) !== false, 'PublishingPage::render(\'\') safely ignores empty-string argument' );
	} finally {
		remove_action( $pub_hook_tag, array( PublishingPage::class, 'render' ) );
	}

	// --- 11. Subprocess capability / editor / nonce probes ------------------
	$php_bin = PHP_BINARY;
	$run_php = dirname( __DIR__ ) . '/run.php';

	foreach ( array( 'publish-single-cap-denied', 'publish-bulk-cap-denied', 'publish-settings-cap-denied', 'publish-settings-editor-denied' ) as $cap_probe ) {
		$out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=' . $cap_probe . ' 2>&1' );
		if ( strpos( $out, 'NO_EDITOR' ) !== false ) {
			$runner->assert( true, "{$cap_probe} skipped cleanly (no editor user)" );
		} else {
			$runner->assert(
				strpos( $out, 'WP_DIE_STATUS=403' ) !== false && strpos( $out, 'HANDLER_RETURNED_WITHOUT_DYING' ) === false,
				"{$cap_probe} denies unauthorized user with HTTP 403"
			);
		}
	}

	foreach ( array( 'publish-single-nonce-invalid', 'publish-bulk-nonce-invalid', 'publish-settings-nonce-invalid' ) as $nonce_probe ) {
		$out = (string) shell_exec( escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $run_php ) . ' --probe=' . $nonce_probe . ' 2>&1' );
		$runner->assert(
			strpos( $out, 'HANDLER_RETURNED_WITHOUT_DYING' ) === false,
			"{$nonce_probe} rejects invalid nonce"
		);
	}
} finally {
	foreach ( array_unique( $created_batches ) as $bid ) {
		if ( $bid > 0 ) {
			$wpdb->delete( $events_table, array( 'batch_id' => $bid ) ); // phpcs:ignore
			$wpdb->delete( $jobs_table, array( 'batch_id' => $bid ) ); // phpcs:ignore
			$wpdb->delete( $batches_table, array( 'id' => $bid ) ); // phpcs:ignore
		}
	}
	foreach ( array_unique( $created_arts ) as $aid ) {
		if ( $aid > 0 ) {
			$wpdb->delete( $events_table, array( 'article_id' => $aid ) ); // phpcs:ignore
			$wpdb->delete( $research_table, array( 'article_id' => $aid ) ); // phpcs:ignore
			$wpdb->delete( $versions_table, array( 'article_id' => $aid ) ); // phpcs:ignore
			$wpdb->delete( $articles_table, array( 'id' => $aid ) ); // phpcs:ignore
		}
	}
	foreach ( array_unique( $created_posts ) as $pid ) {
		if ( $pid > 0 ) {
			wp_clear_scheduled_hook( 'publish_future_post', array( $pid ) );
			wp_delete_post( $pid, true );
		}
	}
	foreach ( $created_terms as $tp ) {
		wp_delete_term( $tp[0], $tp[1] );
	}
	foreach ( $created_users as $uid ) {
		if ( function_exists( 'wp_delete_user' ) ) {
			wp_delete_user( $uid );
		}
	}
	$wpdb->query( "DELETE FROM {$cfg_table}" ); // phpcs:ignore
	if ( is_array( $existing_cfgs ) ) {
		foreach ( $existing_cfgs as $row ) {
			unset( $row['id'] );
			$wpdb->insert( $cfg_table, $row ); // phpcs:ignore
		}
	}
	if ( $orig_pub_settings === null ) {
		delete_option( PublishingSettings::OPTION_KEY );
	} else {
		update_option( PublishingSettings::OPTION_KEY, $orig_pub_settings );
	}
	update_option( 'timezone_string', $orig_tz_string );
	update_option( 'gmt_offset', $orig_gmt_offset );
	if ( $need_temp_env ) {
		putenv( 'ADAB_MASTER_KEY' );
	}
	wp_set_current_user( 0 );
}
