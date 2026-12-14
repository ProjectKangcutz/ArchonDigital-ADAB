<?php
/**
 * Homepage Promotional Banner section template part.
 *
 * @package Archon_Medika
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$catalog_url = class_exists( 'WooCommerce' ) ? get_permalink( wc_get_page_id( 'shop' ) ) : '#produk';
?>
<section class="am-section am-bg-surface" data-reveal>
	<div class="am-container">
		<div class="am-promo-banner promo-gradient">
			<div aria-hidden="true" class="am-promo-orb float-slow"></div>
			<div class="am-promo-copy">
				<h2 class="am-headline-lg am-text-on-secondary"><?php esc_html_e( 'Jaga Kesehatan, Mulai dari Pilihan yang Tepat.', 'archon-medika' ); ?></h2>
				<p class="am-body-lg am-text-on-secondary"><?php esc_html_e( 'Temukan informasi produk dan kebutuhan kesehatan keluarga bersama Archon Medika.', 'archon-medika' ); ?></p>
				<a href="<?php echo esc_url( $catalog_url ); ?>" class="am-btn am-btn-primary am-btn-lg">
					<?php esc_html_e( 'Lihat Katalog', 'archon-medika' ); ?>
				</a>
			</div>
			<div class="am-promo-media">
				<svg viewBox="0 0 420 260" class="am-promo-svg" fill="none" aria-label="<?php esc_attr_e( 'Ilustrasi kesehatan keluarga dan vitamin Archon Medika', 'archon-medika' ); ?>">
					<circle cx="210" cy="130" r="108" fill="#FFFFFF" fill-opacity="0.82" />
					<circle cx="210" cy="130" r="82" stroke="#BDCAC0" stroke-dasharray="4 6" stroke-width="1.5" />
					<rect x="122" y="88" width="66" height="96" rx="12" fill="#FFFFFF" stroke="#16865B" stroke-width="2.5" />
					<rect x="132" y="70" width="46" height="20" rx="5" fill="#16865B" />
					<rect x="134" y="112" width="42" height="44" rx="6" fill="#DFF4E9" />
					<path d="M155 123V145M144 134H166" stroke="#16865B" stroke-width="3.2" stroke-linecap="round" />
					<path d="M242 74L286 90V132C286 158 267 179 242 188C217 179 198 158 198 132V90L242 74Z" fill="#16865B" />
					<path d="M242 146C242 146 221 133 221 118C221 110.5 227 105 234 105C238.2 105 240.8 107.3 242 109.6C243.2 107.3 245.8 105 250 105C257 105 263 110.5 263 118C263 133 242 146 242 146Z" fill="#DFF4E9" />
					<path d="M104 176C104 157 119 144 138 144C138 163 123 176 104 176Z" fill="#34B77A" fill-opacity="0.85" />
				</svg>
			</div>
		</div>
	</div>
</section>
