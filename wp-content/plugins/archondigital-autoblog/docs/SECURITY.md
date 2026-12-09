# ArchonDigital AutoBlog — Security

## Capabilities

| Capability | Granted to (Stage 1) | Intended surface |
|---|---|---|
| `manage_adab_settings` | administrator | Dashboard menu + diagnostics action |
| `manage_adab_content` | administrator | Future content workflows |
| `manage_adab_queue` | administrator | Future queue administration |
| `view_adab_logs` | administrator | Future log viewer |

Authorization always uses `current_user_can()` with these capabilities —
never role names — so site owners may compose roles freely. Granting is
Stage-1-scoped to administrators only (no editor/author grants), keeping
the initial attack surface minimal.

## Request protection

- Every runtime PHP file exits immediately when `ABSPATH` is undefined
  (direct-access blocked; verified per-file in tests).
- The only state-changing endpoint (dashboard diagnostics) requires
  `manage_adab_settings` AND a valid nonce (`check_admin_referer`).
  Failures return a generic 403 without internal detail.
- All input is sanitized (`sanitize_key`, `wp_unslash` + caps/nonces) and
  all output escaped (`esc_html`/`esc_url`).
- The Logger redacts context keys matching
  `pass|secret|token|api[_-]?key|private[_-]?key|credential|auth|signature|master[_-]?key`
  (recursively) before persistence; API keys, ciphertext, and master keys
  must never be passed to it. Migration failures log only an error code.

## Secret Manager

Encryption primitive for Stage 2 provider keys. Stage 1 ships no provider
UI and stores no secrets; `adab_provider_configs` columns are ready.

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

## Feature entitlements

`FeatureManager` is the single source of truth for Free/Premium. Edition
sources (priority): constructor argument (tests) → `ADAB_EDITION` constant
→ `adab_edition` filter → `free`. Entitlement (`entitled()`) is separate
from implementation (`is_implemented()`, Stage 1 = dashboard only), so
Premium features are centrally recognized without pretending they exist.
No license server or activation system exists in Stage 1.
