# ArchonDigital AutoBlog — Security

## Capabilities

| Capability | Granted to (Stages 1–4) | Intended surface |
|---|---|---|
| `manage_adab_settings` | administrator | Dashboard, Providers screen (LLM & Web Research BYOK), diagnostics, and provider save/test/clear actions |
| `manage_adab_content` | administrator | Generate Article screen, single-article generation endpoint, Draft preview, Edit Draft meta box |
| `manage_adab_queue` | administrator | Future queue administration |
| `view_adab_logs` | administrator | Future log viewer |

Authorization always uses `current_user_can()` with these capabilities —
never role names — so site owners may compose roles freely. Granting is
scoped to administrators only (no editor/author grants), keeping
the initial attack surface minimal.

## Request & transport protection

- Every runtime PHP file exits immediately when `ABSPATH` is undefined
  (direct-access blocked; verified per-file in tests).
- Every state-changing endpoint enforces its dedicated capability AND nonce
  (`check_admin_referer`): `adab_run_diagnostics`, `adab_save_providers`,
  `adab_test_provider`, `adab_clear_provider_key`,
  `adab_save_research_provider`, `adab_test_research_provider`, and
  `adab_clear_research_key` require `manage_adab_settings`;
  `adab_generate_article` requires `manage_adab_content`. Failures return a
  generic 403 without internal detail.
- All input is sanitized (`sanitize_key`, `sanitize_text_field`, `wp_unslash`,
  bounds clamping) and all output escaped (`esc_html`/`esc_attr`/`esc_url`).
- Prompt construction separates trusted system instructions from untrusted user
  inputs (`<topic_input>`, `<audience_input>`, `<primary_keyword_input>`,
  `<keyword_intent>`) and untrusted Web Research snippets
  (`<research_sources type="untrusted_data">`) with `<` and `>` stripped;
  model-generated HTML is sanitized via `wp_kses_post()` (with `<h1>` demoted to
  `<h2>`) before storage or preview.
- **Web Research URL / SSRF hardening & link allowlist**:
  - WordPress PHP never fetches result URLs returned by Tavily.
  - `ResearchContextBuilder` validates every source URL: strictly `http`/`https`,
    no embedded `user:pass@` credentials, blocks `localhost`/`.localhost`/`.local`/
    `.internal`/`.localdomain`, blocks obfuscated decimal/hex/octal IPv4 forms,
    rejects private/loopback/link-local/CGNAT/multicast/reserved IPv4 & IPv6
    ranges (including `::ffff:0:0/96` IPv4-mapped IPv6), and strips `#fragment` +
    tracking query params (`utm_*`, `fbclid`, `gclid`, etc.).
  - In `web_research` mode, `ArticleValidator` strips any `<a href>` whose URL is
    not in the validated source allowlist down to plain inner text, and
    `ResearchReferenceFormatter` appends links strictly with `esc_url()` +
    `rel="noopener noreferrer"`.
- Stored API keys are never rendered into HTML, JavaScript, URLs, logs, or
  one-shot transient notices. Password inputs always render empty (`value=""`);
  leaving a key field blank preserves the existing ciphertext.
- Server-side `sodium_memzero()` is applied best-effort to local plaintext key
  variables right after encryption or outbound requests (note: PHP cannot
  guarantee erasure of every copy created earlier by SAPI/string internals).
- Outbound provider requests use `HttpTransport` (`wp_safe_remote_get()` bounded
  `5..30s` for metadata/usage tests; `wp_safe_remote_post()` bounded `5..120s`
  for generation and `5..60s` for Tavily search) with HTTPS-only enforcement,
  `redirection => 0`, `sslverify => true`, `limit_response_size => 2 MiB + 1`
  (2 MiB hard body cap), and `0` automatic retries. API keys are sent strictly
  in HTTP headers (`x-goog-api-key` for Gemini, `Authorization: Bearer` for
  OpenAI and Tavily), never in URL query strings or paths.
- Upstream error bodies and request headers are never forwarded into admin
  notices, exceptions, `adab_usage_logs`, or `adab_logs`.
- Idempotency guarantees prevent duplicate local draft creation and duplicate
  re-submissions via `GET_LOCK`, one-time transient token consumption before
  outbound calls, and `UNIQUE uq_articles_idempotency`. However, if the server
  crashes *after* the external provider completes and *before* local persistence,
  external API cost may still have occurred without a saved local draft (no
  exactly-once guarantee across external HTTP boundaries).
- The Logger redacts context keys matching
  `pass|secret|token|api[_-]?key|private[_-]?key|credential|auth|signature|master[_-]?key`
  (recursively) before persistence; API keys, ciphertext, and master keys
  must never be passed to it.

## Secret Manager

Encryption primitive for provider API keys (`adab_provider_configs`).

**Algorithm priority** (detected at runtime):
1. Sodium XChaCha20-Poly1305-IETF — 24-byte random nonce, AEAD tag embedded.
2. OpenSSL AES-256-GCM fallback — 12-byte random IV, 16-byte tag stored apart.

Every payload records `v` (format version) + `alg`, so values encrypted
before a rotation remain decryptable afterwards. Decryption verifies the
authentication tag; any tampering (ciphertext, nonce, tag, wrong key,
unknown algorithm) fails closed with a generic exception. There is **no
plaintext fallback**: without a valid master key or algorithm, encrypt and
decrypt throw `SecretUnavailableException`.

### Master key configuration (required before Stage 2 providers)

Generate a 32-byte key:

```
php -r "echo base64_encode(random_bytes(32));"
```

Configure it OUTSIDE the database — either in `wp-config.php`:

```php
define( 'ADAB_MASTER_KEY', 'paste-base64-key-here' );
```

or as the `ADAB_MASTER_KEY` environment variable (accepted formats:
base64 of 32 bytes, 64-char hex, or raw 32 bytes).

Rules:
- Never store the master key in the database or in plugin options.
- Never derive it from WordPress salts (`AUTH_KEY`, etc.) — the plugin
  refuses to use salts as a fallback by design.
- Back it up like any production secret; losing it makes stored provider
  keys unrecoverable (by design).
- The dashboard shows only availability status + a machine-readable reason
  code (`no_master_key`, `invalid_master_key`, `no_supported_algorithm`) —
  never any key material.

### Key rotation procedure

1. Generate a new master key; deploy it as `ADAB_MASTER_KEY` (keep the old
   key available in a staging config during the transition if the host
   supports swapping — Stage 2 will add a `key_version` migration tool).
2. For each `adab_provider_configs` row: decrypt with the old key, then
   re-encrypt with the new key, updating `encrypted_key`, `key_alg`,
   `key_nonce`, `key_tag`, and incrementing `key_version`.
3. Verify each row decrypts under the new key only.
4. Destroy the old key material.

### Known Stage 1 limitation

No associated-data (AAD) binding yet: OpenSSL GCM in PHP cannot take AAD
via `openssl_encrypt()`. Stage 2 should bind ciphertexts to their config
row (e.g. provider + name) using Sodium AAD or an encrypt-then-MAC scheme
for OpenSSL payloads, so a ciphertext cannot be transplanted between rows.

## Feature entitlements & License Core (Stage 8A)

`FeatureManager` is the central feature registry and delegates all entitlement
checks (`entitled()`) to `EntitlementResolver`, while keeping
`is_implemented()` independent so `is_available() === entitled() && is_implemented()`.
Legacy production overrides (`ADAB_EDITION` constant, `adab_edition` filter,
string `'premium'` constructor bypasses, and `EntitlementResolver::from_state()`)
are removed:

- **Strict entitlement map resolution**:
  - `entitlements === null` (absent) grants implemented Premium features only
    when the validated provider/plan tuple has explicit policy
    `grant_all_premium = true`.
  - `entitlements === []` (empty array) fails closed to zero Premium features.
  - Any non-array value or any single invalid/unknown feature entry (including
    mixed valid + invalid maps) causes `LicenseRepository` and
    `EntitlementResolver` to reject the **entire** map fail-closed to Free.
- **Test fixture & DI boundary**:
  - `new FeatureManager()` in normal web runtime always resolves via
    `EntitlementResolver::from_repository()` (`LicenseRepository`).
  - `EntitlementResolver::__construct()` is `private`; test fixtures
    (`for_testing()` and `for_testing_with_repository()`) require
    `PHP_SAPI === 'cli'` AND `ADAB_RUNNING_TESTS === true` and throw
    `\LogicException` otherwise (`FeatureManager` also rejects fixture resolvers
    outside CLI test context).
  - *Honest PHP single-process boundary*: inside a shared WordPress PHP runtime,
    any active plugin or `mu-plugin` with filesystem/DB access executes in the
    same PHP process and cannot be cryptographically isolated from calling
    arbitrary WordPress options APIs or reflection; the guard prevents accidental
    or web-exposed runtime fixture injection.
- **Strict server-issued trial validation**: `trial_active` grants Premium only
  when `server_issued === true` (strict boolean), both `trial_started_at` and
  `expires_at` are valid UTC `'Y-m-d H:i:s'` calendar timestamps,
  `trial_started_at < expires_at`, exact duration `=== 30 days` (`2592000`
  seconds), and `expires_at > now_utc`. Client clocks never issue trials.
- **Zero plaintext license keys, secrets, or fingerprints in local storage**:
  `LicenseRepository` persists non-secret metadata only in
  `adab_license_state` (`autoload = false`), stripping `license_key`,
  `key_fingerprint`, `fingerprint`, `api_key`, `secret`, `token`, `auth`, and
  `signature` fields unconditionally and keeping only masked hints (`****-XXXX`).
  Fingerprints are treated as sensitive key-derived identifiers, are never
  treated as proof of license validity, are excluded from storage and logs
  (`Logger::SECRET_KEY_PATTERN`), and no server secret is embedded in the plugin.
- **Unimplemented features remain locked**: `image_retrieval`,
  `ai_image_generation`, `advanced_queue`, and `adsense_optimization` stay
  `implemented: false` regardless of trial or paid license status.

## Dual-Channel Licensing & Channel Isolation (Stage 8B)

- **Admin surface & endpoints**: The `License` screen
  (`archondigital-autoblog-license`) and its POST endpoints
  (`adab_activate_license`, `adab_deactivate_license`, `adab_refresh_license`)
  strictly require `manage_adab_settings` plus `check_admin_referer()`, render
  license inputs as empty `type="password"` (`value=""`), apply
  `sodium_memzero()` to transient plaintext key variables, and never place raw
  keys in redirect query parameters, HTML, JS, or `adab_logs` (`Logger::scrub()`
  redacts `consumer_key`, `consumer_secret`, `public_key`, `license_key`, and
  `secret_key`).
- **Freemius (Global — USD)**: Integrates with the official Freemius
  WordPress SDK only when bundled and configured with real product credentials
  (`ADAB_FREEMIUS_PRODUCT_ID`, `ADAB_FREEMIUS_PUBLIC_KEY`) and explicit
  Freemius plan ID allowlist mapping (`ADAB_FREEMIUS_PLAN_MAP` /
  `adab_freemius_plan_map`). `FreemiusLicenseProvider` enforces a static
  singleton guard so `fs_dynamic_init()` executes at most once per request and
  fails closed (`provider_unavailable`) when SDK/credentials are absent.
- **WooCommerce + License Manager (Indonesia — IDR)**: `lmfwc/v2` store REST
  endpoints require WooCommerce `consumer_key` and `consumer_secret`. Distributed
  plugin code never embeds or persists WooCommerce REST secrets; runtime calls
  fail closed (`provider_unavailable`) unless backed by an approved server-side
  Broker bridge outside the plugin (handling `lmfwc/v2` auth, site URL binding,
  and rate limiting).
- **Indonesia 30-day Trial & clock-tamper immunity**: Local or client-clock
  trial issuance is disabled (`trial_not_eligible`), and plugin activation
  (`Activator::activate()`) does not grant an unverified local trial. Any active
  trial still requires strict boolean `server_issued === true` plus verified UTC
  `trial_started_at` and `expires_at` spanning exactly `2592000` seconds
  (evaluated against authoritative PHP UTC time and external Trial Authority).
- **Atomic switching (`switch_provider()`)**: Verifies target license state
  through `EntitlementResolver::evaluate_state()` before calling `deactivate()`
  on the previous provider, preventing dual active providers or silent privilege
  escalation.
- **Update Guard & anti-tampering (`UpdateGuard`)**: Uses build marker
  `ADAB_DISTRIBUTION_CHANNEL` (`wp_org_free`, `global_pro`, `indonesia_pro`) so
  deleting `adab_license_state` cannot expose a Pro build to `wordpress.org`
  auto-downgrades. On `wp_org_free`, `UpdateGuard` suppresses `wordpress.org`
  updates for WooCommerce only when `EntitlementResolver` resolves a verified
  active `woocommerce` license (never trusting an unverified tampered local
  `'provider' => 'woocommerce'` option alone).
