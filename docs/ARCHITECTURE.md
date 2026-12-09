# ArchonDigital AutoBlog — Architecture (Stages 1 & 2)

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
│   │   ├── Installer.php        Schema v1 (10 tables) & v2 DDL via dbDelta() (InnoDB enforced)
│   │   └── MigrationManager.php Ordered, version-guarded, idempotent migrations (TARGET_VERSION = 2)
│   ├── Security/
│   │   ├── Capabilities.php     4 plugin capabilities, administrator grant
│   │   ├── SecretManager.php    AEAD encryption primitive (Sodium/OpenSSL)
│   │   ├── SecretUnavailableException.php
│   │   └── SecretDecryptionException.php
│   ├── Features/
│   │   └── FeatureManager.php   Central Free/Premium entitlement registry
│   ├── Providers/
│   │   ├── ProviderInterface.php        BYOK provider adapter contract
│   │   ├── ProviderException.php        Secret-safe configuration/API exception
│   │   ├── ConnectionTestResult.php     Immutable connection test result DTO
│   │   ├── HttpTransport.php            Hardened wp_safe_remote_get() wrapper (redirection=0, sslverify=true)
│   │   ├── GeminiProvider.php           Google Gemini adapter (header auth, metadata test)
│   │   ├── OpenAiProvider.php           OpenAI adapter (Bearer auth, metadata test)
│   │   ├── ProviderRegistry.php         Registry for supported providers
│   │   └── ProviderConfigRepository.php Encrypted CRUD + atomic single-active-provider consistency
│   ├── Usage/
│   │   └── UsageLogger.php      Usage & connection-test logger to `adab_usage_logs` (SQL NULL safe)
│   ├── Admin/
│   │   ├── Admin.php            Menu, submenu, assets, capability + nonce guarded admin-post endpoints
│   │   ├── Dashboard.php        Foundation & provider summary dashboard
│   │   └── ProvidersPage.php    BYOK provider settings, server-side connection test, recent test history
│   └── Logging/
│       └── Logger.php           Structured logger with secret redaction
├── assets/
│   ├── css/admin.css            Dashboard & Providers styles (scoped under .adab-wrap)
│   └── js/admin.js              Double-submit guard & custom model field toggle
├── languages/                   Text domain target (archondigital-autoblog)
├── docs/                        Technical documentation
└── tests/
    ├── bootstrap.php            CLI WordPress bootstrap for tests
    ├── run.php                  Standalone test runner + capability/nonce probes
    └── unit/                    Suites 01–11
```

Namespaces map 1:1 to folders via the autoloader (`ArchonDigital\AutoBlog\`). No Composer runtime dependencies are used.

## Lifecycle

| Event | Behavior |
|---|---|
| Load | Autoloader registered; version guards (PHP ≥ 8.2, WP ≥ 6.8) fail soft with an admin notice. No DB work on page load. |
| Activation | Capabilities granted to administrator; pending migrations run (v1 → v2). Failure is logged, never fatal. |
| Deactivation | Log entry only. Tables, options, capabilities untouched. |
| Uninstall | No-op. All data preserved by design. |

## Migrations

Schema version is stored in the `adab_schema_version` option, separately from the plugin version (`ADAB_VERSION`). `MigrationManager::run_pending()` executes ordered migration callables:
- **v1**: Creates all 10 tables via `dbDelta()` and enforces InnoDB.
- **v2**: Adds `model VARCHAR(128) NULL` and `KEY idx_usage_model_created (model, created_at)` to `adab_usage_logs` via `dbDelta()`, leaving the other nine tables and all existing Stage 1 rows intact.

Any failure leaves the stored version unchanged so the next activation or dashboard diagnostics re-check retries safely.

## Stage 2 BYOK Provider Architecture

Stage 2 introduces server-side BYOK configuration and connection verification for **Google Gemini** (`gemini-3.8-flash` default, `gemini-3.5-flash-lite` preset) and **OpenAI** (`gpt-6.2-sol` default, `gpt-6.2-astra` preset):
- Both providers store independent configurations and encrypted keys in `adab_provider_configs`, while an advisory MySQL lock + InnoDB transaction guarantees at most one row has `is_active = 1`.
- Outbound verification runs strictly from WordPress PHP via `HttpTransport` (`wp_safe_remote_get`, `redirection => 0`, `sslverify => true`, timeout bounded to `5..30s`, `0` retries) and verifies **credentials and model metadata access only** (not generation, billing, or quota).
- Content generation, Tavily research, image generation, scheduling, bulk batches, and fallback providers remain deferred to later stages.
