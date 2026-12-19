# Administrator Operations Guide

This document is for the person responsible for operating ArchonDigital AutoBlog on a WordPress site.

## 1. Access and permissions

The plugin uses WordPress capabilities rather than role-name checks.

| Capability | Intended access |
|---|---|
| `manage_adab_settings` | Dashboard, provider configuration, diagnostics, and license/settings operations |
| `manage_adab_content` | Article generation, article-related content actions, publishing and SEO actions as wired by the relevant handlers |
| `manage_adab_queue` | Queue administration capability |
| `view_adab_logs` | Log-view capability |

The activation routine grants the plugin capabilities to the Administrator role. The exact screen and action authorization must still be checked in the relevant handler. Do not grant capabilities to custom roles without understanding the actions they expose.

## 2. Environment baseline

- WordPress 6.8+.
- PHP 8.2+.
- HTTPS enabled.
- PHP Sodium preferred; OpenSSL AES-256-GCM fallback supported.
- Valid `ADAB_MASTER_KEY`.
- Sufficient PHP execution time for the selected operation.
- Working WordPress HTTP API access to the configured providers.
- Database tables created through the plugin's migration manager.

Use a staging copy for upgrades, provider changes, license changes, and publishing automation tests.

## 3. Provider operations

### AI providers
OpenAI and Google Gemini are the implemented text-generation adapters. The provider configuration repository stores encrypted credentials and maintains one active AI provider.

Operational checklist:
1. Confirm the master key is present.
2. Enter or rotate the provider key through the Providers screen.
3. Run the connection test.
4. Confirm the intended provider is active.
5. Review recent usage/connection records where displayed.
6. Monitor provider billing and rate limits in the provider's own account.

Do not put API keys in PHP source, Git, logs, issue reports, or screenshots.

### Tavily
Tavily is configured separately from the LLM provider. Test the research connection and review Tavily usage/cost before enabling Web Research workflows.

## 4. Secret Manager operations

The master key is read from `ADAB_MASTER_KEY` in `wp-config.php` or the server environment. It is not stored in the plugin database.

Supported algorithms:
1. Sodium XChaCha20-Poly1305-IETF.
2. OpenSSL AES-256-GCM fallback.

The plugin fails closed when the master key is absent/invalid or no supported algorithm is available. There is no plaintext fallback and WordPress salts are not used as a fallback.

Back up the master key in a secure secrets manager separate from the database backup. A database backup without the corresponding master key may not be sufficient to recover encrypted provider credentials.

Do not rotate the master key casually. Follow the controlled key-rotation process in [Security](SECURITY.md).

## 5. Database and migrations

The schema target is version 7. The migration manager applies ordered, version-guarded migrations and advances `adab_schema_version` only after successful migration and table verification.

Operational rules:
- Back up the database before plugin upgrades.
- Do not rename or manually delete `adab_*` tables.
- Do not edit license state or encrypted provider rows directly.
- If a migration fails, preserve logs and the database snapshot; do not repeatedly run destructive manual SQL.
- Confirm all expected tables exist after an upgrade.

See [Database](DATABASE.md) for the table inventory and data rules.

## 6. Bulk queue monitoring

The Bulk page exposes provider and runtime preflight information. Monitor:
- Active AI provider readiness.
- Secret Manager readiness.
- Tavily readiness when Web Research is selected.
- `DISABLE_WP_CRON` advisory.
- PHP execution time and the computed worker budget.
- Batch totals and individual job states.

The bulk engine is designed for draft creation. It does not automatically publish generated drafts. Automatic provider retries are not part of the current bulk policy.

If processing stalls:
1. Inspect the batch and job states.
2. Check WordPress cron configuration and server cron scheduling.
3. Confirm the PHP runtime budget is sufficient.
4. Check provider availability and usage limits.
5. Preserve the batch state and logs before attempting recovery.

Do not delete late-created WordPress drafts to force a queue reset.

## 7. Publishing operations

Publishing uses a Quality Gate and WordPress post status transitions.

Default policy:
- `auto_publish_enabled` is false.
- Manual Draft is the default workflow.
- The Quality Gate checks technical integrity and configured editorial policy; it does not externally fact-check content.

Before enabling Auto-Publish:
1. Test on staging.
2. Review all Quality Gate settings.
3. Verify WordPress timezone.
4. Test schedule and cancellation behavior.
5. Confirm editorial approval responsibilities.
6. Document rollback procedures.

Review the Publication Audit Log after important publishing operations.

## 8. SEO operations

The deterministic SEO analyzer performs 12 checks and groups results into five categories. AI recommendations are advisory and use the active LLM provider when enabled.

Metadata integration supports a selected Yoast SEO or Rank Math target, or a disabled/read-only mode. Do not assume both plugins can be updated simultaneously. When both are active, auto-detection safely refuses an ambiguous target.

Metadata changes are explicit user actions. Internal-link suggestions are not inserted automatically.

## 9. License operations

### Global channel
Freemius SDK integration handles account connection and license synchronization. Trial enrollment is an explicit user action and requires verified eligibility. Do not paste secret keys into the plugin or edit Freemius SDK vendor files.

### Indonesia channel
The ArchonDigital provider communicates with the configured official license server over HTTPS and requires signed responses for entitlement-granting operations. Server private signing keys and gateway secrets must remain on the licensing server.

### Legacy WooCommerce state
Legacy LMFWC state is preserved read-only and does not automatically grant Premium entitlement or migrate into the current ArchonDigital provider.

### Offline and grace limits
The resolver enforces a maximum offline verification TTL of 604,800 seconds (7 days) and a maximum grace period of 604,800 seconds (7 days). The exact provider policy and verified timestamps remain authoritative.

### Operational rules
- Do not edit `adab_license_state` directly.
- Do not manually extend expiry timestamps.
- Do not copy license state between domains.
- Do not switch distribution channels to unlock features.
- Treat Unknown, unverified, malformed, or signature-invalid states as non-entitling.
- A local disconnect does not necessarily prove that a remote activation slot was released.

## 10. Logs and diagnostics

Use the Dashboard diagnostics and the relevant provider/license screens. Logs are structured and secret-bearing context is redacted, but administrators should still treat logs as operational data.

When reporting an issue, provide:
- Plugin version and WordPress/PHP versions.
- Distribution channel (not private keys).
- Screen and action involved.
- Timestamp with timezone.
- Sanitized error category/status.
- Relevant batch or article identifier if safe to share.

Never include API keys, master keys, raw license keys, instance tokens, private keys, or unredacted request headers.

## 11. Backup, restore, upgrade, and deactivation

Before an upgrade:
1. Back up WordPress files and database.
2. Securely verify the master key backup.
3. Test the upgrade on staging.
4. Confirm migrations complete.
5. Test provider connection and a single Draft.
6. Verify license status and channel isolation.
7. Verify scheduled posts and cron processing.

Deactivation is designed to preserve plugin data. Uninstall behavior should be reviewed against the current `uninstall.php` before any removal operation. Do not promise data deletion or data retention beyond what the checked source version implements.

## 12. Incident response

For provider outage:
- Switch to another configured provider only if the site's policy permits it.
- Do not copy secrets into tickets or chat.
- Pause bulk operations if repeated failures could create operational confusion.
- Reconcile generated drafts before resubmitting jobs.

For licensing outage:
- Preserve the current license screen state and sanitized diagnostics.
- Do not manually edit entitlement options.
- Respect the configured offline TTL and grace limits.
- Escalate through the verified support route available to the customer.

For publishing incident:
- Review WordPress post statuses and Publication Audit Log.
- Disable Auto-Publish if the site owner needs to stop future automatic publication.
- Revert or edit affected posts through WordPress's normal editorial workflow.
- Preserve evidence before changing database records.
