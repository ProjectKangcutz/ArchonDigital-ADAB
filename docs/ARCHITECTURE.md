# ArchonDigital AutoBlog — Architecture (Stages 1–6)

## Directory structure

```
archondigital-autoblog/
├── archondigital-autoblog.php   Plugin header, constants, hook registration
├── uninstall.php                Preserves all data (no-op by design)
├── readme.txt                   WordPress.org-style readme
├── includes/
│   ├── Autoloader.php           PSR-4-style loader: ArchonDigital\AutoBlog\ → includes/
│   ├── Core/
│   │   ├── Plugin.php           Hook registration (incl. WP-Cron bulk & Stage 6 transition_post_status hooks outside is_admin); deactivation clears bulk cron events & preserves data
│   │   └── Activator.php        Activation: capabilities, migrations (v1→v6), & active-batch WP-Cron re-arm
│   ├── Database/
│   │   ├── Database.php         Dynamic table names (11 tables), existence checks, UTC clock
│   │   ├── Installer.php        Schema v1 (10 tables) through v6 (11 tables) DDL via dbDelta() (InnoDB enforced)
│   │   └── MigrationManager.php Ordered, version-guarded, idempotent migrations (TARGET_VERSION = 6)
│   ├── Security/
│   │   ├── Capabilities.php     4 plugin capabilities, administrator grant
│   │   ├── SecretManager.php    AEAD encryption primitive (Sodium/OpenSSL)
│   │   ├── SecretUnavailableException.php
│   │   └── SecretDecryptionException.php
│   ├── Features/
│   │   └── FeatureManager.php   Central Free/Premium entitlement registry
│   ├── Providers/
│   │   ├── ProviderInterface.php        BYOK LLM provider adapter contract
│   │   ├── TextGenerationInterface.php  Structured text generation contract (Stage 3)
│   │   ├── ProviderException.php        Secret-safe configuration/API exception
│   │   ├── ConnectionTestResult.php     Immutable connection test result DTO
│   │   ├── GenerationResult.php         Immutable text generation result DTO (Stage 3)
│   │   ├── HttpTransport.php            Hardened GET (5–30s) & JSON POST (5–120s) wrapper (redirection=0, sslverify=true, 2 MiB max body)
│   │   ├── GeminiProvider.php           Google Gemini adapter (header auth, metadata test, :generateContent)
│   │   ├── OpenAiProvider.php           OpenAI adapter (Bearer auth, metadata test, /v1/responses)
│   │   ├── ProviderRegistry.php         Registry for supported LLM providers
│   │   └── ProviderConfigRepository.php Encrypted CRUD (`name='default'`) + atomic single-active-provider consistency
│   ├── Research/
│   │   ├── ResearchProviderInterface.php BYOK research adapter contract (isolated from LLM interfaces)
│   │   ├── ResearchRequest.php           Validated research query DTO (depth, topic, max 1..8, time_range, domain filters)
│   │   ├── ResearchSourceItem.php        Normalized source item DTO
│   │   ├── ResearchResult.php            Normalized search result DTO
│   │   ├── ResearchProviderRegistry.php  Registry for supported research providers (Tavily)
│   │   ├── TavilyProvider.php            Tavily adapter (`GET /usage` test, `POST /search`, strict payload whitelist, 0 retries)
│   │   ├── ResearchConfigRepository.php  Isolated encrypted CRUD (`adab_provider_configs`, `name='research'`)
│   │   ├── KeywordAnalysisResult.php     Deterministic keyword analysis DTO
│   │   ├── KeywordAnalyzer.php           Local rule-based intent + time-sensitivity classifier (0 API calls)
│   │   ├── ResearchContext.php           Validated, deduplicated research prompt & persistence context DTO
│   │   ├── ResearchContextBuilder.php    SSRF/URL validator, tracking/fragment stripper, SHA-256 deduplicator, prompt sanitizer
│   │   ├── ResearchReferenceFormatter.php Deterministic `<h2>References</h2>` / `<h2>Referensi</h2>` formatter (allowlisted URLs only)
│   │   └── ResearchSourceRepository.php  Transactional `adab_research_sources` CRUD, attachment, & unlinked pruning
│   ├── Generation/
│   │   ├── GenerationRequest.php        Validated immutable Stage 3/4 DTO + mode (`ai_only` | `web_research`), depth, max_results, time_range
│   │   ├── PromptBuilder.php            Separated system/user prompt + 7-field JSON Schema + `<research_sources type="untrusted_data">`
│   │   ├── ArticleValidator.php         JSON validation, `<h1>`→`<h2>` demotion, `wp_kses_post()`, URL allowlist enforcement, taxonomy validation
│   │   ├── ArticleRepository.php        WP Draft creation (`_adab_generation_token`, `_adab_primary_keyword`, `_adab_research_mode`, `_adab_job_id`, `_adab_worker_id`), atomic InnoDB tx + caller-TX mode (`insert_plugin_records_in_caller_tx()`), Stage 3/4 orphan recovery
│   │   └── GenerationService.php        Advisory lock, Premium gate for `web_research`, preflight, Tavily→Prompt→LLM→Save orchestration, single Tavily usage log, bulk worker execution (`generate_for_bulk_job()`)
│   ├── Bulk/
│   │   ├── TransactionIndeterminateException.php Explicit signal when `COMMIT` or `ROLLBACK` outcome is ambiguous
│   │   ├── BatchTxExecutor.php          Anti-nested-TX 7-state Parent-First transaction runner (`adab_batches` → `adab_jobs`)
│   │   ├── BulkRequest.php              Validated batch DTO (max 25 deduplicated keywords, `ai_only` | `web_research`, language/tone/word target/category/depth)
│   │   ├── PreflightChecker.php         Independent request-start timestamp cascade & safe execution-time budget evaluation
│   │   ├── BatchRepository.php          Batch CRUD, owner-scoped history pagination, status transitions, `sync_aggregates()`
│   │   ├── JobRepository.php            Job seeding, FIFO claim (`status = 'queued'`, `attempts < max_attempts`), lock verification, stale recovery (3-phase + Gate B/C), manual retry, non-destructive orphan reconciliation
│   │   ├── BatchCronDispatcher.php      `adab_process_bulk_batch` WP-Cron scheduling (`0..2s` reschedule, `[60, 180]s` lock backoff), `DISABLE_WP_CRON` detection, deactivation cleanup, activation re-arm
│   │   ├── BatchWorker.php              K-06 single-active advisory lock (`adab_bulk_worker`), bounded time-slice runner, non-destructive lost-lease draft preservation, Gate B late-draft adoption, Gate C duplicate quarantine, H-06 `cancelling` → `cancelled`
│   │   └── BatchService.php             Premium entitlement gate (`bulk_generation` + `batch_processing`), batch creation, pause/resume/cancel/retry controls, & single-step execution API
│   ├── Publishing/
│   │   ├── PublishingSettings.php       `adab_publishing_settings` option (Auto-Publish strictly OFF by default) + policy bounds clamping
│   │   ├── PublicationEventRepository.php Secret-scrubbed CRUD & pagination for `adab_publication_events`
│   │   ├── QualityGateResult.php        Immutable Quality Gate verdict DTO (`passed`, `failed_checks`, `warnings`, `checked_at`, `policy_version`)
│   │   ├── QualityGate.php              12 mandatory technical & policy checks prior to scheduling, Publish Now, or Auto-Publish (not factual verification)
│   │   ├── ScheduleCalculator.php       WP-timezone-aware date validation, UTC conversion, past rejection, & occupied-slot collision avoidance
│   │   ├── PublishingHooks.php          `transition_post_status` listener syncing WP-Cron/editor status transitions to `adab_articles` & audit log
│   │   └── PublishingService.php        Single schedule/reschedule/cancel/publish_now, Bulk Scheduled Publishing, Optional Auto-Publish, & `GET_LOCK('adab_pub_<id>')`
│   ├── Usage/
│   │   └── UsageLogger.php      Usage & connection-test logger to `adab_usage_logs` (SQL NULL safe, bulk `job_id` attribution)
│   ├── Admin/
│   │   ├── Admin.php            Menu, submenus (incl. `Bulk Generate` & `Publishing & Scheduling`), assets, capability + nonce guarded admin-post & AJAX endpoints, Edit Draft meta box (incl. Publication Status)
│   │   ├── Dashboard.php        Foundation, LLM provider, Web Research (Stage 4), Bulk Generation (Stage 5), & Publishing & Scheduling (Stage 6) summary cards
│   │   ├── ProvidersPage.php    Isolated LLM & Web Research (Tavily) BYOK settings, server-side connection tests, recent usage
│   │   ├── GeneratePage.php     Single-article generation form (AI-Only / Web Research), safe Draft preview with Research Sources Used & Schedule/Publish shortcut
│   │   ├── BulkPage.php         Stage 5 Bulk Generate screen (Premium gate, preflight/`DISABLE_WP_CRON` notices, batch creation, live progress monitor, paginated jobs & batch history)
│   │   └── PublishingPage.php   Stage 6 Publishing & Scheduling screen (Single Article + Quality Gate, Bulk Scheduled Publishing + Preview, Auto-Publish/Quality Gate Settings, Audit Log)
│   └── Logging/
│       └── Logger.php           Structured logger with secret redaction
├── assets/
│   ├── css/admin.css            Dashboard, Providers, Generate, Bulk Generation, & Publishing styles (scoped under .adab-wrap)
│   └── js/admin.js              Double-submit guards (incl. Stage 6 forms), custom model/Web Research toggles, & single-flight AJAX bulk monitor
├── languages/                   Text domain target (archondigital-autoblog)
├── docs/                        Technical documentation
└── tests/
    ├── bootstrap.php            CLI WordPress bootstrap for tests
    ├── run.php                  Standalone test runner + capability/nonce probes
    └── unit/                    Suites 01–15
```

Namespaces map 1:1 to folders via the autoloader (`ArchonDigital\AutoBlog\`). No Composer or Node.js runtime dependencies are used.

## Lifecycle

| Event | Behavior |
|---|---|
| Load | Autoloader registered; version guards (PHP ≥ 8.2, WP ≥ 6.8) fail soft with an admin notice. No DB work on page load. |
| Activation | Capabilities granted to administrator; pending migrations run (`v1 → v6`); active batches re-armed on WP-Cron unless `DISABLE_WP_CRON` is enabled. Failure is logged, never fatal. |
| Deactivation | Unschedules all `adab_process_bulk_batch` WP-Cron events and logs deactivation. Tables, options, capabilities, and batch/job rows untouched. |
| Uninstall | No-op. All data preserved by design. |

## Migrations

Schema version is stored in the `adab_schema_version` option, separately from the plugin version (`ADAB_VERSION`). `MigrationManager::run_pending()` executes ordered migration callables:
- **v1**: Creates all 10 tables via `dbDelta()` and enforces InnoDB.
- **v2**: Adds `model VARCHAR(128) NULL` and `KEY idx_usage_model_created (model, created_at)` to `adab_usage_logs` via `dbDelta()`, leaving the other nine tables and all existing Stage 1 rows intact.
- **v3**: Adds `idempotency_key VARCHAR(64) NULL` and `UNIQUE KEY uq_articles_idempotency (idempotency_key)` to `adab_articles` via `dbDelta()`, keeping all other tables intact.
- **v4**: Upgrades `adab_research_sources` (`article_id BIGINT UNSIGNED NULL`, `provider`, `research_token`, `extracted_content`, `published_date`, `fetched_at`, `UNIQUE uq_source_per_session (research_token, url_hash)`, and lookup indexes) via `dbDelta()`, keeping existing data intact.
- **v5**: Upgrades `adab_batches` (`user_id`, `cancelled_jobs`, `idx_batches_user`), `adab_jobs` (`article_id`, `locked_by`, `locked_at`, `error_code`, `payload_json`, `idx_jobs_batch_status`, `idx_jobs_lock`, `idx_jobs_article`), and `adab_research_sources` (`idx_research_job`) via `dbDelta()`, keeping all Stage 1–4 data intact.
- **v6**: Creates `adab_publication_events` audit table (`article_id`, `batch_id`, `event_type`, `previous_status`, `new_status`, `scheduled_at`, `result`, `error_code`, `error_message`, `actor_user_id`, `created_at` and 4 indexes) via `dbDelta()`, keeping all Stage 1–5 data intact.

Any failure leaves the stored version unchanged so the next activation or dashboard diagnostics re-check retries safely.

## Stage 2 BYOK Provider Architecture

Stage 2 introduces server-side BYOK configuration and connection verification for **Google Gemini** (`gemini-3.8-flash` default, `gemini-3.5-flash-lite` preset) and **OpenAI** (`gpt-6.2-sol` default, `gpt-6.2-astra` preset):
- Both providers store independent configurations and encrypted keys in `adab_provider_configs` (`name = 'default'`), while an advisory MySQL lock + InnoDB transaction guarantees at most one LLM row has `is_active = 1`.
- Outbound verification runs strictly from WordPress PHP via `HttpTransport` (`wp_safe_remote_get`, `redirection => 0`, `sslverify => true`, `limit_response_size => 2 MiB + 1`, timeout bounded to `5..30s`, `0` retries) and verifies **credentials and model metadata access only** (not generation, billing, or quota).

## Stage 3 AI Article Generation Engine (Single WordPress Draft)

Stage 3 adds single-article generation (`ai_only`, Free) backed by the active BYOK provider (no automatic provider/model fallback, `0` automatic retries):
- **Structured JSON generation**: `GeminiProvider::generate()` (`POST :generateContent` with `systemInstruction`, `responseMimeType: application/json`, `responseJsonSchema`, and `thought`-part filtering) and `OpenAiProvider::generate()` (`POST /v1/responses` with `instructions`, `input`, `text.format` `json_schema` `strict: true`, no `temperature`, and multi-item `output` parsing).
- **WordPress Draft integrity**: `ArticleRepository::save_with_wp_draft()` creates a WordPress post with `post_status = 'draft'` and `_adab_generation_token` embedded at `wp_insert_post()` time, followed by an InnoDB transaction for plugin records. Failure in plugin persistence triggers `ROLLBACK` and compensating `wp_delete_post($post_id, true)`. Cross-table atomicity between WordPress core tables and plugin tables is never claimed; orphan drafts with `_adab_generation_token` are recoverable locally without re-calling the AI provider.

## Stage 4 Web Research Engine (Tavily BYOK · Single WordPress Draft)

Stage 4 adds grounded **Web Research** generation (`web_research`, gated on Premium `source_research` + `keyword_research`) while keeping Stage 3 `ai_only` 100% functional without any research provider configured:
- **Strict isolation**: Research providers implement `ResearchProviderInterface` (separate from LLM interfaces), register in `ResearchProviderRegistry`, and persist via `ResearchConfigRepository` using `adab_provider_configs` (`name = 'research'`). Saving, activating, or clearing Tavily never alters Gemini/OpenAI rows.
- **Deterministic keyword analysis**: `KeywordAnalyzer::analyze()` classifies keyword intent (`informational`, `commercial`, `transactional`, `navigational`, `news_time_sensitive`), normalized hash, and `suggested_topic_scope` (`general` or `news`) purely locally (0 API calls; never invents SEO volume/difficulty/CPC).
- **Tavily API integration**: `TavilyProvider::test_connection()` calls `GET https://api.tavily.com/usage` (`0` search credits spent); `TavilyProvider::search()` calls `POST https://api.tavily.com/search` enforcing `search_depth` (`basic` default, `advanced` bounded), `max_results` (`1..8`), `include_answer=false`, `include_images=false`, `include_raw_content=false`, `include_usage=true`, no `auto_parameters`, and `0` automatic retries.
- **Fail-closed grounding & deterministic references**: `ResearchContextBuilder` filters out unsafe/private/SSRF URLs, strips tracking params and fragments, deduplicates by `SHA-256`, strips HTML/control chars/`<`/`>`, and enforces snippet/total context caps. If Tavily fails or yields `0` valid sources, generation aborts with explicit error and **never silently falls back to `ai_only`**. `ArticleValidator` strips unallowlisted LLM-authored external links, and `ResearchReferenceFormatter` appends deterministic `<h2>References</h2>` / `<h2>Referensi</h2>` links strictly from validated sources.
- **Atomic traceability**: Inside `ArticleRepository::insert_plugin_records_tx()`, `adab_keywords` is upserted (preserving any existing `volume`/`difficulty`), `adab_articles` stores `keyword_id`, `adab_article_versions` records v1, and `adab_research_sources` stores all validated sources linked by `article_id` and `research_token`. `_adab_research_mode` post meta and `Research Sources Used` are surfaced on both `GeneratePage` and the WordPress Edit Draft meta box.
- **Deferred beyond Stage 6**: AI image retrieval/generation (`image_retrieval`), licensing server, and AdSense optimization (`adsense_optimization`) remain `implemented: false` in `FeatureManager`.

## Stage 5 Bulk Generation & Batch Processing Engine

Stage 5 unlocks **Bulk Generation** and **Batch Processing** (`bulk_generation` + `batch_processing`, Premium-gated) for asynchronous, sequential, Draft-only batch creation (`max 25` deduplicated keywords per batch; `max_attempts = 1` auto-retry = `0`):
- **7-State Parent-First Transaction Contract (`BatchTxExecutor`)**: Enforces anti-nested transaction guards, locks `adab_batches` first (`FOR UPDATE`) then `adab_jobs`, verifies every SQL mutation and `$wpdb->last_error`, executes single-owner `ROLLBACK` on exception/`tx_action === 'ROLLBACK'`, and detects indeterminate `COMMIT` or `ROLLBACK` failures (`TransactionIndeterminateException`) so workers abort post-commit effects cleanly without phantom cron rescheduling.
- **K-05 Non-Destructive Draft Compensation & Reconciliation**: In Stage 5 bulk paths, `wp_delete_post()` is never called. Every WP Draft embeds `_adab_generation_token`, `_adab_job_id`, `_adab_worker_id`, `_adab_primary_keyword`, and `_adab_research_mode`. Lost-lease workers abort cleanly without deleting drafts; Gate B pre-API reconciliation and 3-phase stale recovery (`stale_timeout = 300s`) adopt unique drafts or reconcile existing canonical `adab_articles` rows (`public_post_id` uniqueness enforced across jobs); Gate C detects duplicate drafts/articles and transitions the job to `quarantined` in a fresh Parent-First transaction.
- **K-06 Advisory Worker Lock & Watchdog**: `BatchWorker` acquires MySQL session lock `adab_bulk_worker` (`timeout = 0s`). If contended, cron returns `skipped_locked` and reschedules with bounded backoff (`60s` then `180s`). `BatchCronDispatcher` runs outside `is_admin()`, re-arms active batches on plugin activation, clears hooks on deactivation, and warns admins in `BulkPage` when `DISABLE_WP_CRON` is true (with manual `Process Next Job Now` AJAX fallback).
- **K-07 Independent Execution Budget**: `PreflightChecker` evaluates `$injected_request_start` → `$_SERVER['REQUEST_TIME_FLOAT']` → `$_SERVER['REQUEST_TIME']` independently (never skipping later valid sources when an earlier source is present but invalid) and caps batch slices safely below `max_execution_time`.
- **H-06 Cooperative Cancellation & Admin Endpoints**: Cancelling an active batch marks `adab_batches.status = 'cancelling'` and cancels queued jobs immediately; any running job completes or safely stops at checkpoints and finalizes `cancelling → cancelled`. `Admin` exposes GET read-only `adab_bulk_batch_status` and POST-only `adab_bulk_process_step` (`405` on non-POST), with capability (`adab_manage_content`), nonce, and user-ownership checks (`edit_others_posts` / `manage_options` override).

## Stage 6 Publishing & Scheduling Engine

Stage 6 activates **Publishing Workflow** and **Scheduling Automation** (`publishing_workflow` + `scheduling_automation`, Premium-gated) using native WordPress post statuses (`draft`, `future`, `publish`) and WordPress's native `publish_future_post` cron scheduler (never a parallel custom publisher cron):
- **Default Manual Draft Preserved**: `PublishingSettings::is_auto_publish_enabled()` defaults strictly to `false` (`Manual Draft`). Unless explicitly enabled by an administrator holding `manage_adab_settings`, every generated single or bulk article stays a WordPress `draft`.
- **Mandatory Quality Gate (`QualityGate`)**: Enforces 12 technical and editorial policy checks (`article_not_found`/`wp_post_missing`/`invalid_post_status`, `invalid_title`, `insufficient_content`, `unsafe_html`/`sanitization_empty`, `missing_excerpt`, `missing_seo_meta`, `missing_primary_keyword`, `missing_category`, `invalid_tags`, `already_published`, `idempotency_conflict`/`already_scheduled`/`status_conflict`, and `missing_research_sources` for `web_research`). Explicitly evaluates technical/policy readiness only — not external factual verification.
- **Timezone & Collision Prevention (`ScheduleCalculator`)**: Resolves `wp_timezone()` (`timezone_string` / `gmt_offset`), validates calendar dates strictly, converts local timestamps to UTC, rejects past timestamps, and prevents collisions with existing `future` posts across single and sequential bulk scheduling.
- **Single, Bulk, Auto-Publish & Hooks (`PublishingService` & `PublishingHooks`)**: Supports `schedule_article()`, `reschedule_article()`, `cancel_schedule()`, `publish_now()` (explicit confirmation required), `preview_bulk_schedule()`, `schedule_bulk_articles()` (independent per-article processing on completed Stage 5 jobs without modifying `adab_jobs.status`), and `try_auto_publish()`. Per-article advisory locks (`adab_pub_<id>`) + conditional `adab_articles` updates prevent race conditions, while `PublishingHooks::on_transition_post_status()` runs outside `is_admin()` to sync native WP-Cron (`publish_future_post`) or manual editor transitions into `adab_articles` and `adab_publication_events`. No article is ever deleted when publishing or scheduling fails.
- **Production WP-Cron Note**: Because native scheduled posts rely on WP-Cron firing `publish_future_post`, production sites setting `DISABLE_WP_CRON = true` should configure a server System Cron calling `wp-cron.php?doing_wp_cron` (or `wp cron event run --due-now`) on a 1–5 minute interval. `PublishingPage` displays an advisory banner whenever `DISABLE_WP_CRON` is enabled or scheduled posts become overdue.
