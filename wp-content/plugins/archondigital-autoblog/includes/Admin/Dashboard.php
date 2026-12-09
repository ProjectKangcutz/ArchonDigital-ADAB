<?php
/**
 * Stage 1 dashboard: foundation status only. Generation, research,
 * publishing, and automation do not exist yet and are labeled as such.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Admin;

use ArchonDigital\AutoBlog\Database\Database;
use ArchonDigital\AutoBlog\Database\MigrationManager;
use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\Security\Capabilities;
use ArchonDigital\AutoBlog\Security\SecretManager;

defined( 'ABSPATH' ) || exit;

final class Dashboard {

	public static function render(): void {
		if ( ! Capabilities::can( Capabilities::MANAGE_SETTINGS ) ) {
			echo '<div class="wrap"><p>'
				. esc_html__( 'You do not have permission to view this page.', 'archondigital-autoblog' )
				. '</p></div>';
			return;
		}

		$existing   = Database::existing_tables();
		$missing    = array_diff( Database::TABLES, $existing );
		$schema_ok  = ! MigrationManager::needs_migration();
		$secrets    = SecretManager::from_config();
		$features   = new FeatureManager();
		$edition    = $features->edition();

		?>
		<div class="wrap adab-wrap">
			<header class="adab-hero">
				<h1><?php echo esc_html__( 'ArchonDigital AutoBlog', 'archondigital-autoblog' ); ?></h1>
				<p class="adab-hero-sub">
					<?php
					printf(
						/* translators: %s: plugin version */
						esc_html__( 'Foundation stage (Tahap 1) · Version %s', 'archondigital-autoblog' ),
						esc_html( ADAB_VERSION )
					);
					?>
				</p>
			</header>

			<div class="notice adab-notice">
				<p>
					<strong><?php echo esc_html__( 'Foundation build:', 'archondigital-autoblog' ); ?></strong>
					<?php echo esc_html__( 'Content generation, research, publishing, and automation are not available in this stage. This page verifies the plugin foundation only.', 'archondigital-autoblog' ); ?>
				</p>
			</div>

			<div class="adab-grid">
				<section class="adab-card">
					<h2><?php echo esc_html__( 'Plugin Foundation', 'archondigital-autoblog' ); ?></h2>
					<dl>
						<dt><?php echo esc_html__( 'Plugin version', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo esc_html( ADAB_VERSION ); ?></dd>
						<dt><?php echo esc_html__( 'Schema version', 'archondigital-autoblog' ); ?></dt>
						<dd>
							<?php
							printf(
								/* translators: 1: current schema version, 2: target schema version */
								esc_html__( '%1$s / %2$s', 'archondigital-autoblog' ),
								esc_html( (string) MigrationManager::current_version() ),
								esc_html( (string) MigrationManager::target_version() )
							);
							?>
							<span class="adab-badge adab-badge--<?php echo $schema_ok ? 'ok' : 'warn'; ?>">
								<?php echo $schema_ok ? esc_html__( 'Up to date', 'archondigital-autoblog' ) : esc_html__( 'Migration pending', 'archondigital-autoblog' ); ?>
							</span>
						</dd>
						<dt><?php echo esc_html__( 'Edition (internal test config)', 'archondigital-autoblog' ); ?></dt>
						<dd>
							<span class="adab-badge adab-badge--edition"><?php echo esc_html( strtoupper( $edition ) ); ?></span>
						</dd>
					</dl>
				</section>

				<section class="adab-card">
					<h2><?php echo esc_html__( 'Database', 'archondigital-autoblog' ); ?></h2>
					<dl>
						<dt><?php echo esc_html__( 'Tables', 'archondigital-autoblog' ); ?></dt>
						<dd>
							<?php
							printf(
								/* translators: 1: existing tables, 2: expected tables */
								esc_html__( '%1$s of %2$s present', 'archondigital-autoblog' ),
								esc_html( (string) count( $existing ) ),
								esc_html( (string) count( Database::TABLES ) )
							);
							?>
						</dd>
						<dt><?php echo esc_html__( 'Missing', 'archondigital-autoblog' ); ?></dt>
						<dd><?php echo $missing ? esc_html( implode( ', ', $missing ) ) : esc_html__( 'None', 'archondigital-autoblog' ); ?></dd>
					</dl>
				</section>

				<section class="adab-card">
					<h2><?php echo esc_html__( 'Secret Manager', 'archondigital-autoblog' ); ?></h2>
					<?php if ( $secrets->is_available() ) : ?>
						<p>
							<span class="adab-badge adab-badge--ok"><?php echo esc_html__( 'Ready', 'archondigital-autoblog' ); ?></span>
							<?php echo esc_html__( 'Master key configured. Preferred algorithm:', 'archondigital-autoblog' ); ?>
							<code><?php echo esc_html( SecretManager::available_algorithms()[0] ); ?></code>
						</p>
					<?php else : ?>
						<p>
							<span class="adab-badge adab-badge--warn"><?php echo esc_html__( 'Unavailable', 'archondigital-autoblog' ); ?></span>
							<?php echo esc_html__( 'No valid master key is configured. See docs/SECURITY.md.', 'archondigital-autoblog' ); ?>
							<code><?php echo esc_html( $secrets->unavailable_reason() ); ?></code>
						</p>
					<?php endif; ?>
				</section>

				<section class="adab-card">
					<h2><?php echo esc_html__( 'Providers', 'archondigital-autoblog' ); ?></h2>
					<p>
						<span class="adab-badge adab-badge--edition"><?php echo esc_html__( 'Not configured', 'archondigital-autoblog' ); ?></span>
						<?php echo esc_html__( 'Provider configuration arrives in Stage 2. No API keys are stored in this stage.', 'archondigital-autoblog' ); ?>
					</p>
				</section>
			</div>

			<section class="adab-card adab-card--wide">
				<h2><?php echo esc_html__( 'Diagnostics', 'archondigital-autoblog' ); ?></h2>
				<p><?php echo esc_html__( 'Re-checks database tables, schema version, and Secret Manager status, and records the outcome in the plugin log.', 'archondigital-autoblog' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="adab-diag-form">
					<input type="hidden" name="action" value="adab_run_diagnostics" />
					<?php wp_nonce_field( Admin::NONCE_ACTION ); ?>
					<button type="submit" class="button button-primary adab-diag-btn">
						<?php echo esc_html__( 'Run diagnostics', 'archondigital-autoblog' ); ?>
					</button>
				</form>
			</section>
		</div>
		<?php
	}
}
