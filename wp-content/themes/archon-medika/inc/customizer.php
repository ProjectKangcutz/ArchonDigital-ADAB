<?php
/**
 * WordPress Customizer settings for Archon Medika.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register Customizer panels, sections, settings, and controls.
 *
 * @param WP_Customize_Manager $wp_customize Theme Customizer object.
 */
function archon_medika_customize_register( $wp_customize ) {
	$wp_customize->add_panel(
		'archon_medika_panel',
		array(
			'title'       => esc_html__( 'Pengaturan Archon Medika', 'archon-medika' ),
			'description' => esc_html__( 'Sesuaikan warna, tipografi, kontak apotek, peta, dan bagian beranda tanpa mengedit kode.', 'archon-medika' ),
			'priority'    => 30,
		)
	);

	// 1. Brand Colors & Typography.
	$wp_customize->add_section(
		'archon_brand_style',
		array(
			'title' => esc_html__( 'Warna & Tipografi', 'archon-medika' ),
			'panel' => 'archon_medika_panel',
		)
	);

	$wp_customize->add_setting(
		'archon_primary_color',
		array(
			'default'           => '#16865B',
			'sanitize_callback' => 'sanitize_hex_color',
		)
	);
	$wp_customize->add_control(
		new WP_Customize_Color_Control(
			$wp_customize,
			'archon_primary_color',
			array(
				'label'   => esc_html__( 'Warna Utama (Primary)', 'archon-medika' ),
				'section' => 'archon_brand_style',
			)
		)
	);

	$wp_customize->add_setting(
		'archon_secondary_color',
		array(
			'default'           => '#DFF4E9',
			'sanitize_callback' => 'sanitize_hex_color',
		)
	);
	$wp_customize->add_control(
		new WP_Customize_Color_Control(
			$wp_customize,
			'archon_secondary_color',
			array(
				'label'   => esc_html__( 'Warna Sekunder (Mint)', 'archon-medika' ),
				'section' => 'archon_brand_style',
			)
		)
	);

	$wp_customize->add_setting(
		'archon_accent_color',
		array(
			'default'           => '#34B77A',
			'sanitize_callback' => 'sanitize_hex_color',
		)
	);
	$wp_customize->add_control(
		new WP_Customize_Color_Control(
			$wp_customize,
			'archon_accent_color',
			array(
				'label'   => esc_html__( 'Warna Aksen', 'archon-medika' ),
				'section' => 'archon_brand_style',
			)
		)
	);

	$wp_customize->add_setting(
		'archon_heading_font',
		array(
			'default'           => 'plus-jakarta-sans',
			'sanitize_callback' => 'archon_medika_sanitize_select',
		)
	);
	$wp_customize->add_control(
		'archon_heading_font',
		array(
			'label'   => esc_html__( 'Font Judul (Heading)', 'archon-medika' ),
			'section' => 'archon_brand_style',
			'type'    => 'select',
			'choices' => array(
				'plus-jakarta-sans' => esc_html__( 'Plus Jakarta Sans (Default)', 'archon-medika' ),
				'poppins'           => esc_html__( 'Poppins', 'archon-medika' ),
			),
		)
	);

	// 2. Contact, Hours & Socials.
	$wp_customize->add_section(
		'archon_contact_section',
		array(
			'title' => esc_html__( 'Kontak, Jam Buka & Media Sosial', 'archon-medika' ),
			'panel' => 'archon_medika_panel',
		)
	);

	$contact_fields = array(
		'archon_announcement_text' => array(
			'label'   => __( 'Teks Announcement Bar', 'archon-medika' ),
			'default' => 'Selamat Datang di Archon Medika | Solusi Kesehatan Keluarga Anda',
			'type'    => 'text',
		),
		'archon_announcement_area' => array(
			'label'   => __( 'Label Area Pengumuman', 'archon-medika' ),
			'default' => 'Prototipe Desain • Area Cikokol, Tangerang',
			'type'    => 'text',
		),
		'archon_tagline'           => array(
			'label'   => __( 'Tagline Header', 'archon-medika' ),
			'default' => 'Your Health, Our Priority.',
			'type'    => 'text',
		),
		'archon_whatsapp_display'  => array(
			'label'   => __( 'Nomor WhatsApp Tampilan', 'archon-medika' ),
			'default' => '+62 800-0000-0000 (Demo)',
			'type'    => 'text',
		),
		'archon_whatsapp_url'      => array(
			'label'   => __( 'Link WhatsApp (cth: https://wa.me/628xxx)', 'archon-medika' ),
			'default' => '#kontak',
			'type'    => 'whatsapp',
		),
		'archon_email'             => array(
			'label'   => __( 'Alamat Email', 'archon-medika' ),
			'default' => 'halo@archonmedika.example',
			'type'    => 'email',
		),
		'archon_address'           => array(
			'label'   => __( 'Alamat Usaha', 'archon-medika' ),
			'default' => 'Area Cikokol, Kota Tangerang, Banten 15117',
			'type'    => 'textarea',
		),
		'archon_hours_weekday'     => array(
			'label'   => __( 'Jam Operasional Senin–Sabtu', 'archon-medika' ),
			'default' => 'Senin–Sabtu: 08:00–21:00',
			'type'    => 'text',
		),
		'archon_hours_sunday'      => array(
			'label'   => __( 'Jam Operasional Minggu', 'archon-medika' ),
			'default' => 'Minggu: 09:00–17:00',
			'type'    => 'text',
		),
		'archon_instagram_url'     => array(
			'label'   => __( 'URL Instagram', 'archon-medika' ),
			'default' => '#kontak',
			'type'    => 'whatsapp',
		),
	);

	foreach ( $contact_fields as $id => $cfg ) {
		$sanitize = 'sanitize_text_field';
		if ( 'textarea' === $cfg['type'] ) {
			$sanitize = 'sanitize_textarea_field';
		} elseif ( 'email' === $cfg['type'] ) {
			$sanitize = 'sanitize_email';
		} elseif ( 'whatsapp' === $cfg['type'] ) {
			$sanitize = 'archon_medika_sanitize_whatsapp_link';
		}

		$wp_customize->add_setting(
			$id,
			array(
				'default'           => $cfg['default'],
				'sanitize_callback' => $sanitize,
			)
		);

		$wp_customize->add_control(
			$id,
			array(
				'label'   => esc_html( $cfg['label'] ),
				'section' => 'archon_contact_section',
				'type'    => ( 'textarea' === $cfg['type'] ) ? 'textarea' : 'text',
			)
		);
	}

	// 3. Google Maps Section.
	$wp_customize->add_section(
		'archon_maps_section',
		array(
			'title' => esc_html__( 'Integrasi Google Maps', 'archon-medika' ),
			'panel' => 'archon_medika_panel',
		)
	);

	$wp_customize->add_setting(
		'archon_maps_embed_url',
		array(
			'default'           => 'https://www.google.com/maps?q=Cikokol%2C%20Kota%20Tangerang%2C%20Banten%2015117&output=embed',
			'sanitize_callback' => 'archon_medika_sanitize_maps_embed_url',
		)
	);
	$wp_customize->add_control(
		'archon_maps_embed_url',
		array(
			'label'       => esc_html__( 'Google Maps Embed URL (https://www.google.com/maps...)', 'archon-medika' ),
			'description' => esc_html__( 'Ganti dengan URL embed lokasi apotek yang terverifikasi sebelum peluncuran.', 'archon-medika' ),
			'section'     => 'archon_maps_section',
			'type'        => 'url',
		)
	);

	$wp_customize->add_setting(
		'archon_maps_directions_url',
		array(
			'default'           => 'https://www.google.com/maps/search/?api=1&query=Cikokol%2C+Kota+Tangerang%2C+Banten',
			'sanitize_callback' => 'esc_url_raw',
		)
	);
	$wp_customize->add_control(
		'archon_maps_directions_url',
		array(
			'label'   => esc_html__( 'URL Petunjuk Arah Google Maps', 'archon-medika' ),
			'section' => 'archon_maps_section',
			'type'    => 'url',
		)
	);

	$wp_customize->add_setting(
		'archon_maps_disclaimer',
		array(
			'default'           => 'Catatan: Peta menampilkan area umum Cikokol untuk keperluan prototipe, bukan alamat gerai terverifikasi.',
			'sanitize_callback' => 'sanitize_textarea_field',
		)
	);
	$wp_customize->add_control(
		'archon_maps_disclaimer',
		array(
			'label'   => esc_html__( 'Catatan Peta Lokasi', 'archon-medika' ),
			'section' => 'archon_maps_section',
			'type'    => 'textarea',
		)
	);

	// 4. Homepage Hero & Content.
	$wp_customize->add_section(
		'archon_hero_section',
		array(
			'title' => esc_html__( 'Konten Hero & Tentang Kami', 'archon-medika' ),
			'panel' => 'archon_medika_panel',
		)
	);

	$hero_text_fields = array(
		'archon_hero_kicker'         => array(
			'label'   => __( 'Label Kicker Hero', 'archon-medika' ),
			'default' => 'APOTEK MODERN • TANGERANG',
			'type'    => 'text',
		),
		'archon_hero_title'          => array(
			'label'   => __( 'Judul Hero Beranda', 'archon-medika' ),
			'default' => 'Solusi Kesehatan Keluarga Anda, Lebih Mudah dan Dekat.',
			'type'    => 'text',
		),
		'archon_hero_description'    => array(
			'label'   => __( 'Deskripsi Hero Beranda', 'archon-medika' ),
			'default' => 'Jelajahi berbagai kebutuhan kesehatan, vitamin, suplemen, dan perlengkapan medis dalam satu tempat bersama Archon Medika.',
			'type'    => 'textarea',
		),
		'archon_hero_cta_label'      => array(
			'label'   => __( 'Label Tombol Utama Hero', 'archon-medika' ),
			'default' => 'Jelajahi Produk',
			'type'    => 'text',
		),
		'archon_hero_cta_url'        => array(
			'label'   => __( 'Link Tombol Utama Hero', 'archon-medika' ),
			'default' => '#produk',
			'type'    => 'text',
		),
		'archon_hero_cta2_label'     => array(
			'label'   => __( 'Label Tombol Sekunder Hero', 'archon-medika' ),
			'default' => 'Hubungi Apotek',
			'type'    => 'text',
		),
		'archon_hero_cta2_url'       => array(
			'label'   => __( 'Link Tombol Sekunder Hero', 'archon-medika' ),
			'default' => '#kontak',
			'type'    => 'text',
		),
		'archon_about_title'         => array(
			'label'   => __( 'Judul Bagian Tentang Kami', 'archon-medika' ),
			'default' => 'Lebih dari Sekadar Tempat Memenuhi Kebutuhan Kesehatan.',
			'type'    => 'text',
		),
		'archon_about_p1'            => array(
			'label'   => __( 'Paragraf 1 Tentang Kami', 'archon-medika' ),
			'default' => 'Archon Medika hadir dengan konsep apotek modern yang mengutamakan kemudahan akses informasi produk, kenyamanan pelanggan, serta pelayanan yang bertanggung jawab.',
			'type'    => 'textarea',
		),
		'archon_about_p2'            => array(
			'label'   => __( 'Paragraf 2 Tentang Kami', 'archon-medika' ),
			'default' => 'Berbasis di kawasan Cikokol, Kota Tangerang, Archon Medika dirancang untuk mendekatkan kebutuhan kesehatan kepada masyarakat sekitar.',
			'type'    => 'textarea',
		),
	);

	foreach ( $hero_text_fields as $id => $cfg ) {
		$wp_customize->add_setting(
			$id,
			array(
				'default'           => $cfg['default'],
				'sanitize_callback' => ( 'textarea' === $cfg['type'] ) ? 'sanitize_textarea_field' : 'sanitize_text_field',
			)
		);
		$wp_customize->add_control(
			$id,
			array(
				'label'   => esc_html( $cfg['label'] ),
				'section' => 'archon_hero_section',
				'type'    => $cfg['type'],
			)
		);
	}

	$wp_customize->add_setting(
		'archon_hero_image',
		array(
			'default'           => '',
			'sanitize_callback' => 'esc_url_raw',
		)
	);
	$wp_customize->add_control(
		new WP_Customize_Image_Control(
			$wp_customize,
			'archon_hero_image',
			array(
				'label'   => esc_html__( 'Gambar Hero Beranda', 'archon-medika' ),
				'section' => 'archon_hero_section',
			)
		)
	);

	$wp_customize->add_setting(
		'archon_about_image',
		array(
			'default'           => '',
			'sanitize_callback' => 'esc_url_raw',
		)
	);
	$wp_customize->add_control(
		new WP_Customize_Image_Control(
			$wp_customize,
			'archon_about_image',
			array(
				'label'   => esc_html__( 'Gambar Tentang Kami', 'archon-medika' ),
				'section' => 'archon_hero_section',
			)
		)
	);

	// 5. Homepage Section Visibility.
	$wp_customize->add_section(
		'archon_visibility_section',
		array(
			'title' => esc_html__( 'Visibilitas Bagian Beranda', 'archon-medika' ),
			'panel' => 'archon_medika_panel',
		)
	);

	$visibility_sections = array(
		'archon_show_announcement' => __( 'Tampilkan Announcement Bar', 'archon-medika' ),
		'archon_show_hero'         => __( 'Tampilkan Bagian Hero', 'archon-medika' ),
		'archon_show_trust'        => __( 'Tampilkan Kartu Keunggulan', 'archon-medika' ),
		'archon_show_categories'   => __( 'Tampilkan Kategori Produk', 'archon-medika' ),
		'archon_show_products'     => __( 'Tampilkan Produk Pilihan', 'archon-medika' ),
		'archon_show_promo'        => __( 'Tampilkan Banner Promosi', 'archon-medika' ),
		'archon_show_about'        => __( 'Tampilkan Tentang Archon Medika', 'archon-medika' ),
		'archon_show_how_to_order' => __( 'Tampilkan Cara Pemesanan', 'archon-medika' ),
		'archon_show_service_area' => __( 'Tampilkan Area Layanan', 'archon-medika' ),
		'archon_show_maps'         => __( 'Tampilkan Peta Google Maps', 'archon-medika' ),
		'archon_show_articles'     => __( 'Tampilkan Artikel Kesehatan', 'archon-medika' ),
		'archon_show_testimonials' => __( 'Tampilkan Testimoni Pelanggan', 'archon-medika' ),
		'archon_show_faq'          => __( 'Tampilkan FAQ Accordion', 'archon-medika' ),
		'archon_show_final_cta'    => __( 'Tampilkan CTA Penutup', 'archon-medika' ),
	);

	foreach ( $visibility_sections as $id => $label ) {
		$wp_customize->add_setting(
			$id,
			array(
				'default'           => true,
				'sanitize_callback' => 'archon_medika_sanitize_checkbox',
			)
		);
		$wp_customize->add_control(
			$id,
			array(
				'label'   => esc_html( $label ),
				'section' => 'archon_visibility_section',
				'type'    => 'checkbox',
			)
		);
	}

	// 6. Footer Settings.
	$wp_customize->add_section(
		'archon_footer_section',
		array(
			'title' => esc_html__( 'Footer & Hak Cipta', 'archon-medika' ),
			'panel' => 'archon_medika_panel',
		)
	);

	$wp_customize->add_setting(
		'archon_footer_description',
		array(
			'default'           => 'Apotek modern berbasis konsep layanan keluarga di kawasan Cikokol, Kota Tangerang. Konten demonstrasi prototipe.',
			'sanitize_callback' => 'sanitize_textarea_field',
		)
	);
	$wp_customize->add_control(
		'archon_footer_description',
		array(
			'label'   => esc_html__( 'Deskripsi Singkat Footer', 'archon-medika' ),
			'section' => 'archon_footer_section',
			'type'    => 'textarea',
		)
	);

	$wp_customize->add_setting(
		'archon_copyright_text',
		array(
			'default'           => 'Copyright © 2026 Archon Medika. Kebijakan Privasi | Syarat dan Ketentuan | Disclaimer.',
			'sanitize_callback' => 'sanitize_text_field',
		)
	);
	$wp_customize->add_control(
		'archon_copyright_text',
		array(
			'label'   => esc_html__( 'Teks Copyright Footer', 'archon-medika' ),
			'section' => 'archon_footer_section',
			'type'    => 'text',
		)
	);

	$wp_customize->add_setting(
		'archon_footer_disclaimer',
		array(
			'default'           => 'Prototipe fiktif — data dan izin usaha memerlukan verifikasi sebelum produksi.',
			'sanitize_callback' => 'sanitize_text_field',
		)
	);
	$wp_customize->add_control(
		'archon_footer_disclaimer',
		array(
			'label'   => esc_html__( 'Catatan Kepatuhan Footer', 'archon-medika' ),
			'section' => 'archon_footer_section',
			'type'    => 'text',
		)
	);

	$wp_customize->add_setting(
		'archon_show_developer_credit',
		array(
			'default'           => true,
			'sanitize_callback' => 'archon_medika_sanitize_checkbox',
		)
	);
	$wp_customize->add_control(
		'archon_show_developer_credit',
		array(
			'label'       => esc_html__( 'Tampilkan Kredit Pengembang (Archon Digital)', 'archon-medika' ),
			'description' => esc_html__( 'Menampilkan tautan atribusi pengembang tema di bagian bawah footer.', 'archon-medika' ),
			'section'     => 'archon_footer_section',
			'type'        => 'checkbox',
		)
	);
}
add_action( 'customize_register', 'archon_medika_customize_register' );
