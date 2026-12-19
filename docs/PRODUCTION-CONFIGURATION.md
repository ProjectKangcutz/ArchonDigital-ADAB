# Production Configuration and Release-Candidate Preflight

This guide covers the two server-side settings surfaced by the License & Edition screen.

## 1. ADAB_MASTER_KEY

The key protects provider credentials and ArchonDigital license instance tokens at rest. It is not a WordPress option and must not be bundled in the plugin ZIP.

Generate a unique 32-byte key (64 hexadecimal characters) using a trusted server shell or local machine:

```sh
openssl rand -hex 32
```

Configure it in the site's `wp-config.php`, above the "That's all, stop editing!" line:

```php
define( 'ADAB_MASTER_KEY', 'YOUR_UNIQUE_64_CHARACTER_HEX_VALUE' );
```

Alternatively, set the `ADAB_MASTER_KEY` environment variable in the hosting control panel/runtime.

Operational requirements:

- Keep the same key across requests and deployments.
- Back it up securely outside the WordPress database and web root.
- Never commit it, put it in plugin source, paste it into support tickets, or include it in screenshots/logs.
- If encrypted credentials already exist, do not replace their key without a tested migration/rotation plan.
- Do not substitute WordPress salts. The plugin intentionally has no plaintext fallback.

A valid key must be 64 hex characters, base64 decoding to 32 bytes, or raw 32-byte material. Sodium XChaCha20-Poly1305 is preferred; OpenSSL AES-256-GCM is the fallback.

## 2. ADAB_FREEMIUS_PUBLIC_KEY

The Global channel initializes the official Freemius SDK only when the product public key is configured. Obtain the **Public Key** for ArchonDigital AutoBlog product ID `49149` from the Freemius dashboard. It must match the SDK's expected `pk_...` format.

Configure it in `wp-config.php`:

```php
define( 'ADAB_FREEMIUS_PUBLIC_KEY', 'pk_REPLACE_WITH_THE_REAL_PRODUCT_PUBLIC_KEY' );
```

Or provide the same name as a server environment variable.

Do not use a Freemius secret key or API secret. The public key is not derivable from the product ID; never invent or hardcode a guessed value.

## 3. Combined configuration example

Place both definitions before WordPress loads `wp-settings.php`:

```php
define( 'ADAB_MASTER_KEY', 'YOUR_UNIQUE_64_CHARACTER_HEX_VALUE' );
define( 'ADAB_FREEMIUS_PUBLIC_KEY', 'pk_YOUR_REAL_FREEMIUS_PRODUCT_PUBLIC_KEY' );
```

The values above are placeholders, not working credentials. Replace them on the server only.

## 4. Verification after configuration

1. Load the WordPress admin and open AutoBlog > License & Edition.
2. Confirm the Master Key Unavailable notice is gone.
3. Confirm the Freemius SDK Unavailable notice is gone and the SDK readiness/diagnostic state reports loaded.
4. Complete the Freemius opt-in from the License & Edition page.
5. Start the native cardless trial only through the explicit Start 30-Day Premium Trial action, after Freemius confirms eligibility.
6. Confirm the trial/paid state through the SDK and verify the resolved edition. Never manually edit entitlement options.
7. For the Indonesia channel, validate the separate ArchonDigital license API and signed response contract; the Freemius SDK is intentionally isolated there.

## 5. Release-candidate safety

- The ZIP must never contain either configuration value.
- Missing or invalid values must continue to fail closed.
- No plaintext instance-token fallback is permitted.
- A successful PHP lint or ZIP inspection does not prove live Freemius opt-in, trial, paid-license, or remote license-server E2E behavior.
- Test clean installation and upgrade on a staging copy before replacing a production plugin.
