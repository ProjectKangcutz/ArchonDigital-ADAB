=== ArchonDigital AutoBlog ===
Contributors: archondigital
Tags: autoblog, ai, content, foundation
Requires at least: 6.8
Requires PHP: 8.2
Tested up to: 7.2
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Foundation stage (Tahap 1) of ArchonDigital AutoBlog: database schema,
migrations, capabilities, secret encryption primitive, feature entitlements,
logging, and an admin status dashboard. Content generation, research,
publishing, and automation arrive in later stages.

== Description ==

ArchonDigital AutoBlog is developed by ArchonDigital (`https://archondigital.web.id/`).

* Official Website: https://archondigital.web.id/
* Author: ArchonDigital
* Text Domain: archondigital-autoblog

This release builds the plugin foundation only:

* 10 plugin database tables (InnoDB, dynamic table prefix) created by
  idempotent, version-guarded migrations.
* Four plugin capabilities granted to administrators at activation.
* A Secret Manager (Sodium XChaCha20-Poly1305, OpenSSL AES-256-GCM
  fallback) for future provider keys. The master key lives outside the
  database (wp-config.php constant or environment variable).
* A central Free/Premium feature registry.
* Structured logging that redacts secret-bearing context keys.
* An admin dashboard showing foundation, database, and security status.

Deactivation and uninstall preserve all data by design.

== Installation ==

1. Copy the `archondigital-autoblog` folder into `wp-content/plugins/`.
2. Plugins -> Add New -> Activate (or activate from the Plugins screen).
   Activation creates the 10 tables and grants capabilities to administrators.
3. Optional: define the secret master key before Stage 2 provider
   configuration. Generate one with:
   `php -r "echo base64_encode(random_bytes(32));"`
   Then add to wp-config.php (above "That's all, stop editing!"):
   `define( 'ADAB_MASTER_KEY', 'PASTE_BASE64_KEY_HERE' );`
   Or set the ADAB_MASTER_KEY environment variable. Never store the key
   in the database and never reuse WordPress salts as the master key.
4. Feature entitlements are controlled strictly by `LicenseRepository` and
   `EntitlementResolver` (`ADAB_EDITION` is ignored). Automated tests use
   CLI-guarded `EntitlementResolver::for_testing()` fixtures (`php tests/run.php`).

See the `docs/` folder for architecture, database schema, security, and
testing documentation.

== Frequently Asked Questions ==

= Does deactivation or uninstall delete data? =
No. Both preserve every table, the schema-version option, and granted
capabilities. Re-activation is safe and idempotent.

= Which providers are supported in this release? =
None yet. Stage 1 ships the encryption primitive only; provider
configuration arrives in Stage 2.

== Changelog ==

= 0.1.0 =
* Initial foundation release (Tahap 1).
