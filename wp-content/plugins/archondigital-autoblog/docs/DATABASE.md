# Database Schema and Data Management

## 1. Schema overview

The migration manager targets schema version **8**. The current schema contains 14 plugin tables, created with the active WordPress database prefix:

`{$wpdb->prefix}adab_<table_name>`

Never hardcode `wp_` as the prefix.

Schema rules:
- InnoDB.
- WordPress charset and collation.
- Application-managed relationships; no foreign-key constraints.
- UTC timestamps assigned by the application.
- Versioned, ordered, idempotent migrations.
- The stored schema version advances only after migrations complete and all expected tables are present.

## 2. Table inventory

| Table | Purpose |
|---|---|
| `adab_keywords` | Normalized keyword records and keyword metadata. |
| `adab_jobs` | Individual generation jobs, including batch linkage, status, idempotency, lease, and error metadata. |
| `adab_batches` | Bulk batch parent records, ownership, status, counts, and settings snapshot. |
| `adab_articles` | AutoBlog article records and links to WordPress posts. |
| `adab_article_versions` | Version history for AutoBlog article content. |
| `adab_research_sources` | Validated research source metadata and article/job associations. |
| `adab_provider_configs` | Encrypted AI and research provider configuration records. |
| `adab_usage_logs` | Provider usage and operation metadata. |
| `adab_logs` | Structured operational log records with secret redaction. |
| `adab_templates` | Article/template configuration records. |
| `adab_publication_events` | Publishing, scheduling, and post-transition audit events (schema v6). |
| `adab_seo_analyses` | SEO analysis snapshots and result metadata (schema v7). |
| `adab_prompts` | Prompt Studio master records, targets, approval state, and immutable approved snapshots (schema v8). |
| `adab_prompt_versions` | Immutable Prompt Studio version history with unique `(prompt_id, version_number)` key (schema v8). |

The license state is stored in the WordPress option `adab_license_state` with autoload disabled; it is not an additional `adab_*` table.

## 3. Important data rules

### Keywords
Keyword identity is normalized and hashed. The keyword hash is uniquely indexed to prevent duplicate keyword records.

### Jobs and batches
- Batch statuses include pending, processing, paused, cancelling, cancelled, completed, and failed.
- Job statuses include queued, processing, completed, failed, cancelled, and quarantined.
- Job idempotency keys are unique and non-null.
- Bulk jobs use a deterministic SHA-256 idempotency key derived from the batch and normalized keyword hash.
- Bulk job attempts are initialized with a maximum of one attempt under the current no-automatic-retry policy.

### Articles
AutoBlog article records can link to WordPress posts. The article repository is not a replacement for the WordPress posts table. The WordPress post remains the editable/public content object.

### Research sources
Research source records can be staged before association with an article and later linked to an article/job. Source URL validation is handled by the application layer.

### Provider configuration
Provider credentials are stored as encrypted payload metadata. The master key is external to the database. Never export or expose ciphertext and master-key material together without a controlled security process.

### Publication events
Publication events provide a history of relevant publishing and scheduling transitions. Event timestamps are stored in UTC.

### SEO analyses
SEO analysis snapshots preserve analysis results for later inspection. A snapshot can become stale when the underlying post changes.

### Prompts and prompt versions
`adab_prompts` stores Prompt Studio definitions, lifecycle status (`draft`, `approved`, `used`, `archived`), word/character targets, and the canonical approved snapshot JSON + SHA-256 hash. `adab_prompt_versions` retains immutable historical versions (`UNIQUE KEY uq_prompt_version (prompt_id, version_number)`). Every edit or regeneration increments the version, resets status to `draft`, and clears prior approval columns.

## 4. Migration history

| Schema version | Scope |
|---|---|
| v1 | Initial foundation tables. |
| v2 | Provider usage metadata additions. |
| v3 | Article idempotency support. |
| v4 | Research source schema. |
| v5 | Bulk batches/jobs, idempotency, ownership, and worker lease fields. |
| v6 | Publication event history. |
| v7 | SEO analysis snapshots. |
| v8 | Prompt Studio records, immutable approval snapshots, and version history (`adab_prompts`, `adab_prompt_versions`). |

The migration manager uses `adab_schema_version` in `wp_options` and targets version 8.

## 5. Relationships

Relationships are enforced by repositories and application logic rather than SQL foreign keys.

Typical relationships:
- A batch has multiple jobs.
- A job may reference a keyword and a resulting AutoBlog article.
- An AutoBlog article may link to a WordPress post.
- An article may have multiple versions.
- Research sources may be associated with jobs and/or articles.
- Publication events refer to the relevant article/post workflow.
- SEO analysis snapshots refer to the analyzed WordPress content.
- A prompt has multiple version rows in `adab_prompt_versions`; approved snapshots are frozen into bulk job `payload_json` at batch creation time.

Consult the current `Installer.php` and repositories before writing custom SQL or performing a migration.

## 6. Backup and recovery

Before upgrading:
1. Back up the complete WordPress database.
2. Back up plugin files.
3. Securely back up `ADAB_MASTER_KEY` separately.
4. Test migration on staging.
5. Verify schema version and expected tables after upgrade.

Do not manually drop, rename, or alter `adab_*` tables. Do not manually edit license options or encrypted provider rows. If a migration fails, preserve the database snapshot and sanitized logs before attempting recovery.
