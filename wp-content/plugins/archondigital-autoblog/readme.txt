=== ArchonDigital AutoBlog ===
Contributors: archondigital
Tags: ai, content, article-generation, wordpress, seo
Requires at least: 6.8
Requires PHP: 8.2
Tested up to: 7.2
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI-assisted WordPress article drafting with optional web research, draft batch processing, publishing controls, and on-page SEO analysis.

== Description ==

ArchonDigital AutoBlog helps WordPress site administrators create and manage AI-assisted article drafts.

Features include Prompt Studio with explicit approval and immutable snapshots (Stage 9.10), single article generation, optional Tavily research, Premium bulk draft generation, an Article Library, editorial publishing controls, deterministic SEO analysis, optional AI SEO recommendations, encrypted provider credentials, and distribution-channel-aware license resolution.

The Global Freemius SDK uses the dashboard-issued public product key bundled as non-secret product metadata. No Freemius private credential is bundled.

AI-generated content requires human review. SEO analysis and the publishing Quality Gate do not guarantee factual accuracy or search-engine rankings.

Version 1.0.0 is prepared as the first feature-complete release through Stage 9.10 (Prompt Studio & Approval Workflow). This readme does not assert that the plugin is listed in the WordPress.org directory.

== Requirements ==

* WordPress 6.8 or newer.
* PHP 8.2 or newer.
* Standard WordPress security salts configured in wp-config.php; the plugin creates its installation key automatically. Existing installations with a legacy ADAB_MASTER_KEY should keep that same value.
* An API key for the selected AI provider.
* A Tavily API key only when using Web Research.

The Global Freemius Public Key is bundled in the plugin and can optionally be overridden with ADAB_FREEMIUS_PUBLIC_KEY. Do not place a Freemius secret key or WP.org gatekeeper token in wp-config.php, the plugin, Git, or support messages.

== Installation ==

1. Back up your WordPress files and database.
2. Upload the archondigital-autoblog plugin ZIP through Plugins > Add New > Upload Plugin, or copy the plugin folder into wp-content/plugins/.
3. Activate ArchonDigital AutoBlog; the Secure Key Manager initializes automatically.
4. Open AutoBlog > License & Edition and verify that the Freemius SDK loads on the Global channel and secure key storage is available.
5. Open AutoBlog > Providers, configure OpenAI or Google Gemini, and test the connection.

== Frequently Asked Questions ==

= Does the plugin publish generated articles automatically? =

Single generation and Bulk Generation create WordPress drafts. Publishing and scheduling are separate workflow actions. Auto-Publish is disabled by default.

= Is Tavily required? =

No. AI-Only generation is available without Tavily. Web Research requires a configured Tavily key and the relevant Premium entitlement.

= Does the plugin guarantee SEO rankings? =

No. SEO analysis evaluates implemented on-page and readability signals. Search rankings depend on many external factors.

= Does deactivating the plugin delete generated WordPress posts? =

The plugin's deactivation lifecycle is designed to preserve plugin data. Generated WordPress posts remain WordPress content. Always maintain a backup before upgrades, deactivation, or uninstall operations.

= Can a Freemius trial start automatically when the plugin is activated? =

No. The native cardless trial is an explicit, user-initiated action and is subject to Freemius eligibility checks in the Global distribution channel.

= Does the client need to configure ADAB_MASTER_KEY manually? =

No. New installations initialize a random key automatically using the Secure Key Manager. Existing installations that already encrypted data with a manually configured ADAB_MASTER_KEY must retain that same key until a supported migration is completed.

= Why does the License page report Freemius SDK Unavailable? =

The plugin includes the public key supplied by the Freemius product dashboard. If the SDK remains unavailable, check that the bundled SDK files exist and are readable, the distribution channel is global_pro or wp_org_free, and any optional ADAB_FREEMIUS_PUBLIC_KEY override is valid. No secret key is required for SDK initialization.

== Changelog ==

= 1.0.0 =
* Feature-complete release through Stage 9.10: Prompt Studio & Approval Workflow with immutable approved snapshots, SHA-256 hash verification, version history, word/character length measurement, bounded single expansion, and single/bulk draft-only integration.
* Added database schema v8 (`adab_prompts` and `adab_prompt_versions`, 14 InnoDB tables total using dynamic `$wpdb->prefix`).
* Hardened Secure Key Manager (`KeyManager::normalize_key()`) to normalize 64-character hex, raw 32-byte, or strict base64-encoded 32-byte keys and fail closed with `invalid_master_key` on invalid inputs.
* Aligned License page missing-key warning assertion (Suite 18) and Secure Key Manager standalone contract tests (Suite 26).
* Verified prior to version metadata bump via owner-reported local regression suite (2,265 PASS / 0 FAIL). Re-run validation and clean-install packaging verification before tagging `v1.0.0`.

= 0.1.1 =
* Configure Freemius using the dashboard-issued public product key.
* Align SDK menu configuration with the official Freemius dashboard snippet.
* Document server-side master-key requirements and fail-closed behavior.

= 0.1.0 =
* Initial repository version.
