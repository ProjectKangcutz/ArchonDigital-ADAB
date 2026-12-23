# Security Model and Operational Guidance

## 1. Security principles

ArchonDigital AutoBlog follows these principles:
- Server-side authorization.
- Nonce protection for state-changing WordPress actions.
- Input sanitization and output escaping.
- Encrypted provider credential storage.
- Fail-closed secret and entitlement handling.
- Bounded outbound HTTP requests.
- Secret-redacted structured logging.
- Distribution-channel isolation.

## 2. WordPress capabilities

The plugin defines:
- `manage_adab_settings`
- `manage_adab_content`
- `manage_adab_queue`
- `view_adab_logs`

Authorization uses WordPress capability checks, not role-name checks. Activation grants these capabilities to the Administrator role. A custom role must be configured deliberately by a site administrator.

## 3. Request protection

The Admin module uses dedicated nonces for provider configuration, research configuration, Prompt Studio (`create`, `edit`, `regenerate`, `approve`, `archive`), generation, bulk operations, publishing, SEO, and license actions.

State-changing operations are implemented through WordPress admin-post or AJAX handlers and require the appropriate capability and nonce. Inputs are sanitized and bounded; rendered output is escaped.

Do not create direct database or URL-based shortcuts around these handlers.

## 4. Secret Manager

Provider API keys are encrypted by `Security\SecretManager`.

### Master key
The master key is resolved in this order:
1. Existing authenticated wrapped installation key.
2. Explicit legacy ADAB_MASTER_KEY constant in wp-config.php.
3. ADAB_MASTER_KEY server environment variable.
4. Automatic Secure Key Manager initialization.

The Secure Key Manager creates a random 32-byte data-encryption key once. It stores
only an authenticated envelope in a non-autoloaded WordPress option. The envelope
is protected with a key derived from the standard WordPress secret constants in
wp-config.php. Database-only disclosure does not reveal the random data key.

The raw data key is never displayed, logged, or stored as a plaintext option.
Explicit `ADAB_MASTER_KEY` values retain compatibility with existing installations and are normalized to exactly 32 raw bytes (supporting 64-char hex, raw 32-byte strings, or strict base64 encoding of 32 bytes). Malformed configured keys fail closed with status `invalid_master_key` without silently generating a replacement key.
There is no plaintext fallback; missing or invalid key material fails closed.

Operational requirements:
- Back up wp-config.php (including all standard WordPress secret constants) and
  the database together.
- Keep WordPress salts stable. Changing them without a supported re-wrap procedure
  makes the automatic data key unavailable.
- Never delete the wrapped-key option to "reset" encryption.
- Existing ciphertext without a wrapped key requires the original ADAB_MASTER_KEY;
  the plugin must not silently generate a replacement.
- Do not commit key material or include it in screenshots, logs, or support messages.

### Algorithms
1. Sodium XChaCha20-Poly1305-IETF (preferred when available).
2. OpenSSL AES-256-GCM (fallback when available).

Payloads record a format version and algorithm identifier. Authentication failures, tampering, wrong keys, and unsupported formats fail decryption.

### Key rotation
Do not replace the master key without a migration plan. Existing ciphertext may become unreadable under a different key. Inventory affected encrypted records, maintain a recoverable backup, and follow a tested rotation process. Do not attempt ad hoc SQL updates to ciphertext.

## 5. Provider API keys

- API keys are encrypted before persistence.
- Password fields render empty.
- Stored plaintext keys are not returned to the browser.
- Keys are sent in provider request headers, not URL query strings.
- Leaving a key field blank is intended to preserve the existing stored key.
- Clearing a key is an explicit action.
- Never pass raw keys or ciphertext to logs.

Supported LLM adapters in the current registry are OpenAI and Google Gemini. Tavily is a separate research provider.

## 6. HTTP transport and Web Research

The shared HTTP transport applies bounded timeouts, HTTPS verification, redirect restrictions, response-size limits, and no automatic retries.

Research source URLs are validated before use. The plugin blocks local/private/reserved network targets and strips tracking parameters and fragments. WordPress PHP does not fetch arbitrary source URLs returned by Tavily. Research content is treated as untrusted input when added to prompts.

## 7. Logging

The structured logger recursively redacts context keys matching secret-bearing patterns such as password, secret, token, API key, private key, credential, authorization, signature, and master key.

Do not rely on redaction as permission to log credentials. Never log raw keys, instance tokens, private signing material, request authorization headers, or full upstream error bodies.

### Prompt Studio snapshot integrity (Stage 9.10)
- Editing or regenerating any prompt immediately invalidates prior approvals and clears snapshot columns.
- Approved snapshots are verified in constant time (`hash_equals`) against a canonical SHA-256 hash before token consumption or AI provider calls.
- Tampered, corrupted, scope-mismatched, or unapproved snapshots fail closed.
- Untrusted inputs (`keyword`, `topic`, `audience`, brand/linking/notes, research snippets) have angle-bracket delimiters stripped before substitution.
- Cross-user prompt access requires `manage_adab_settings`.

## 8. License security

### Entitlement resolution
`EntitlementResolver` is the single source of truth. Only verified active states can grant Premium. Unknown, malformed, unverified, mismatched, or revoked states fail closed.

### Freemius
- A single SDK instance is owned by `FreemiusBootstrap`.
- The plugin does not store Freemius secret keys.
- Trial enrollment is explicit and user-initiated.
- Trial state is checked against the SDK; the plugin does not fabricate a trial start timestamp.
- Freemius SDK vendor files should not be modified.

### ArchonDigital License Server
- The server URL is controlled by server-side configuration and constrained to the official HTTPS host allowlist.
- Entitlement-granting responses require valid Ed25519 signatures.
- Site identity and signed fields are checked.
- Instance tokens are encrypted at rest.
- Private signing keys remain on the licensing server, never in the plugin.

### Offline and grace policy
- Maximum offline TTL: 604,800 seconds (7 days).
- Maximum grace period: 604,800 seconds (7 days).
- Exact 30-day trial duration: 2,592,000 seconds.
- Provider-reported timestamps and successful verification are authoritative.

### Distribution channels
- `global_pro`: Freemius.
- `indonesia_pro`: ArchonDigital License Server.
- `wp_org_free`: Free distribution behavior.

The plugin entry point currently falls back to `global_pro` if no channel constant is defined. Production builds should define the correct channel explicitly. Invalid channel values must not be treated as a valid Premium route.

Legacy WooCommerce LMFWC license state is preserved read-only and does not automatically grant Premium.

## 9. WordPress updates

`License\UpdateGuard` isolates WordPress.org update behavior according to the configured distribution channel. Do not change channel constants to bypass update or entitlement restrictions.

## 10. Incident handling

If a credential may have been exposed:
1. Revoke or rotate it with the upstream provider.
2. Update the credential through the plugin's supported settings page.
3. Review provider account activity.
4. Review sanitized logs.
5. Do not paste the exposed credential into an issue or support request.

If a master key may have been exposed, treat all encrypted credentials protected by it as potentially compromised and plan a controlled rotation. Do not publish the old or replacement key.
