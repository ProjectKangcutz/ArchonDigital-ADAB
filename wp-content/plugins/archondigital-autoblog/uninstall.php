<?php
/**
 * Uninstall handler — ArchonDigital AutoBlog (Tahap 1).
 *
 * Stage 1 policy: uninstall preserves ALL plugin data (database tables,
 * options, capabilities). Nothing is removed here. A future stage may add
 * an explicit, opt-in purge behind a separate decision; it must never
 * happen silently at uninstall time.
 *
 * @package ArchonDigital\AutoBlog
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
