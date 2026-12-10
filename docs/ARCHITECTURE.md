# ArchonDigital AutoBlog — Architecture (Stages 1–4)

## Directory structure

```
archondigital-autoblog/
├── archondigital-autoblog.php   Plugin header, constants, hook registration
├── uninstall.php                Preserves all data (no-op by design)
├── readme.txt                   WordPress.org-style readme
├── includes/
│   ├── Autoloader.php           PSR-4-style loader: ArchonDigital\AutoBlog\ → includes/
│   ├── Core/
│   │   ├── Plugin.php           Hook registration; deactivation preserves data
│   │   └── Activator.php        Activation: capabilities + migrations
│   ├── Database/
│   │   ├── Database.php         Dynamic table names, existence checks, UTC clock
│   │   ├── Installer.php        Schema v1 (10 tables), v2, v3, & v4 DDL via dbDelta() (InnoDB enforced)
│   │   └── MigrationManager.php Ordered, version-guarded, idempotent migrations (TARGET_VERSION = 4)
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
│   │   ├── ArticleRepository.php        WP Draft creation (`_adab_generation_token`, `_adab_primary_keyword`, `_adab_research_mode`), atomic InnoDB tx (`keywords`, `articles`, `article_versions`, `research_sources`), orphan recovery
│   │   └── GenerationService.php        Advisory lock, Premium gate for `web_research`, preflight, Tavily→Prompt→LLM→Save orchestration, single Tavily usage log
│   ├── Usage/
│   │   └── UsageLogger.php      Usage & connection-test logger to `adab_usage_logs` (SQL NULL safe)
│   ├── Admin/
│   │   ├── Admin.php            Menu, submenus, assets, capability + nonce guarded admin-post endpoints (LLM + Research + Generate), Edit Draft meta box
│   │   ├── Dashboard.php        Foundation, LLM provider, & Web Research (Stage 4) summary cards
│   │   ├── ProvidersPage.php    Isolated LLM & Web Research (Tavily) BYOK settings, server-side connection tests, recent usage
│   │   └── GeneratePage.php     Single-article generation form (AI-Only / Web Research), safe Draft preview with Research Sources Used
│   └── Logging/
│       └── Logger.php           Structured logger with secret redaction
├── assets/
│   ├── css/admin.css            Dashboard, Providers, & Generate styles (scoped under .adab-wrap)
│   └── js/admin.js              Double-submit guard, custom model toggle, & Web Research options toggle
├── languages/                   Text domain target (archondigital-autoblog)
├── docs/                        Technical documentation
└── tests/
    ├── bootstrap.php            CLI WordPress bootstrap for tests
    ├── run.php                  Standalone test runner + capability/nonce probes
    └── unit/                    Suites 01–13
```

Namespaces map 1:1 to folders via the autoloader (`ArchonDigital\AutoBlog\`). No Composer or Node.js runtime dependencies are used.

## Lifecycle

| Event | Behavior |
|---|---|
| Load | Autoloader registered; version guards (PHP ≥ 8.2, WP ≥ 6.8) fail soft with an admin notice. No DB work on page load. |
| Activation | Capabilities granted to administrator; pending migrations run (`v1 → v4`). Failure is logged, never fatal. |
| Deactivation | Log entry only. Tables, options, capabilities untouched. |
| Uninstall | No-op. All data preserved by design. |

## Migrations

Schema version is stored in the `adab_schema_version` option, separately from the plugin version (`ADAB_VERSION`). `MigrationManager::run_pending()` executes ordered migration callables:
- **v1**: Creates all 10 tables via `dbDelta()` and enforces InnoDB.
- **v2**: Adds `model VARCHAR(128) NULL` and `KEY idx_usage_model_created (model, created_at)` to `adab_usage_logs` via `dbDelta()`, leaving the other nine tables and all existing Stage 1 rows intact.
- **v3**: Adds `idempotency_key VARCHAR(64) NULL` and `UNIQUE KEY uq_articles_idempotency (idempotency_key)` to `adab_articles` via `dbDelta()`, keeping all other tables intact.
- **v4**: Upgrades `adab_research_sources` (`article_id BIGINT UNSIGNED NULL`, `provider`, `research_token`, `extracted_content`, `published_date`, `fetched_at`, `UNIQUE uq_source_per_session (research_token, url_hash)`, and lookup indexes) via `dbDelta()`, keeping existing data intact.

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
- **Deferred beyond Stage 4**: Bulk generation, queue/batch execution, scheduler/auto-publish, licensing server, AI image retrieval/generation, and AdSense optimization remain `implemented: false` in `FeatureManager`.
