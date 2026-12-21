<?php
/**
 * Plugin Name:       CommunityHub
 * Description:       Gutenberg-native community website builder: member profiles, activity feeds, groups, forums, messaging, notifications, events, gamification and moderation with 25 server-rendered blocks.
 * Version:           1.0.0-alpha.1
 * Requires at least: 6.5
 * Requires PHP:      8.2
 * Author:            CommunityHub core team
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       communityhub
 *
 * CommunityHub — Bootstrap.
 *
 * Plugin header, canonical constants, the PHP/WordPress environment gate and
 * the autoloader bootstrap. The gate runs before any autoloaded class is
 * executed; on unmet floors the plugin deactivates gracefully with an admin
 * notice and never fatals (PHASE_00 §3; TECHNICAL_ARCHITECTURE.md §5).
 *
 * This file stays parseable by old PHP versions on purpose: no namespaced
 * declarations and no PHP 8-only syntax live here, so a legacy host can run
 * the graceful-deactivation path instead of fatalling on a parse error.
 *
 * @package CommunityHub
 */

defined( 'ABSPATH' ) || exit;

/*
 * Canonical constants (PHASE_00 §3). Single source of truth — constants are
 * never redefined elsewhere; review checklist item PHASE_00 §15.
 */
define( 'COMMUNITYHUB_VERSION', '1.0.0-alpha.1' );
define( 'COMMUNITYHUB_PLUGIN_FILE', __FILE__ );
define( 'COMMUNITYHUB_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'COMMUNITYHUB_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'COMMUNITYHUB_DB_VERSION', '1.0.0' );
define( 'COMMUNITYHUB_MIN_PHP', '8.2' );
define( 'COMMUNITYHUB_MIN_WP', '6.5' );

/**
 * Whether the current environment meets the plugin floors (PHP 8.2+, WP 6.5+).
 *
 * Deliberately procedural and dependency-free so it can run before the
 * autoloader and before any PHP 8-only file is parsed.
 *
 * @return bool True when both floors are met.
 */
function communityhub_environment_ok() {
	if ( version_compare( PHP_VERSION, COMMUNITYHUB_MIN_PHP, '<' ) ) {
		return false;
	}

	if ( version_compare( get_bloginfo( 'version' ), COMMUNITYHUB_MIN_WP, '<' ) ) {
		return false;
	}

	return true;
}

/**
 * Admin notice shown after the graceful deactivation on unmet floors.
 *
 * States the required PHP and WordPress floors and the recovery path
 * (PHASE_00 §9 — the only UI surface in this phase).
 *
 * @return void
 */
function communityhub_requirements_notice() {
	printf(
		'<div class="notice notice-error"><p>%s</p></div>',
		esc_html__(
			'CommunityHub requires PHP 8.2 or newer and WordPress 6.5 or newer. The plugin has been deactivated. Please upgrade your environment and activate the plugin again.',
			'communityhub'
		)
	);
}

if ( ! communityhub_environment_ok() ) {
	/*
	 * Graceful deactivation (PHASE_00 §10): deactivate without firing the
	 * plugin's own deactivate hooks, queue the requirements notice and stop
	 * before any autoloaded class executes. Never a fatal.
	 */
	if ( ! function_exists( 'deactivate_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	deactivate_plugins( plugin_basename( __FILE__ ), true );
	add_action( 'admin_notices', 'communityhub_requirements_notice' );

	return;
}

/*
 * Boot path — floors are met. Composer is dev-only, never runtime (AD-002):
 * the custom autoloader maps CommunityHub\{Module}\{Class} to includes/.
 */
require_once COMMUNITYHUB_PLUGIN_DIR . 'includes/Core/Autoloader.php';
CommunityHub\Core\Autoloader::register();

/**
 * Boot the plugin on plugins_loaded: build the container, the kernel and the
 * module registry, then register and boot every module.
 *
 * @return void
 */
function communityhub_boot() {
	CommunityHub\Core\Plugin::instance()->run();
}

/**
 * Safe upgrade path: on admin requests, apply pending migrations when the
 * stored DB version is older than COMMUNITYHUB_DB_VERSION
 * (DATABASE_MIGRATIONS.md §1 — activation plus admin-request version compare).
 *
 * @return void
 */
function communityhub_upgrade_check() {
	$plugin = CommunityHub\Core\Plugin::instance();

	if ( ! $plugin->is_booted() ) {
		return;
	}

	$runner = $plugin->container()->get( CommunityHub\Database\MigrationRunner::class );
	$runner->maybe_run();
}

register_activation_hook( __FILE__, array( 'CommunityHub\Core\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'CommunityHub\Core\Plugin', 'deactivate' ) );
add_action( 'plugins_loaded', 'communityhub_boot', 10 );
add_action( 'admin_init', 'communityhub_upgrade_check', 10 );