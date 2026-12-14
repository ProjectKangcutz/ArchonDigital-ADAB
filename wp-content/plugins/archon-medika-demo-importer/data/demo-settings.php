<?php
/**
 * Customizer theme_mods and site identity defaults for Archon Medika demo subsite.
 * Audited directly against archon-medika/inc/customizer.php.
 *
 * @package Archon_Medika_Demo_Importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Return exact demo settings for Apotek Sehat Medika (simulation data).
 *
 * @return array<string, mixed>
 */
function amdi_get_demo_settings() {
	return array(
		'site_options' => array(
			'blogname'                              => 'Apotek Sehat Medika (Demo)',
			'blogdescription'                       => 'Solusi Kesehatan Keluarga Anda — Data Simulasi Demo',
			'woocommerce_currency'                  => 'IDR',
			'woocommerce_currency_pos'              => 'left_space',
			'woocommerce_price_thousand_sep'        => '.',
			'woocommerce_price_decimal_sep'         => ',',
			'woocommerce_price_num_decimals'        => 0,
			'woocommerce_default_country'           => 'ID:JK',
			'woocommerce_enable_ajax_add_to_cart'   => 'yes',
		),
		'theme_mods'   => array(
			'archon_primary_color'       => '#16865B',
			'archon_secondary_color'     => '#DFF4E9',
			'archon_accent_color'        => '#34B77A',
			'archon_heading_font'        => 'plus-jakarta-sans',
			'archon_announcement_text'   => 'Selamat Datang di Apotek Sehat Medika | Solusi Kesehatan Keluarga Anda',
			'archon_announcement_area'   => 'Data Simulasi Demo · Jl. Sehat Sentosa No. 25, Jakarta Selatan',
			'archon_tagline'             => 'Solusi Kesehatan Keluarga Anda',
			'archon_whatsapp_display'    => '+62 800-0000-0000 (Data Simulasi)',
			'archon_whatsapp_url'        => 'https://wa.me/6280000000000',
			'archon_email'               => 'demo@example.com',
			'archon_address'             => 'Jl. Sehat Sentosa No. 25, Jakarta Selatan (Alamat Simulasi Demo)',
			'archon_hours_weekday'       => 'Senin–Sabtu: 08:00–21:00 (Demo)',
			'archon_hours_sunday'        => 'Minggu: 09:00–17:00 (Demo)',
			'archon_instagram_url'       => '#kontak',
			'archon_maps_embed_url'      => 'https://www.google.com/maps?q=Jakarta%20Selatan%2C%20DKI%20Jakarta&output=embed',
			'archon_maps_directions_url' => 'https://www.google.com/maps/search/?api=1&query=Jakarta+Selatan',
			'archon_maps_disclaimer'     => 'Catatan: Alamat Jl. Sehat Sentosa No. 25, Jakarta Selatan dan nomor WhatsApp +62 800-0000-0000 adalah data simulasi demo tema Archon Medika.',
			'archon_hero_kicker'         => 'APOTEK MODERN · DATA SIMULASI DEMO',
			'archon_hero_title'          => 'Solusi Kesehatan Keluarga Anda, Lebih Mudah dan Dekat.',
			'archon_hero_description'    => 'Jelajahi katalog obat bebas, vitamin, suplemen, alat kesehatan, dan layanan informasi apotek keluarga dalam satu platform modern bersama Apotek Sehat Medika (Demo).',
			'archon_hero_cta_label'      => 'Jelajahi Produk',
			'archon_hero_cta_url'        => '#produk',
			'archon_hero_cta2_label'     => 'Hubungi Apotek (Demo)',
			'archon_hero_cta2_url'       => '#kontak',
			'archon_about_title'         => 'Apotek Sehat Medika — Solusi Kesehatan Keluarga Anda (Simulasi).',
			'archon_about_p1'            => 'Apotek Sehat Medika merupakan contoh implementasi tema WordPress Archon Medika dengan konsep apotek modern yang mengutamakan kenyamanan akses informasi produk kesehatan, kebersihan layanan, serta edukasi keluarga.',
			'archon_about_p2'            => 'Seluruh data identitas usaha (Jl. Sehat Sentosa No. 25, Jakarta Selatan, WhatsApp 6280000000000, demo@example.com), produk katalog, harga, dan artikel pada subsite ini bersifat simulasi demonstrasi.',
			'archon_show_announcement'   => true,
			'archon_show_hero'           => true,
			'archon_show_trust'          => true,
			'archon_show_categories'     => true,
			'archon_show_products'       => true,
			'archon_show_promo'          => true,
			'archon_show_about'          => true,
			'archon_show_how_to_order'   => true,
			'archon_show_service_area'   => true,
			'archon_show_maps'           => true,
			'archon_show_articles'       => true,
			'archon_show_testimonials'   => true,
			'archon_show_faq'            => true,
			'archon_show_final_cta'      => true,
			'archon_footer_description'  => 'Apotek Sehat Medika — Solusi Kesehatan Keluarga Anda. Alamat simulasi: Jl. Sehat Sentosa No. 25, Jakarta Selatan.',
			'archon_copyright_text'      => 'Copyright © 2026 Apotek Sehat Medika (Situs Demo Archon Medika).',
			'archon_footer_disclaimer'   => 'Data simulasi demo — identitas usaha, produk, dan kontak hanya untuk pratinjau tema.',
			'archon_show_developer_credit' => true,
		),
	);
}
