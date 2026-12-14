<?php
/**
 * WordPress Subsite Admin Dashboard for Archon Medika Demo Importer.
 *
 * @package Archon_Medika_Demo_Importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AMDI_Admin {

	/**
	 * Register subsite Tools submenu and secure POST handlers.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_post_amdi_run_action', array( __CLASS__, 'handle_post_action' ) );
	}

	/**
	 * Register submenu under Tools -> Archon Medika Demo.
	 */
	public static function register_menu() {
		add_management_page(
			__( 'Archon Medika Demo Importer', 'archon-medika-demo-importer' ),
			__( 'Archon Medika Demo', 'archon-medika-demo-importer' ),
			'manage_options',
			'archon-medika-demo',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Handle nonce-verified administrator import or reset POST requests.
	 */
	public static function handle_post_action() {
		if ( ! current_user_can( 'manage_options' ) || is_network_admin() ) {
			wp_die( esc_html__( 'Anda tidak memiliki izin administrator subsite untuk aksi ini.', 'archon-medika-demo-importer' ) );
		}

		check_admin_referer( 'amdi_action_nonce', 'amdi_nonce' );

		$action_type = isset( $_POST['amdi_action'] ) ? sanitize_key( wp_unslash( $_POST['amdi_action'] ) ) : '';
		$redirect    = admin_url( 'tools.php?page=archon-medika-demo' );

		if ( 'reset' === $action_type ) {
			$confirm = isset( $_POST['amdi_confirm_reset'] ) ? sanitize_key( wp_unslash( $_POST['amdi_confirm_reset'] ) ) : '';
			if ( 'yes' !== $confirm ) {
				wp_safe_redirect( add_query_arg( array( 'amdi_status' => 'confirm_required' ), $redirect ) );
				exit;
			}

			$result = AMDI_Importer::reset_demo_content();
			if ( is_wp_error( $result ) ) {
				set_transient( 'amdi_flash_error_' . get_current_user_id(), $result->get_error_message(), 60 );
				wp_safe_redirect( add_query_arg( array( 'amdi_status' => 'error' ), $redirect ) );
				exit;
			}

			set_transient( 'amdi_flash_reset_' . get_current_user_id(), $result, 60 );
			wp_safe_redirect( add_query_arg( array( 'amdi_status' => 'reset_ok' ), $redirect ) );
			exit;
		}

		$scope_map = array(
			'import_all'      => 'all',
			'import_products' => 'products',
			'import_articles' => 'articles',
			'import_pages'    => 'pages',
		);

		$scope  = isset( $scope_map[ $action_type ] ) ? $scope_map[ $action_type ] : 'all';
		$result = AMDI_Importer::run_import( $scope );

		if ( is_wp_error( $result ) ) {
			set_transient( 'amdi_flash_error_' . get_current_user_id(), $result->get_error_message(), 60 );
			wp_safe_redirect( add_query_arg( array( 'amdi_status' => 'error' ), $redirect ) );
			exit;
		}

		wp_safe_redirect( add_query_arg( array( 'amdi_status' => 'imported_ok' ), $redirect ) );
		exit;
	}

	/**
	 * Render Admin Dashboard UI with environment status, actions, and verification report.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$checks = AMDI_Guards::get_environment_checks();
		$status = isset( $_GET['amdi_status'] ) ? sanitize_key( wp_unslash( $_GET['amdi_status'] ) ) : '';
		$report = get_option( AMDI_REPORT_OPTION, array() );
		$uid    = get_current_user_id();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Archon Medika — Importer Konten Demo Subsite', 'archon-medika-demo-importer' ); ?></h1>
			<p><?php esc_html_e( 'Khusus subsite demo tema ARCHON MEDIKA di WordPress Multisite. Seluruh produk, artikel, identitas Apotek Sehat Medika, dan kontak merupakan data simulasi.', 'archon-medika-demo-importer' ); ?></p>

			<?php
			if ( 'error' === $status ) {
				$err = get_transient( 'amdi_flash_error_' . $uid );
				delete_transient( 'amdi_flash_error_' . $uid );
				if ( $err ) :
					?>
					<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $err ); ?></p></div>
					<?php
				endif;
			} elseif ( 'confirm_required' === $status ) {
				?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'Centang kotak konfirmasi sebelum menjalankan Reset Konten Demo.', 'archon-medika-demo-importer' ); ?></p></div>
				<?php
			} elseif ( 'reset_ok' === $status ) {
				$res = get_transient( 'amdi_flash_reset_' . $uid );
				delete_transient( 'amdi_flash_reset_' . $uid );
				?>
				<div class="notice notice-success is-dismissible">
					<p>
						<?php
						printf(
							/* translators: 1: posts count, 2: attachments, 3: terms, 4: menus */
							esc_html__( 'Reset selesai: %1$d konten (post/halaman/produk), %2$d gambar media, %3$d kategori, dan %4$d menu demo telah dihapus tanpa menyentuh konten asli Anda.', 'archon-medika-demo-importer' ),
							(int) ( $res['posts'] ?? 0 ),
							(int) ( $res['attachments'] ?? 0 ),
							(int) ( $res['terms'] ?? 0 ),
							(int) ( $res['menus'] ?? 0 )
						);
						?>
					</p>
				</div>
				<?php
			} elseif ( 'imported_ok' === $status ) {
				?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Import konten demo selesai dijalankan. Lihat laporan ringkas & hasil verifikasi di bawah.', 'archon-medika-demo-importer' ); ?></p>
				</div>
				<?php
			}
			?>

			<h2><?php esc_html_e( 'Pemeriksaan Lingkungan Subsite', 'archon-medika-demo-importer' ); ?></h2>
			<table class="widefat striped" style="max-width:780px;margin-bottom:20px;">
				<tbody>
					<tr>
						<td><strong><?php esc_html_e( 'Konteks Blog Subsite', 'archon-medika-demo-importer' ); ?></strong></td>
						<td>
							<?php
							printf(
								/* translators: %d: blog ID */
								esc_html__( 'Blog ID: %d', 'archon-medika-demo-importer' ),
								(int) $checks['blog_id']
							);
							echo ' — ';
							if ( $checks['is_main_site'] ) {
								echo '<strong style="color:#b32d2e;">' . esc_html__( 'DIBLOKIR (Ini adalah website utama Multisite!)', 'archon-medika-demo-importer' ) . '</strong>';
							} else {
								echo '<strong style="color:#16865B;">' . esc_html__( 'Aman (Subsite Demo)', 'archon-medika-demo-importer' ) . '</strong>';
							}
							?>
						</td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Tema Aktif', 'archon-medika-demo-importer' ); ?></strong></td>
						<td>
							<?php echo esc_html( $checks['theme_slug'] ); ?> —
							<?php if ( $checks['theme_active'] ) : ?>
								<strong style="color:#16865B;"><?php esc_html_e( 'ARCHON MEDIKA Aktif', 'archon-medika-demo-importer' ); ?></strong>
							<?php else : ?>
								<strong style="color:#b32d2e;"><?php esc_html_e( 'Belum Aktif (Aktifkan tema archon-medika)', 'archon-medika-demo-importer' ); ?></strong>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Status WooCommerce', 'archon-medika-demo-importer' ); ?></strong></td>
						<td>
							<?php if ( $checks['wc_active'] ) : ?>
								<strong style="color:#16865B;"><?php esc_html_e( 'Aktif (Siap mengimpor 6 kategori & 26 produk demo)', 'archon-medika-demo-importer' ); ?></strong>
							<?php else : ?>
								<strong style="color:#996800;"><?php esc_html_e( 'Belum Aktif (Aktifkan WooCommerce untuk mengimpor produk)', 'archon-medika-demo-importer' ); ?></strong>
							<?php endif; ?>
						</td>
					</tr>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Pilih Aksi Importer (Idempoten / Aman Dijalankan Ulang)', 'archon-medika-demo-importer' ); ?></h2>
			<div style="display:flex;flex-wrap:wrap;gap:12px;margin-bottom:24px;">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="amdi_run_action">
					<input type="hidden" name="amdi_action" value="import_all">
					<?php wp_nonce_field( 'amdi_action_nonce', 'amdi_nonce' ); ?>
					<button type="submit" class="button button-primary button-hero" <?php disabled( ! $checks['ready_commerce'] ); ?>>
						<?php esc_html_e( 'Import Semua Konten Demo (Lengkap)', 'archon-medika-demo-importer' ); ?>
					</button>
				</form>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="amdi_run_action">
					<input type="hidden" name="amdi_action" value="import_products">
					<?php wp_nonce_field( 'amdi_action_nonce', 'amdi_nonce' ); ?>
					<button type="submit" class="button button-secondary button-hero" <?php disabled( ! $checks['ready_commerce'] ); ?>>
						<?php esc_html_e( 'Import Produk Saja (26 Produk)', 'archon-medika-demo-importer' ); ?>
					</button>
				</form>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="amdi_run_action">
					<input type="hidden" name="amdi_action" value="import_articles">
					<?php wp_nonce_field( 'amdi_action_nonce', 'amdi_nonce' ); ?>
					<button type="submit" class="button button-secondary button-hero" <?php disabled( ! $checks['ready_core'] ); ?>>
						<?php esc_html_e( 'Import Artikel Saja (15 Artikel)', 'archon-medika-demo-importer' ); ?>
					</button>
				</form>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="amdi_run_action">
					<input type="hidden" name="amdi_action" value="import_pages">
					<?php wp_nonce_field( 'amdi_action_nonce', 'amdi_nonce' ); ?>
					<button type="submit" class="button button-secondary button-hero" <?php disabled( ! $checks['ready_core'] ); ?>>
						<?php esc_html_e( 'Import Halaman & Menu Saja (11 Halaman)', 'archon-medika-demo-importer' ); ?>
					</button>
				</form>
			</div>

			<div style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:16px;max-width:780px;margin-bottom:24px;">
				<h3 style="margin-top:0;color:#b32d2e;"><?php esc_html_e( 'Reset Konten Demo Subsite', 'archon-medika-demo-importer' ); ?></h3>
				<p><?php esc_html_e( 'Penghapusan hanya menargetkan produk, artikel, halaman, kategori, menu, dan media yang memiliki penanda _archon_demo_content_id. Konten asli buatan Anda tidak akan terhapus.', 'archon-medika-demo-importer' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="amdi_run_action">
					<input type="hidden" name="amdi_action" value="reset">
					<?php wp_nonce_field( 'amdi_action_nonce', 'amdi_nonce' ); ?>
					<label style="display:block;margin-bottom:10px;">
						<input type="checkbox" name="amdi_confirm_reset" value="yes">
						<?php esc_html_e( 'Saya mengerti dan mengonfirmasi penghapusan seluruh konten demo pada subsite ini.', 'archon-medika-demo-importer' ); ?>
					</label>
					<button type="submit" class="button button-link-delete" <?php disabled( ! $checks['ready_core'] ); ?>>
						<?php esc_html_e( 'Hapus Konten Demo Sekarang', 'archon-medika-demo-importer' ); ?>
					</button>
				</form>
			</div>

			<?php if ( ! empty( $report ) && is_array( $report ) ) : ?>
				<h2><?php esc_html_e( 'Laporan Hasil Import Terakhir & Pengujian', 'archon-medika-demo-importer' ); ?></h2>
				<table class="widefat striped" style="max-width:780px;margin-bottom:20px;">
					<tbody>
						<tr><td><strong><?php esc_html_e( 'Blog ID / Scope / Waktu', 'archon-medika-demo-importer' ); ?></strong></td><td><?php echo esc_html( sprintf( 'Blog #%d · %s · %s', (int) ( $report['blog_id'] ?? 0 ), (string) ( $report['scope'] ?? '' ), (string) ( $report['timestamp'] ?? '' ) ) ); ?></td></tr>
						<tr><td><strong><?php esc_html_e( 'Produk Demo', 'archon-medika-demo-importer' ); ?></strong></td><td><?php echo esc_html( sprintf( '%d dibuat, %d diperbarui', (int) ( $report['products_created'] ?? 0 ), (int) ( $report['products_updated'] ?? 0 ) ) ); ?></td></tr>
						<tr><td><strong><?php esc_html_e( 'Kategori Produk Demo', 'archon-medika-demo-importer' ); ?></strong></td><td><?php echo esc_html( sprintf( '%d dibuat, %d diperbarui', (int) ( $report['categories_created'] ?? 0 ), (int) ( $report['categories_updated'] ?? 0 ) ) ); ?></td></tr>
						<tr><td><strong><?php esc_html_e( 'Artikel Kesehatan Demo', 'archon-medika-demo-importer' ); ?></strong></td><td><?php echo esc_html( sprintf( '%d dibuat, %d diperbarui', (int) ( $report['articles_created'] ?? 0 ), (int) ( $report['articles_updated'] ?? 0 ) ) ); ?></td></tr>
						<tr><td><strong><?php esc_html_e( 'Halaman Website Demo', 'archon-medika-demo-importer' ); ?></strong></td><td><?php echo esc_html( sprintf( '%d dibuat, %d diperbarui', (int) ( $report['pages_created'] ?? 0 ), (int) ( $report['pages_updated'] ?? 0 ) ) ); ?></td></tr>
						<tr><td><strong><?php esc_html_e( 'Gambar Media Library', 'archon-medika-demo-importer' ); ?></strong></td><td><?php echo esc_html( sprintf( '%d diunggah baru, %d digunakan ulang (idempoten)', (int) ( $report['media_uploaded'] ?? 0 ), (int) ( $report['media_reused'] ?? 0 ) ) ); ?></td></tr>
						<tr><td><strong><?php esc_html_e( 'Menu Navigasi Dikonfigurasi', 'archon-medika-demo-importer' ); ?></strong></td><td><?php echo esc_html( sprintf( '%d lokasi menu', (int) ( $report['menus_configured'] ?? 0 ) ) ); ?></td></tr>
						<tr>
							<td><strong><?php esc_html_e( 'Error Ditemukan', 'archon-medika-demo-importer' ); ?></strong></td>
							<td>
								<?php if ( empty( $report['errors'] ) ) : ?>
									<strong style="color:#16865B;"><?php esc_html_e( '0 error', 'archon-medika-demo-importer' ); ?></strong>
								<?php else : ?>
									<ul style="margin:0;color:#b32d2e;">
										<?php foreach ( $report['errors'] as $err_msg ) : ?>
											<li><?php echo esc_html( $err_msg ); ?></li>
										<?php endforeach; ?>
									</ul>
								<?php endif; ?>
							</td>
						</tr>
					</tbody>
				</table>

				<?php if ( ! empty( $report['verification'] ) && is_array( $report['verification'] ) ) : ?>
					<h3><?php esc_html_e( 'Checklist Verifikasi Otomatis 14 Poin', 'archon-medika-demo-importer' ); ?></h3>
					<table class="widefat striped" style="max-width:780px;">
						<thead>
							<tr><th><?php esc_html_e( 'Kriteria Pengujian', 'archon-medika-demo-importer' ); ?></th><th><?php esc_html_e( 'Status', 'archon-medika-demo-importer' ); ?></th></tr>
						</thead>
						<tbody>
							<?php foreach ( $report['verification'] as $row ) : ?>
								<?php
								$st    = (string) ( $row['status'] ?? 'NOT TESTED' );
								$color = ( 'PASS' === $st ) ? '#16865B' : ( 'FAIL' === $st ? '#b32d2e' : '#996800' );
								?>
								<tr>
									<td><?php echo esc_html( (string) ( $row['item'] ?? '' ) ); ?></td>
									<td><strong style="color:<?php echo esc_attr( $color ); ?>;"><?php echo esc_html( $st ); ?></strong></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}
}
