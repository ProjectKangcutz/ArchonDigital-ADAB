=== ArchonDigital AutoBlog ===
Contributors: archondigital
Tags: ai, content, article-generation, wordpress, seo
Requires at least: 6.8
Requires PHP: 8.2
Tested up to: 7.2
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI-assisted WordPress article drafting with optional web research, draft batch processing, publishing controls, and on-page SEO analysis.

== Description ==

ArchonDigital AutoBlog helps WordPress site administrators create and manage AI-assisted article drafts.

Features implemented in the repository include:

* Single article generation using configured OpenAI or Google Gemini providers.
* Optional Tavily web research for eligible Premium sites.
* Premium bulk generation with up to 50 unique keywords per batch. Batch jobs create WordPress drafts and do not automatically publish.
* An Article Library for reviewing AutoBlog-managed content and linked WordPress posts.
* A publishing workflow with a configurable Quality Gate and WordPress scheduling.
* Deterministic on-page SEO and readability analysis.
* Optional AI SEO recommendations and internal-link suggestions where the current entitlement allows them.
* Server-side encrypted provider credentials when a valid ADAB_MASTER_KEY and supported cryptographic algorithm are available.
* License and entitlement resolution with distribution-channel isolation.

AI-generated content requires human review. Neither SEO analysis nor the publishing Quality Gate guarantees factual accuracy or search-engine rankings.

The repository currently identifies the plugin as version 0.1.0. This readme does not claim that the plugin is listed in the WordPress.org directory or that a public release has been published.

== Requirements ==

* WordPress 6.8 or newer.
* PHP 8.2 or newer.
* A configured ADAB_MASTER_KEY before saving encrypted provider credentials.
* An API key for the selected AI provider.
* A Tavily API key only when using Web Research.

== Installation ==

1. Back up your WordPress files and database.
2. Upload the `archondigital-autoblog` plugin ZIP through Plugins > Add New > Upload Plugin, or copy the plugin folder into `wp-content/plugins/`.
3. Activate ArchonDigital AutoBlog from the Plugins screen.
4. Configure ADAB_MASTER_KEY in wp-config.php before saving provider credentials. Follow the Security documentation in the source repository.
5. Open AutoBlog > Providers, configure OpenAI or Google Gemini, and test the connection.
6. Follow the Quick Start and User Guide in the source repository.

== Frequently Asked Questions ==

= Does the plugin publish generated articles automatically? =

Single generation and Bulk Generation create WordPress drafts. Publishing and scheduling are separate workflow actions. Auto-Publish is disabled by default.

= Do I need an AI provider API key? =

Yes. Configure a supported provider (OpenAI or Google Gemini) and supply your own API key. The plugin does not include AI provider usage.

= Is Tavily required? =

No. AI-Only generation is available without Tavily. Web Research requires a configured Tavily key and the relevant Premium entitlement.

= Does the plugin guarantee SEO rankings? =

No. SEO analysis evaluates implemented on-page and readability signals. Search rankings depend on many external factors.

= Does deactivating the plugin delete generated WordPress posts? =

The plugin's deactivation lifecycle is designed to preserve plugin data. Generated WordPress posts remain WordPress content. Always maintain a backup before upgrades, deactivation, or uninstall operations.

= Can a Freemius trial start automatically when the plugin is activated? =

No. The native cardless trial is an explicit, user-initiated action and is subject to Freemius eligibility checks in the Global distribution channel.

== Changelog ==

= 0.1.0 =
* Repository version identifier. Consult the project repository for the current implementation and release notes.
