# Archon Medika — Dokumentasi Tema WordPress

**Archon Medika** adalah tema WordPress klasik yang dikembangkan oleh **[Archon Digital](https://archondigital.web.id/)** menggunakan PHP, HTML5 semantik, CSS3 modern, dan Vanilla JavaScript untuk apotek modern serta katalog produk kesehatan keluarga. Tema ini mempertahankan hirarki visual dari desain Google Stitch serta dapat dikustomisasi melalui WordPress Customizer tanpa menyentuh kode sumber.

- **Pengembang Tema**: Archon Digital ([https://archondigital.web.id/](https://archondigital.web.id/))
- **Lisensi**: GNU General Public License v2 or later

## 1. Persyaratan Sistem

- WordPress 6.4 atau lebih baru
- PHP 8.0 atau lebih baru
- Opsional: WooCommerce (untuk katalog produk, keranjang, checkout, dan akun pelanggan)

## 2. Cara Instalasi

1. Unduh file `archon-medika.zip`.
2. Masuk ke **WordPress Dashboard → Appearance → Themes → Add New Theme → Upload Theme**.
3. Unggah `archon-medika.zip`, lalu klik **Install Now** dan **Activate**.
4. (Opsional) Jika membutuhkan fitur toko online, pasang dan aktifkan plugin resmi gratis **WooCommerce** dari **Plugins → Add New**.

## 3. Panduan Konfigurasi Tema

Buka **Appearance → Customize** untuk mengatur seluruh elemen utama:

- **Site Identity**: Unggah logo apotek kustom (`Custom Logo`), judul situs, dan ikon situs.
- **Pengaturan Archon Medika → Warna & Tipografi**: Ubah warna Primary (`#16865B`), Secondary (`#DFF4E9`), Accent (`#34B77A`), serta pilihan font heading (`Plus Jakarta Sans` atau `Poppins`).
- **Pengaturan Archon Medika → Kontak, Jam Buka & Media Sosial**: Atur teks Announcement Bar, tagline, nomor WhatsApp tampilan, tautan WhatsApp (`https://wa.me/...`), email, alamat usaha, jam operasional, dan tautan Instagram.
- **Pengaturan Archon Medika → Integrasi Google Maps**: Perbarui URL embed Google Maps dan URL petunjuk arah ke lokasi apotek terverifikasi.
- **Pengaturan Archon Medika → Konten Hero & Tentang Kami**: Edit teks kicker, judul hero, deskripsi, tombol CTA, gambar hero, serta konten dan gambar Tentang Kami.
- **Pengaturan Archon Medika → Visibilitas Bagian Beranda**: Tampilkan atau sembunyikan masing-masing dari 14 bagian beranda secara individual.
- **Pengaturan Archon Medika → Footer & Hak Cipta**: Atur deskripsi footer, teks copyright, catatan kepatuhan, serta visibilitas kredit pengembang (*Website dikembangkan oleh Archon Digital*).
- **Metadata & SEO Bisnis**: Tema tidak mencetak meta tag SEO atau schema duplikat; pengelolaan metadata SEO penuh diserahkan kepada WordPress dan plugin SEO seperti **The SEO Framework** atau **Yoast SEO** agar identitas bisnis **Archon Medika** tetap terjaga.

### Template Halaman Bawaan (`templates/`)

Buat halaman baru di **Pages → Add New** lalu pilih template pada panel **Page Attributes / Template**:
- **Tentang Kami — Archon Medika** (`templates/page-about.php`)
- **Kontak & Lokasi — Archon Medika** (`templates/page-contact.php`) — mendukung formulir kontak bawaan ber-nonce serta shortcode Contact Form 7.
- **FAQ — Archon Medika** (`templates/page-faq.php`)
- **Layanan Apotek — Archon Medika** (`templates/page-services.php`)
- **Halaman Kebijakan & Informasi — Archon Medika** (`templates/page-policy.php`) — untuk Kebijakan Privasi, Syarat & Ketentuan, Pengiriman, dan Pengembalian Dana.

### Pengamanan Produk Resep di WooCommerce

Pada editor produk WooCommerce (**Product Data → General**), tersedia kotak centang **Memerlukan Resep Dokter**. Jika dicentang:
1. Pembelian otomatis / Add to Cart dinonaktifkan.
2. Halaman detail produk menampilkan pemberitahuan verifikasi resep resmi dan tombol konsultasi WhatsApp ke apoteker.

## 4. Daftar Data Placeholder yang Harus Diganti Sebelum Peluncuran

Sebelum situs dipublikasikan secara komersial, administrator **wajib** mengganti data prototipe berikut:
1. **Alamat Usaha & Google Maps**: Saat ini mengarah ke area umum *Cikokol, Kota Tangerang, Banten 15117*. Ganti dengan alamat gerai resmi dan URL embed Google Maps yang terverifikasi.
2. **Nomor WhatsApp & Email**: Ganti `+62 800-0000-0000 (Demo)` dan `halo@archonmedika.example` dengan kontak apotek resmi.
3. **Jam Operasional**: Sesuaikan jam operasional nyata apotek dan jadwal apoteker penanggung jawab.
4. **Informasi Izin Apotek & Tenaga Kefarmasian**: Tambahkan nomor SIA, SIPA, dan identitas apoteker resmi sesuai regulasi Kementerian Kesehatan RI pada halaman Tentang Kami / Footer.
5. **Katalog Produk & Harga**: Ganti produk demonstrasi (`Demo Vita`, `Demo Care`, `Demo Hygiene`, `Demo Health`) dengan produk asli beserta izin edar BPOM / Kemenkes yang valid.
6. **Artikel Edukasi Kesehatan & Testimoni**: Tinjau ulang seluruh materi edukasi oleh tenaga kesehatan yang kompeten, dan ganti testimoni sampel dengan ulasan pelanggan asli yang sah.
7. **Halaman Kebijakan**: Lengkapi halaman Kebijakan Privasi, Syarat & Ketentuan, Pengiriman, dan Pengembalian Barang.
