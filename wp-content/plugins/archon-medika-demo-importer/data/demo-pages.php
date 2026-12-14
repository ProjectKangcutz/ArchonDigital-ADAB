<?php
/**
 * Demo pages using official templates from the Archon Medika WordPress theme.
 *
 * @package Archon_Medika_Demo_Importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Return definitions for the 11 required demo pages.
 *
 * @return array<int, array<string, mixed>>
 */
function amdi_get_demo_pages() {
	return array(
		array(
			'demo_id'  => 'page-beranda',
			'role'     => 'front',
			'title'    => 'Beranda',
			'slug'     => 'beranda',
			'template' => '',
			'content'  => '<p>Halaman utama Apotek Sehat Medika (Data Simulasi Demo Tema WordPress Archon Medika). Seluruh bagian beranda dirender melalui template beranda modular tema.</p>',
		),
		array(
			'demo_id'  => 'page-tentang-kami',
			'role'     => 'about',
			'title'    => 'Tentang Kami',
			'slug'     => 'tentang-kami',
			'template' => 'templates/page-about.php',
			'content'  => '<h2>Profil Apotek Sehat Medika (Data Simulasi Demo)</h2>
<p><strong>Pemberitahuan Penting:</strong> Halaman ini berisi contoh profil apotek untuk demonstrasi tema WordPress <em>Archon Medika</em>. Alamat Jl. Sehat Sentosa No. 25, Jakarta Selatan, nomor WhatsApp +62 800-0000-0000, serta email demo@example.com bukan kontak usaha operasional.</p>
<h3>Visi dan Komitmen Layanan</h3>
<p>Apotek Sehat Medika dirancang sebagai ilustrasi layanan apotek modern yang mendekatkan informasi produk kesehatan, suplemen harian, alat pemantau medis rumah tangga, serta edukasi kefarmasian yang bertanggung jawab bagi keluarga.</p>
<h3>Standar Informasi Kefarmasian</h3>
<ul>
<li>Menyediakan informasi produk yang jelas mencakup kemasan, penyimpanan, dan peringatan umum.</li>
<li>Menjalankan pemisahan yang tegas antara produk bebas dan produk yang memerlukan verifikasi resep dokter melalui fitur pengaman tema Archon Medika.</li>
<li>Dalam penggunaan produksi nyata, pengelola wajib menampilkan nomor Surat Izin Apotek (SIA), Surat Izin Praktik Apoteker (SIPA), dan nama Apoteker Penanggung Jawab resmi.</li>
</ul>',
		),
		array(
			'demo_id'  => 'page-kategori-produk',
			'role'     => 'categories',
			'title'    => 'Kategori Produk',
			'slug'     => 'kategori-produk',
			'template' => '',
			'content'  => '<p>Jelajahi kategori produk kesehatan simulasi di <strong>Apotek Sehat Medika (Demo)</strong>. Klik salah satu kategori di bawah ini untuk melihat daftar produk terkait.</p>
[product_categories columns="3" number="0" hide_empty="0"]
<p><em>Catatan: Seluruh kategori, daftar barang, dan harga yang tampil di situs ini merupakan data simulasi demonstrasi dan tidak menerima transaksi sungguhan.</em></p>',
		),
		array(
			'demo_id'  => 'page-semua-produk',
			'role'     => 'shop',
			'title'    => 'Semua Produk',
			'slug'     => 'produk',
			'template' => '',
			'content'  => '',
		),
		array(
			'demo_id'  => 'page-artikel-kesehatan',
			'role'     => 'posts',
			'title'    => 'Artikel Kesehatan',
			'slug'     => 'artikel-kesehatan',
			'template' => '',
			'content'  => '<p>Kumpulan artikel edukasi kesehatan keluarga untuk situs demo Apotek Sehat Medika.</p>',
		),
		array(
			'demo_id'  => 'page-cara-pemesanan',
			'role'     => 'how_to_order',
			'title'    => 'Cara Pemesanan',
			'slug'     => 'cara-pemesanan',
			'template' => 'templates/page-services.php',
			'content'  => '<h2>Alur Simulasi Pemesanan Produk Kesehatan</h2>
<p>Halaman ini menjelaskan contoh prosedur pemesanan produk pada demo <strong>Apotek Sehat Medika</strong> menggunakan tema Archon Medika:</p>
<ol>
<li><strong>Telusuri Katalog Produk:</strong> Gunakan halaman Semua Produk atau Kategori Produk untuk memilih kebutuhan kesehatan keluarga.</li>
<li><strong>Periksa Keterangan Produk:</strong> Baca deskripsi, aturan penyimpanan, serta label simulasi sebelum memasukkan barang ke daftar pesanan.</li>
<li><strong>Konfirmasi ke Tim Apotek (Demo):</strong> Untuk produk bebas, katalog dapat diuji hingga halaman keranjang/checkout demo (tanpa pembayaran nyata) atau konsultasikan melalui kontak simulasi WhatsApp.</li>
<li><strong>Verifikasi Obat Wajib Resep:</strong> Produk yang bertanda <em>Memerlukan Resep Dokter</em> tidak dapat dibeli bebas secara otomatis dan diarahkan ke prosedur verifikasi apoteker.</li>
</ol>
<p><em>Catatan: Tidak ada pembayaran online aktif maupun pengiriman barang nyata pada situs demo ini.</em></p>',
		),
		array(
			'demo_id'  => 'page-layanan-pengiriman',
			'role'     => 'shipping',
			'title'    => 'Layanan Pengiriman',
			'slug'     => 'layanan-pengiriman',
			'template' => 'templates/page-services.php',
			'content'  => '<h2>Informasi Simulasi Layanan Pengiriman Apotek</h2>
<p>Pada situs produksi apotek, bagian ini menginformasikan opsi pengantaran kurir lokal maupun pengambilan langsung di apotek. Sebagai bagian dari demo <strong>Apotek Sehat Medika</strong> (alamat simulasi: Jl. Sehat Sentosa No. 25, Jakarta Selatan):</p>
<ul>
<li><strong>Pengambilan di Gerai (Ilustrasi):</strong> Pelanggan dapat mengecek kesiapan produk terlebih dahulu melalui layanan informasi sebelum berkunjung.</li>
<li><strong>Pengiriman Lokal Area Layanan (Ilustrasi):</strong> Produk kesehatan tertentu membutuhkan kemasan aman yang terhindar dari panas berlebih dan guncangan selama di perjalanan.</li>
<li><strong>Pemberitahuan Simulasi:</strong> Seluruh jadwal pengantaran dan area layanan yang tampil di demo ini bersifat contoh konfigurasi dan tidak memproses pengiriman barang nyata.</li>
</ul>',
		),
		array(
			'demo_id'  => 'page-faq',
			'role'     => 'faq',
			'title'    => 'FAQ',
			'slug'     => 'faq',
			'template' => 'templates/page-faq.php',
			'content'  => '<p>Daftar pertanyaan yang sering diajukan seputar penggunaan demo Apotek Sehat Medika dan prosedur informasi produk.</p>',
		),
		array(
			'demo_id'  => 'page-kontak',
			'role'     => 'contact',
			'title'    => 'Kontak',
			'slug'     => 'kontak',
			'template' => 'templates/page-contact.php',
			'content'  => '',
		),
		array(
			'demo_id'  => 'page-kebijakan-privasi',
			'role'     => 'privacy',
			'title'    => 'Kebijakan Privasi',
			'slug'     => 'kebijakan-privasi',
			'template' => 'templates/page-policy.php',
			'content'  => '<h2>Kebijakan Privasi (Contoh Konten Demo)</h2>
<p>Dokumen ini merupakan contoh teks kebijakan privasi untuk situs demonstrasi <strong>Apotek Sehat Medika</strong>. Sebelum digunakan secara resmi di apotek berizin, pengelola situs wajib menyesuaikan seluruh isi kebijakan dengan ketentuan hukum perlindungan data pribadi yang berlaku di Indonesia.</p>
<h3>1. Data yang Dikumpulkan dalam Simulasi</h3>
<p>Formulir kontak demo tidak ditujukan untuk mengirimkan data rekam medis atau informasi sensitif pasien. Harap tidak memasukkan nomor identitas pribadi, resep asli, atau data pembayaran pada lingkungan demo.</p>
<h3>2. Penggunaan Informasi</h3>
<p>Dalam lingkungan operasional nyata, informasi pelanggan digunakan secara terbatas untuk melayani permintaan informasi produk, konfirmasi pesanan, serta verifikasi kefarmasian yang sah.</p>
<h3>3. Hubungi Pengelola Situs</h3>
<p>Kontak simulasi untuk demonstrasi tema ini adalah <strong>demo@example.com</strong> dengan alamat ilustrasi <strong>Jl. Sehat Sentosa No. 25, Jakarta Selatan</strong>.</p>',
		),
		array(
			'demo_id'  => 'page-syarat-ketentuan',
			'role'     => 'terms',
			'title'    => 'Syarat dan Ketentuan',
			'slug'     => 'syarat-ketentuan',
			'template' => 'templates/page-policy.php',
			'content'  => '<h2>Syarat dan Ketentuan Penggunaan Situs Demo</h2>
<p>Situs <strong>Apotek Sehat Medika (Demo)</strong> diselenggarakan sebagai demonstrasi fungsionalitas tema WordPress <em>Archon Medika</em>. Dengan mengakses halaman ini, pengunjung memahami bahwa:</p>
<ul>
<li><strong>Data Simulasi:</strong> Seluruh produk, harga dalam Rupiah, stok, alamat Jl. Sehat Sentosa No. 25 Jakarta Selatan, dan nomor WhatsApp 6280000000000 hanyalah contoh ilustrasi.</li>
<li><strong>Tidak Ada Transaksi Nyata:</strong> Tidak ada proses penagihan kartu kredit, transfer dana, maupun pengiriman produk komersial dari situs demo ini.</li>
<li><strong>Edukasi Umum:</strong> Artikel kesehatan bersifat informatif umum dan bukan pengganti konsultasi tatap muka dengan dokter maupun apoteker berlisensi.</li>
<li><strong>Pengamanan Obat Wajib Resep:</strong> Produk bertanda wajib resep pada katalog demo mengaktifkan fitur pemblokiran keranjang bawaan tema untuk menunjukkan kepatuhan alur verifikasi resep.</li>
</ul>',
		),
	);
}
