# ArchonDigital AutoBlog

Repository khusus plugin WordPress **ArchonDigital AutoBlog** (standalone WordPress plugin repository).

## Status Tahap Pengembangan

Repository ini berisi implementasi **Tahap 1 (Foundation Stage / `0.1.0`)** dengan arsitektur Modular Monolith berbasis PHP 8.2+ dan WordPress 6.8+:

- **Entry point plugin**: `archondigital-autoblog.php` dan `uninstall.php`
- **Namespace & Autoloader**: `ArchonDigital\AutoBlog\*` (`includes/Autoloader.php`)
- **Database & Migrasi**: 10 tabel berprefix dinamis (`$wpdb->prefix . 'adab_*'`) dengan engine `InnoDB` dan migrasi idempoten (`includes/Database/`)
- **Keamanan**: Capabilities + nonce (`includes/Security/Capabilities.php`, `includes/Admin/Admin.php`) dan enkripsi AEAD Sodium XChaCha20-Poly1305 / OpenSSL AES-256-GCM fail-closed (`includes/Security/SecretManager.php`)
- **Feature Entitlements**: Registry Free/Premium (`includes/Features/FeatureManager.php`)
- **Logging & Dashboard**: Structured logger dengan redaksi rahasia (`includes/Logging/Logger.php`) dan admin status dashboard (`includes/Admin/Dashboard.php`)

## Instalasi ke WordPress

1. Clone atau tempatkan isi repository ini ke direktori plugin WordPress sebagai `wp-content/plugins/archondigital-autoblog/`:
   ```bash
   git clone https://github.com/ProjectKangcutz/ArchonDigital-ADAB.git wp-content/plugins/archondigital-autoblog
   ```
2. Aktifkan plugin **ArchonDigital AutoBlog** melalui menu **Plugins** di wp-admin.
3. *(Opsional untuk Secret Manager)* Konfigurasikan `ADAB_MASTER_KEY` di `wp-config.php` atau environment variable server (lihat `docs/SECURITY.md`).

## Dokumentasi & Pengujian

- `docs/ARCHITECTURE.md` — Struktur modul dan siklus hidup plugin
- `docs/DATABASE.md` — Skema 10 tabel database v1 dan kebijakan idempotensi
- `docs/SECURITY.md` — Model keamanan, capability, dan konfigurasi `ADAB_MASTER_KEY`
- `docs/TESTING.md` — Panduan menjalankan test suite mandiri (`tests/run.php`) pada lingkungan PHP 8.2+ & WordPress 6.8+

> **Catatan distribusi**: `.distignore` mengecualikan `tests/`, `docs/`, dan metadata pengembangan saat pembuatan paket distribusi plugin.
