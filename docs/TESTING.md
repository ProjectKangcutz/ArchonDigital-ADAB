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
| 01 Autoloader | Namespace → file mapping for all 12 classes; unknown/foreign classes ignored |
| 02 Feature Manager | Free vs Premium entitlements; implemented-vs-entitled; unknown features; invalid editions |
| 03 Secret Manager | Hex/base64/raw keys; Sodium + OpenSSL roundtrips; random nonces; tamper/tag/wrong-key rejection; fail-closed without key (no plaintext fallback) |
| 04 Logger | Levels, recursive secret redaction, invalid-level coercion |
| 05 Capabilities | Administrator grants (incl. remove-then-regrant proof); anonymous denial |
| 06 Database schema | 10 tables; alternative-prefix naming + no hardcoded prefixes in source; InnoDB; expected indexes; UNIQUE/NOT NULL idempotency policies; dbDelta re-run = zero changes; migration re-run preserves data |
| 07 Lifecycle | Activation, deactivation preserves tables/rows/options, reactivation, repeated activation |
| 08 Admin & nonce | Menu registration; asset scoping; dashboard denial for anonymous; dashboard content for administrator; invalid/valid nonce at unit level + handler level (subprocess probes, since `check_admin_referer` dies by design) |
| 09 Direct access | Every runtime PHP file exits silently without `ABSPATH` |
| 10 Lint | `php -l` on all plugin PHP files |
| 11 BYOK Providers | Stage 2 class autoloading, schema v2 migration/idempotency, Gemini/OpenAI headers & normalization, no URL key leaks, redirect=0 & sslverify=true, HTTP 200/3xx/4xx/5xx/`WP_Error` mapping, encrypted repo & single-active invariant, fail-closed without `ADAB_MASTER_KEY`, SQL NULL integrity in `UsageLogger`, capability/nonce probes, secret-free HTML |
| 12 Article Generation | Stage 3 class autoloading, schema v3 (`idempotency_key` + `uq_articles_idempotency`) & v2→v3 migration, `HttpTransport::post_json()` (`5..120s`, HTTPS-only), Gemini & OpenAI mock generation (no `temperature`, `thought` filtering, reasoning-before-message, `refusal`/`incomplete`/`SAFETY`), `GenerationRequest` Primary Keyword (`2–120` chars), `PromptBuilder` & `ArticleValidator` (`wp_kses_post`, `<h1>`→`<h2>`, WP category validation & tag dedupe/fallbacks), WP Draft creation (`_adab_primary_keyword` + taxonomy assignment/resilience + compensation rollback + orphan recovery), `GenerationService` deduplication & `UsageLogger`, `GeneratePage` & capability/nonce probes |

## Reference environment results

### Tahap 1 acceptance
- PHP 8.3.36 (sodium + openssl + mysqli), WordPress 7.2, MySQL 8.4.3,
  Laragon on Windows. Suite result: **181 passed (later expanded to 198 PASS, 0 FAIL)**
  across Stage 1 suites `01–10`.
- `php -l`: clean.
- Activation created exactly 10 InnoDB tables; schema version option = 1;
  administrator holds all 4 capabilities.

### Stage 2 & Stage 3 verification
- Suites `11-providers.php` and `12-generation.php`, schema migrations (`v1→v2→v3`),
  and subprocess probes require a CLI PHP 8.2+ runtime with WordPress and MySQL
  (`php tests/run.php`).
- Adapter and generation tests in Suites 11 and 12 use an injected `HttpTransport`
  mock sender. Live outbound generation tests across the 4 Stage 3 presets
  (`gemini-3.8-flash`, `gemini-3.5-flash-lite`, `gpt-6.2-sol`, `gpt-6.2-astra`)
  require real user BYOK credentials in a live WordPress environment and remain
  **NOT RUN** until executed manually with live keys.

## Not run / limitations (honest gaps)

- **MariaDB 10.6**: no MariaDB instance in the reference environment.
  DDL was written conservatively for compatibility (see DATABASE.md), but
  MariaDB execution is **NOT RUN**.
- **WordPress 6.8 exactly**: reference site runs WordPress 7.2. Only stable
  APIs (present since ≤6.8) are used, but a 6.8 run is **NOT RUN**.
- **Live 4-preset AI generation (`gemini-3.8-flash`, `gemini-3.5-flash-lite`, `gpt-6.2-sol`, `gpt-6.2-astra`)**: **NOT RUN** in automated suite (no live API keys in test environment).
- **Authenticated browser visual check** of the Dashboard, Providers, and Generate Article screens:
  no browser session is available to the automated environment. Visual/CSS
  confirmation in a real browser remains for manual review.
- **Alternative `$wpdb` prefix end-to-end install**: prefix handling is
  proven by construction (every table name derives from `$wpdb->prefix`,
  unit-checked with an explicit alternate prefix, and source-scanned for
  hardcoded prefixes). A second WP install with a non-`wp_` prefix was not
  provisioned — **NOT RUN** as a full install.
- **FND-014** (core/other plugins unchanged): satisfied by construction and
  inspection — implementation writes only inside the plugin directory and
  its own tables/options.
