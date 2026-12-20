=== Archon Booking & Queue QRIS ===
Contributors: archondigital
Tags: booking, appointment, queue, qris, midtrans
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 8.1
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Plugin standalone WordPress untuk reservasi jadwal layanan, manajemen antrean loket, dan pembayaran QRIS otomatis via Midtrans Core API tanpa WooCommerce.

== Description ==

**Archon Booking & Queue QRIS** membantu klinik, bengkel, salon, instansi layanan publik, dan bisnis jasa menerima pemesanan slot waktu, menerbitkan kode QRIS dinamis secara otomatis, memantau status pembayaran real-time, serta mengelola pemanggilan nomor antrean harian langsung dari WP Admin.

**Fitur Utama:**
* Standalone 100% tanpa WooCommerce atau dependency eksternal saat runtime.
* Manajemen Master Layanan (harga, durasi slot, kapasitas kuota, mode booking `scheduled`/`walk_in`/`both`, dan prefix antrean) beserta ringkasan metrik harian.
* Pengaturan Jam Operasional mingguan dan Tanggal Libur Khusus (Blackout Dates).
* Integrasi Midtrans Core API QRIS (`/v2/charge`) dengan verifikasi webhook SHA512 idempoten dan WP-Cron kedaluwarsa otomatis.
* Bypass QRIS otomatis untuk layanan gratis (`price = 0`) dengan penerbitan tiket antrean digital instan dan token tiket unik.
* Monitor Antrean Layar Publik auto-refresh dan Panel Operator Loket di WP Admin (`check_in`, `call_next`, `recall`, `skip`, `no_show`, `complete`) plus status refund terpisah (`none`, `refund_pending`, `refunded`).

== Shortcodes ==

* `[archon_booking_form]` — Menampilkan formulir booking real-time, pemilihan slot kuota, kode QRIS, countdown batas waktu, polling status pembayaran, dan tiket antrean digital.
  * Atribut opsional: `service_id` (contoh: `[archon_booking_form service_id="1"]`).
* `[archon_queue_display]` — Menampilkan papan monitor antrean aktif (`Sedang Dilayani`) dan daftar antrean menunggu hari berjalan dengan auto-refresh berkala.
  * Atribut opsional: `service_id` dan `refresh` dalam detik minimal `3` (contoh: `[archon_queue_display service_id="1" refresh="5"]`).

== Installation ==

1. Unggah file `archon-booking-qris.zip` melalui menu **Plugins → Add New → Upload Plugin** di WP Admin (atau ekstrak folder `archon-booking-qris` ke `/wp-content/plugins/`).
2. Aktifkan plugin melalui menu **Plugins**.
3. Buka menu **Archon Booking → Pengaturan** untuk mengisi kredensial Midtrans (Sandbox/Production) dan menyalin URL Webhook ke Midtrans Dashboard.
4. Tambahkan layanan di **Archon Booking → Layanan** serta jam operasional di **Archon Booking → Jadwal & Libur**.
5. Pasang shortcode `[archon_booking_form]` dan `[archon_queue_display]` pada halaman WordPress Anda.

== Frequently Asked Questions ==

= Apakah plugin ini membutuhkan WooCommerce? =
Tidak. Archon Booking & Queue QRIS berjalan mandiri menggunakan tabel kustom WordPress (`{$wpdb->prefix}abq_*`) dan REST API internal.

= Apa yang terjadi jika pelanggan membayar tepat saat status booking kedaluwarsa? =
Handler webhook Midtrans memvalidasi signature SHA512 dalam transaksi database terkunci, mengonfirmasi booking dari status `expired` menjadi `confirmed`, dan mencatat jejak pemulihan pada kolom `raw_payload`.

== Changelog ==

= 1.2.0 =
* Tambah modul monetisasi iklan otomatis Google AdSense untuk rilis gratis tanpa halaman pengaturan admin terpisah.
* Batasi penayangan iklan hanya pada area non-transaksi yang diizinkan (`admin_dashboard_bottom`, `frontend_header`, `frontend_content_bottom`, `frontend_footer`, `booking_page_header`, `booking_page_info`) dengan proteksi penuh di dalam formulir booking, QRIS, konfirmasi pembayaran, dan tiket.
* Muat skrip `adsbygoogle.js` maksimal satu kali per halaman secara bersyarat tanpa transmisi data pelanggan atau transaksi ke luar.

= 1.1.0 =
* Tambah dukungan mode layanan `scheduled`, `walk_in`, dan `both` untuk antrean langsung hari berjalan.
* Tambah `ticket_token` acak unik per booking dan validasi token pada endpoint cek status tiket.
* Tambah status booking `no_show` serta aksi panggil ulang antrean `skipped` pada Panel Operator Loket.
* Tambah kolom `refund_status` (`none`, `refund_pending`, `refunded`) pada `abq_transactions` terpisah dari status booking.
* Tambah ringkasan metrik harian pada halaman utama Archon Booking.

= 1.0.0 =
* Rilis komersial perdana Archon Booking & Queue QRIS.
* Skema database kustom (`abq_services`, `abq_schedules`, `abq_bookings`, `abq_transactions`).
* Panel admin Layanan, Jadwal & Libur, Pengaturan Midtrans, dan Operator Loket.
* Integrasi Midtrans Core API QRIS, webhook SHA512 idempoten, dan WP-Cron pembersihan kedaluwarsa.
* Shortcode frontend `[archon_booking_form]` dan `[archon_queue_display]`.
