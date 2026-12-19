# Frequently Asked Questions

## Installation and setup

### What are the minimum requirements?
WordPress 6.8+ and PHP 8.2+. The WordPress readme currently lists 7.2 as the tested version. Confirm compatibility with your exact hosting environment before production deployment.

### Why does the plugin say Secret Manager is unavailable?
The plugin needs a valid 32-byte `ADAB_MASTER_KEY` and a supported cryptographic implementation (Sodium XChaCha20-Poly1305 or OpenSSL AES-256-GCM). It intentionally has no plaintext fallback and does not fall back to WordPress salts.

### Where should I put the master key?
In `wp-config.php` or the server environment, not in the database or plugin source. Keep a secure backup and never share the value.

## Providers and generation

### Which AI text providers are implemented?
The current provider registry contains OpenAI and Google Gemini adapters. You must provide your own API key and pay the provider according to its terms.

### Does the plugin include AI usage?
No. Provider usage is billed or governed by the provider account associated with your API key.

### Why is my API key not visible after saving?
Stored keys are encrypted on the server and are not returned to the browser. A blank key field is intentional; leaving it blank preserves an existing key when saving other settings.

### Do I need Tavily?
No. AI-Only generation works without Tavily. Tavily is required only for Web Research mode, which is Premium-gated and requires its own API key.

### Does generated content publish automatically?
No. Single generation and Bulk Generation create WordPress drafts. Publishing and scheduling are separate actions. Auto-Publish is disabled by default.

### Is the AI output guaranteed to be accurate?
No. Review factual claims, references, dates, statistics, and quotations before publication.

## Bulk generation

### How many keywords can I submit in one batch?
The current `BulkRequest` implementation allows up to 50 unique keywords per batch. Duplicate normalized keywords are deduplicated.

### Does Bulk Generation retry failed provider requests automatically?
No automatic provider retries are part of the current bulk job policy. The interface may expose a manual retry action for eligible failed jobs.

### Does Bulk Generation publish articles?
No. It creates drafts. Scheduling completed drafts is a separate Publishing workflow action.

## Publishing and SEO

### What does the Quality Gate check?
It checks the article and WordPress post against technical integrity and configured publishing policies such as excerpt, metadata, category, research-source linkage, title length, and word count. It does not externally fact-check the article.

### Does SEO analysis guarantee Google rankings?
No. It evaluates implemented on-page and readability signals. Search rankings depend on many external factors.

### Are SEO metadata recommendations applied automatically?
No. Applying recommended metadata is an explicit action. Internal-link suggestions are not inserted automatically.

### Which SEO plugins are supported?
The code includes Yoast SEO and Rank Math adapters. The SEO integration settings select a target; auto-detection refuses an ambiguous configuration when both are active.

## Licensing

### Does a Premium plugin build mean I have Premium access?
No. The resolved entitlement depends on verified provider/license state. A build label or account display alone is not sufficient proof.

### Does the Freemius trial start when I activate the plugin?
No. The Global-channel cardless trial requires explicit user action after the Freemius opt-in/registration prerequisites and a successful verified `start_trial` result.

### Can I restart the trial by deactivating and reactivating the plugin?
The implementation checks Freemius trial utilization and does not treat plugin reactivation as a new trial enrollment.

### What happens if license verification is unavailable?
The entitlement resolver is fail-closed. An unverified or unknown state does not grant Premium access. Bounded offline and grace behavior is enforced by the resolver.

### Should I enter a Freemius Secret Key in the plugin?
No. Freemius account connection is handled through the native SDK. Never paste a Freemius Secret Key into the plugin.

### What is the Indonesia licensing channel?
The Indonesia channel uses the ArchonDigital License Server provider. Enter an ArchonDigital license key only in the dedicated field shown for that channel.

## Data and maintenance

### Does deactivation delete generated WordPress posts?
Generated WordPress posts are WordPress content. Plugin deactivation is designed to preserve plugin data. Always back up the site before maintenance.

### Does uninstall delete all plugin data?
Do not assume that. Review the current `uninstall.php` and release-specific uninstall policy before removing the plugin. Keep a database backup.

### Can I change the distribution channel in wp-config.php?
Only as part of a planned deployment using the matching distribution build and provider configuration. Changing the channel casually can isolate the wrong provider and affect license/update behavior.
