# Production Configuration

## Freemius SDK

The Global Freemius integration is preconfigured with the product public key supplied by the Freemius dashboard for product ID 49149 and slug `archon-digital-autoblog`. The public key is non-secret product metadata and is bundled in the plugin. An operator may override it with `ADAB_FREEMIUS_PUBLIC_KEY` if the product key is rotated.

Do not add a Freemius secret key, WP.org gatekeeper token, `WP_FS__DEV_MODE`, or `WP_FS__SKIP_EMAIL_ACTIVATION` to the plugin package or production configuration. The SDK does not require a private key in the client-side plugin bootstrap.

## Automatic Secure Key Manager

Clients do not need to add `ADAB_MASTER_KEY` to `wp-config.php`. On first activation, the plugin generates a random 32-byte installation key and stores it only as an authenticated encrypted envelope in a non-autoloaded WordPress option. The wrapping key is derived from the standard WordPress secret constants already present in `wp-config.php`. The raw installation key is never stored in the database or displayed in the admin UI.

Important:
- Back up `wp-config.php` (including its WordPress salts) together with the database.
- Keep the WordPress salts stable. Replacing them without first completing a supported key re-wrap procedure makes the stored installation key unavailable.
- Existing installations that already encrypted data using `ADAB_MASTER_KEY` continue to use that configured key. Do not remove or replace it until a tested migration is available.
- If encrypted legacy data exists but its original key is missing, the plugin refuses to create a replacement key. Restore the original key first.
- WordPress salts are used only to wrap a separately generated random data key; they are not used directly as the data-encryption key.
- There is no plaintext fallback.

An operator may define `ADAB_MASTER_KEY` or set the same-named server environment variable before first initialization for managed deployments. On an installation that already has a wrapped key, that existing key remains authoritative; adding a different override later does not replace it. Legacy installations with encrypted data and no wrapped key continue to use their existing `ADAB_MASTER_KEY`.

## Verification

1. Activate ArchonDigital AutoBlog.
2. Open AutoBlog > License & Edition and confirm secure key storage is available.
3. Open AutoBlog > Providers, save a provider credential, and confirm the connection test succeeds.
4. Confirm encrypted provider credentials and license instance-token storage remain available after deactivation/reactivation.
5. Back up and restore the database together with the matching `wp-config.php` salts in a staging environment before production use.
6. Use the explicit user-initiated Freemius opt-in and Start 30-Day Premium Trial flow only after the SDK reports loaded and the account is eligible.

Successful PHP lint and ZIP verification do not prove live Freemius opt-in, trial, paid-license, or remote license-server E2E behavior.
