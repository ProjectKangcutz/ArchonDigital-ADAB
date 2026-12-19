=== ArchonDigital AutoBlog ===
Contributors: archondigital
Tags: ai, content, article-generation, wordpress, seo
Requires at least: 6.8
Requires PHP: 8.2
Tested up to: 7.2
Stable tag: 0.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI-assisted WordPress article drafting with optional web research, draft batch processing, publishing controls, and on-page SEO analysis.

== Description ==

ArchonDigital AutoBlog helps WordPress site administrators create and manage AI-assisted article drafts.

Features include single article generation, optional Tavily research, Premium bulk draft generation, an Article Library, editorial publishing controls, deterministic SEO analysis, optional AI SEO recommendations, encrypted provider credentials, and distribution-channel-aware license resolution.

The Global Freemius SDK uses the dashboard-issued public product key bundled as non-secret product metadata. No Freemius private credential is bundled.

AI-generated content requires human review. SEO analysis and the publishing Quality Gate do not guarantee factual accuracy or search-engine rankings.

This is a release-candidate build for controlled WordPress testing. It is not a claim that the plugin is listed in the WordPress.org directory or that a public commercial release has been published.

== Requirements ==

* WordPress 6.8 or newer.
* PHP 8.2 or newer.
* A configured ADAB_MASTER_KEY before saving encrypted provider credentials or activating the ArchonDigital license-server provider.
* An API key for the selected AI provider.
* A Tavily API key only when using Web Research.

The Global Freemius Public Key is bundled in the plugin and can optionally be overridden with ADAB_FREEMIUS_PUBLIC_KEY. Do not place a Freemius secret key or WP.org gatekeeper token in wp-config.php, the plugin, Git, or support messages.

== Installation ==

1. Back up your WordPress files and database.
2. Upload the archondigital-autoblog plugin ZIP through Plugins > Add New > Upload Plugin, or copy the plugin folder into wp-content/plugins/.
3. Configure ADAB_MASTER_KEY in wp-config.php or the server environment before saving encrypted provider credentials. Follow docs/PRODUCTION-CONFIGURATION.md in the source repository.
4. Activate ArchonDigital AutoBlog from the Plugins screen.
5. Open AutoBlog > License & Edition and verify that the Freemius SDK loads on the Global channel.
6. Open AutoBlog > Providers, configure OpenAI or Google Gemini, and test the connection.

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

= Why does the License page report Master Key Unavailable? =

The server has not supplied a valid ADAB_MASTER_KEY. Configure it as described in the production configuration guide. The plugin deliberately does not fall back to WordPress salts or plaintext storage.

= Why does the License page report Freemius SDK Unavailable? =

The plugin includes the public key supplied by the Freemius product dashboard. If the SDK remains unavailable, check that the bundled SDK files exist and are readable, the distribution channel is global_pro or wp_org_free, and any optional ADAB_FREEMIUS_PUBLIC_KEY override is valid. No secret key is required for SDK initialization.

== Changelog ==

= 0.1.1 =
* Configure Freemius using the dashboard-issued public product key.
* Align SDK menu configuration with the official Freemius dashboard snippet.
* Document server-side master-key requirements and fail-closed behavior.

= 0.1.0 =
* Initial repository version.
