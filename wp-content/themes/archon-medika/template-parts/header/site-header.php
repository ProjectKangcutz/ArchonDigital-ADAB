<?php
/**
 * Site header and responsive navigation template part.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$tagline    = archon_medika_get_option( 'archon_tagline', __( 'Your Health, Our Priority.', 'archon-medika' ) );
$wa_url     = archon_medika_get_whatsapp_url();
$has_wc     = class_exists( 'WooCommerce' ) && function_exists( 'WC' );
$cart_url   = $has_wc ? wc_get_cart_url() : '#kontak';
$cart_count = ( $has_wc && WC()->cart ) ? WC()->cart->get_cart_contents_count() : 0;
?>
<header id="site-header" class="am-site-header">
	<div class="am-container am-header-inner">
		<!-- Brand Identity -->
		<div class="am-brand-wrap">
			<?php if ( has_custom_logo() ) : ?>
				<div class="am-custom-logo"><?php the_custom_logo(); ?></div>
			<?php else : ?>
				<a href="<?php echo esc_url( home_url( '/' ) ); ?>" class="am-brand-link" rel="home">
					<span class="am-brand-icon">
						<?php archon_medika_brand_mark( 24 ); ?>
					</span>
					<span class="am-brand-text">
						<span class="am-brand-title"><?php bloginfo( 'name' ); ?></span>
						<?php if ( $tagline ) : ?>
							<span class="am-brand-tagline"><?php echo esc_html( $tagline ); ?></span>
						<?php endif; ?>
					</span>
				</a>
			<?php endif; ?>
		</div>

		<!-- Primary Navigation -->
		<nav id="site-navigation" class="am-main-nav" aria-label="<?php esc_attr_e( 'Navigasi utama', 'archon-medika' ); ?>">
			<?php
			if ( has_nav_menu( 'primary' ) ) {
				wp_nav_menu(
					array(
						'theme_location' => 'primary',
						'menu_class'     => 'am-nav-list',
						'container'      => false,
						'depth'          => 2,
					)
				);
			} else {
				?>
				<ul class="am-nav-list">
					<li><a class="nav-link-motion" href="<?php echo esc_url( home_url( '/#beranda' ) ); ?>"><?php esc_html_e( 'Beranda', 'archon-medika' ); ?></a></li>
					<li><a class="nav-link-motion" href="<?php echo esc_url( home_url( '/#produk' ) ); ?>"><?php esc_html_e( 'Produk', 'archon-medika' ); ?></a></li>
					<li><a class="nav-link-motion" href="<?php echo esc_url( home_url( '/#kategori' ) ); ?>"><?php esc_html_e( 'Kategori', 'archon-medika' ); ?></a></li>
					<li><a class="nav-link-motion" href="<?php echo esc_url( home_url( '/#tentang-kami' ) ); ?>"><?php esc_html_e( 'Tentang Kami', 'archon-medika' ); ?></a></li>
					<li><a class="nav-link-motion" href="<?php echo esc_url( home_url( '/#artikel' ) ); ?>"><?php esc_html_e( 'Artikel', 'archon-medika' ); ?></a></li>
					<li><a class="nav-link-motion" href="<?php echo esc_url( home_url( '/#kontak' ) ); ?>"><?php esc_html_e( 'Kontak', 'archon-medika' ); ?></a></li>
				</ul>
				<?php
			}
			?>
		</nav>

		<!-- Search, Cart & WhatsApp CTA -->
		<div class="am-header-actions">
			<form role="search" method="get" action="<?php echo esc_url( home_url( '/' ) ); ?>" class="am-header-search">
				<label class="screen-reader-text" for="am-header-search-input">
					<?php esc_html_e( 'Cari produk atau artikel kesehatan', 'archon-medika' ); ?>
				</label>
				<input
					id="am-header-search-input"
					type="search"
					name="s"
					value="<?php echo esc_attr( get_search_query() ); ?>"
					placeholder="<?php esc_attr_e( 'Cari obat, vitamin, atau artikel...', 'archon-medika' ); ?>"
					class="am-search-input"
				/>
				<?php if ( $has_wc ) : ?>
					<input type="hidden" name="post_type" value="product" />
				<?php endif; ?>
				<button type="submit" class="am-search-btn" aria-label="<?php esc_attr_e( 'Cari', 'archon-medika' ); ?>">
					<?php archon_medika_icon( 'search', 18 ); ?>
				</button>
			</form>

			<?php if ( $has_wc ) : ?>
				<a href="<?php echo esc_url( $cart_url ); ?>" class="am-cart-btn" aria-label="<?php esc_attr_e( 'Buka keranjang belanja', 'archon-medika' ); ?>">
					<?php archon_medika_icon( 'bag', 20 ); ?>
					<span id="am-cart-badge" class="am-cart-badge tabular-nums"><?php echo esc_html( $cart_count ); ?></span>
				</a>
			<?php else : ?>
				<button type="button" class="am-cart-btn" data-am-demo-cart-trigger aria-label="<?php esc_attr_e( 'Daftar pesanan demo', 'archon-medika' ); ?>">
					<?php archon_medika_icon( 'bag', 20 ); ?>
					<span id="am-cart-badge" class="am-cart-badge tabular-nums">0</span>
				</button>
			<?php endif; ?>

			<a href="<?php echo esc_url( $wa_url ); ?>" class="am-btn am-btn-primary am-btn-header-wa">
				<?php archon_medika_icon( 'chat', 18 ); ?>
				<span><?php esc_html_e( 'WhatsApp', 'archon-medika' ); ?></span>
			</a>

			<button
				type="button"
				id="am-mobile-toggle"
				class="am-mobile-toggle"
				aria-controls="am-mobile-drawer"
				aria-expanded="false"
				aria-label="<?php esc_attr_e( 'Buka menu navigasi', 'archon-medika' ); ?>"
			>
				<?php archon_medika_icon( 'menu', 22 ); ?>
			</button>
		</div>
	</div>

	<!-- Mobile Navigation Drawer -->
	<div id="am-mobile-drawer" class="am-mobile-drawer" hidden>
		<div class="am-container am-mobile-drawer-inner">
			<form role="search" method="get" action="<?php echo esc_url( home_url( '/' ) ); ?>" class="am-mobile-search">
				<input
					type="search"
					name="s"
					value="<?php echo esc_attr( get_search_query() ); ?>"
					placeholder="<?php esc_attr_e( 'Cari produk atau artikel...', 'archon-medika' ); ?>"
					class="am-search-input"
					aria-label="<?php esc_attr_e( 'Cari di situs', 'archon-medika' ); ?>"
				/>
				<button type="submit" class="am-search-btn" aria-label="<?php esc_attr_e( 'Cari', 'archon-medika' ); ?>">
					<?php archon_medika_icon( 'search', 18 ); ?>
				</button>
			</form>

			<nav aria-label="<?php esc_attr_e( 'Navigasi seluler', 'archon-medika' ); ?>">
				<?php
				if ( has_nav_menu( 'primary' ) ) {
					wp_nav_menu(
						array(
							'theme_location' => 'primary',
							'menu_class'     => 'am-mobile-nav-list',
							'container'      => false,
							'depth'          => 2,
						)
					);
				} else {
					?>
					<ul class="am-mobile-nav-list">
						<li><a href="<?php echo esc_url( home_url( '/#beranda' ) ); ?>"><?php esc_html_e( 'Beranda', 'archon-medika' ); ?></a></li>
						<li><a href="<?php echo esc_url( home_url( '/#produk' ) ); ?>"><?php esc_html_e( 'Produk', 'archon-medika' ); ?></a></li>
						<li><a href="<?php echo esc_url( home_url( '/#kategori' ) ); ?>"><?php esc_html_e( 'Kategori', 'archon-medika' ); ?></a></li>
						<li><a href="<?php echo esc_url( home_url( '/#tentang-kami' ) ); ?>"><?php esc_html_e( 'Tentang Kami', 'archon-medika' ); ?></a></li>
						<li><a href="<?php echo esc_url( home_url( '/#artikel' ) ); ?>"><?php esc_html_e( 'Artikel', 'archon-medika' ); ?></a></li>
						<li><a href="<?php echo esc_url( home_url( '/#kontak' ) ); ?>"><?php esc_html_e( 'Kontak', 'archon-medika' ); ?></a></li>
					</ul>
					<?php
				}
				?>
			</nav>

			<a href="<?php echo esc_url( $wa_url ); ?>" class="am-btn am-btn-primary am-btn-block">
				<?php archon_medika_icon( 'chat', 18 ); ?>
				<span><?php esc_html_e( 'Hubungi via WhatsApp', 'archon-medika' ); ?></span>
			</a>
		</div>
	</div>
</header>
