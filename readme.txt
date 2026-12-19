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
* Explicit production preflight guidance for the server-side master key and Freemius public SDK key.

AI-generated content requires human review. Neither SEO analysis nor the publishing Quality Gate guarantees factual accuracy or search-engine rankings.

This is a release-candidate build for controlled WordPress testing. It is not a claim that the plugin is listed in the WordPress.org directory or that a public commercial release has been published.

== Requirements ==

* WordPress 6.8 or newer.
* PHP 8.2 or newer.
* A configured ADAB_MASTER_KEY before saving encrypted provider credentials or activating the ArchonDigital license-server provider.
* ADAB_FREEMIUS_PUBLIC_KEY from the Freemius product dashboard for the Global (Freemius) distribution channel.
* An API key for the selected AI provider.
* A Tavily API key only when using Web Research.

== Installation ==

1. Back up your WordPress files and database.
2. Upload the `archondigital-autoblog` plugin ZIP through Plugins > Add New > Upload Plugin, or copy the plugin folder into `wp-content/plugins/`.
3. Configure the server-side constants below in `wp-config.php`, above the line that says `That's all, stop editing!`.
4. Keep the master key in a secure password manager or secrets manager. Never commit it or share it in screenshots, logs, or support messages.
5. Activate ArchonDigital AutoBlog from the Plugins screen, or refresh the License & Edition page if it is already active.
6. Open AutoBlog > License & Edition and confirm the configuration diagnostics are clear before connecting Freemius or activating a license.

=== Required server-side configuration ===

Generate a unique 32-byte master key on the server or a trusted local machine. For example, with OpenSSL:

```sh
openssl rand -hex 32
```

Add the generated 64-character hexadecimal value and the product's Freemius **Public Key** to `wp-config.php`:

```php
define( 'ADAB_MASTER_KEY', 'REPLACE_WITH_YOUR_UNIQUE_64_CHARACTER_HEX_KEY' );
define( 'ADAB_FREEMIUS_PUBLIC_KEY', 'REPLACE_WITH_THE_PUBLIC_KEY_FROM_FREEMIUS' );
```

Configuration rules:

* Obtain the Freemius public key from the Freemius dashboard for ArchonDigital AutoBlog product ID 49149. It must be the public key beginning with `pk_`.
* Do not use a Freemius secret key, API secret, or private credential in place of the public key.
* Do not use the example placeholders as real values.
* Do not generate a new master key each time the site loads. Keep the same key and back it up securely, separately from the database.
* If a valid master key was already used to encrypt existing credentials, retain that exact key. Replacing it can make existing encrypted data unreadable.
* The plugin never stores plaintext provider keys or instance tokens as a fallback. Missing or invalid configuration keeps protected operations disabled.
* The Global channel uses Freemius. The Indonesia channel uses the separate ArchonDigital license server and does not load the Freemius SDK.

If the hosting environment provides environment variables, the same names may be configured there instead of PHP constants. Do not place secrets in the plugin directory, database options, Git, or this ZIP.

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

= Why does the License page report Master Key Unavailable? =

The server has not supplied a valid ADAB_MASTER_KEY. Configure the constant or environment variable as described above. The plugin deliberately does not fall back to WordPress salts or plaintext storage.

= Why does the License page report Freemius SDK Unavailable? =

The Global channel requires ADAB_FREEMIUS_PUBLIC_KEY from the Freemius dashboard for product 49149. Configure the public key as described above. The plugin cannot derive or safely invent this value.

== Changelog ==

= 0.1.1 =
* Release candidate: document required server-side encryption and Freemius SDK configuration.
* Clarify fail-closed behavior and production license preflight requirements.

= 0.1.0 =
* Repository version identifier. Consult the project repository for the current implementation and release notes.
