# ArchonDigital AutoBlog — Database Schema v3

All tables: InnoDB, WordPress charset/collation (`$wpdb->get_charset_collate()`),
physical names built from the active prefix (`{$prefix}adab_<name>` — never
hardcoded), `BIGINT UNSIGNED AUTO_INCREMENT` primary keys, no foreign keys
(relations are application-managed), timestamps `DATETIME NOT NULL` assigned
by the application in UTC (`current_time('mysql', true)`).

## Tables

### adab_keywords
| Column | Type | Notes |
|---|---|---|
| keyword | VARCHAR(255) NOT NULL | Display text (normalized by app) |
| keyword_hash | CHAR(64) NOT NULL | SHA-256 of normalized keyword; UNIQUE `uq_keywords_hash` |
| language | VARCHAR(16) NOT NULL DEFAULT 'en' | |
| status | VARCHAR(32) NOT NULL DEFAULT 'new' | App-validated |
| intent, volume, difficulty | VARCHAR(32) NULL / BIGINT UNSIGNED NULL / TINYINT UNSIGNED NULL | Metrics; NULL = unknown |
| created_at, updated_at | DATETIME NOT NULL | App-assigned UTC |

Indexes: `idx_keywords_status`, `idx_keywords_created`.

### adab_jobs
| Column | Type | Notes |
|---|---|---|
| batch_id, keyword_id | BIGINT UNSIGNED NULL | Optional parents |
| idempotency_key | VARCHAR(191) NOT NULL | **UNIQUE `uq_jobs_idempotency_key`** — see policy below |
| status | VARCHAR(32) NOT NULL DEFAULT 'queued' | App-validated |
| priority | INT NOT NULL DEFAULT 0 | Higher = sooner (app policy) |
| attempts / max_attempts | INT UNSIGNED NOT NULL DEFAULT 0 / 3 | |
| last_error | TEXT NULL | Sanitized by app; never secrets |
| scheduled_at, started_at, finished_at | DATETIME NULL | Lifecycle stamps |
| created_at, updated_at | DATETIME NOT NULL | |

Indexes: `idx_jobs_status_priority (status, priority)`, `idx_jobs_batch`,
`idx_jobs_keyword`, `idx_jobs_scheduled`.

**Idempotency policy (critical decision).** A nullable UNIQUE column would
NOT enforce idempotency: MySQL and MariaDB both permit unlimited NULLs in a
UNIQUE index, so jobs inserted without keys would never collide. Therefore
`idempotency_key` is `NOT NULL` + `UNIQUE`: the database guarantees at most
one row per key. The application layer MUST additionally reject empty
strings and build scope-unique keys (e.g. SHA-256 of
`batch_id|keyword_id|provider|...` or a UUID). Verified in tests: NULL
insert fails with "cannot be null"; duplicate keys fail on the UNIQUE index;
a second empty-string key also collides.

### adab_batches
name VARCHAR(191); status VARCHAR(32) DEFAULT 'pending'; total/completed/
failed_jobs INT UNSIGNED DEFAULT 0; settings_json LONGTEXT NULL (app-encoded
JSON). Indexes: `idx_batches_status`, `idx_batches_created`.

### adab_articles
job_id, keyword_id NULL; idempotency_key VARCHAR(64) NULL *(added in schema v3)*
with `UNIQUE KEY uq_articles_idempotency (idempotency_key)` (allows multiple
legacy/manual `NULL` rows while guaranteeing uniqueness for Stage 3+ 64-hex
submission tokens); title VARCHAR(255) NOT NULL; slug VARCHAR(191) NULL;
content LONGTEXT NULL; excerpt TEXT NULL; status VARCHAR(32) DEFAULT 'draft';
public_post_id BIGINT UNSIGNED NULL (Stage 3 sets linked WordPress `draft` post ID);
seo_title VARCHAR(255) NULL; seo_description VARCHAR(512) NULL.
Indexes: job, keyword, status, public_post, `uq_articles_idempotency`.

### adab_article_versions
article_id BIGINT UNSIGNED NOT NULL; version_number INT UNSIGNED NOT NULL;
title/content/change_note NULL; created_by BIGINT UNSIGNED NULL (WP user).
UNIQUE `uq_article_version (article_id, version_number)` — one row per version.

### adab_research_sources
article_id NOT NULL; job_id NULL (traceability); url_hash CHAR(64) NOT NULL
(SHA-256 of normalized URL); source_url TEXT NOT NULL; title/snippet/domain;
relevance_score DECIMAL(5,4) NULL. UNIQUE `uq_source_per_article
(article_id, url_hash)` — same source cannot attach twice to one article.

### adab_provider_configs
provider VARCHAR(64) NOT NULL; name VARCHAR(128) DEFAULT 'default';
UNIQUE `uq_provider_name (provider, name)`.
Secret fields (ciphertext only, populated in Stage 2):
`encrypted_key TEXT NULL`, `key_alg VARCHAR(64) NULL`
(`sodium-xchacha20poly1305-ietf` | `openssl-aes-256-gcm`),
`key_nonce VARCHAR(64) NULL` (base64), `key_tag VARCHAR(64) NULL` (base64,
OpenSSL only; Sodium embeds the tag), `key_version INT UNSIGNED DEFAULT 1`
(master-key generation for rotation). `settings_json LONGTEXT NULL` holds
NON-secret settings only (`model`, `timeout_seconds`). `is_active TINYINT DEFAULT 0`
(at most one row has `is_active = 1`, enforced server-side via advisory lock + InnoDB transaction).

### adab_usage_logs
provider VARCHAR(64); model VARCHAR(128) NULL *(added in schema v2)*;
job_id/article_id NULL; operation VARCHAR(64);
tokens_in/out INT UNSIGNED NULL; units/cost_usd DECIMAL(12,6) NULL;
duration_ms INT UNSIGNED NULL; status VARCHAR(32) DEFAULT 'success'.
Indexes: `idx_usage_provider_created (provider, created_at)`,
`idx_usage_model_created (model, created_at)` *(added in schema v2)*,
`idx_usage_job (job_id)`.
Stage 2 `connection_test` rows omit `tokens_in`, `tokens_out`, `cost_usd`,
`job_id`, and `article_id` so MySQL stores `NULL` rather than fabricated zero metrics.
Stage 3 `article_generation` rows store actual provider `tokens_in` / `tokens_out`
when reported by the API (otherwise SQL `NULL`) and always keep `cost_usd = NULL`.

### adab_logs
level VARCHAR(16) (debug|info|warning|error); context VARCHAR(64);
message TEXT; context_data LONGTEXT NULL (JSON, secret-scrubbed by Logger);
user_id BIGINT UNSIGNED NULL. Indexes: `(level, created_at)`,
`(context, created_at)`.

### adab_templates
name VARCHAR(191); slug VARCHAR(191) UNIQUE `uq_template_slug`;
prompt_template LONGTEXT NOT NULL; variables_json LONGTEXT NULL;
is_default TINYINT DEFAULT 0.

## Schema design rules applied

- **No ENUM columns.** Status-like columns are VARCHAR + app validation;
  ENUM changes via dbDelta are brittle across MySQL/MariaDB versions.
- **Indexed VARCHAR ≤ 191 chars** (×4 bytes utf8mb4 = 764 ≤ the classic
  767-byte index limit), safe on every supported build.
- **Long-text dedupe via CHAR(64) SHA-256 hashes** + UNIQUE (keyword, URL).
- **No JSON column type** — opaque JSON is stored in LONGTEXT (`*_json`)
  because MariaDB treats JSON as a LONGTEXT alias and dbDelta comparison
  loops on type-alias columns.
- **Application-assigned UTC timestamps** (no DB-generated defaults) so UTC
  semantics are explicit and identical on MySQL 8 / MariaDB 10.6.
- **dbDelta-compatible DDL**: verified empirically — a second install run
  produces zero dbDelta messages and preserves all rows.
- **Compatibility scope**: DDL avoids MySQL-8-only syntax (no expression
  indexes, no CHECK constraints in DDL, no functional key parts). Local
  verification was on MySQL 8.4; MariaDB 10.6 was not available to test
  (see docs/TESTING.md).
