# ArchonDigital AutoBlog — Architecture (Stages 1–3)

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
│   │   ├── Installer.php        Schema v1 (10 tables), v2, & v3 DDL via dbDelta() (InnoDB enforced)
│   │   └── MigrationManager.php Ordered, version-guarded, idempotent migrations (TARGET_VERSION = 3)
│   ├── Security/
│   │   ├── Capabilities.php     4 plugin capabilities, administrator grant
│   │   ├── SecretManager.php    AEAD encryption primitive (Sodium/OpenSSL)
│   │   ├── SecretUnavailableException.php
│   │   └── SecretDecryptionException.php
│   ├── Features/
│   │   └── FeatureManager.php   Central Free/Premium entitlement registry
│   ├── Providers/
│   │   ├── ProviderInterface.php        BYOK provider adapter contract
│   │   ├── TextGenerationInterface.php  Structured text generation contract (Stage 3)
│   │   ├── ProviderException.php        Secret-safe configuration/API exception
│   │   ├── ConnectionTestResult.php     Immutable connection test result DTO
│   │   ├── GenerationResult.php         Immutable text generation result DTO (Stage 3)
│   │   ├── HttpTransport.php            Hardened GET (5–30s) & JSON POST (5–120s) wrapper (redirection=0, sslverify=true)
│   │   ├── GeminiProvider.php           Google Gemini adapter (header auth, metadata test, :generateContent)
│   │   ├── OpenAiProvider.php           OpenAI adapter (Bearer auth, metadata test, /v1/responses)
│   │   ├── ProviderRegistry.php         Registry for supported providers
│   │   └── ProviderConfigRepository.php Encrypted CRUD + atomic single-active-provider consistency
│   ├── Generation/
│   │   ├── GenerationRequest.php        Validated immutable Stage 3 input DTO + Primary Keyword (2–120 chars) + 64-hex token
│   │   ├── PromptBuilder.php            Separated system/user prompt + 7-field JSON Schema + WP categories + keyword focus
│   │   ├── ArticleValidator.php         JSON validation, <h1>→<h2> demotion, wp_kses_post(), category/tag validation + fallbacks
│   │   ├── ArticleRepository.php        WP Draft creation (`_adab_generation_token`, `_adab_primary_keyword`) + taxonomy assignment + recovery
│   │   └── GenerationService.php        Advisory lock, one-time token consumption, 0-retry generation, usage logging
│   ├── Usage/
│   │   └── UsageLogger.php      Usage & connection-test logger to `adab_usage_logs` (SQL NULL safe)
│   ├── Admin/
│   │   ├── Admin.php            Menu, submenus, assets, capability + nonce guarded admin-post endpoints
│   │   ├── Dashboard.php        Foundation & provider summary dashboard
│   │   ├── ProvidersPage.php    BYOK provider settings, server-side connection test, recent test history
│   │   └── GeneratePage.php     Single-article generation form, safe Draft preview, recent drafts list
│   └── Logging/
│       └── Logger.php           Structured logger with secret redaction
├── assets/
│   ├── css/admin.css            Dashboard, Providers, & Generate styles (scoped under .adab-wrap)
│   └── js/admin.js              Double-submit guard & custom model field toggle
├── languages/                   Text domain target (archondigital-autoblog)
├── docs/                        Technical documentation
└── tests/
    ├── bootstrap.php            CLI WordPress bootstrap for tests
    ├── run.php                  Standalone test runner + capability/nonce probes
    └── unit/                    Suites 01–12
```

Namespaces map 1:1 to folders via the autoloader (`ArchonDigital\AutoBlog\`). No Composer runtime dependencies are used.

## Lifecycle

| Event | Behavior |
|---|---|
| Load | Autoloader registered; version guards (PHP ≥ 8.2, WP ≥ 6.8) fail soft with an admin notice. No DB work on page load. |
| Activation | Capabilities granted to administrator; pending migrations run (v1 → v3). Failure is logged, never fatal. |
| Deactivation | Log entry only. Tables, options, capabilities untouched. |
| Uninstall | No-op. All data preserved by design. |

## Migrations

Schema version is stored in the `adab_schema_version` option, separately from the plugin version (`ADAB_VERSION`). `MigrationManager::run_pending()` executes ordered migration callables:
- **v1**: Creates all 10 tables via `dbDelta()` and enforces InnoDB.
- **v2**: Adds `model VARCHAR(128) NULL` and `KEY idx_usage_model_created (model, created_at)` to `adab_usage_logs` via `dbDelta()`, leaving the other nine tables and all existing Stage 1 rows intact.
- **v3**: Adds `idempotency_key VARCHAR(64) NULL` and `UNIQUE KEY uq_articles_idempotency (idempotency_key)` to `adab_articles` via `dbDelta()`, keeping all other tables intact.

Any failure leaves the stored version unchanged so the next activation or dashboard diagnostics re-check retries safely.

## Stage 2 BYOK Provider Architecture

Stage 2 introduces server-side BYOK configuration and connection verification for **Google Gemini** (`gemini-3.8-flash` default, `gemini-3.5-flash-lite` preset) and **OpenAI** (`gpt-6.2-sol` default, `gpt-6.2-astra` preset):
- Both providers store independent configurations and encrypted keys in `adab_provider_configs`, while an advisory MySQL lock + InnoDB transaction guarantees at most one row has `is_active = 1`.
- Outbound verification runs strictly from WordPress PHP via `HttpTransport` (`wp_safe_remote_get`, `redirection => 0`, `sslverify => true`, timeout bounded to `5..30s`, `0` retries) and verifies **credentials and model metadata access only** (not generation, billing, or quota).

## Stage 3 AI Article Generation Engine (Single WordPress Draft)

Stage 3 adds single-article generation backed by the active BYOK provider (no automatic provider/model fallback, `0` automatic retries):
- **Structured JSON generation**: `GeminiProvider::generate()` (`POST :generateContent` with `systemInstruction`, `responseMimeType: application/json`, `responseJsonSchema`, and `thought`-part filtering) and `OpenAiProvider::generate()` (`POST /v1/responses` with `instructions`, `input`, `text.format` `json_schema` `strict: true`, no `temperature`, and multi-item `output` parsing).
- **WordPress Draft integrity**: `ArticleRepository::save_with_wp_draft()` creates a WordPress post with `post_status = 'draft'` and `_adab_generation_token` embedded at `wp_insert_post()` time, followed by an InnoDB transaction for `adab_articles` + `adab_article_versions` v1. Failure in plugin persistence triggers `ROLLBACK` and compensating `wp_delete_post($post_id, true)`. Cross-table atomicity between WordPress core tables and plugin tables is never claimed; orphan drafts with `_adab_generation_token` are recoverable locally without re-calling the AI provider.
- **Deferred beyond Stage 3**: Bulk generation, web/Tavily research, scheduler/auto-publish, licensing server, AI image generation, and AdSense injection remain `implemented: false` in `FeatureManager`.
