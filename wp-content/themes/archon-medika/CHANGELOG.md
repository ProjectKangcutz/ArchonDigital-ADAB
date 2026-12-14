# Changelog — Archon Medika

## [1.0.0] - 2026-12-11
### Added
- Implementasi penuh tema WordPress klasik **Archon Medika** yang dikembangkan oleh **Archon Digital** (`https://archondigital.web.id/`).
- Dukungan 16 bagian beranda modular di `template-parts/home/` dengan tombol visibilitas di WordPress Customizer.
- Template halaman khusus: Tentang Kami (`templates/page-about.php`), Kontak (`templates/page-contact.php`), FAQ (`templates/page-faq.php`), Layanan (`templates/page-services.php`), dan Kebijakan (`templates/page-policy.php`).
- Integrasi opsional **WooCommerce** (`inc/integrations/woocommerce.php`) lengkap dengan pengaman pembatasan pembelian otomatis untuk obat wajib resep dokter (`_archon_requires_prescription`).
- Atribusi pengembang **Archon Digital** pada metadata tema (`style.css`), komentar HTML standar, dokumentasi, dan kredit footer yang dapat diatur di Customizer (`archon_show_developer_credit`).
- Dukungan penuh sanitasi input, escaping output, nonce formulir kontak, aksesibilitas keyboard, `prefers-reduced-motion`, dan terjemahan (`archon-medika.pot`).
