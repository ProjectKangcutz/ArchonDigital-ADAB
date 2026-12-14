<?php
/**
 * 15 educational Indonesian health articles (440-560 words each, H2/H3 structure, SEO metadata, featured WebP images).
 *
 * @package Archon_Medika_Demo_Importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Helper to generate structured 440-560 word educational article content safely.
 *
 * @param string $intro        Opening paragraph.
 * @param array  $sections     Array of H2/H3 subsections.
 * @param string $practical    Practical home checklist paragraph.
 * @param string $consultation Closing pharmacist/doctor guidance.
 * @return string
 */
function amdi_format_article_body( $intro, $sections, $practical, $consultation ) {
	$html = '<p>' . $intro . '</p>';
	foreach ( $sections as $sec ) {
		$html .= '<h2>' . esc_html( $sec['h2'] ) . '</h2>';
		foreach ( $sec['paragraphs'] as $p ) {
			$html .= '<p>' . $p . '</p>';
		}
		if ( ! empty( $sec['h3'] ) ) {
			$html .= '<h3>' . esc_html( $sec['h3'] ) . '</h3>';
			if ( ! empty( $sec['bullets'] ) ) {
				$html .= '<ul>';
				foreach ( $sec['bullets'] as $b ) {
					$html .= '<li>' . $b . '</li>';
				}
				$html .= '</ul>';
			}
		}
	}
	$html .= '<h2>Penerapan Kebiasaan Baik Sehari-hari di Keluarga</h2>';
	$html .= '<p>' . $practical . '</p>';
	$html .= '<h2>Kapan Perlu Konsultasi Lebih Lanjut?</h2>';
	$html .= '<p>' . $consultation . '</p>';
	$html .= '<p><em>Catatan Edukasi (Simulasi Demo): Artikel ini disusun sebagai materi edukasi kesehatan umum pada subsite demonstrasi Apotek Sehat Medika dan tidak menggantikan pemeriksaan maupun diagnosis langsung oleh dokter atau apoteker berlisensi.</em></p>';
	return $html;
}

/**
 * Return all 15 educational demo health articles.
 *
 * @return array<int, array<string, mixed>>
 */
function amdi_get_demo_articles() {
	return array(
		array(
			'demo_id'   => 'art-01',
			'title'     => 'Tips Menjaga Daya Tahan Tubuh di Tengah Aktivitas Padat',
			'slug'      => 'tips-menjaga-daya-tahan-tubuh',
			'category'  => 'Edukasi Kesehatan Keluarga',
			'image'     => 'art-imunitas-vitamin.webp',
			'alt'       => 'Ilustrasi edukasi menjaga daya tahan tubuh keluarga',
			'date_days' => 2,
			'meta_desc' => 'Pelajari kebiasaan sehari-hari yang membantu menjaga daya tahan tubuh keluarga melalui tidur cukup, gizi seimbang, dan hidrasi teratur.',
			'excerpt'   => 'Langkah sederhana menjaga kebugaran tubuh keluarga lewat pola tidur, asupan gizi seimbang, aktivitas fisik, dan pengelolaan stres.',
			'content'   => amdi_format_article_body(
				'Menjalani rutinitas harian yang padat sering membuat pola makan, waktu istirahat, dan kebiasaan hidrasi terabaikan tanpa terasa. Padahal, sistem kekebalan tubuh manusia bekerja optimal apabila tubuh memperoleh dukungan nutrisi seimbang, cairan cukup, serta pemulihan harian yang teratur. Menjaga daya tahan tubuh tidak harus selalu bergantung pada cara yang rumit atau produk mahal, melainkan dimulai dari kebiasaan konsisten yang diterapkan bersama seluruh anggota keluarga di rumah.',
				array(
					array(
						'h2'         => 'Peran Tidur Berkualitas dan Nutrisi Seimbang',
						'paragraphs' => array(
							'Tidur malam yang nyenyak memberikan kesempatan penting bagi sel-sel tubuh untuk melakukan pemulihan alami dan menjaga keseimbangan hormon. Orang dewasa umumnya membutuhkan sekitar tujuh hingga delapan jam tidur berkualitas setiap malam, sementara anak-anak usia sekolah dan remaja memerlukan durasi tidur lebih panjang sesuai fase tumbuh kembangnya. Kebiasaan begadang secara berkepanjangan dapat membuat tubuh lebih mudah terasa lelah dan kurang bugar saat menghadapi perubahan cuaca maupun tekanan pekerjaan.',
							'Selain istirahat yang cukup, pemenuhan gizi harian dari makanan utuh tetap menjadi fondasi utama kesehatan keluarga. Usahakan setiap piring makan berisi karbohidrat secukupnya sebagai sumber tenaga, protein nabati maupun hewani untuk regenerasi jaringan, serta beragam sayuran dan buah-buahan segar berwarna cerah yang kaya serat, vitamin, dan antioksidan alami.',
						),
						'h3'         => 'Kebiasaan Praktis Harian di Rumah',
						'bullets'    => array(
							'Biasakan sarapan bergizi sebelum memulai pekerjaan atau sekolah agar energi tetap stabil.',
							'Penuhi asupan cairan dengan minum air putih secara berkala sepanjang hari tanpa menunggu haus.',
							'Lakukan olahraga ringan seperti berjalan kaki, bersepeda santai, atau peregangan selama 20 hingga 30 menit.',
							'Luangkan waktu berjemur di bawah sinar matahari pagi secara wajar untuk membantu sintesis vitamin D alami.',
						),
					),
					array(
						'h2'         => 'Kebersihan Lingkungan dan Dukungan Tambahan',
						'paragraphs' => array(
							'Menjaga kebersihan tangan setelah menggunakan transportasi umum, sebelum menyiapkan makanan, dan sepulang beraktivitas membantu menurunkan risiko perpindahan kuman ke dalam rumah. Sirkulasi udara ruangan juga penting diperhatikan dengan membuka jendela kamar dan ruang keluarga setiap pagi agar cahaya alami masuk dan udara segar berganti secara berkala.',
							'Pada kondisi aktivitas yang sangat padat atau ketika asupan buah dan sayur sedang kurang terpenuhi akibat jadwal makan yang tidak menentu, sebagian keluarga mempertimbangkan suplementasi harian sesuai angka kecukupan gizi masing-masing individu.',
						),
						'h3'         => 'Hal yang Perlu Diperhatikan Sebelum Memilih Suplemen',
						'bullets'    => array(
							'Periksa komposisi label kemasan dan pastikan produk memiliki izin edar resmi.',
							'Hindari mengonsumsi beberapa produk multivitamin sekaligus yang memiliki kandungan zat aktif serupa.',
							'Simpan botol vitamin di tempat kering dan sejuk agar mutunya tidak menurun.',
						),
					),
				),
				'Kunci utama menjaga kesehatan keluarga bukanlah perubahan drastis yang hanya bertahan beberapa hari, melainkan konsistensi langkah kecil setiap minggu. Mengajak anak-anak membawa botol air minum sendiri, menyiapkan bekal buah potong sederhana, serta menjadwalkan waktu tidur tanpa layar gawai akan memberikan dampak jangka panjang yang terasa nyata bagi kebugaran rumah tangga.',
				'Apabila Anda memiliki kondisi kesehatan kronis tertentu, sedang hamil, menyusui, atau rutin mengonsumsi obat resep dari dokter, sebaiknya konsultasikan terlebih dahulu dengan dokter atau apoteker sebelum menambahkan suplemen harian baru maupun mengubah pola aktivitas fisik.'
			),
		),
		array(
			'demo_id'   => 'art-02',
			'title'     => 'Mengenal Pentingnya Vitamin C bagi Kesehatan Harian Keluarga',
			'slug'      => 'mengenal-pentingnya-vitamin-c',
			'category'  => 'Vitamin & Nutrisi',
			'image'     => 'art-imunitas-vitamin.webp',
			'alt'       => 'Ilustrasi edukasi manfaat vitamin C untuk nutrisi harian',
			'date_days' => 5,
			'meta_desc' => 'Mengenal fungsi vitamin C dalam tubuh, sumber makanan alami kaya vitamin C, dan panduan memilih suplemen secara bijak.',
			'excerpt'   => 'Memahami peran vitamin C sebagai nutrisi penting larut air, sumber pangan alaminya, serta cara mengonsumsinya dengan aman.',
			'content'   => amdi_format_article_body(
				'Vitamin C atau asam askorbat merupakan salah satu mikronutrien yang paling populer dan akrab di telinga masyarakat. Sebagai vitamin yang bersifat larut dalam air, tubuh manusia tidak dapat memproduksi sendiri maupun menyimpannya dalam cadangan besar untuk jangka panjang. Kelebihan asupan harian umumnya akan dikeluarkan melalui urine, sehingga pemenuhan vitamin C perlu dilakukan secara teratur setiap hari melalui makanan bergizi seimbang maupun pendamping nutrisi bila diperlukan.',
				array(
					array(
						'h2'         => 'Fungsi Utama Vitamin C dalam Tubuh',
						'paragraphs' => array(
							'Di dalam tubuh, vitamin C menjalankan berbagai peran biokimia penting sebagai antioksidan yang membantu melindungi sel-sel tubuh dari stres oksidatif akibat polusi udara, paparan asap kendaraan, dan proses metabolisme normal sehari-hari. Selain itu, vitamin C merupakan komponen esensial dalam proses sintesis kolagen, yakni protein struktural yang membantu menjaga kekuatan kulit, pembuluh darah, gusi, tulang rawan, serta mendukung proses pemulihan jaringan luka ringan.',
							'Vitamin C juga berperan membantu meningkatkan penyerapan zat besi non-heme yang berasal dari sumber nabati di saluran pencernaan. Mengombinasikan lauk nabati seperti bayam, tahu, atau kacang-kacangan bersama buah segar kaya vitamin C merupakan kebiasaan makan sederhana yang saling melengkapi untuk mencegah kekurangan zat besi.',
						),
						'h3'         => 'Sumber Alami Vitamin C yang Mudah Dijumpai',
						'bullets'    => array(
							'Buah-buahan segar seperti jambu biji merah, jeruk, kiwi, stroberi, pepaya, nanas, dan mangga.',
							'Sayuran berwarna seperti paprika merah, brokoli, tomat, bayam, sawi hijau, dan kembang kol.',
							'Olah sayuran dengan teknik mengukus singkat atau menumis cepat agar kadar vitamin C tidak banyak rusak akibat pemanasan berlebih.',
						),
					),
					array(
						'h2'         => 'Memahami Asupan Harian yang Wajar',
						'paragraphs' => array(
							'Kebutuhan vitamin C setiap individu berbeda tergantung kelompok usia, kondisi kehamilan, menyusui, serta kebiasaan hidup seperti paparan asap rokok. Secara umum, konsumsi dua hingga tiga porsi buah dan sayur segar beragam setiap hari sudah sangat membantu mencukupi kebutuhan dasar orang dewasa yang sehat tanpa harus bergantung pada dosis suplemen yang tinggi.',
							'Jika Anda memilih menggunakan suplemen vitamin C tambahan saat aktivitas padat, pilih kadar yang wajar sesuai angka kecukupan gizi dan minumlah sesudah makan bersama segelas air putih. Mengonsumsi dosis sangat tinggi tanpa anjuran medis tidak otomatis meningkatkan perlindungan tubuh, justru dapat memicu rasa perih di lambung atau gangguan pencernaan ringan.',
						),
						'h3'         => 'Hal yang Perlu Dievaluasi Saat Menggunakan Suplemen',
						'bullets'    => array(
							'Muncul rasa perih, panas di ulu hati, atau mual setelah mengonsumsi suplemen vitamin C.',
							'Memiliki riwayat batu ginjal atau sedang menjalani pembatasan mineral dan vitamin tertentu oleh dokter.',
						),
					),
				),
				'Membiasakan penyediaan buah potong segar sebagai camilan sore di meja makan keluarga merupakan langkah praktis untuk memenuhi asupan vitamin C secara alami. Selain memberikan vitamin C, buah utuh juga menyumbang serat pangan dan cairan alami yang menyegarkan tubuh seluruh anggota keluarga.',
				'Apabila Anda masih ragu memilih bentuk sediaan vitamin C yang nyaman—seperti tablet kunyah, tablet biasa, atau varian tidak asam untuk lambung sensitif—tanyakan kepada apoteker agar disesuaikan dengan riwayat kesehatan lambung dan kebutuhan pribadi Anda.'
			),
		),
		array(
			'demo_id'   => 'art-03',
			'title'     => 'Cara Menggunakan Termometer Digital dengan Tepat di Rumah',
			'slug'      => 'cara-menggunakan-termometer-digital',
			'category'  => 'Alat Kesehatan',
			'image'     => 'art-alat-p3k.webp',
			'alt'       => 'Ilustrasi panduan penggunaan termometer digital di rumah',
			'date_days' => 8,
			'meta_desc' => 'Panduan langkah demi langkah memakai termometer digital ketiak dan dahi secara higienis agar hasil pengukuran suhu tubuh di rumah akurat.',
			'excerpt'   => 'Langkah mudah menyiapkan, memakai, membaca, dan membersihkan termometer digital agar hasil pengukuran suhu tubuh lebih konsisten.',
			'content'   => amdi_format_article_body(
				'Memiliki termometer digital di dalam kotak perlengkapan kesehatan rumah membantu keluarga memantau kondisi suhu tubuh anggota keluarga secara jauh lebih objektif dibandingkan sekadar meraba dahi dengan punggung tangan. Namun demikian, kesalahan penempatan sensor, sisa keringat, atau melakukan pengukuran tepat setelah beraktivitas fisik maupun minum air panas dapat membuat angka pembacaan pada layar menjadi kurang konsisten.',
				array(
					array(
						'h2'         => 'Persiapan Sebelum Mengukur Suhu Tubuh',
						'paragraphs' => array(
							'Sebelum menyalakan tombol termometer digital, pastikan orang yang akan diperiksa sudah beristirahat duduk atau berbaring tenang selama kurang lebih sepuluh hingga lima belas menit. Apabila menggunakan termometer ujung fleksibel untuk pengukuran ketiak, keringkan area lipatan ketiak terlebih dahulu dengan tisu atau handuk bersih karena kelembapan keringat dapat mengganggu sensitivitas pembacaan sensor logam.',
							'Periksa pula kondisi ujung sensor apakah bersih, tidak retak, dan pastikan indikator baterai pada layar LCD tampil terang. Apabila simbol baterai lemah muncul atau layar berkedip redup, segera ganti baterai kancing atau AAA sesuai buku petunjuk perangkat agar hasil pengukuran tetap stabil dan dapat dipercaya.',
						),
						'h3'         => 'Langkah Pengukuran Termometer Ketiak (Aksila)',
						'bullets'    => array(
							'Tekan tombol daya dan tunggu beberapa detik hingga layar menampilkan simbol siap ukur.',
							'Letakkan ujung sensor logam tepat di bagian tengah lipatan ketiak yang kering tanpa terhalang kain baju.',
							'Rapatkan lengan menempel ke samping tubuh dengan tenang sampai terdengar bunyi bip penanda pengukuran selesai.',
							'Baca angka suhu pada layar lalu catat beserta jam pengukurannya untuk memantau perkembangan kondisi tubuh.',
						),
					),
					array(
						'h2'         => 'Perawatan dan Kebersihan Setelah Pemakaian',
						'paragraphs' => array(
							'Setelah selesai membaca dan mencatat suhu tubuh, bersihkan bagian ujung sensor memakai kapas yang dibasahi alkohol 70% atau tisu disinfektan yang aman bagi perangkat medis. Hindari merendam seluruh bodi layar ke dalam air apabila perangkat tidak berlabel tahan air penuh karena air dapat merusak sirkuit elektronik di dalamnya.',
							'Masukkan kembali termometer ke dalam kotak pelindungnya dan simpan di laci sejuk yang terlindung dari paparan sinar matahari langsung serta jauh dari jangkauan bermain anak-anak agar tidak terjatuh.',
						),
						'h3'         => 'Memahami Angka Pembacaan Suhu dengan Bijak',
						'bullets'    => array(
							'Suhu normal tubuh manusia rata-rata berkisar di sekitar 36,5°C hingga 37,5°C tergantung lokasi ukur dan waktu pengukuran.',
							'Catat pola perubahan suhu dari pagi ke malam hari untuk membantu penjelasan saat berkonsultasi ke dokter.',
						),
					),
				),
				'Untuk keluarga dengan balita, membiasakan pengukuran suhu sambil mengalihkan perhatian anak dengan buku gambar atau cerita singkat akan membuat anak lebih tenang selama beberapa puluh detik hingga bunyi bip selesai berbunyi. Pengukuran yang tenang dan konsisten menghasilkan catatan medis rumah tangga yang jauh lebih akurat.',
				'Hasil pengukuran suhu hanyalah salah satu informasi pendukung kondisi fisik. Jika demam terjadi pada bayi berusia di bawah tiga bulan, disertai kejang, sesak napas, lemas berat, atau berlangsung lebih dari dua hingga tiga hari, segera bawa pasien ke fasilitas layanan kesehatan terdekat.'
			),
		),
		array(
			'demo_id'   => 'art-04',
			'title'     => 'Panduan Menyimpan Obat di Rumah agar Tetap Aman dan Berkualitas',
			'slug'      => 'panduan-menyimpan-obat-di-rumah',
			'category'  => 'Info Kefarmasian',
			'image'     => 'art-kefarmasian-aman.webp',
			'alt'       => 'Ilustrasi panduan cara menyimpan obat dengan aman di rumah',
			'date_days' => 11,
			'meta_desc' => 'Pelajari suhu penyimpanan obat yang tepat, tempat yang harus dihindari seperti kamar mandi atau mobil, serta cara memusnahkan obat kedaluwarsa.',
			'excerpt'   => 'Mengenal aturan penyimpanan obat berdasarkan label kemasan agar efektivitas dan keamanannya terjaga hingga masa pakai berakhir.',
			'content'   => amdi_format_article_body(
				'Banyak keluarga masih menyimpan persediaan obat di lemari cermin kamar mandi, di rak dekat kompor dapur, atau di dalam kompartemen mobil agar mudah diambil sewaktu-waktu. Padahal, perubahan suhu ekstrem, uap air lembap, dan paparan sinar matahari langsung dapat mempercepat kerusakan bahan aktif di dalam sediaan obat jauh sebelum tanggal kedaluwarsa yang tercetak pada kotak kemasan.',
				array(
					array(
						'h2'         => 'Membaca Petunjuk Suhu pada Kemasan Obat',
						'paragraphs' => array(
							'Setiap sediaan farmasi memiliki persyaratan suhu penyimpanan khusus yang tercetak jelas pada kotak luar maupun etiket apotek. Sebagian besar tablet, kaplet, kapsul, dan sirup kering sebelum dilarutkan dirancang untuk disimpan pada suhu ruang terkendali sekitar 15°C hingga 25°C atau di bawah 30°C di ruang kering yang terlindung dari cahaya terang.',
							'Sebaliknya, sediaan tertentu seperti suppositoria, beberapa obat tetes mata khusus, atau sediaan biologis mewajibkan penyimpanan di suhu sejuk lemari pendingin (2°C hingga 8°C)—bukan di bagian freezer yang dapat membekukan cairan. Selain itu, hindari memindahkan tablet dari kemasan blister aslinya ke wadah polos tanpa label karena berisiko menghilangkan identitas obat dan tanggal kedaluwarsa.',
						),
						'h3'         => 'Lokasi Penyimpanan yang Harus Dihindari di Rumah',
						'bullets'    => array(
							'Kamar mandi: kelembapan uap air mandi panas mudah melunakkan cangkang kapsul dan merusak tablet.',
							'Dasbor mobil atau bagasi motor: suhu kabin kendaraan yang terparkir di luar ruangan dapat melonjak sangat tinggi.',
							'Meja dekat jendela barat atau di atas perangkat elektronik penghasil panas seperti kulkas dan dispenser air panas.',
						),
					),
					array(
						'h2'         => 'Keamanan Anak dan Masa Simpan Setelah Dibuka',
						'paragraphs' => array(
							'Tempatkan kotak penyimpanan obat di lemari tertutup pada posisi tinggi atau berkunci agar tidak dapat dijangkau oleh balita dan anak kecil yang mudah tertarik pada warna tablet maupun botol sirup manis. Selain tanggal kedaluwarsa pabrik (EXP), perhatikan pula batas waktu pakai setelah kemasan dibuka (Beyond Use Date), misalnya obat tetes mata steril atau sirup antibiotik racikan yang memiliki masa guna sangat singkat setelah dibuka.',
							'Jadwalkan pemeriksaan kotak obat keluarga setiap enam bulan sekali untuk memilah obat yang sudah melewati masa berlaku atau mengalami perubahan fisik.',
						),
						'h3'         => 'Langkah Aman Mengelola Obat Kedaluwarsa',
						'bullets'    => array(
							'Jangan membuang kemasan obat utuh langsung ke tempat sampah tanpa merusak etiket data pribadi.',
							'Tanyakan kepada apotek setempat mengenai tata cara pemusnahan obat rusak atau kedaluwarsa yang ramah lingkungan.',
						),
					),
				),
				'Membiasakan penggunaan satu wadah tertutup berlabel jelas di ruang keluarga atau kamar tidur utama yang sejuk membantu seluruh anggota keluarga dewasa menemukan persediaan obat bebas dan perlengkapan P3K dengan cepat, tertib, dan tetap terjaga kualitasnya.',
				'Bila Anda menemukan perubahan warna, muncul bercak, bau menyengat yang tidak biasa, atau penggumpalan pada sediaan obat di rumah meskipun belum melewati tanggal kedaluwarsa, jangan digunakan dan konsultasikan kelayakan produk tersebut kepada apoteker.'
			),
		),
		array(
			'demo_id'   => 'art-05',
			'title'     => 'Mengenal Perbedaan Obat Bebas, Obat Bebas Terbatas, dan Obat Keras',
			'slug'      => 'perbedaan-obat-bebas-dan-obat-keras',
			'category'  => 'Info Kefarmasian',
			'image'     => 'art-kefarmasian-aman.webp',
			'alt'       => 'Ilustrasi perbedaan logo golongan obat bebas dan obat keras',
			'date_days' => 14,
			'meta_desc' => 'Memahami arti lingkaran hijau, biru, dan merah berhuruf K pada kemasan obat di Indonesia beserta aturan penggunaannya.',
			'excerpt'   => 'Panduan mudah mengenali logo golongan obat di Indonesia agar masyarakat memahami batas swamedikasi dan pentingnya resep dokter.',
			'content'   => amdi_format_article_body(
				'Apabila Anda memperhatikan bagian depan atau sudut kanan atas kemasan obat resmi yang beredar di Indonesia, terdapat simbol lingkaran berwarna hijau, biru, atau merah dengan huruf K di tengahnya. Simbol penggolongan tersebut bukanlah sekadar hiasan grafis kemasan, melainkan tanda regulasi kefarmasian yang menentukan tingkat risiko, cara memperoleh obat, serta pengawasan yang diperlukan demi keselamatan pasien.',
				array(
					array(
						'h2'         => 'Obat Bebas dan Obat Bebas Terbatas',
						'paragraphs' => array(
							'Obat Bebas ditandai oleh lingkaran berwarna hijau dengan garis tepi hitam. Golongan obat ini relatif aman digunakan untuk penanganan mandiri sementara (swamedikasi) atas keluhan ringan sehari-hari—seperti demam ringan atau pegal ringan—selama pengguna membaca dan mematuhi aturan pakai serta batasan usia pada kemasan produk.',
							'Obat Bebas Terbatas ditandai oleh lingkaran berwarna biru dengan garis tepi hitam yang wajib disertai kotak tanda peringatan berwarna hitam bertulisan putih (P. No. 1 sampai P. No. 6). Obat golongan ini masih dapat dibeli tanpa resep dokter di apotek atau toko obat berizin resmi, namun pengguna harus lebih cermat memperhatikan peringatan dosis, efek kantuk, serta larangan penggunaan jangka panjang.',
						),
						'h3'         => 'Hal yang Perlu Diperhatikan Saat Swamedikasi Mandiri',
						'bullets'    => array(
							'Pastikan keluhan memang bersifat ringan, umum, dan baru berlangsung dalam waktu singkat.',
							'Periksa zat aktif di dalamnya agar tidak menggandakan konsumsi zat yang sama dari dua produk berbeda.',
							'Hentikan penggunaan dan periksakan ke dokter apabila gejala tidak membaik setelah tiga hari.',
						),
					),
					array(
						'h2'         => 'Obat Keras dan Alasan Wajib Resep Dokter',
						'paragraphs' => array(
							'Obat Keras ditandai oleh lingkaran berwarna merah bergaris tepi hitam dengan huruf K berwarna hitam di tengahnya. Golongan ini mencakup sebagian besar antibiotik, obat pengendali tekanan darah, obat gula darah, kortikosteroid sistemik, serta berbagai terapi khusus yang memiliki efek farmakologis kuat terhadap organ tubuh.',
							'Karena memerlukan penentuan diagnosis medis yang tepat, penyesuaian dosis individual, serta pemantauan potensi efek samping atau interaksi obat, obat keras hanya boleh diserahkan di apotek berdasarkan resep dokter asli dan verifikasi langsung oleh apoteker. Penggunaan obat keras secara sembarangan dapat memicu resistensi kuman maupun gangguan kesehatan serius.',
						),
						'h3'         => 'Mengapa Apoteker Wajib Memverifikasi Resep Asli?',
						'bullets'    => array(
							'Memastikan ketepatan identitas pasien, jenis obat, dosis, bentuk sediaan, dan durasi pengobatan.',
							'Mendeteksi interaksi antarobat apabila pasien sedang menjalani pengobatan rutin lainnya.',
						),
					),
				),
				'Mengenali simbol lingkaran hijau, biru, dan merah membantu setiap keluarga bersikap lebih kritis saat memilih produk kesehatan. Kebiasaan ini juga mendukung penggunaan obat yang rasional sehingga biaya pengobatan menjadi lebih tepat sasaran dan aman bagi tubuh.',
				'Setiap kali Anda ragu mengenai golongan obat yang cocok untuk anggota keluarga, tanyakan secara langsung kepada apoteker resmi atau konsultasikan gejala dengan dokter agar mendapatkan penanganan medis yang akurat.'
			),
		),
		array(
			'demo_id'   => 'art-06',
			'title'     => 'Tips Menjaga Kebersihan Tangan untuk Mencegah Penularan Kuman',
			'slug'      => 'tips-menjaga-kebersihan-tangan',
			'category'  => 'Kesehatan Keluarga',
			'image'     => 'art-ibu-anak-keluarga.webp',
			'alt'       => 'Ilustrasi edukasi kebersihan tangan dengan sabun dan hand sanitizer',
			'date_days' => 17,
			'meta_desc' => 'Ketahui waktu penting mencuci tangan, langkah mencuci tangan pakai sabun selama 20 detik, serta kapan menggunakan hand sanitizer.',
			'excerpt'   => 'Kebiasaan mencuci tangan yang benar merupakan langkah paling sederhana dan efektif melindungi keluarga dari kuman penyebab penyakit.',
			'content'   => amdi_format_article_body(
				'Tangan merupakan bagian tubuh yang paling aktif menyentuh berbagai benda umum setiap hari—mulai dari pegangan pintu, uang tunai, tombol lift, layar ponsel, hingga pegangan transportasi umum—dan kemudian tanpa disadari menyentuh wajah, mata, atau makanan. Membiasakan kebersihan tangan merupakan langkah pencegahan paling sederhana sekaligus sangat efektif untuk menekan penyebaran kuman di dalam rumah tangga.',
				array(
					array(
						'h2'         => 'Waktu Penting Mencuci Tangan dengan Sabun dan Air Mengalir',
						'paragraphs' => array(
							'Mencuci tangan memakai sabun dan air mengalir tetap menjadi standar utama karena busa sabun dan bilasan air mampu mengangkat kotoran fisik, minyak kulit, sekaligus berbagai mikroorganisme secara menyeluruh. Biasakan mencuci tangan sebelum menyiapkan atau menyantap makanan, setelah menggunakan kamar mandi, sesudah membersihkan popok anak, setelah batuk atau bersin, serta segera setelah tiba di rumah dari luar ruangan.',
							'Pastikan proses menggosok tangan dengan sabun berlangsung sekurang-kurangnya dua puluh detik mencakup enam area penting: telapak tangan, punggung tangan, sela-sela jari, punggung jari secara mengunci, ibu jari diputar bergantian, serta ujung-ujung kuku, lalu bilas dan keringkan dengan handuk atau tisu sekali pakai yang bersih.',
						),
						'h3'         => 'Panduan Ringkas Pemakaian Hand Sanitizer di Perjalanan',
						'bullets'    => array(
							'Pilih gel atau cairan antiseptik berbasis alkohol dengan kadar minimal 60–70% saat berada di luar dan tidak tersedia wastafel.',
							'Tuangkan cairan secukupnya ke telapak tangan, gosokkan merata ke seluruh tangan selama 20 detik hingga kering sendiri tanpa dilap tisu.',
							'Apabila tangan tampak kotor berdebu atau berminyak bekas makanan, tetap wajib mencuci dengan sabun dan air mengalir.',
						),
					),
					array(
						'h2'         => 'Merawat Kelembapan Kulit Tangan Sehari-hari',
						'paragraphs' => array(
							'Frekuensi mencuci tangan dan memakai pembersih antiseptik yang sering terkadang membuat lapisan kulit terasa kering, kesat, atau mudah mengelupas. Memilih sabun cuci tangan berformula lembut serta mengoleskan pelembap tangan ringan bebas pewangi keras setelah mencuci tangan dapat membantu menjaga kenyamanan kulit anggota keluarga.',
							'Selain memilih sabun berformula lembut, perhatikan pula kondisi handuk pengering yang dipakai bersama di kamar mandi rumah. Sebaiknya ganti handuk tangan kain setiap satu hingga dua hari atau sediakan tisu kertas bersih sekali pakai saat ada anggota keluarga yang sedang batuk dan pilek agar kuman tidak berpindah melalui permukaan kain yang lembap.',
						),
						'h3'         => 'Membiasakan Anak Rajin Mencuci Tangan',
						'bullets'    => array(
							'Sediakan pijakan kaki kecil yang stabil di dekat wastafel agar anak mudah menjangkau keran secara mandiri.',
							'Ajak anak menyanyikan lagu singkat sekitar 20 detik saat menyabuni tangan agar kebiasaan terasa menyenangkan.',
						),
					),
				),
				'Selain menjaga kebersihan kulit tangan, bersihkan pula benda yang sering disentuh bersama—seperti layar ponsel, remote televisi, dan gagang pintu rumah—secara berkala dengan kain lembut yang sesuai agar tangan yang sudah dicuci bersih tidak kembali terkontaminasi.',
				'Apabila kulit tangan mengalami kemerahan, gatal berkepanjangan, atau iritasi berat setelah penggunaan produk sabun maupun antiseptik tertentu, hentikan pemakaian produk tersebut sementara dan konsultasikan dengan dokter atau apoteker.'
			),
		),
		array(
			'demo_id'   => 'art-07',
			'title'     => 'Mengenal Perlengkapan P3K Dasar yang Wajib Ada di Rumah',
			'slug'      => 'mengenal-perlengkapan-p3k-di-rumah',
			'category'  => 'Alat Kesehatan',
			'image'     => 'art-alat-p3k.webp',
			'alt'       => 'Ilustrasi perlengkapan kotak P3K dasar untuk keluarga di rumah',
			'date_days' => 20,
			'meta_desc' => 'Daftar perlengkapan P3K rumah tangga yang ideal meliputi kasa steril, plester, antiseptik, gunting, hingga termometer beserta tips perawatannya.',
			'excerpt'   => 'Menyiapkan isi kotak P3K dasar yang lengkap dan teratur membantu penanganan awal cedera ringan di rumah lebih cepat dan higienis.',
			'content'   => amdi_format_article_body(
				'Luka gores ringan saat memotong bahan masakan di dapur, kulit lecet ketika anak terjatuh di halaman rumah, atau memar ringan dapat terjadi kapan saja tanpa diduga. Memiliki kotak Pertolongan Pertama pada Kecelakaan (P3K) yang tertata rapi memudahkan keluarga memberikan penanganan awal secara higienis sebelum menentukan apakah cedera cukup dirawat di rumah atau perlu diperiksakan ke fasilitas kesehatan.',
				array(
					array(
						'h2'         => 'Daftar Isi Kotak P3K Keluarga yang Disarankan',
						'paragraphs' => array(
							'Isi kotak P3K rumah tangga tidak harus rumit, namun perlu mencakup perlengkapan dasar untuk membersihkan luka, melindungi area luka dari kotoran, serta alat bantu sederhana. Gunakan kotak plastik bersih yang kedap debu, mudah dikenali simbolnya oleh anggota keluarga dewasa, dan tetap ditempatkan di lokasi aman yang sulit dijangkau anak balita.',
							'Tempelkan daftar nomor telepon darurat—seperti puskesmas terdekat, rumah sakit rujukan keluarga, dan dokter jaga—di bagian dalam tutup kotak P3K agar mudah dibaca dengan cepat ketika situasi panik atau mendesak.',
						),
						'h3'         => 'Komponen Utama yang Sebaiknya Tersedia',
						'bullets'    => array(
							'Cairan pembersih luka seperti larutan NaCl 0,9% steril serta antiseptik ringan khusus pemakaian luar.',
							'Kasa steril terbungkus satuan, kapas medis bersih, plester luka tahan air berbagai ukuran, dan plester gulung lembut.',
							'Perban elastis beserta klip pengait untuk membebat kasa atau menopang sendi terkilir ringan sementara.',
							'Gunting berujung tumpul, pinset bersih, sarung tangan pemeriksaan sekali pakai, dan termometer digital.',
						),
					),
					array(
						'h2'         => 'Merawat dan Memperbarui Isi Kotak P3K Secara Berkala',
						'paragraphs' => array(
							'Kotak P3K yang dibiarkan bertahun-tahun tanpa pernah diperiksa sering kali berisi plester yang perekatnya sudah mengering, kemasan kasa yang sobek, atau botol antiseptik yang telah melewati tanggal kedaluwarsa. Jadwalkan pemeriksaan isi kotak setiap enam bulan sekali dan biasakan segera membeli pengganti setiap kali salah satu item habis terpakai.',
							'Pisahkan kotak perlengkapan perawatan luka dari wadah obat minum agar tidak tertukar saat dibutuhkan dengan cepat di malam hari. Pastikan pula cairan antiseptik selalu tertutup rapat setelah digunakan serta simpan kotak di tempat bersuhu ruang yang kering agar perekat plester maupun kualitas kain kasa steril tetap terjaga baik hingga dibutuhkan kembali oleh anggota keluarga.',
						),
						'h3'         => 'Cedera yang Tetap Memerlukan Penanganan Medis Segera',
						'bullets'    => array(
							'Luka terbuka dalam yang perdarahannya tidak berhenti meski sudah ditekan dengan kasa bersih.',
							'Luka tusuk akibat benda logam berkarat atau luka bakar melepuh berukuran luas.',
						),
					),
				),
				'Selain di rumah, menyiapkan kotak P3K versi ringkas di dalam tas perjalanan atau kompartemen kendaraan keluarga sangat membantu ketika berlibur bersama anak-anak. Pastikan obat khusus anggota keluarga—bila ada—selalu dibawa dalam kemasan berlabel asli.',
				'Ingat bahwa kotak P3K hanya ditujukan untuk pertolongan awal cedera ringan. Apabila terjadi cedera berat, pusing hebat setelah benturan kepala, atau tanda infeksi seperti luka bernanah dan bengkak, segera bawa pasien ke klinik atau IGD terdekat.'
			),
		),
		array(
			'demo_id'   => 'art-08',
			'title'     => 'Panduan Memilih Alat Kesehatan Dasar untuk Kebutuhan Keluarga',
			'slug'      => 'panduan-memilih-alat-kesehatan-keluarga',
			'category'  => 'Alat Kesehatan',
			'image'     => 'art-alat-p3k.webp',
			'alt'       => 'Ilustrasi panduan memilih alat pemantau kesehatan keluarga',
			'date_days' => 23,
			'meta_desc' => 'Tips praktis memilih termometer, tensimeter digital, dan oximeter yang mudah dipakai, berizin resmi, dan sesuai kebutuhan anggota keluarga.',
			'excerpt'   => 'Kriteria penting saat memilih alat kesehatan rumah tangga seperti termometer, tensimeter, dan oximeter agar nyaman dan andal digunakan.',
			'content'   => amdi_format_article_body(
				'Perkembangan teknologi medis kini membuat berbagai alat pemantau kesehatan dasar semakin praktis dan mudah dioperasikan sendiri di rumah. Kehadiran perangkat seperti termometer digital, tensimeter lengan otomatis, maupun pulse oximeter membantu anggota keluarga melakukan pencatatan tanda vital secara rutin sebagai data pendukung yang objektif ketika berdiskusi dengan tenaga medis.',
				array(
					array(
						'h2'         => 'Menyesuaikan Jenis Alat dengan Kebutuhan Rumah Tangga',
						'paragraphs' => array(
							'Tidak setiap keluarga perlu membeli seluruh jenis peralatan medis sekaligus. Mulailah dengan memilih perangkat yang paling relevan dengan komposisi usia serta kebutuhan anggota keluarga di rumah. Keluarga yang memiliki bayi atau balita umumnya memprioritaskan termometer digital ujung lentur yang cepat dan nyaman dipakai, sedangkan keluarga dengan orang tua lanjut usia sangat terbantu dengan kehadiran tensimeter digital lengan atas.',
							'Bagi anggota keluarga yang perlu memantau perkiraan saturasi oksigen perifer dan denyut nadi harian, pulse oximeter jepit jari yang ringkas dapat melengkapi kotak kesehatan rumah dengan praktis.',
						),
						'h3'         => 'Kriteria Penting Sebelum Membeli Alat Kesehatan',
						'bullets'    => array(
							'Pastikan perangkat memiliki nomor izin edar alat kesehatan resmi serta dukungan garansi atau servis purna jual yang jelas.',
							'Pilih layar angka digital yang lebar dan berkontras tinggi agar mudah dibaca oleh orang tua.',
							'Pada tensimeter digital, periksa kecocokan lingkar manset terhadap ukuran lengan atas pengguna agar pembacaan akurat.',
							'Perhatikan sumber daya perangkat (baterai AA/AAA standar atau adaptor) serta ketersediaan aksesorinya.',
						),
					),
					array(
						'h2'         => 'Menjaga Ketahanan dan Akurasi Alat Elektronik',
						'paragraphs' => array(
							'Sensor pada alat kesehatan elektronik peka terhadap kelembapan tinggi, debu, serta benturan keras. Biasakan memasukkan kembali perangkat ke dalam tas atau kotak penyimpanannya segera setelah digunakan, dan keluarkan baterai apabila perangkat tidak dipakai selama beberapa bulan untuk mencegah kebocoran cairan baterai.',
							'Lakukan pemeriksaan berkala atau kalibrasi di pusat layanan resmi jika hasil pembacaan alat tampak tidak wajar atau setelah pemakaian jangka panjang. Untuk membersihkan permukaan luar seperti ujung sensor termometer atau selang manset, gunakan kain kering lembut atau tisu alkohol sesuai petunjuk pabrik tanpa merendam bagian layar ke dalam air mengalir.',
						),
						'h3'         => 'Kebiasaan Bijak dalam Membaca Hasil Pengukuran',
						'bullets'    => array(
							'Catat hasil pengukuran berulang pada waktu yang konsisten agar dokter dapat melihat tren perubahan kondisi secara utuh.',
							'Jangan menghentikan atau mengubah dosis obat rutin sendiri hanya berdasarkan satu kali angka pengukuran di rumah.',
						),
					),
				),
				'Membaca buku panduan pengguna bawaan alat sejak hari pertama pembelian sangat disarankan agar seluruh anggota keluarga memahami posisi tubuh yang benar saat mengukur—seperti duduk tenang lima menit sebelum mengukur tekanan darah, meletakkan lengan sejajar jantung, serta memastikan jari tidak berkuku cat tebal saat memakai pulse oximeter agar pembacaan lebih stabil.',
				'Jika Anda masih bingung membandingkan ukuran manset tensimeter atau jenis termometer yang paling tepat bagi kondisi keluarga, berkonsultasilah dengan staf apotek terlatih sebelum menentukan pilihan.'
			),
		),
		array(
			'demo_id'   => 'art-09',
			'title'     => 'Pentingnya Membaca Label Kemasan dan Kedaluwarsa Obat Sebelum Digunakan',
			'slug'      => 'pentingnya-membaca-label-kemasan-obat',
			'category'  => 'Info Kefarmasian',
			'image'     => 'art-kefarmasian-aman.webp',
			'alt'       => 'Ilustrasi memeriksa informasi label kemasan dan tanggal kedaluwarsa obat',
			'date_days' => 26,
			'meta_desc' => 'Pelajari bagian penting pada kemasan obat meliputi komposisi zat aktif, aturan pakai, tanggal kedaluwarsa, nomor batch, dan peringatan.',
			'excerpt'   => 'Membiasakan diri membaca komposisi, aturan minum, dan tanggal kedaluwarsa mencegah kesalahan penggunaan obat di rumah.',
			'content'   => amdi_format_article_body(
				'Mengenali produk kesehatan hanya berdasarkan warna kotak, ukuran botol, atau bentuk tablet merupakan kebiasaan yang berisiko karena banyak produk memiliki tampilan kemasan serupa sementara kandungan bahan aktifnya berbeda. Meluangkan waktu kurang dari satu menit untuk membaca informasi lengkap pada kemasan sebelum menggunakan obat adalah langkah sederhana namun krusial demi keselamatan seluruh keluarga.',
				array(
					array(
						'h2'         => 'Bagian Informasi Utama pada Label Kemasan Obat',
						'paragraphs' => array(
							'Hal pertama yang perlu dilihat adalah nama merek sekaligus nama zat aktif beserta kekuatannya per satuan tablet atau mililiter sirup. Memahami zat aktif membantu Anda mencegah konsumsi ganda bahan yang sama—misalnya paracetamol yang sering terdapat baik dalam obat penurun panas tunggal maupun di dalam obat flu kombinasi.',
							'Hal kedua adalah membaca indikasi, aturan takaran per kelompok usia, cara penggunaan (sebelum atau sesudah makan), serta bagian peringatan, perhatian, dan efek samping seperti kemungkinan rasa mengantuk setelah minum obat.',
						),
						'h3'         => 'Memeriksa Nomor Batch, Izin Edar, dan Kedaluwarsa (EXP)',
						'bullets'    => array(
							'Cari cetakan bulan dan tahun kedaluwarsa (EXP) pada kotak maupun bagian pinggir lembaran blister obat.',
							'Hindari menggunting lembaran blister hingga memotong tanggal kedaluwarsa dan nama obatnya.',
							'Periksa kelengkapan segel kemasan luar dan pastikan nomor izin edar resmi tertera jelas pada produk asli.',
						),
					),
					array(
						'h2'         => 'Memahami Etiket Resmi dari Apotek',
						'paragraphs' => array(
							'Untuk obat yang diserahkan langsung oleh tenaga apotek—baik obat resep maupun racikan—selalu perhatikan stiker etiket berwarna putih atau biru yang menempel pada kemasan. Etiket putih menandakan sediaan untuk diminum melalui mulut (oral), sedangkan etiket biru menandakan sediaan pemakaian luar seperti salep, krim, atau obat tetes tertentu yang tidak boleh ditelan.',
							'Patuhi jeda jam pemakaian yang tertera agar kadar obat bekerja stabil serta meminimalkan risiko lupa dosis. Selain itu, perhatikan keterangan tambahan pada brosur atau etiket mengenai tanda peringatan pengoperasian kendaraan bermotor maupun anjuran penyimpanan khusus—misalnya harus dihabiskan dalam tujuh hari setelah serbuk sirup dilarutkan dengan air matang di apotek.',
						),
						'h3'         => 'Pertanyaan Penting Saat Menerima Obat di Apotek',
						'bullets'    => array(
							'Apakah obat ini perlu dihabiskan atau hanya diminum saat gejala muncul saja?',
							'Makanan, minuman, atau suplemen apa yang sebaiknya diberi jeda saat mengonsumsi obat ini?',
						),
					),
				),
				'Jika ada lansia di rumah yang kesulitan membaca huruf kecil pada kemasan obat, anggota keluarga lain dapat membantu membacakan aturan pakai dan menuliskannya kembali secara jelas di kertas jadwal harian tanpa membuang kemasan maupun brosur asli obat. Kebiasaan sederhana ini membantu menghindari tertukarnya tablet antarjadwal makan pagi, siang, dan malam hari.',
				'Apabila tulisan pada etiket terhapus, stiker terkelupas akibat lembap, atau Anda ragu mengenai maksud instruksi aturan pakai serta jeda jam minum obat, segera hubungi kembali apoteker tempat memperoleh obat sebelum mengonsumsinya demi ketepatan dosis yang aman bagi keluarga.'
			),
		),
		array(
			'demo_id'   => 'art-10',
			'title'     => 'Tips Menjaga Kesehatan Keluarga melalui Kebiasaan Hidup Bersih Sehari-hari',
			'slug'      => 'tips-menjaga-kesehatan-keluarga',
			'category'  => 'Kesehatan Keluarga',
			'image'     => 'art-ibu-anak-keluarga.webp',
			'alt'       => 'Ilustrasi gaya hidup bersih dan sehat untuk seluruh anggota keluarga',
			'date_days' => 29,
			'meta_desc' => 'Panduan membangun kebiasaan hidup bersih dan sehat di rumah bersama keluarga melalui kebersihan air, makanan, ventilasi, dan aktivitas fisik.',
			'excerpt'   => 'Membentuk rutinitas hidup bersih dan sehat bersama keluarga mulai dari sanitasi dapur, udara ruangan, hingga jadwal gerak bersama.',
			'content'   => amdi_format_article_body(
				'Rumah merupakan tempat utama seluruh anggota keluarga beristirahat, belajar, dan memulihkan tenaga setelah beraktivitas seharian. Menerapkan Perilaku Hidup Bersih dan Sehat (PHBS) di lingkungan rumah tangga menciptakan ruang tinggal yang lebih nyaman sekaligus membantu mengurangi berbagai faktor pemicu gangguan kesehatan yang sering berawal dari lingkungan sekitar kita.',
				array(
					array(
						'h2'         => 'Menjaga Kebersihan Udara, Air, dan Area Dapur',
						'paragraphs' => array(
							'Kualitas udara dalam ruangan sangat memengaruhi kenyamanan pernapasan anggota keluarga. Biasakan membuka jendela kamar tidur dan ruang tengah setiap pagi agar udara pengap keluar dan cahaya matahari alami masuk membantu mengurangi kelembapan berlebih. Selain itu, bersihkan debu pada bilah kipas angin, saringan pendingin udara, serta gorden secara rutin.',
							'Di area dapur, pastikan air minum keluarga berasal dari sumber bersih yang dimasak matang atau memenuhi standar air minum aman. Pisahkan pula penggunaan talenan dan pisau antara bahan mentah seperti daging dan ikan dengan bahan makanan siap santap atau buah potong segar.',
						),
						'h3'         => 'Langkah Praktis Kebersihan Rumah Tangga',
						'bullets'    => array(
							'Cuci dan ganti seprai, sarung bantal, serta handuk mandi secara terjadwal setiap satu hingga dua minggu.',
							'Gunakan tempat sampah bertutup di dapur dan kosongkan sisa sampah basah setiap hari agar tidak mengundang hama.',
							'Kuras serta sikat bak atau penampungan air bersih secara rutin guna mencegah tempat berkembang biaknya jentik nyamuk.',
						),
					),
					array(
						'h2'         => 'Membangun Kebiasaan Aktif dan Seimbang Bersama',
						'paragraphs' => array(
							'Kesehatan keluarga tidak hanya bergantung pada kebersihan fisik bangunan, melainkan juga keseimbangan waktu gerak dan pengelolaan waktu layar gawai. Ajak anak-anak berolahraga santai di halaman, berjalan pagi bersama di akhir pekan, atau melakukan peregangan singkat di ruang keluarga.',
							'Libatkan anak-anak saat memilih sayur dan buah segar ketika berbelanja agar mereka lebih bersemangat menyantap makanan bergizi yang dimasak di rumah. Jadwalkan pula waktu makan bersama tanpa distraksi layar ponsel di meja makan agar anak terbiasa mengunyah makanan dengan tenang sekaligus menjadi momen komunikasi hangat bagi orang tua memantau kondisi harian anak.',
						),
						'h3'         => 'Pencegahan Sederhana Penyakit Menular di Rumah',
						'bullets'    => array(
							'Biasakan etika batuk dengan menutup mulut menggunakan siku bagian dalam atau tisu bersih.',
							'Pastikan barang pribadi seperti sikat gigi dan gelas minum tidak dipakai bergantian.',
						),
					),
				),
				'Membangun pola hidup bersih jauh lebih efektif bila dimulai dari keteladanan orang tua melalui hal sederhana, seperti melepas alas kaki luar di teras, mengganti pakaian setelah pulang kerja sebelum menggendong anak, mencuci tangan sebelum makan bersama, serta membiasakan minum air putih cukup setiap anggota keluarga beraktivitas di dalam maupun luar rumah.',
				'Apabila anggota keluarga mengalami keluhan berulang seperti bersin pagi akibat alergi debu atau gangguan pencernaan yang tidak kunjung membaik, periksakan langsung ke dokter keluarga untuk mengevaluasi penanganan medis dan perbaikan lingkungan rumah.'
			),
		),
		array(
			'demo_id'   => 'art-11',
			'title'     => 'Mengenal Gejala Dehidrasi Ringan dan Langkah Pencegahannya',
			'slug'      => 'mengenal-gejala-dehidrasi-dan-pencegahannya',
			'category'  => 'Edukasi Kesehatan Keluarga',
			'image'     => 'art-imunitas-vitamin.webp',
			'alt'       => 'Ilustrasi edukasi mengenali tanda dehidrasi ringan dan kecukupan cairan',
			'date_days' => 32,
			'meta_desc' => 'Kenali tanda awal dehidrasi ringan seperti rasa haus, bibir kering, dan urine berwarna gelap beserta cara menjaga kecukupan cairan tubuh.',
			'excerpt'   => 'Memahami tanda awal kekurangan cairan pada anak dan orang dewasa serta langkah mudah menjaga hidrasi setiap hari.',
			'content'   => amdi_format_article_body(
				'Air merupakan komponen terbesar dalam tubuh manusia yang berperan menjaga kestabilan suhu tubuh, melancarkan sirkulasi darah, membantu pencernaan, serta membawa nutrisi menuju sel-sel tubuh. Ketika jumlah cairan yang keluar melalui keringat, pernapasan, maupun saluran cerna melebihi cairan yang masuk, tubuh secara perlahan akan mengalami kondisi kekurangan cairan atau dehidrasi.',
				array(
					array(
						'h2'         => 'Tanda Awal Dehidrasi Ringan yang Sering Terlewat',
						'paragraphs' => array(
							'Banyak orang beranggapan dehidrasi hanya terjadi bila seseorang sudah merasa sangat kehausan atau pingsan di bawah terik matahari. Kenyataannya, saat rasa haus muncul, tubuh sebenarnya sudah mulai mengalami penurunan cadangan cairan ringan. Tanda awal lain yang dapat diamati adalah bibir serta rongga mulut terasa kering, frekuensi buang air kecil menjadi jarang, warna urine tampak kuning pekat, dan tubuh terasa cepat lelah atau sulit berkonsentrasi.',
							'Pada anak kecil dan orang tua lanjut usia, gejala kekurangan cairan perlu dipantau lebih cermat karena respons rasa haus mereka terkadang kurang terasa, terutama saat cuaca panas maupun ketika sedang mengalami demam dan diare ringan.',
						),
						'h3'         => 'Langkah Mudah Mencegah Kekurangan Cairan Harian',
						'bullets'    => array(
							'Sediakan botol air minum di meja kerja atau tas sekolah sebagai pengingat visual agar rutin meneguk air.',
							'Minum air putih secara bertahap sedikit demi sedikit sepanjang hari, jangan menunggu hingga merasa sangat haus.',
							'Tambahkan konsumsi makanan berkuah bening dan buah tinggi kandungan air seperti semangka, jeruk, atau pir.',
						),
					),
					array(
						'h2'         => 'Peran Larutan Rehidrasi Saat Kehilangan Cairan',
						'paragraphs' => array(
							'Apabila anggota keluarga mengalami buang air besar cair atau muntah ringan, mengganti cairan dengan air putih saja terkadang belum mencukupi kebutuhan elektrolit tubuh yang ikut terbuang. Larutan garam rehidrasi oral (oralit) yang dicampur menggunakan air matang sesuai takaran pada kemasan membantu mengembalikan keseimbangan cairan dan elektrolit secara lebih tepat.',
							'Berikan larutan oralit secara bertahap menggunakan sendok atau tegukan kecil setiap lima hingga sepuluh menit agar lambung tidak mudah terasa mual dibandingkan langsung meminum satu gelas penuh sekaligus. Hindari pula memberikan minuman bersoda, minuman energi tinggi kafein, atau jus buah yang terlalu manis saat tubuh sedang berusaha memulihkan keseimbangan cairan pencernaan.',
						),
						'h3'         => 'Tanda Bahaya Dehidrasi yang Harus Segera ke Dokter',
						'bullets'    => array(
							'Pasien terus-menerus muntah sehingga tidak mampu menahan cairan masuk sama sekali.',
							'Anak tampak sangat mengantuk atau lemas, menangis tanpa air mata, mata terlihat cekung, atau popok tetap kering lebih dari enam jam.',
						),
					),
				),
				'Membiasakan melihat warna urine sebagai indikator sederhana status hidrasi harian sangat berguna bagi seluruh anggota keluarga. Urine berwarna kuning pucat jernih umumnya menandakan asupan cairan harian cukup baik, sedangkan warna pekat menandakan perlunya menambah minum air putih.',
				'Segera bawa ke puskesmas, klinik, atau IGD rumah sakit apabila kondisi kekurangan cairan disertai demam tinggi, diare berdarah, lemas berat, atau penderita tidak mau minum sama sekali.'
			),
		),
		array(
			'demo_id'   => 'art-12',
			'title'     => 'Cara Menyimpan Vitamin dan Suplemen dengan Benar agar Tidak Rusak',
			'slug'      => 'cara-menyimpan-vitamin-dengan-benar',
			'category'  => 'Vitamin & Nutrisi',
			'image'     => 'art-imunitas-vitamin.webp',
			'alt'       => 'Ilustrasi cara menyimpan botol vitamin dan suplemen agar stabil',
			'date_days' => 35,
			'meta_desc' => 'Panduan menjaga mutu vitamin C, D3, kapsul lunak minyak ikan, dan probiotik di rumah dari panas, cahaya, serta kelembapan.',
			'excerpt'   => 'Tips menyimpan tablet vitamin, kapsul lunak, dan suplemen agar tidak menggumpal, lengket, atau kehilangan kualitas nutrisinya.',
			'content'   => amdi_format_article_body(
				'Berbeda dengan bahan makanan kering biasa, vitamin dan suplemen mengandung senyawa mikronutrien sensitif yang mudah bereaksi terhadap oksigen udara, cahaya matahari langsung, suhu panas, serta uap lembap. Menyimpan botol suplemen di atas kulkas yang mengeluarkan hawa hangat, di meja dekat jendela terang, atau di kamar mandi dapat mempercepat kerusakan sebelum waktu kedaluwarsa.',
				array(
					array(
						'h2'         => 'Kebiasaan Harian untuk Menjaga Mutu Botol Suplemen',
						'paragraphs' => array(
							'Setiap kali mengambil tablet atau kapsul vitamin dari botol aslinya, pastikan kedua tangan dalam keadaan bersih dan benar-benar kering. Mengambil tablet menggunakan jari basah akan membawa uap air masuk ke dalam botol dan merusak sisa tablet lainnya. Setelah selesai, tutup kembali ulir tutup botol sampai benar-benar rapat.',
							'Biarkan kantong kecil silika gel (penyerap lembap) bawaan tetap berada di dalam botol vitamin selama produk masih dikonsumsi karena berfungsi menyerap sisa kelembapan udara—tentu tetap jauhkan botol dari jangkauan anak kecil agar tidak tertelan.',
						),
						'h3'         => 'Perbedaan Perlakuan Penyimpanan Tiap Bentuk Sediaan',
						'bullets'    => array(
							'Tablet & kaplet hisap: simpan di laci tertutup yang kering dan sejuk pada suhu ruangan di bawah 25–30°C.',
							'Kapsul lunak (softgel Vitamin D3 atau minyak ikan): hindari paparan suhu panas agar cangkang gelatin tidak melunak dan saling lengket.',
							'Probiotik atau suplemen cair tertentu: baca aturan kemasan apakah harus masuk lemari pendingin setelah segel dibuka.',
						),
					),
					array(
						'h2'         => 'Mengenali Tanda Suplemen Sudah Mengalami Kerusakan',
						'paragraphs' => array(
							'Sebelum meminum suplemen yang sudah cukup lama tersimpan di rumah, periksa tampilan fisik serta aromanya terlebih dahulu. Perubahan warna menjadi cokelat gelap atau berbintik pada vitamin C, aroma tengik menyengat pada kapsul minyak ikan, atau tablet yang rapuh berbubuk menandakan adanya oksidasi dan paparan kelembapan.',
							'Catat pula tanggal pertama kali Anda membuka segel botol pada label kecil di samping kemasan agar anggota keluarga mudah memperkirakan lama penyimpanan setelah segel terbuka. Pastikan seluruh botol suplemen tetap diletakkan pada rak tinggi atau lemari tertutup terkunci demi mencegah anak balita mengira tablet hisap atau gummy vitamin sebagai permen biasa.',
						),
						'h3'         => 'Menyimpan Suplemen Saat Bepergian',
						'bullets'    => array(
							'Apabila memindahkan beberapa butir ke kotak pil mingguan, isi secukupnya hanya untuk kebutuhan perjalanan beberapa hari.',
							'Simpan tas obat di kabin berpendingin udara, bukan di bagasi mobil yang terpapar terik matahari.',
						),
					),
				),
				'Membeli kemasan suplemen dengan ukuran yang proporsional—misalnya cukup untuk kebutuhan satu hingga dua bulan pemakaian keluarga—juga membantu memastikan produk habis dikonsumsi dalam kondisi terbaik tanpa terlalu lama terpapar udara setelah segel dibuka, sekaligus menjaga kotak P3K dan lemari vitamin di rumah tetap ringkas serta mudah diperiksa tanggal kedaluwarsanya secara berkala.',
				'Bila Anda mendapati vitamin di rumah berubah warna, lengket, atau berbau menyimpang meski belum kedaluwarsa, jangan dikonsumsi lagi dan konsultasikan dengan apoteker mengenai cara penyimpanan yang sesuai.'
			),
		),
		array(
			'demo_id'   => 'art-13',
			'title'     => 'Panduan Penggunaan Masker yang Benar saat Beraktivitas di Luar Rumah',
			'slug'      => 'panduan-penggunaan-masker-yang-benar',
			'category'  => 'Kesehatan Keluarga',
			'image'     => 'art-alat-p3k.webp',
			'alt'       => 'Ilustrasi cara memakai dan melepas masker medis 3 lapis dengan higienis',
			'date_days' => 38,
			'meta_desc' => 'Pelajari cara memasang, menyesuaikan klip hidung, mengganti, dan membuang masker medis sekali pakai agar perlindungan optimal dan tetap higienis.',
			'excerpt'   => 'Cara tepat memakai dan membuang masker medis 3 lapis agar mulut dan hidung terlindung baik saat beraktivitas di luar atau sedang batuk.',
			'content'   => amdi_format_article_body(
				'Mengenakan masker merupakan langkah pencegahan yang sangat dianjurkan ketika kita mengunjungi klinik atau rumah sakit, berada di kendaraan umum padat penumpang, melintasi jalanan berdebu, ataupun saat diri sendiri sedang mengalami batuk dan pilek agar tidak menularkan droplet ke orang sekitar. Meski tampak mudah, efektivitas masker sangat bergantung pada kerapatan pemasangan dan kebersihan tangan saat melepasnya.',
				array(
					array(
						'h2'         => 'Langkah Memasang Masker Medis 3 Lapis Secara Rapat',
						'paragraphs' => array(
							'Selalu bersihkan tangan menggunakan sabun atau hand sanitizer terlebih dahulu sebelum menyentuh masker bersih dari kotak. Kenali sisi luar dan sisi dalam masker: sisi berwarna (umumnya hijau atau biru muda) berada di luar untuk menahan cipratan air, sedangkan sisi putih lembut menempel ke wajah, dengan kawat penyangga berada di sisi atas.',
							'Kaitkan tali elastis ke kedua telinga dengan nyaman, tekan perlahan kawat tipis mengikuti lekuk pangkal hidung, dan tarik lipatan bawah masker sehingga menutupi sempurna mulai dari batang hidung hingga ke bawah dagu tanpa meninggalkan celah besar di kanan kiri pipi.',
						),
						'h3'         => 'Kebiasaan Pemakaian Masker yang Perlu Dihindari',
						'bullets'    => array(
							'Menurunkan masker menggantung di leher atau dagu saat berbicara dan makan lalu memakainya kembali.',
							'Sering meraba atau membetulkan bagian tengah depan masker tanpa mencuci tangan sesudahnya.',
							'Memakai ulang masker medis sekali pakai yang sudah basah terkena uap napas atau keringat.',
						),
					),
					array(
						'h2'         => 'Jadwal Penggantian dan Cara Membuang Masker Bekas',
						'paragraphs' => array(
							'Masker medis sekali pakai sebaiknya diganti setiap empat jam pemakaian atau lebih cepat apabila terasa lembap, kotor, maupun rusak. Ketika melepas masker, pegang hanya bagian tali telinganya agar permukaan luar penyaring tidak mengotori jari tangan Anda.',
							'Lipat bagian luar masker ke arah dalam atau gulung rapi, buang ke tempat sampah tertutup, kemudian segera cuci tangan memakai sabun atau antiseptik sebelum menyentuh wajah maupun ponsel. Sebelum dibuang ke kantong sampah, Anda juga dapat menggunting tali pengait telinga masker sekali pakai agar tidak tersangkut satwa kecil maupun disalahgunakan kembali oleh pihak tidak bertanggung jawab.',
						),
						'h3'         => 'Catatan Tambahan untuk Penggunaan Masker Anak',
						'bullets'    => array(
							'Gunakan masker berukuran khusus wajah anak agar tidak kebesaran dan tidak menutup penglihatan.',
							'Anak berusia di bawah dua tahun tidak disarankan memakai masker demi keamanan kelancaran pernapasan.',
						),
					),
				),
				'Menyimpan beberapa lembar masker cadangan di dalam wadah plastik bersih atau kantong ritsleting khusus di tas kerja dan tas sekolah akan memudahkan anggota keluarga mengganti masker tepat waktu ketika masker lama terasa lembap saat perjalanan, kehujanan, atau sesudah selesai berolahraga ringan di luar ruangan.',
				'Jika Anda mengalami sesak napas tidak wajar ketika mengenakan masker atau memiliki riwayat penyakit paru maupun jantung kronis, diskusikan dengan dokter mengenai jenis pelindung pernapasan dan aktivitas yang aman bagi Anda.'
			),
		),
		array(
			'demo_id'   => 'art-14',
			'title'     => 'Tips Menjaga Kesehatan Ibu dan Anak secara Sederhana di Rumah',
			'slug'      => 'tips-menjaga-kesehatan-ibu-dan-anak',
			'category'  => 'Kesehatan Ibu & Anak',
			'image'     => 'art-ibu-anak-keluarga.webp',
			'alt'       => 'Ilustrasi edukasi perawatan kesehatan dasar ibu dan anak di rumah',
			'date_days' => 41,
			'meta_desc' => 'Panduan ringan menjaga kesehatan ibu dan buah hati lewat gizi seimbang, kebersihan perlengkapan anak, dan pemantauan tumbuh kembang.',
			'excerpt'   => 'Langkah sederhana menjaga kenyamanan dan kesehatan ibu serta anak melalui gizi, kebersihan perlengkapan, dan jadwal kontrol rutin.',
			'content'   => amdi_format_article_body(
				'Masa kehamilan, menyusui, hingga fase emas pertumbuhan balita merupakan tahapan penting dalam kehidupan keluarga yang memerlukan perhatian khusus terhadap asupan gizi, kebersihan peralatan pribadi, serta pemantauan kesehatan teratur. Kesehatan ibu yang terjaga baik—baik secara fisik maupun ketenangan pikiran—menjadi penopang utama bagi tumbuh kembang optimal buah hati di rumah.',
				array(
					array(
						'h2'         => 'Keseimbangan Gizi dan Kecukupan Istirahat bagi Ibu',
						'paragraphs' => array(
							'Dalam kesibukan mengurus rumah dan buah hati, tidak jarang seorang ibu lupa memperhatikan jadwal makan serta kecukupan cairan dirinya sendiri. Padahal, ibu hamil maupun ibu menyusui membutuhkan asupan energi, protein hewani dan nabati, zat besi, kalsium, asam folat, serta cairan yang lebih tinggi setiap hari.',
							'Biasakan menyiapkan segelas air putih tepat di samping tempat menyusui agar ibu mudah minum setiap kali selesai menyusui. Berbagi tugas pengasuhan bersama pasangan atau keluarga terdekat juga sangat membantu ibu memperoleh waktu istirahat yang memadai.',
						),
						'h3'         => 'Kebersihan Perlengkapan Anak Sehari-hari',
						'bullets'    => array(
							'Cuci bersih botol susu dan alat makan anak menggunakan cairan pembersih khusus perlengkapan bayi lalu bilas hingga bersih.',
							'Gunakan perlengkapan perawatan pribadi terpisah untuk bayi seperti gunting kuku berujung bulat dan termometer khusus.',
							'Pilih tisu basah bebas alkohol dan bebas pewangi menyengat apabila anak memiliki kulit sensitif atau mudah ruam.',
						),
					),
					array(
						'h2'         => 'Pentingnya Pemantauan Tumbuh Kembang dan Imunisasi',
						'paragraphs' => array(
							'Simpan catatan berat badan, tinggi badan, lingkar kepala, serta jadwal imunisasi anak secara tertib melalui buku Kesehatan Ibu dan Anak (KIA), posyandu, bidan, atau dokter spesialis anak. Pemantauan berkala membantu mendeteksi gangguan pertumbuhan sejak dini sebelum berkembang menjadi masalah kesehatan lanjutan.',
							'Selain itu, hindari kebiasaan memberikan obat bebas dosis dewasa yang dibagi atau dikira-kira sendiri kepada bayi maupun anak kecil tanpa petunjuk medis. Pastikan juga setiap ruang tidur anak memiliki sirkulasi udara yang segar, pencahayaan nyaman, serta bebas dari paparan asap rokok anggota keluarga maupun asap obat nyamuk bakar agar saluran pernapasan buah hati tetap terlindungi.',
						),
						'h3'         => 'Prinsip Kehati-hatian Obat pada Ibu dan Anak',
						'bullets'    => array(
							'Ibu hamil dan ibu menyusui wajib mengonfirmasi keamanan setiap obat bebas, salep, maupun jamu sebelum digunakan.',
							'Takaran obat cair anak selalu diukur memakai sendok takar atau pipet mililiter bawaan, bukan sendok makan dapur.',
						),
					),
				),
				'Menyiapkan sudut khusus di kamar untuk perlengkapan kebersihan bayi—termasuk kapas lembut, kain bersih, termometer anak, dan tisu basah yang tertutup rapat—membuat rutinitas merawat buah hati lebih tenang, higienis, dan teratur, terutama pada malam hari ketika orang tua perlu bergerak cepat tanpa membangunkan seluruh anggota keluarga.',
				'Setiap obat, vitamin kehamilan, maupun keluhan kesehatan pada ibu hamil, ibu menyusui, dan anak di bawah lima tahun sebaiknya selalu dikonsultasikan terlebih dahulu dengan dokter, bidan, atau apoteker resmi.'
			),
		),
		array(
			'demo_id'   => 'art-15',
			'title'     => 'Kapan Harus Berkonsultasi dengan Dokter atau Apoteker?',
			'slug'      => 'kapan-harus-konsultasi-dokter-atau-apoteker',
			'category'  => 'Info Kefarmasian',
			'image'     => 'art-kefarmasian-aman.webp',
			'alt'       => 'Ilustrasi panduan membedakan kapan perlu konsultasi ke apoteker atau dokter',
			'date_days' => 45,
			'meta_desc' => 'Memahami peran apoteker dalam informasi obat dan kapan keluhan kesehatan harus segera diperiksakan langsung ke dokter atau fasilitas medis.',
			'excerpt'   => 'Mengetahui batas aman penanganan keluhan ringan di rumah serta kapan waktu yang tepat mengunjungi dokter atau bertanya kepada apoteker.',
			'content'   => amdi_format_article_body(
				'Kemudahan akses informasi kesehatan dan tersedianya obat bebas membantu masyarakat melakukan perawatan awal untuk keluhan ringan di rumah. Namun demikian, memahami batas yang jelas antara kondisi ringan yang dapat dibantu penanganan mandiri dengan tanda bahaya yang mewajibkan pemeriksaan dokter secara langsung sangat penting agar penanganan medis tidak pernah terlambat dilakukan.',
				array(
					array(
						'h2'         => 'Peran Penting Apoteker dalam Layanan Kesehatan Keluarga',
						'paragraphs' => array(
							'Apoteker adalah tenaga kefarmasian berlisensi yang memiliki keahlian mendalam mengenai cara kerja obat, aturan penggunaan yang tepat, potensi interaksi antarobat, hingga cara penyimpanan sediaan farmasi. Anda sangat dianjurkan bertanya kepada apoteker di apotek saat ingin memilih obat bebas untuk keluhan ringan singkat, maupun ketika menebus resep dokter agar benar-benar memahami jadwal minum sebelum atau sesudah makan.',
							'Apoteker juga membantu mengevaluasi apakah suplemen vitamin atau produk herbal yang hendak dibeli aman digunakan beriringan dengan obat penyakit kronis yang rutin dikonsumsi anggota keluarga.',
						),
						'h3'         => 'Informasi Penting yang Perlu Disampaikan ke Apoteker',
						'bullets'    => array(
							'Usia pasien serta perkiraan berat badan saat ini apabila menanyakan kebutuhan obat untuk anak.',
							'Daftar lengkap obat resep, obat bebas, vitamin, atau jamu yang sedang rutin diminum setiap hari.',
							'Riwayat alergi terhadap obat tertentu serta kondisi kehamilan atau menyusui.',
						),
					),
					array(
						'h2'         => 'Kondisi yang Mengharuskan Pemeriksaan Dokter Secara Langsung',
						'paragraphs' => array(
							'Apabila keluhan ringan tidak membaik setelah dua hingga tiga hari penggunaan obat bebas sesuai aturan, atau gejala justru tampak bertambah berat, jangan terus mengganti merek obat sendiri tanpa arah diagnosis. Pemeriksaan fisik langsung dan pemeriksaan penunjang oleh dokter diperlukan untuk memastikan sumber penyebab keluhan.',
							'Hal serupa berlaku pada kelompok rentan seperti bayi, balita, ibu hamil, ibu menyusui, serta lansia dengan penyakit penyerta seperti diabetes, gangguan ginjal, atau penyakit jantung. Penilaian dokter sejak awal pada kelompok ini jauh lebih aman dibandingkan menunda pemeriksaan dengan mencoba-coba berbagai produk obat tanpa pengawasan medis langsung.',
						),
						'h3'         => 'Gejala Darurat yang Tidak Boleh Ditunda',
						'bullets'    => array(
							'Nyeri dada hebat menjalar, sesak napas mendadak, bibir kebiruan, atau penurunan kesadaran.',
							'Demam tinggi disertai kejang, leher kaku, ruam kulit menyebar cepat, atau muntah terus-menerus.',
							'Tanda reaksi alergi berat seperti pembengkakan wajah, kelopak mata, bibir, atau rasa tercekik setelah minum obat.',
						),
					),
				),
				'Membiasakan diri mencatat riwayat alergi obat, hasil pengukuran tekanan darah di rumah, serta daftar obat rutin keluarga di buku kecil atau catatan ponsel akan sangat memudahkan saat Anda berdiskusi baik dengan apoteker di apotek maupun dokter di klinik sehingga informasi medis tersampaikan runtut, lengkap, dan akurat.',
				'Jadikan artikel edukasi kesehatan sebagai referensi literasi keluarga yang bijak dan selalu utamakan konsultasi langsung dengan dokter serta apoteker berlisensi setiap kali menghadapi keluhan yang meragukan atau ketidakpastian medis.'
			),
		),
	);
}
