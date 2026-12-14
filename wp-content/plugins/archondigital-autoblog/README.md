# ArchonDigital AutoBlog

Repository khusus plugin WordPress **ArchonDigital AutoBlog** (standalone WordPress plugin repository).

## Status Tahap Pengembangan

Repository ini berisi implementasi **Tahap 1–8B (`0.1.0`)** dengan arsitektur Modular Monolith berbasis PHP 8.2+ dan WordPress 6.8+:

- **Entry point plugin**: `archondigital-autoblog.php` dan `uninstall.php`
- **Namespace & Autoloader**: `ArchonDigital\AutoBlog\*` (`includes/Autoloader.php`)
- **Database & Migrasi**: 12 tabel berprefix dinamis (`$wpdb->prefix . 'adab_*'`) dengan engine `InnoDB` dan migrasi idempoten (`includes/Database/`, schema v1→v7)
- **Keamanan**: Capabilities + nonce (`includes/Security/Capabilities.php`, `includes/Admin/Admin.php`) dan enkripsi AEAD Sodium XChaCha20-Poly1305 / OpenSSL AES-256-GCM fail-closed (`includes/Security/SecretManager.php`)
- **Feature Entitlements, License Core & Dual-Channel Licensing (Stage 8A–8B)**:
  - Registry fitur (`includes/Features/FeatureManager.php`) didelegasikan penuh ke `EntitlementResolver` dan `LicenseManager` (`includes/License/`) dengan validasi fail-closed tanpa plaintext license key/secret dan tanpa bypass produksi
  - **Global Channel (`freemius`, USD)**: Adapter `FreemiusLicenseProvider` membungkus Freemius WordPress SDK resmi (`fs_dynamic_init()` dengan singleton double-init guard)
  - **Indonesia Channel (`woocommerce`, IDR)**: Adapter `WooCommerceLicenseProvider` untuk **License Manager for WooCommerce (`lmfwc/v2`)** dan checkout WooCommerce + Midtrans via server-side Broker bridge + server-side 30-day Trial Authority (Xendit tidak termasuk Stage 8B)
  - **Isolasi Distribusi (`UpdateGuard`)**: Tiga build marker (`wp_org_free`, `global_pro`, `indonesia_pro` melalui `ADAB_DISTRIBUTION_CHANNEL`) plus layar admin `AutoBlog → License` (`includes/Admin/LicensePage.php`)
- **AI, Web Research, Bulk & Publishing**: BYOK LLM (`includes/Providers/`), Tavily Web Research (`includes/Research/`), Single Draft Generation (`includes/Generation/`), Batch Queue Engine (`includes/Bulk/`), serta Quality Gate & Native WP Scheduling (`includes/Publishing/`)
- **SEO Intelligence & Content Scoring (Stage 7)**: 12 pemeriksaan SEO deterministik, keterbacaan terpisah EN/ID, skoring berbobot, saran tautan internal, integrasi aman Yoast SEO / Rank Math, rekomendasi AI opsional, serta riwayat analisis (`includes/SEO/`, `includes/Admin/SEOPage.php`)
- **Logging & Dashboard**: Structured logger dengan redaksi rahasia (`includes/Logging/Logger.php`) dan layar admin di bawah `AutoBlog` (`includes/Admin/`)

## Instalasi & Konfigurasi ke WordPress

1. Clone atau tempatkan isi repository ini ke direktori plugin WordPress sebagai `wp-content/plugins/archondigital-autoblog/`:
   ```bash
   git clone https://github.com/ProjectKangcutz/ArchonDigital-ADAB.git wp-content/plugins/archondigital-autoblog
   ```
2. Aktifkan plugin **ArchonDigital AutoBlog** melalui menu **Plugins** di wp-admin.
3. *(Opsional untuk Secret Manager)* Konfigurasikan `ADAB_MASTER_KEY` di `wp-config.php` atau environment variable server (lihat `docs/SECURITY.md`).
4. *(Konfigurasi Stage 8B Licensing)* Atur konstanta sesuai distribusi/channel aktif (lihat detail di `docs/ARCHITECTURE.md`):
   - `ADAB_DISTRIBUTION_CHANNEL`: `'wp_org_free'` (default), `'global_pro'`, atau `'indonesia_pro'`
   - Global (Freemius): `ADAB_FREEMIUS_PRODUCT_ID`, `ADAB_FREEMIUS_PUBLIC_KEY`, `ADAB_FREEMIUS_PLAN_MAP` + paket resmi `vendor/freemius/start.php`
   - Indonesia (WooCommerce): `ADAB_WC_PRODUCT_PLAN_MAP` dan konfigurasi server-side Broker bridge + Trial Authority (tanpa `consumer_key` / `consumer_secret` di plugin)

## Dokumentasi & Pengujian

- `docs/ARCHITECTURE.md` — Struktur modul, siklus hidup plugin, arsitektur Stage 8A–8B Dual-Channel Licensing, spesifikasi Broker API, & isolasi distribusi
- `docs/DATABASE.md` — Skema 12 tabel database v7 dan kebijakan idempotensi
- `docs/SECURITY.md` — Model keamanan, capability, License Core, Dual-Channel security boundaries, dan konfigurasi `ADAB_MASTER_KEY`
- `docs/TESTING.md` — Panduan menjalankan test suite mandiri (`tests/run.php`, Suites `01–18`) pada lingkungan PHP 8.2+ & WordPress 6.8+

> **Catatan distribusi**: `.distignore` mengecualikan `tests/`, `docs/`, dan metadata pengembangan saat pembuatan paket distribusi plugin.
