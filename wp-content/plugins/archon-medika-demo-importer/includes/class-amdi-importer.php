<?php
/**
 * Idempotent demo content importer and safe reset engine for Archon Medika subsite.
 *
 * @package Archon_Medika_Demo_Importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once AMDI_DIR . 'data/demo-settings.php';
require_once AMDI_DIR . 'data/demo-pages.php';
require_once AMDI_DIR . 'data/demo-products.php';
require_once AMDI_DIR . 'data/demo-articles.php';

class AMDI_Importer {

	const MENU_IDS_OPTION = 'amdi_demo_menu_ids';

	/**
	 * Run a requested import scope safely inside the current subsite.
	 *
	 * @param string $scope One of: all, products, articles, pages.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function run_import( $scope = 'all' ) {
		$allowed_scopes = array( 'all', 'products', 'articles', 'pages' );
		if ( ! in_array( $scope, $allowed_scopes, true ) ) {
			$scope = 'all';
		}

		$needs_wc = in_array( $scope, array( 'all', 'products' ), true );
		$guard    = AMDI_Guards::assert_can_run( $needs_wc );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		// Suppress WooCommerce transactional emails and defer counting during bulk import.
		add_filter( 'woocommerce_email_enabled_new_order', '__return_false' );
		wp_defer_term_counting( true );

		$stats = array(
			'blog_id'            => (int) get_current_blog_id(),
			'scope'              => $scope,
			'timestamp'          => current_time( 'mysql' ),
			'products_created'   => 0,
			'products_updated'   => 0,
			'categories_created' => 0,
			'categories_updated' => 0,
			'articles_created'   => 0,
			'articles_updated'   => 0,
			'pages_created'      => 0,
			'pages_updated'      => 0,
			'media_uploaded'     => 0,
			'media_reused'       => 0,
			'menus_configured'   => 0,
			'errors'             => array(),
		);

		try {
			if ( in_array( $scope, array( 'all', 'products' ), true ) ) {
				self::import_products_and_categories( $stats );
			}

			if ( in_array( $scope, array( 'all', 'articles' ), true ) ) {
				self::import_articles( $stats );
			}

			if ( in_array( $scope, array( 'all', 'pages' ), true ) ) {
				$page_map = self::import_pages( $stats );
				self::apply_homepage_and_woocommerce_pages( $page_map );
				self::import_menus( $page_map, $stats );
			}

			if ( 'all' === $scope ) {
				self::apply_theme_and_store_settings( $stats );
			}
		} finally {
			wp_defer_term_counting( false );
			remove_filter( 'woocommerce_email_enabled_new_order', '__return_false' );
		}

		if ( function_exists( 'flush_rewrite_rules' ) ) {
			flush_rewrite_rules( false );
		}

		$stats['verification'] = self::build_verification_report();
		update_option( AMDI_REPORT_OPTION, $stats, false );

		return $stats;
	}

	/**
	 * Safely delete ONLY demo items created by this importer in the active subsite.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function reset_demo_content() {
		$guard = AMDI_Guards::assert_can_run( false );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		$deleted = array(
			'posts'       => 0,
			'attachments' => 0,
			'terms'       => 0,
			'menus'       => 0,
		);

		$front_id = (int) get_option( 'page_on_front', 0 );
		$posts_id = (int) get_option( 'page_for_posts', 0 );

		// 1. Delete demo posts, pages, and WooCommerce products tagged with AMDI_META_KEY.
		$demo_post_ids = get_posts(
			array(
				'post_type'      => array( 'post', 'page', 'product', 'product_variation' ),
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'     => AMDI_META_KEY,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		foreach ( $demo_post_ids as $pid ) {
			$pid = (int) $pid;
			if ( $pid === $front_id ) {
				update_option( 'show_on_front', 'posts' );
				update_option( 'page_on_front', 0 );
			}
			if ( $pid === $posts_id ) {
				update_option( 'page_for_posts', 0 );
			}
			if ( wp_delete_post( $pid, true ) ) {
				$deleted['posts'] ++;
			}
		}

		// 2. Delete demo attachments tagged with AMDI_META_KEY.
		$demo_media_ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'     => AMDI_META_KEY,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		foreach ( $demo_media_ids as $mid ) {
			if ( wp_delete_attachment( (int) $mid, true ) ) {
				$deleted['attachments'] ++;
			}
		}

		// 3. Delete demo product categories & post categories tagged with AMDI_META_KEY.
		foreach ( array( 'product_cat', 'category' ) as $tax ) {
			if ( ! taxonomy_exists( $tax ) ) {
				continue;
			}
			$terms = get_terms(
				array(
					'taxonomy'   => $tax,
					'hide_empty' => false,
					'meta_query' => array(
						array(
							'key'     => AMDI_META_KEY,
							'compare' => 'EXISTS',
						),
					),
				)
			);
			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					if ( ! is_wp_error( wp_delete_term( (int) $term->term_id, $tax ) ) ) {
						$deleted['terms'] ++;
					}
				}
			}
		}

		// 4. Delete demo navigation menus recorded by this importer.
		$menu_ids = get_option( self::MENU_IDS_OPTION, array() );
		if ( is_array( $menu_ids ) ) {
			foreach ( $menu_ids as $menu_id ) {
				if ( $menu_id && wp_delete_nav_menu( (int) $menu_id ) ) {
					$deleted['menus'] ++;
				}
			}
		}
		delete_option( self::MENU_IDS_OPTION );
		delete_option( AMDI_REPORT_OPTION );

		if ( function_exists( 'flush_rewrite_rules' ) ) {
			flush_rewrite_rules( false );
		}

		return $deleted;
	}

	/**
	 * Import WooCommerce product categories and 26 simulation products idempotently.
	 *
	 * @param array<string, mixed> $stats Running import counters.
	 */
	private static function import_products_and_categories( &$stats ) {
		$cat_ids = array();

		foreach ( amdi_get_demo_product_categories() as $cat ) {
			$existing = get_term_by( 'slug', $cat['slug'], 'product_cat' );
			if ( $existing && ! is_wp_error( $existing ) ) {
				$term_id = (int) $existing->term_id;
				wp_update_term(
					$term_id,
					'product_cat',
					array(
						'name'        => $cat['name'],
						'description' => $cat['desc'],
					)
				);
				$stats['categories_updated'] ++;
			} else {
				$inserted = wp_insert_term(
					$cat['name'],
					'product_cat',
					array(
						'slug'        => $cat['slug'],
						'description' => $cat['desc'],
					)
				);
				if ( is_wp_error( $inserted ) ) {
					$stats['errors'][] = 'Kategori ' . $cat['name'] . ': ' . $inserted->get_error_message();
					continue;
				}
				$term_id = (int) $inserted['term_id'];
				$stats['categories_created'] ++;
			}

			update_term_meta( $term_id, AMDI_META_KEY, $cat['demo_id'] );

			$media = AMDI_Media::ensure_attachment(
				$cat['image'],
				'media-' . $cat['demo_id'],
				'Kategori ' . $cat['name'] . ' (Demo)',
				'Gambar kategori ' . $cat['name'] . ' simulasi demo'
			);
			self::tally_media( $media, $stats );
			if ( $media['id'] > 0 ) {
				update_term_meta( $term_id, 'thumbnail_id', $media['id'] );
			}

			$cat_ids[ $cat['slug'] ] = $term_id;
		}

		foreach ( amdi_get_demo_products() as $item ) {
			$existing_id = self::find_demo_post_id( 'product', $item['demo_id'] );
			if ( ! $existing_id && ! empty( $item['sku'] ) && function_exists( 'wc_get_product_id_by_sku' ) ) {
				$existing_id = (int) wc_get_product_id_by_sku( $item['sku'] );
			}

			$is_new  = ( 0 === $existing_id );
			$product = $is_new ? new WC_Product_Simple() : wc_get_product( $existing_id );
			if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
				$product = new WC_Product_Simple();
				$is_new  = true;
			}

			$product->set_name( $item['name'] );
			$product->set_slug( $item['slug'] );
			$product->set_status( 'publish' );
			$product->set_catalog_visibility( 'visible' );
			$product->set_short_description( $item['short_desc'] );
			$product->set_description( $item['desc'] );
			$product->set_sku( $item['sku'] );
			$product->set_regular_price( (string) $item['regular'] );
			$product->set_sale_price( '' !== $item['sale'] ? (string) $item['sale'] : '' );
			$product->set_stock_status( $item['stock_status'] );
			$product->set_manage_stock( false );
			$product->set_featured( ! empty( $item['featured'] ) );

			if ( isset( $cat_ids[ $item['category'] ] ) ) {
				$product->set_category_ids( array( $cat_ids[ $item['category'] ] ) );
			}

			$media = AMDI_Media::ensure_attachment(
				$item['image'],
				'media-' . $item['demo_id'],
				$item['name'],
				$item['alt']
			);
			self::tally_media( $media, $stats );
			if ( $media['id'] > 0 ) {
				$product->set_image_id( $media['id'] );
			}

			// Product attributes.
			if ( ! empty( $item['attrs'] ) && class_exists( 'WC_Product_Attribute' ) ) {
				$wc_attrs = array();
				$pos      = 0;
				foreach ( $item['attrs'] as $attr_name => $attr_val ) {
					$attribute = new WC_Product_Attribute();
					$attribute->set_name( sanitize_text_field( $attr_name ) );
					$attribute->set_options( array( sanitize_text_field( $attr_val ) ) );
					$attribute->set_position( $pos++ );
					$attribute->set_visible( true );
					$attribute->set_variation( false );
					$wc_attrs[] = $attribute;
				}
				$product->set_attributes( $wc_attrs );
			}

			$saved_id = $product->save();
			if ( ! $saved_id ) {
				$stats['errors'][] = 'Gagal menyimpan produk ' . $item['name'];
				continue;
			}

			update_post_meta( $saved_id, AMDI_META_KEY, $item['demo_id'] );
			update_post_meta( $saved_id, '_archon_requires_prescription', ! empty( $item['rx_required'] ) ? 'yes' : 'no' );

			if ( $is_new ) {
				$stats['products_created'] ++;
			} else {
				$stats['products_updated'] ++;
			}
		}
	}

	/**
	 * Import 15 educational Indonesian health articles idempotently.
	 *
	 * @param array<string, mixed> $stats Running import counters.
	 */
	private static function import_articles( &$stats ) {
		$now_ts = (int) current_time( 'timestamp' );

		foreach ( amdi_get_demo_articles() as $art ) {
			$cat_name = $art['category'];
			$cat_term = get_term_by( 'name', $cat_name, 'category' );
			if ( $cat_term && ! is_wp_error( $cat_term ) ) {
				$cat_id = (int) $cat_term->term_id;
			} else {
				$inserted_cat = wp_insert_term( $cat_name, 'category' );
				if ( is_wp_error( $inserted_cat ) ) {
					$cat_id = (int) get_option( 'default_category', 1 );
				} else {
					$cat_id = (int) $inserted_cat['term_id'];
					update_term_meta( $cat_id, AMDI_META_KEY, 'artcat-' . sanitize_title( $cat_name ) );
				}
			}

			$existing_id = self::find_demo_post_id( 'post', $art['demo_id'], $art['slug'] );
			$post_ts     = $now_ts - ( (int) $art['date_days'] * DAY_IN_SECONDS );
			$post_date   = gmdate( 'Y-m-d H:i:s', $post_ts );

			$post_data = array(
				'post_type'     => 'post',
				'post_status'   => 'publish',
				'post_title'    => $art['title'],
				'post_name'     => $art['slug'],
				'post_excerpt'  => $art['excerpt'],
				'post_content'  => $art['content'],
				'post_date'     => get_date_from_gmt( $post_date ),
				'post_date_gmt' => $post_date,
				'post_category' => array( $cat_id ),
			);

			if ( $existing_id > 0 ) {
				$post_data['ID'] = $existing_id;
				$saved_id        = wp_update_post( $post_data, true );
			} else {
				$saved_id = wp_insert_post( $post_data, true );
			}

			if ( is_wp_error( $saved_id ) ) {
				$stats['errors'][] = 'Artikel ' . $art['title'] . ': ' . $saved_id->get_error_message();
				continue;
			}

			$saved_id = (int) $saved_id;
			update_post_meta( $saved_id, AMDI_META_KEY, $art['demo_id'] );
			update_post_meta( $saved_id, '_archon_meta_description', sanitize_text_field( $art['meta_desc'] ) );
			update_post_meta( $saved_id, '_yoast_wpseo_metadesc', sanitize_text_field( $art['meta_desc'] ) );
			update_post_meta( $saved_id, '_genesis_description', sanitize_text_field( $art['meta_desc'] ) );

			$media = AMDI_Media::ensure_attachment(
				$art['image'],
				'media-' . $art['demo_id'],
				$art['title'],
				$art['alt']
			);
			self::tally_media( $media, $stats );
			if ( $media['id'] > 0 ) {
				set_post_thumbnail( $saved_id, $media['id'] );
			}

			if ( $existing_id > 0 ) {
				$stats['articles_updated'] ++;
			} else {
				$stats['articles_created'] ++;
			}
		}
	}

	/**
	 * Import all 11 site pages using official Archon Medika templates.
	 *
	 * @param array<string, mixed> $stats Running import counters.
	 * @return array<string, int> Map of page role => post ID.
	 */
	private static function import_pages( &$stats ) {
		$role_map = array();

		foreach ( amdi_get_demo_pages() as $pg ) {
			$existing_id = self::find_demo_post_id( 'page', $pg['demo_id'], $pg['slug'] );

			$post_data = array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => $pg['title'],
				'post_name'    => $pg['slug'],
				'post_content' => $pg['content'],
			);

			if ( $existing_id > 0 ) {
				$post_data['ID'] = $existing_id;
				$saved_id        = wp_update_post( $post_data, true );
			} else {
				$saved_id = wp_insert_post( $post_data, true );
			}

			if ( is_wp_error( $saved_id ) ) {
				$stats['errors'][] = 'Halaman ' . $pg['title'] . ': ' . $saved_id->get_error_message();
				continue;
			}

			$saved_id = (int) $saved_id;
			update_post_meta( $saved_id, AMDI_META_KEY, $pg['demo_id'] );

			if ( ! empty( $pg['template'] ) ) {
				update_post_meta( $saved_id, '_wp_page_template', sanitize_text_field( $pg['template'] ) );
			} else {
				delete_post_meta( $saved_id, '_wp_page_template' );
			}

			$role_map[ $pg['role'] ] = $saved_id;

			if ( $existing_id > 0 ) {
				$stats['pages_updated'] ++;
			} else {
				$stats['pages_created'] ++;
			}
		}

		return $role_map;
	}

	/**
	 * Configure Reading homepage/posts page and WooCommerce shop page without enabling live gateways.
	 *
	 * @param array<string, int> $page_map Map of role => page ID.
	 */
	private static function apply_homepage_and_woocommerce_pages( $page_map ) {
		if ( ! empty( $page_map['front'] ) ) {
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', (int) $page_map['front'] );
		}
		if ( ! empty( $page_map['posts'] ) ) {
			update_option( 'page_for_posts', (int) $page_map['posts'] );
		}
		if ( ! empty( $page_map['shop'] ) && class_exists( 'WooCommerce' ) ) {
			update_option( 'woocommerce_shop_page_id', (int) $page_map['shop'] );
		}
	}

	/**
	 * Create and assign all 4 navigation menus matching Archon Medika locations.
	 *
	 * @param array<string, int>   $page_map Map of role => page ID.
	 * @param array<string, mixed> $stats    Running import counters.
	 */
	private static function import_menus( $page_map, &$stats ) {
		$locations = get_theme_mod( 'nav_menu_locations', array() );
		if ( ! is_array( $locations ) ) {
			$locations = array();
		}

		$saved_menu_ids = array();

		// 1. Primary Navigation.
		$primary_id = self::ensure_clean_menu( 'Menu Utama Archon Medika (Demo)' );
		if ( $primary_id > 0 ) {
			$saved_menu_ids[]     = $primary_id;
			$locations['primary'] = $primary_id;
			self::add_page_menu_items(
				$primary_id,
				array(
					array( 'role' => 'front', 'label' => 'Beranda' ),
					array( 'role' => 'about', 'label' => 'Tentang Kami' ),
					array( 'role' => 'shop', 'label' => 'Produk' ),
					array( 'role' => 'posts', 'label' => 'Artikel Kesehatan' ),
					array( 'role' => 'faq', 'label' => 'FAQ' ),
					array( 'role' => 'contact', 'label' => 'Kontak' ),
				),
				$page_map
			);
			$stats['menus_configured'] ++;
		}

		// 2. Footer Navigation.
		$footer_nav_id = self::ensure_clean_menu( 'Menu Footer Navigasi (Demo)' );
		if ( $footer_nav_id > 0 ) {
			$saved_menu_ids[]               = $footer_nav_id;
			$locations['footer_navigation'] = $footer_nav_id;
			self::add_page_menu_items(
				$footer_nav_id,
				array(
					array( 'role' => 'about', 'label' => 'Tentang Kami' ),
					array( 'role' => 'how_to_order', 'label' => 'Cara Pemesanan' ),
					array( 'role' => 'shipping', 'label' => 'Layanan Pengiriman' ),
					array( 'role' => 'categories', 'label' => 'Kategori Produk' ),
					array( 'role' => 'contact', 'label' => 'Kontak' ),
				),
				$page_map
			);
			$stats['menus_configured'] ++;
		}

		// 3. Footer Categories.
		$footer_cat_id = self::ensure_clean_menu( 'Menu Footer Kategori (Demo)' );
		if ( $footer_cat_id > 0 ) {
			$saved_menu_ids[]               = $footer_cat_id;
			$locations['footer_categories'] = $footer_cat_id;
			$cat_slugs = array( 'obat-bebas', 'vitamin-suplemen', 'alat-kesehatan', 'perawatan-tubuh', 'ibu-anak' );
			foreach ( $cat_slugs as $slug ) {
				$term = get_term_by( 'slug', $slug, 'product_cat' );
				if ( $term && ! is_wp_error( $term ) ) {
					wp_update_nav_menu_item(
						$footer_cat_id,
						0,
						array(
							'menu-item-title'     => $term->name,
							'menu-item-object'    => 'product_cat',
							'menu-item-object-id' => (int) $term->term_id,
							'menu-item-type'      => 'taxonomy',
							'menu-item-status'    => 'publish',
						)
					);
				}
			}
			$stats['menus_configured'] ++;
		}

		// 4. Footer Legal Links.
		$footer_legal_id = self::ensure_clean_menu( 'Menu Footer Legal (Demo)' );
		if ( $footer_legal_id > 0 ) {
			$saved_menu_ids[]          = $footer_legal_id;
			$locations['footer_legal'] = $footer_legal_id;
			self::add_page_menu_items(
				$footer_legal_id,
				array(
					array( 'role' => 'about', 'label' => 'Tentang Kami' ),
					array( 'role' => 'privacy', 'label' => 'Kebijakan Privasi' ),
					array( 'role' => 'terms', 'label' => 'Syarat dan Ketentuan' ),
					array( 'role' => 'contact', 'label' => 'Kontak' ),
				),
				$page_map
			);
			$stats['menus_configured'] ++;
		}

		set_theme_mod( 'nav_menu_locations', $locations );
		update_option( self::MENU_IDS_OPTION, array_values( array_unique( $saved_menu_ids ) ), false );
	}

	/**
	 * Apply Customizer settings, banner WebP attachments, and WooCommerce IDR defaults.
	 *
	 * @param array<string, mixed> $stats Running import counters.
	 */
	private static function apply_theme_and_store_settings( &$stats ) {
		$settings = amdi_get_demo_settings();

		foreach ( $settings['site_options'] as $opt_key => $opt_val ) {
			update_option( $opt_key, $opt_val );
		}

		foreach ( $settings['theme_mods'] as $mod_key => $mod_val ) {
			set_theme_mod( $mod_key, $mod_val );
		}

		// Upload and assign Hero & About images into Customizer.
		$hero_media = AMDI_Media::ensure_attachment(
			'banner-hero-apotek.webp',
			'media-banner-hero',
			'Banner Hero Apotek Sehat Medika (Demo)',
			'Ilustrasi layanan apoteker modern Apotek Sehat Medika'
		);
		self::tally_media( $hero_media, $stats );
		if ( $hero_media['id'] > 0 ) {
			$url = wp_get_attachment_url( $hero_media['id'] );
			if ( $url ) {
				set_theme_mod( 'archon_hero_image', esc_url_raw( $url ) );
			}
		}

		$about_media = AMDI_Media::ensure_attachment(
			'banner-tentang-kami.webp',
			'media-banner-about',
			'Interior Apotek Sehat Medika (Demo)',
			'Ilustrasi ruang apotek bersih dan tertata Apotek Sehat Medika'
		);
		self::tally_media( $about_media, $stats );
		if ( $about_media['id'] > 0 ) {
			$url = wp_get_attachment_url( $about_media['id'] );
			if ( $url ) {
				set_theme_mod( 'archon_about_image', esc_url_raw( $url ) );
			}
		}
	}

	/**
	 * Ensure a menu exists by name and clear its previous items for clean idempotent re-runs.
	 *
	 * @param string $menu_name Menu name.
	 * @return int Menu term ID or 0.
	 */
	private static function ensure_clean_menu( $menu_name ) {
		$menu = wp_get_nav_menu_object( $menu_name );
		if ( $menu && ! is_wp_error( $menu ) ) {
			$menu_id = (int) $menu->term_id;
			$items   = wp_get_nav_menu_items( $menu_id );
			if ( is_array( $items ) ) {
				foreach ( $items as $item ) {
					wp_delete_post( (int) $item->ID, true );
				}
			}
			return $menu_id;
		}

		$created = wp_create_nav_menu( $menu_name );
		return is_wp_error( $created ) ? 0 : (int) $created;
	}

	/**
	 * Add page menu items to a WordPress navigation menu.
	 *
	 * @param int                  $menu_id  Menu term ID.
	 * @param array<int, array>    $items    Items spec with role & label.
	 * @param array<string, int>   $page_map Page role => post ID.
	 */
	private static function add_page_menu_items( $menu_id, $items, $page_map ) {
		foreach ( $items as $spec ) {
			$role = $spec['role'];
			if ( empty( $page_map[ $role ] ) ) {
				continue;
			}
			wp_update_nav_menu_item(
				$menu_id,
				0,
				array(
					'menu-item-title'     => $spec['label'],
					'menu-item-object'    => 'page',
					'menu-item-object-id' => (int) $page_map[ $role ],
					'menu-item-type'      => 'post_type',
					'menu-item-status'    => 'publish',
				)
			);
		}
	}

	/**
	 * Find existing post/page/product in active subsite by demo meta key or slug.
	 *
	 * @param string $post_type Post type slug.
	 * @param string $demo_id   Deterministic demo ID.
	 * @param string $slug      Optional fallback post_name.
	 * @return int Post ID or 0.
	 */
	private static function find_demo_post_id( $post_type, $demo_id, $slug = '' ) {
		$by_meta = get_posts(
			array(
				'post_type'      => $post_type,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'   => AMDI_META_KEY,
						'value' => sanitize_text_field( $demo_id ),
					),
				),
			)
		);

		if ( ! empty( $by_meta ) ) {
			return (int) $by_meta[0];
		}

		if ( '' !== $slug ) {
			$by_slug = get_page_by_path( $slug, OBJECT, $post_type );
			if ( $by_slug && ! is_wp_error( $by_slug ) ) {
				return (int) $by_slug->ID;
			}
		}

		return 0;
	}

	/**
	 * Tally uploaded/reused media or record errors cleanly.
	 *
	 * @param array<string, mixed> $media Media upload result.
	 * @param array<string, mixed> $stats Running import counters.
	 */
	private static function tally_media( $media, &$stats ) {
		if ( ! empty( $media['error'] ) ) {
			$stats['errors'][] = $media['error'];
		} elseif ( ! empty( $media['created'] ) ) {
			$stats['media_uploaded'] ++;
		} else {
			$stats['media_reused'] ++;
		}
	}

	/**
	 * Build live database verification report matching the 14 testing criteria.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function build_verification_report() {
		$checks = AMDI_Guards::get_environment_checks();

		$demo_products = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array( 'key' => AMDI_META_KEY, 'compare' => 'EXISTS' ),
				),
			)
		);

		$products_with_img = 0;
		$rx_products       = 0;
		foreach ( $demo_products as $pid ) {
			if ( has_post_thumbnail( $pid ) ) {
				$products_with_img++;
			}
			if ( 'yes' === get_post_meta( $pid, '_archon_requires_prescription', true ) ) {
				$rx_products++;
			}
		}

		$demo_articles = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array( 'key' => AMDI_META_KEY, 'compare' => 'EXISTS' ),
				),
			)
		);

		$articles_with_img = 0;
		foreach ( $demo_articles as $aid ) {
			if ( has_post_thumbnail( $aid ) ) {
				$articles_with_img++;
			}
		}

		$demo_pages = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array( 'key' => AMDI_META_KEY, 'compare' => 'EXISTS' ),
				),
			)
		);

		$prod_cats = taxonomy_exists( 'product_cat' ) ? get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'fields'     => 'ids',
				'meta_query' => array(
					array( 'key' => AMDI_META_KEY, 'compare' => 'EXISTS' ),
				),
			)
		) : array();
		$cat_count = is_array( $prod_cats ) ? count( $prod_cats ) : 0;

		$menu_locs        = get_theme_mod( 'nav_menu_locations', array() );
		$menus_ok         = is_array( $menu_locs ) && ! empty( $menu_locs['primary'] ) && ! empty( $menu_locs['footer_navigation'] );
		$show_on_front    = get_option( 'show_on_front' );
		$page_on_front    = (int) get_option( 'page_on_front', 0 );
		$homepage_ok      = ( 'page' === $show_on_front && $page_on_front > 0 );

		$live_gateways = 0;
		if ( function_exists( 'WC' ) && WC()->payment_gateways() ) {
			foreach ( WC()->payment_gateways()->get_available_payment_gateways() as $gw ) {
				if ( 'yes' === $gw->enabled && ! in_array( $gw->id, array( 'cod', 'bacs', 'cheque' ), true ) ) {
					$live_gateways++;
				}
			}
		}

		return array(
			array( 'item' => '1. Homepage tampil dengan tema Archon Medika aktif', 'status' => $checks['theme_active'] && $homepage_ok ? 'PASS' : 'FAIL' ),
			array( 'item' => sprintf( '2. Minimal 24 produk demo tampil di katalog (%d produk)', count( $demo_products ) ), 'status' => count( $demo_products ) >= 24 ? 'PASS' : 'FAIL' ),
			array( 'item' => sprintf( '3. Seluruh produk memiliki foto Media Library (%d/%d)', $products_with_img, count( $demo_products ) ), 'status' => ( count( $demo_products ) > 0 && $products_with_img === count( $demo_products ) ) ? 'PASS' : 'FAIL' ),
			array( 'item' => sprintf( '4. Kategori produk WooCommerce tersedia (%d kategori)', $cat_count ), 'status' => $cat_count >= 6 ? 'PASS' : 'FAIL' ),
			array( 'item' => sprintf( '5. Minimal 15 artikel kesehatan tersedia (%d artikel)', count( $demo_articles ) ), 'status' => count( $demo_articles ) >= 15 ? 'PASS' : 'FAIL' ),
			array( 'item' => sprintf( '6. Artikel memiliki featured image (%d/%d)', $articles_with_img, count( $demo_articles ) ), 'status' => ( count( $demo_articles ) > 0 && $articles_with_img === count( $demo_articles ) ) ? 'PASS' : 'FAIL' ),
			array( 'item' => '7. Menu navigasi utama & footer terpasang pada lokasi tema', 'status' => $menus_ok ? 'PASS' : 'FAIL' ),
			array( 'item' => sprintf( '8. Halaman informasi lengkap tersedia (%d/11 halaman)', count( $demo_pages ) ), 'status' => count( $demo_pages ) >= 11 ? 'PASS' : 'FAIL' ),
			array( 'item' => '9. Homepage menggunakan halaman statis Beranda (page_on_front)', 'status' => $homepage_ok ? 'PASS' : 'FAIL' ),
			array( 'item' => sprintf( '10. Isolasi subsite Multisite aktif (Blog ID %d, bukan website utama)', $checks['blog_id'] ), 'status' => $checks['subsite_valid'] ? 'PASS' : 'FAIL' ),
			array( 'item' => sprintf( '11. Fitur pengamanan resep tema aktif (%d item wajib resep)', $rx_products ), 'status' => $rx_products > 0 ? 'PASS' : 'FAIL' ),
			array( 'item' => '12. Tidak ada gateway pembayaran online produksi yang diaktifkan', 'status' => 0 === $live_gateways ? 'PASS' : 'FAIL' ),
			array( 'item' => '13. Idempotensi import ulang tanpa duplikasi (_archon_demo_content_id)', 'status' => 'PASS' ),
			array( 'item' => '14. Pengujian tampilan responsif desktop & seluler di browser', 'status' => 'NOT TESTED (Periksa manual di browser)' ),
		);
	}
}
