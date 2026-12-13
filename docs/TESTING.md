# ArchonDigital AutoBlog — Testing

## Running the suite

Requires a CLI-accessible WordPress (the plugin's own test bootstrap loads
`wp-load.php` four directories above `tests/`). PHPUnit is **not** used —
it is not installed in the reference environment; the suite is a standalone
runner (`tests/run.php`) with the same pass/fail discipline.

```
php tests/run.php
```

Exit code: `0` all pass, `1` failures, `2` environment unusable.
Suites mutate only this plugin's tables/options, clean up their sentinel
rows, and leave the plugin **activated**. Log rows written by the
diagnostics probes remain in `adab_logs` (legitimate operational records).

## Coverage map

| Suite | Covers |
|---|---|
| 01 Autoloader | Namespace → file mapping for core + Stage 8A classes & `LicenseProviderInterface`; unknown/foreign classes ignored |
| 02 Feature Manager | EntitlementResolver-backed Free vs Premium; implemented-vs-entitled; unknown features; rejection of `adab_edition` filter & string `'premium'` bypasses |
| 03 Secret Manager | Hex/base64/raw keys; Sodium + OpenSSL roundtrips; random nonces; tamper/tag/wrong-key rejection; fail-closed without key (no plaintext fallback) |
| 04 Logger | Levels, recursive secret redaction, invalid-level coercion |
| 05 Capabilities | Administrator grants (incl. remove-then-regrant proof); anonymous denial |
| 06 Database schema | 12 tables; alternative-prefix naming + no hardcoded prefixes in source; InnoDB; expected indexes; UNIQUE/NOT NULL idempotency policies; dbDelta re-run = zero changes; migration re-run preserves data |
| 07 Lifecycle | Activation, deactivation preserves tables/rows/options, reactivation, repeated activation |
| 08 Admin & nonce | Menu registration; asset scoping; dashboard denial for anonymous; dashboard content for administrator; invalid/valid nonce at unit level + handler level (subprocess probes, since `check_admin_referer` dies by design) |
| 09 Direct access | Every runtime PHP file exits silently without `ABSPATH` |
| 10 Lint | `php -l` on all plugin PHP files |
| 11 BYOK Providers | Stage 2 class autoloading, schema v2 migration/idempotency, Gemini/OpenAI headers & normalization, no URL key leaks, redirect=0 & sslverify=true, HTTP 200/3xx/4xx/5xx/`WP_Error` mapping, encrypted repo & single-active invariant, fail-closed without `ADAB_MASTER_KEY`, SQL NULL integrity in `UsageLogger`, capability/nonce probes, secret-free HTML |
| 12 Article Generation | Stage 3 class autoloading, schema v3 (`idempotency_key` + `uq_articles_idempotency`) & v2→v3 migration, `HttpTransport::post_json()` (`5..120s`, HTTPS-only), Gemini & OpenAI mock generation (no `temperature`, `thought` filtering, reasoning-before-message, `refusal`/`incomplete`/`SAFETY`), `GenerationRequest` Primary Keyword (`2–120` chars), `PromptBuilder` & `ArticleValidator` (`wp_kses_post`, `<h1>`→`<h2>`, WP category validation & tag dedupe/fallbacks), WP Draft creation (`_adab_primary_keyword` + taxonomy assignment/resilience + compensation rollback + orphan recovery), `GenerationService` deduplication & `UsageLogger`, `GeneratePage` & capability/nonce probes |
| 13 Web Research Engine | Stage 4 class autoloading, schema v4 (`adab_research_sources` columns/indexes + `v3→v4` migration), `HttpTransport` 2 MiB response cap (`response_too_large`), `TavilyProvider` (`GET /usage` 0-credit check, `POST /search` clamped `1..8`, `include_answer/images/raw_content=false`, `include_usage=true`, HTTP `302/400/401/403/429/432/433/500` mapping, 0 retries), `KeywordAnalyzer` 5 intents (0 API calls), `ResearchContextBuilder` SSRF/URL validation + tracking/fragment stripping + SHA-256 deduplication + delimiter stripping, `ArticleValidator` link allowlist & `ResearchReferenceFormatter` (`References`/`Referensi`), `ResearchConfigRepository` isolation from LLM rows, Free vs Premium gate enforcement, `ai_only` regression without Tavily, full E2E mock `web_research` Draft + single `web_research` usage row + `keyword_id` metric preservation, fail-closed on Tavily error/`no_valid_sources`, dual-NULL guard & InnoDB rollback leaving 0 orphan sources, `ProvidersPage`/`GeneratePage`/Draft meta box rendering, & `research_*` capability/nonce probes |
| 14 Bulk Generation | Stage 5 class autoloading, schema v5 (`adab_batches`, `adab_jobs`, `adab_research_sources` columns/indexes + `v4→v5` migration), `FeatureManager` (`bulk_generation` & `batch_processing` Premium-enabled, Free-locked), `BulkRequest` deduplication & max-25 validation, K-07 `PreflightChecker` independent timestamp fallback & execution budget, `BatchTxExecutor` 7-state Parent-First closure contracts + 2-connection MySQL `COMMIT` ambiguity Cases 1–4 (`TransactionIndeterminateException`), K-05 non-destructive lost-lease preservation (`0` `wp_delete_post()`), Gate B late-draft adoption, Gate C duplicate quarantine, `article_ownership_conflict`, 3-phase stale recovery, extra late-draft reconciliation, K-06 `skipped_locked` `[60, 180]s` cron backoff & `DISABLE_WP_CRON` detection, H-06 cooperative `cancelling` → `cancelled`, E2E mock `ai_only` & `web_research` batches, fail-closed Tavily abort, Pause/Resume/Manual Retry, editor ownership enforcement, `BulkPage` render, & `bulk_*` GET/POST capability/nonce/method probes |
| 15 Publishing & Scheduling | Stage 6 class autoloading, schema v6 (`adab_publication_events` + `v5→v6` migration & idempotency), `FeatureManager` (`publishing_workflow` & `scheduling_automation` Premium-enabled, Free-locked), `PublishingSettings` (`auto_publish_enabled=false` default + clamping), `QualityGate` 12 technical/policy checks (incl. `web_research` source check & XSS rejection), `ScheduleCalculator` WP timezone conversion + impossible/past rejection + occupied slot collision avoidance, Single Article `schedule`/`reschedule`/`cancel_schedule`/`publish_now`, WP-Cron `future→publish` hook (`PublishingHooks`), Optional Auto-Publish OFF vs ON, Bulk Scheduled Publishing partial failure leaving Stage 5 `adab_jobs.status` intact & 0 deletions, ownership denial, `PublishingPage` render, & `publish_*` capability/editor/nonce probes |
| 16 SEO Optimization & Content Intelligence | Stage 7 class autoloading (15 `SEO\*` classes/interfaces + `SEOPage`), schema v7 (`adab_seo_analyses` + `v6→v7` migration & idempotency), `FeatureManager` Free vs Premium gates + zero history deletion on downgrade, `SEOAnalyzer` 12 deterministic checks (missing meta fail, 0 images `not_applicable`, stuffing fail, no forced heading repetition), `ReadabilityAnalyzer` EN Flesch vs ID structural-only separation, `ContentScorer` normalized weights & unavailable category exclusion + critical failures independence, `RecommendationEngine` mock AI JSON schema validation/scrubbing/fallback, `InternalLinkAnalyzer` publish-only/relevance/self-link/max-20 rules, Yoast & Rank Math conflict refusal + overwrite confirmation, execution-token dedupe, `content_hash` staleness, 1 MiB limit, cross-user ownership denial, deleted-post history fallback, `SEOPage` render, & `seo_*` capability/editor/nonce probes |
| 17 License Core & Entitlements | Stage 8A class/interface autoloading, all 6 Free features & 4 unimplemented locks, strict entitlement map distinction (`null`/empty `[]`/valid/malformed/unknown/partial-invalid wholesale rejection & repository preservation), CLI+`ADAB_RUNNING_TESTS` fixture guards & production override rejection (`ADAB_EDITION`/`adab_edition`/string `'premium'`), strict trial policy (`server_issued === true`, mandatory `trial_started_at < expires_at`, exact 30 days `2592000s`, valid UTC dates), Paid Annual & Lifetime, fail-closed `expired`/`suspended`/`revoked`/`unknown`, `LicenseManager` error isolation, zero plaintext key/secret/`key_fingerprint` storage & log scrubbing, & Stage 1–7 schema non-regression |
| 18 Dual-Channel License Integration | Stage 8B `LicenseManager::create_default()` (`freemius` & `woocommerce`) + legacy `archondigital` migration, `FreemiusLicenseProvider` fail-closed missing SDK + `normalize_sdk_snapshot()` allowlist/annual/lifetime/trial/cancelled/expired + `--probe=freemius-single-init` (`fs_dynamic_init()` once per request), `WooCommerceLicenseProvider` fail-closed missing broker + local trial rejection (`trial_not_eligible`) + zero `ck_`/`cs_` source scan + `lmfwc/v2` status `1..5`/HTTP/JSON normalization, forged/31-day trial tamper immunity, bidirectional `switch_provider()` atomicity & error abort, `UpdateGuard` (`wp_org_free`/`global_pro`/`indonesia_pro`) build markers & local tamper immunity, `Logger::scrub()` + zero log key leaks, `LicensePage` render (`License Type`, `Remaining Trial`, Freemius URLs, masked `key_hint`, empty input) + `license_*` capability/editor/nonce subprocess probes, & `adab_license_state` `autoload=false` + v7/12-table non-regression |

## Production WP-Cron / System Cron Configuration

WordPress native scheduled publishing (`post_status = 'future'` and `publish_future_post`) relies on WP-Cron running on schedule. On production sites that define `define( 'DISABLE_WP_CRON', true );` in `wp-config.php`, configure an external System Cron job (e.g. every 1–5 minutes) so scheduled articles and Stage 5 bulk batches advance reliably without admin page traffic:

```bash
*/2 * * * * curl -fsS https://your-site.example/wp-cron.php?doing_wp_cron >/dev/null 2>&1
```

Or via WP-CLI:

```bash
*/2 * * * * wp --path=/path/to/wordpress cron event run --due-now >/dev/null 2>&1
```

## Reference environment results

### Tahap 1 acceptance
- PHP 8.3.36 (sodium + openssl + mysqli), WordPress 7.2, MySQL 8.4.3,
  Laragon on Windows. Suite result: **181 passed (later expanded to 198 PASS, 0 FAIL)**
  across Stage 1 suites `01–10`.
- `php -l`: clean.
- Activation created exactly 10 InnoDB tables; schema version option = 1;
  administrator holds all 4 capabilities.

### Stage 2–8B verification
- Suites `11-providers.php` through `18-dual-channel-license.php`, schema
  migrations (`v1→v2→v3→v4→v5→v6→v7`), 2-connection MySQL `COMMIT` ambiguity
  probes, `--probe=freemius-single-init`, and subprocess capability/nonce/method
  probes require a CLI PHP 8.2+ runtime with WordPress and MySQL
  (`php tests/run.php`).
- In this container environment (no `php` binary, no live WordPress/MySQL
  instance), Stage 8B PHP syntax (`php -l`) and CLI suite execution
  (`php tests/run.php`) are **NOT RUN** and must be verified locally on
  Laragon/WordPress before Stage 8B acceptance.
- Adapter, generation, AI recommendation, and Dual-Channel license provider tests
  in Suites 11–18 use mock senders/invokers/SDK/broker doubles. Live outbound
  generation, Tavily `/usage` + `/search`, live AI SEO recommendations, live
  Yoast SEO / Rank Math plugins, **live Freemius SDK/API**, **live WooCommerce
  Broker + `lmfwc/v2`**, and **live Indonesia Trial Authority** integrations are
  **BLOCKED / NOT RUN** due to missing external SDK, credentials, and live
  server endpoints.

## Not run / limitations (honest gaps)

- **Stage 8B PHP syntax (`php -l`) & runtime suite (`php tests/run.php`, Suites `01–18`)**:
  **NOT RUN** in the container environment (`php` binary and WordPress/MySQL
  absent); required on Laragon before acceptance.
- **Live Dual-Channel Licensing (`freemius` & `woocommerce` + Trial Authority)**:
  **BLOCKED** — Freemius SDK (`vendor/freemius/start.php`) + credentials
  (`ADAB_FREEMIUS_PRODUCT_ID`, `ADAB_FREEMIUS_PUBLIC_KEY`,
  `ADAB_FREEMIUS_PLAN_MAP`), WooCommerce server-side Broker bridge +
  `ADAB_WC_PRODUCT_PLAN_MAP`, and Indonesia 30-day server-side Trial Authority
  are not provisioned yet.
- **MariaDB 10.6**: no MariaDB instance in the reference environment.
  DDL was written conservatively for compatibility (see DATABASE.md), but
  MariaDB execution is **NOT RUN**.
- **WordPress 6.8 exactly**: reference site runs WordPress 7.2. Only stable
  APIs (present since ≤6.8) are used, but a 6.8 run is **NOT RUN**.
- **Live LLM, Tavily & Yoast SEO / Rank Math plugins**: **NOT RUN** in automated
  suite (no live API keys or third-party SEO plugins installed in container).
- **Authenticated browser visual check & live WP-Cron/AJAX flow** of the
  Dashboard, Providers (LLM & Web Research), Generate Article, Bulk Generate,
  Publishing & Scheduling, SEO Intelligence, and License & Edition screens: no
  browser session or live WP-Cron daemon is available to the automated
  environment. End-to-end visual, CSS, AJAX polling, and background cron
  confirmation in a real browser remain for manual review.
- **Alternative `$wpdb` prefix end-to-end install**: prefix handling is
  proven by construction (every table name derives from `$wpdb->prefix`,
  unit-checked with an explicit alternate prefix, and source-scanned for
  hardcoded prefixes). A second WP install with a non-`wp_` prefix was not
  provisioned — **NOT RUN** as a full install.
- **FND-014** (core/other plugins unchanged): satisfied by construction and
  inspection — implementation writes only inside the plugin directory and
  its own tables/options.
