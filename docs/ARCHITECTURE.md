# ArchonDigital AutoBlog — Architecture (Stages 1–7)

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
│   │   └── Activator.php        Activation: capabilities, migrations (v1→v7), & active-batch WP-Cron re-arm
│   ├── Database/
│   │   ├── Database.php         Dynamic table names (12 tables), existence checks, UTC clock
│   │   ├── Installer.php        Schema v1 (10 tables) through v7 (12 tables) DDL via dbDelta() (InnoDB enforced)
│   │   └── MigrationManager.php Ordered, version-guarded, idempotent migrations (TARGET_VERSION = 7)
│   ├── Security/
│   │   ├── Capabilities.php     4 plugin capabilities, administrator grant
│   │   ├── SecretManager.php    AEAD encryption primitive (Sodium/OpenSSL)
│   │   ├── SecretUnavailableException.php
│   │   └── SecretDecryptionException.php
│   ├── Features/
│   │   └── FeatureManager.php   Central entitlement & implementation registry delegating to EntitlementResolver
│   ├── License/
│   │   ├── Contracts/
│   │   │   └── LicenseProviderInterface.php Normalized provider contract (Freemius / ArchonDigital / doubles)
│   │   ├── LicenseStatus.php    Canonical statuses, plan types, provider IDs, and error categories
│   │   ├── LicenseRepository.php Non-secret license metadata persistence (`adab_license_state`, autoload=false)
│   │   ├── EntitlementResolver.php Single source of truth for fail-closed license/trial entitlement resolution
│   │   └── LicenseManager.php   Provider lifecycle coordinator (`activate`, `validate`, `deactivate`, `refresh_status`)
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
│   ├── SEO/
│   │   ├── SEOCheckResult.php           Deterministic check DTO (`pass`, `warning`, `fail`, `not_applicable`, critical-failure flag)
│   │   ├── SEOAnalysisRequest.php       Validated immutable Stage 7 request DTO (1 MiB ceiling, `id`/`en`, `post`/`page`, execution token)
│   │   ├── SEOAnalysisResult.php        Immutable Stage 7 report DTO (`ANALYSIS_VERSION = '1.0'`, explicit non-ranking-guarantee disclaimer)
│   │   ├── SEOAnalyzer.php              12 deterministic on-page/structural/linking checks (0 AI calls; never rewards missing metadata)
│   │   ├── ReadabilityAnalyzer.php      Language-separated readability (`en_flesch_structural` vs Indonesian `id_structural` with Flesch marked `not_applicable`)
│   │   ├── ContentScorer.php            Normalized weighted scorer (35/20/20/15/10), unavailable-category exclusion, & independent critical failures
│   │   ├── InternalLinkCandidate.php    Bounded internal link suggestion DTO (suggestion-only)
│   │   ├── InternalLinkAnalyzer.php     Same-site `publish`-only post/page matcher (max 150 DB scan, max 20 results, self/already-linked exclusion)
│   │   ├── SEOProviderInterface.php     Contract for external SEO plugin metadata adapters
│   │   ├── YoastSEOAdapter.php          Yoast SEO read/write adapter (`_yoast_wpseo_*`, explicit overwrite confirmation)
│   │   ├── RankMathAdapter.php          Rank Math SEO read/write adapter (`rank_math_*`, explicit overwrite confirmation)
│   │   ├── RecommendationEngine.php     Deterministic prioritized recommendations + optional Premium AI recommendations (prompt-isolated JSON schema, secret scrubbed)
│   │   ├── SEOAnalysisRepository.php    Immutable `adab_seo_analyses` snapshot persistence, `SHA-256` `content_hash`, & execution-token dedupe
│   │   ├── SEOHistoryRepository.php     Paginated `adab_seo_analyses` history (20/page) with `LEFT JOIN` deleted-post graceful fallback
│   │   └── SEOService.php               Stage 7 orchestrator (Free vs Premium gating, cross-user ownership checks, ambiguity refusal, hash staleness check)
│   ├── Usage/
│   │   └── UsageLogger.php      Usage & connection-test logger to `adab_usage_logs` (SQL NULL safe, bulk `job_id` attribution, `seo_recommendation` operation)
│   ├── Admin/
│   │   ├── Admin.php            Menu, submenus (incl. `Bulk Generate`, `Publishing & Scheduling`, & `SEO Intelligence`), assets, capability + nonce guarded admin-post & AJAX endpoints, Edit Draft meta box
│   │   ├── Dashboard.php        Foundation, LLM provider, Web Research (Stage 4), Bulk Generation (Stage 5), Publishing & Scheduling (Stage 6), & SEO Intelligence (Stage 7) summary cards
│   │   ├── ProvidersPage.php    Isolated LLM & Web Research (Tavily) BYOK settings, server-side connection tests, recent usage
│   │   ├── GeneratePage.php     Single-article generation form (AI-Only / Web Research), safe Draft preview with Research Sources Used & `Analyze SEO` shortcut
│   │   ├── BulkPage.php         Stage 5 Bulk Generate screen (Premium gate, preflight/`DISABLE_WP_CRON` notices, batch creation, live progress monitor, paginated jobs & manual `Analyze SEO` link)
│   │   ├── PublishingPage.php   Stage 6 Publishing & Scheduling screen (Single Article + Quality Gate + non-blocking Stage 7 SEO summary, Bulk Scheduled Publishing + Preview, Settings, Audit Log)
│   │   └── SEOPage.php          Stage 7 SEO Optimization & Content Intelligence screen (analysis runner, score/critical failures, readability, recommendations, safe Yoast/Rank Math apply, internal links, history, & integration settings)
│   └── Logging/
│       └── Logger.php           Structured logger with secret redaction
├── assets/
│   ├── css/admin.css            Dashboard, Providers, Generate, Bulk Generation, Publishing, & SEO Intelligence styles (scoped under .adab-wrap)
│   └── js/admin.js              Double-submit guards (incl. Stage 6 & Stage 7 forms), custom model/Web Research toggles, & single-flight AJAX bulk monitor
├── languages/                   Text domain target (archondigital-autoblog)
├── docs/                        Technical documentation
└── tests/
    ├── bootstrap.php            CLI WordPress bootstrap for tests
    ├── run.php                  Standalone test runner + capability/nonce probes
    └── unit/                    Suites 01–17
```

Namespaces map 1:1 to folders via the autoloader (`ArchonDigital\AutoBlog\`). No Composer or Node.js runtime dependencies are used.

## Lifecycle

| Event | Behavior |
|---|---|
| Load | Autoloader registered; version guards (PHP ≥ 8.2, WP ≥ 6.8) fail soft with an admin notice. No DB work on page load. |
| Activation | Capabilities granted to administrator; pending migrations run (`v1 → v7`); active batches re-armed on WP-Cron unless `DISABLE_WP_CRON` is enabled. Failure is logged, never fatal. |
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
- **v7**: Creates `adab_seo_analyses` snapshot table (`post_id`, `user_id`, `analysis_version`, `content_hash`, `overall_score`, `status`, `results_json`, `recommendations_json`, `created_at` and 3 indexes) via `dbDelta()`, keeping all Stage 1–6 data intact.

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
- **Deferred beyond Stage 7**: AI image retrieval/generation (`image_retrieval`), licensing server, and AdSense optimization (`adsense_optimization`) remain `implemented: false` in `FeatureManager`.

## Stage 7 SEO Optimization & Content Intelligence

Stage 7 adds deterministic on-page SEO evaluation, language-aware readability analysis, normalized scoring, safe Yoast/Rank Math metadata writeback, internal link discovery, optional AI recommendations, and analysis snapshot history — while keeping Stages 1–6 untouched (manual Draft generation remains default, bulk jobs do NOT trigger automatic per-job SEO checks, and Stage 7 never auto-publishes or auto-rewrites post content):
- **Free vs Premium Feature Matrix (`FeatureManager`)**:
  - **Free**: `basic_seo_analysis`, `readability_analysis`, `content_quality_score`, `seo_metadata_integration` (works live across Draft/Scheduled/Published `post` & `page` items without storing DB history).
  - **Premium**: `ai_seo_recommendations` (optional advisory recommendations using existing BYOK `ProviderConfigRepository` + `TextGenerationInterface`), `advanced_internal_linking` (max 20 published candidates), and `seo_analysis_history` (immutable `adab_seo_analyses` snapshots; downgrading to Free locks history access without deleting existing rows).
- **Deterministic SEO & Language-Separated Readability**: `SEOAnalyzer` executes 12 deterministic checks (rewarding natural structure without forcing exact keyword repetition in every heading, failing keyword stuffing, marking `image_alt_attributes` as `not_applicable` when `<img>` count is 0, and never passing missing SEO metadata). `ReadabilityAnalyzer` strictly separates `'en'` (`en_flesch_structural` with English Flesch Reading Ease computed for `>= 20` words) from `'id'` (`id_structural`, marking English Flesch explicitly `not_applicable`).
- **Normalized Weighted Scoring (`ContentScorer`)**: Weights `on_page_seo` (`35`), `content_structure` (`20`), `readability` (`20`), `content_completeness` (`15`), and `internal_linking` (`10`), excludes `unavailable` categories from the denominator, classifies `90+` (`Excellent`), `75+` (`Good`), `60+` (`Needs Improvement`), `<60` (`Poor`), and surfaces `critical_failures` independently of overall numerical score alongside an explicit non-ranking-guarantee disclaimer.
- **Safe SEO Plugin Integration & Prompt-Isolated AI**: `YoastSEOAdapter` and `RankMathAdapter` refuse to guess when both plugins are active (`resolved_target = 'ambiguous'`), refuse silent overwrite of non-empty metadata without explicit `confirm_overwrite`, and reject stale applies via `SHA-256` `content_hash`. `RecommendationEngine` runs AI calls outside any DB TX (`0` retries), wraps article snippets in `<article_data type="untrusted_data">`, enforces a strict JSON schema (`<= 10` items, tags & secrets scrubbed), and degrades safely so AI errors never affect deterministic scores.

## Stage 8A License Core & Entitlement Refactor

Stage 8A introduces the foundational License Core and removes production edition bypasses (`ADAB_EDITION`, `adab_edition` filter, raw `'premium'` string constructor overrides, and public in-memory `from_state()` factories):
- **Provider Contract (`LicenseProviderInterface`)**: Defines a normalized interface (`id`, `label`, `activate`, `validate`, `deactivate`, `get_status`) distinguishing transport/provider failures (`network_error`, `provider_unavailable`, `invalid_response`) from explicit license rejections (`invalid_license`, `expired_license`, `revoked_license`, `suspended_license`). Live Freemius SDK, ArchonDigital License Server HTTP APIs, payments, and webhooks remain out of scope for Stage 8A.
- **Secret- & Fingerprint-Free Storage (`LicenseRepository`)**: Persists only normalized metadata (`adab_license_state` option, `autoload = false`, masked `key_hint`, UTC timestamps, strict boolean `server_issued`, and raw-vs-valid `entitlements`) while unconditionally stripping plaintext `license_key`, `key_fingerprint`, `fingerprint`, and secret fields. Schema remains at v7 (`MigrationManager::TARGET_VERSION = 7`, 12 InnoDB tables).
- **Fail-Closed Resolution (`EntitlementResolver` + `FeatureManager`)**: `FeatureManager::entitled()` delegates strictly to `EntitlementResolver`, enforcing `feature_available = entitled && implemented`. Runtime execution resolves exclusively via `from_repository()`; test fixtures (`for_testing()`, `for_testing_with_repository()`) require CLI `ADAB_RUNNING_TESTS === true`. Absent (`null`) entitlement maps follow explicit validated plan `grant_all_premium` policy, empty (`[]`) maps grant zero Premium features, and partial-valid/malformed maps reject wholesale to Free. Trials require strict boolean `server_issued === true`, valid `trial_started_at < expires_at`, exact duration `=== 30 days` (`2592000` seconds), and future `expires_at`. Global (`freemius`) and local (`archondigital`) plan maps are validated independently without assuming identical slugs.
