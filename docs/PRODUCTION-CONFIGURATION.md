# Production Configuration

## Freemius SDK

The Global Freemius integration is preconfigured with the product public key supplied by the Freemius dashboard for product ID 49149 and slug archon-digital-autoblog. The public key is non-secret product metadata and is bundled in the plugin. An operator may override it with ADAB_FREEMIUS_PUBLIC_KEY in wp-config.php or the server environment if the product key is rotated.

Do not add a Freemius secret key, WP.org gatekeeper token, WP_FS__DEV_MODE, or WP_FS__SKIP_EMAIL_ACTIVATION to the plugin package or production configuration. The SDK does not require a private key in the client-side plugin bootstrap.

The SDK menu configuration follows the dashboard-provided slug and Settings parent. The plugin's own AutoBlog menu remains separate.

## ADAB_MASTER_KEY

ADAB_MASTER_KEY is a separate server-side secret used to encrypt provider credentials and license instance-token material. It is not part of Freemius configuration and must never be bundled in the plugin ZIP.

Generate a unique 32-byte key (64 hexadecimal characters) on a trusted machine or server:

```sh
openssl rand -hex 32
```

Add the generated value to wp-config.php above the line that says That's all, stop editing:

```php
define( 'ADAB_MASTER_KEY', 'REPLACE_WITH_YOUR_UNIQUE_64_CHARACTER_HEX_KEY' );
```

Alternatively, configure the ADAB_MASTER_KEY environment variable through the hosting environment.

Important:
- Replace the placeholder with a newly generated value; the example is not a working key.
- Keep the same key across requests and deployments.
- Back it up securely outside the web root and separately from the database.
- If existing data was encrypted using a previous key, do not replace it without a tested key-rotation/migration procedure.
- Do not substitute WordPress salts or store plaintext credentials/tokens.

## Verification

1. Open AutoBlog > License & Edition.
2. Confirm the Freemius SDK is loaded on the Global channel. If not, inspect SDK file availability, the selected distribution channel, and any ADAB_FREEMIUS_PUBLIC_KEY override.
3. Confirm the Master Key Unavailable diagnostic is gone after configuring a valid ADAB_MASTER_KEY.
4. Confirm provider credential encryption and license-token storage work without plaintext fallback.
5. Use the explicit user-initiated Freemius opt-in and Start 30-Day Premium Trial flow only after the SDK reports loaded and the account is eligible.

Successful PHP lint and ZIP verification do not prove live Freemius opt-in, trial, paid-license, or remote license-server E2E behavior.
