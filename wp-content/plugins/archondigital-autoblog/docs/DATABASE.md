# ArchonDigital AutoBlog — Database Schema v7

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

### adab_jobs *(upgraded in schema v5)*
| Column | Type | Notes |
|---|---|---|
| batch_id, keyword_id, article_id | BIGINT UNSIGNED NULL | Parent batch, keyword, & finalized `adab_articles.id` (`article_id` added in v5) |
| idempotency_key | VARCHAR(191) NOT NULL | **UNIQUE `uq_jobs_idempotency_key`** (`sha256('adab_job_v5\|' . $batch_id . '\|' . $keyword_hash)`) |
| status | VARCHAR(32) NOT NULL DEFAULT 'queued' | `queued`, `processing`, `completed`, `failed`, `cancelled`, `quarantined` |
| priority | INT NOT NULL DEFAULT 0 | Higher = sooner (app policy) |
| attempts / max_attempts | INT UNSIGNED NOT NULL DEFAULT 0 / 3 | Stage 5 bulk jobs initialize `max_attempts = 1` (0 automatic retries) |
| locked_by / locked_at | VARCHAR(64) NULL / DATETIME NULL | Worker lease identity & UTC claim stamp *(added in v5)* |
| error_code / last_error | VARCHAR(64) NULL / TEXT NULL | Structured error code *(v5)* & secret-sanitized failure text |
| payload_json | LONGTEXT NULL | Validated job settings & primary keyword snapshot *(added in v5)* |
| scheduled_at, started_at, finished_at | DATETIME NULL | Lifecycle stamps |
| created_at, updated_at | DATETIME NOT NULL | App-assigned UTC |

Indexes: `idx_jobs_status_priority (status, priority)`, `idx_jobs_batch (batch_id)`,
`idx_jobs_keyword (keyword_id)`, `idx_jobs_scheduled (scheduled_at)`,
`idx_jobs_batch_status (batch_id, status, priority, id)` *(v5)*,
`idx_jobs_lock (status, locked_at)` *(v5)*, `idx_jobs_article (article_id)` *(v5)*.

**Idempotency policy (critical decision).** A nullable UNIQUE column would
NOT enforce idempotency: MySQL and MariaDB both permit unlimited NULLs in a
UNIQUE index, so jobs inserted without keys would never collide. Therefore
`idempotency_key` is `NOT NULL` + `UNIQUE`: the database guarantees at most
one row per key. In Stage 5 bulk batches, each job computes
`hash('sha256', 'adab_job_v5|' . $batch_id . '|' . $keyword_hash)` (64-hex),
which is also propagated to `adab_articles.idempotency_key` and WP Draft post
meta `_adab_generation_token` for Gate B / Gate C reconciliation. Verified in
tests: NULL insert fails with "cannot be null"; duplicate keys fail on the
UNIQUE index; a second empty-string key also collides.

### adab_batches *(upgraded in schema v5)*
`user_id` BIGINT UNSIGNED NOT NULL DEFAULT 0 *(v5 batch owner)*;
`name` VARCHAR(191); `status` VARCHAR(32) DEFAULT 'pending' (`pending`, `processing`,
`paused`, `cancelling`, `cancelled`, `completed`, `failed`);
`total_jobs`, `completed_jobs`, `failed_jobs`, `cancelled_jobs` *(v5)* INT UNSIGNED DEFAULT 0;
`settings_json` LONGTEXT NULL (app-encoded JSON).
Indexes: `idx_batches_status (status)`, `idx_batches_created (created_at)`,
`idx_batches_user (user_id)` *(v5)*.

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

### adab_research_sources *(upgraded in schema v4 & v5)*
| Column | Type | Notes |
|---|---|---|
| article_id | BIGINT UNSIGNED NULL | Linked `adab_articles.id`; nullable in v4+ for session-staged sources |
| job_id | BIGINT UNSIGNED NULL | Optional batch/job traceability (`idx_research_job` added in v5) |
| provider | VARCHAR(64) NOT NULL DEFAULT 'tavily' | Research provider ID (`tavily`) |
| research_token | VARCHAR(64) NULL | 64-hex generation/session correlation token |
| url_hash | CHAR(64) NOT NULL | SHA-256 of normalized canonical URL |
| source_url | TEXT NOT NULL | Validated `http`/`https` public URL (tracking params & fragments stripped) |
| title | VARCHAR(255) NULL | Plain-text sanitized title |
| snippet | TEXT NULL | Plain-text sanitized excerpt (`<= 500` chars) |
| extracted_content | LONGTEXT NULL | Reserved (`NULL` when `include_raw_content=false`) |
| domain | VARCHAR(191) NULL | Normalized hostname |
| relevance_score | DECIMAL(5,4) NULL | Clamped `0.0000..1.0000` |
| published_date | VARCHAR(64) NULL | Validated date string or `NULL` |
| fetched_at | DATETIME NULL | UTC retrieval timestamp |
| created_at | DATETIME NOT NULL | UTC insert timestamp |

Indexes: `UNIQUE uq_source_per_article (article_id, url_hash)`,
`UNIQUE uq_source_per_session (research_token, url_hash)`,
`KEY idx_research_article (article_id)`, `KEY idx_research_token (research_token)`,
`KEY idx_research_job (job_id)` *(v5)*.
Application invariant: `ResearchSourceRepository::save_sources()` rejects rows
where both `article_id` and `research_token` are empty/null so MySQL/MariaDB
NULL-unique semantics cannot bypass deduplication.

### adab_provider_configs
provider VARCHAR(64) NOT NULL; name VARCHAR(128) DEFAULT 'default';
UNIQUE `uq_provider_name (provider, name)`.
- LLM providers (`gemini`, `openai`) use `name = 'default'`.
- Research providers (`tavily`) use `name = 'research'`, strictly isolated from
  LLM provider queries, locking (`adab_res_cfg_*`), and `is_active` state.
Secret fields (ciphertext only, populated in Stage 2/4):
`encrypted_key TEXT NULL`, `key_alg VARCHAR(64) NULL`
(`sodium-xchacha20poly1305-ietf` | `openssl-aes-256-gcm`),
`key_nonce VARCHAR(64) NULL` (base64), `key_tag VARCHAR(64) NULL` (base64,
OpenSSL only; Sodium embeds the tag), `key_version INT UNSIGNED DEFAULT 1`
(master-key generation for rotation). `settings_json LONGTEXT NULL` holds
NON-secret settings only (e.g., `model`, `timeout_seconds`,
`default_search_depth`, `default_max_results`). `is_active TINYINT DEFAULT 0`
(at most one active row per `name` scope, enforced server-side via advisory lock
+ InnoDB transaction).

### adab_usage_logs
provider VARCHAR(64); model VARCHAR(128) NULL *(added in schema v2)*;
job_id/article_id NULL; operation VARCHAR(64);
tokens_in/out INT UNSIGNED NULL; units/cost_usd DECIMAL(12,6) NULL;
duration_ms INT UNSIGNED NULL; status VARCHAR(32) DEFAULT 'success'.
Indexes: `idx_usage_provider_created (provider, created_at)`,
`idx_usage_model_created (model, created_at)` *(added in schema v2)*,
`idx_usage_job (job_id)`.
Stage 2 `connection_test` and Stage 4 `research_connection_test` rows omit
`tokens_in`, `tokens_out`, `cost_usd`, `job_id`, and `article_id` so MySQL stores
`NULL` rather than fabricated zero metrics (`research_connection_test` also keeps
`model = NULL` and `units = NULL`).
Stage 3–5 `article_generation` rows store actual provider `tokens_in` /
`tokens_out` when reported by the API (otherwise SQL `NULL`), always keep
`cost_usd = NULL`, and populate `job_id` for Stage 5 bulk jobs. Stage 4–5
`web_research` rows record at most one row per run with `provider = 'tavily'`,
`model = NULL`, `units = usage.credits` when reported by Tavily (otherwise `NULL`),
`cost_usd = NULL`, and `job_id` when executed inside a bulk job. Stage 7
`seo_recommendation` rows store provider/model/token telemetry when AI SEO
recommendations run (`cost_usd = NULL`, `job_id = NULL`).

### adab_logs
level VARCHAR(16) (debug|info|warning|error); context VARCHAR(64);
message TEXT; context_data LONGTEXT NULL (JSON, secret-scrubbed by Logger);
user_id BIGINT UNSIGNED NULL. Indexes: `(level, created_at)`,
`(context, created_at)`.

### adab_templates
name VARCHAR(191); slug VARCHAR(191) UNIQUE `uq_template_slug`;
prompt_template LONGTEXT NOT NULL; variables_json LONGTEXT NULL;
is_default TINYINT DEFAULT 0.

### adab_publication_events *(added in schema v6)*
| Column | Type | Notes |
|---|---|---|
| article_id | BIGINT UNSIGNED NOT NULL | Linked `adab_articles.id` |
| batch_id | BIGINT UNSIGNED NULL | Optional linked Stage 5 `adab_batches.id` |
| event_type | VARCHAR(64) NOT NULL | `scheduled`, `rescheduled`, `schedule_cancelled`, `published_now`, `auto_published`, `bulk_scheduled`, `wp_cron_published`, `quality_gate_failed`, `schedule_conflict`, etc. |
| previous_status | VARCHAR(32) NOT NULL DEFAULT '' | Prior WP/article status (`draft`, `future`, etc.) |
| new_status | VARCHAR(32) NOT NULL DEFAULT '' | Resulting WP/article status (`draft`, `future`, `publish`) |
| scheduled_at | DATETIME NULL | Target publication timestamp in UTC (if scheduled) |
| result | VARCHAR(32) NOT NULL DEFAULT 'success' | `success`, `blocked`, `failed` |
| error_code | VARCHAR(64) NULL | Structured Quality Gate / publishing error code |
| error_message | TEXT NULL | Secret-scrubbed diagnostic message |
| actor_user_id | BIGINT UNSIGNED NULL | Initiating WP user ID (`NULL` for WP-Cron/external transitions) |
| created_at | DATETIME NOT NULL | App-assigned UTC timestamp |

Indexes: `KEY idx_pub_events_article (article_id, created_at)`,
`KEY idx_pub_events_batch (batch_id, created_at)`,
`KEY idx_pub_events_type_created (event_type, created_at)`,
`KEY idx_pub_events_result_created (result, created_at)`.

### adab_seo_analyses *(added in schema v7)*
| Column | Type | Notes |
|---|---|---|
| post_id | BIGINT UNSIGNED NOT NULL | Linked WordPress `post` / `page` ID |
| user_id | BIGINT UNSIGNED NOT NULL DEFAULT 0 | Requesting WP user ID (ownership scoping) |
| analysis_version | VARCHAR(32) NOT NULL DEFAULT '1.0' | Scoring/check specification version |
| content_hash | CHAR(64) NOT NULL | SHA-256 fingerprint of analyzed title, body, excerpt, slug, meta, keyword & language |
| overall_score | DECIMAL(5,2) NULL | `0.00..100.00` weighted normalized score (`NULL` if no applicable categories) |
| status | VARCHAR(20) NOT NULL DEFAULT 'completed' | Immutable completed snapshot status |
| results_json | LONGTEXT NOT NULL | Secret-scrubbed JSON (`checks`, `category_scores`, `critical_failures`, `readability`, `internal_links`, `metadata_snapshot`; bounded `<= 512 KiB`) |
| recommendations_json | LONGTEXT NULL | Secret-scrubbed JSON array of prioritized deterministic & optional AI recommendations (`<= 512 KiB`) |
| created_at | DATETIME NOT NULL | App-assigned UTC timestamp |

Indexes: `KEY idx_seo_post_created (post_id, created_at)`,
`KEY idx_seo_user_created (user_id, created_at)`,
`KEY idx_seo_content_hash (content_hash)`.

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
