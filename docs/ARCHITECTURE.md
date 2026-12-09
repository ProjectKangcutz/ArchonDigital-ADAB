# ArchonDigital AutoBlog — Architecture (Tahap 1)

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
│   │   ├── Installer.php        Schema v1 DDL via dbDelta() (InnoDB enforced)
│   │   └── MigrationManager.php Ordered, version-guarded, idempotent migrations
│   ├── Security/
│   │   ├── Capabilities.php     4 plugin capabilities, administrator grant
│   │   └── SecretManager.php    AEAD encryption primitive (Sodium/OpenSSL)
│   ├── Features/
│   │   └── FeatureManager.php   Central Free/Premium entitlement registry
│   ├── Admin/
│   │   ├── Admin.php            Menu, assets, nonce-guarded diagnostics endpoint
│   │   └── Dashboard.php        Foundation status dashboard
│   └── Logging/
│       └── Logger.php           Structured logger with secret redaction
├── assets/
│   ├── css/admin.css            Dashboard styles (scoped, brand colors)
│   └── js/admin.js              Diagnostics double-submit guard
├── languages/                   Text domain target (archondigital-autoblog)
├── docs/                        This documentation
└── tests/
    ├── bootstrap.php            CLI WordPress bootstrap for tests
    ├── run.php                  Standalone test runner + nonce probes
    └── unit/                    Suites 01–10
```

Namespaces map 1:1 to folders via the autoloader; no additional files were
needed beyond the specified structure (docs/ holds the §M documentation).

## Lifecycle

| Event | Behavior |
|---|---|
| Load | Autoloader registered; version guards (PHP ≥ 8.2, WP ≥ 6.8) fail soft with an admin notice. No DB work on page load. |
| Activation | Capabilities granted to administrator; pending migrations run. Failure is logged, never fatal. |
| Deactivation | Log entry only. Tables, options, capabilities untouched. |
| Uninstall | No-op. All data preserved by design. |

## Migrations

Schema version is stored in the `adab_schema_version` option, separately
from the plugin version (`ADAB_VERSION`). `MigrationManager::run_pending()`
executes ordered migration callables (v1 = create all 10 tables via
dbDelta), verifies all tables exist, and only then advances the stored
version. Any failure leaves the version unchanged so the next activation
or dashboard diagnostics re-check retries safely. Migrations never drop
data; re-running them is a no-op (verified in tests).

The dashboard diagnostics action (capability + nonce) re-runs pending
migrations on demand — the only post-activation trigger in Stage 1.
