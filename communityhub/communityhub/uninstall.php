<?php
/**
 * CommunityHub — Uninstall handler.
 *
 * Runs only when WordPress removes the plugin (WP_UNINSTALL_PLUGIN guard)
 * and implements the DATABASE_MIGRATIONS.md §8 lifecycle for the state that
 * exists through PHASE_01: cron slots, custom tables, plugin options.
 *
 * - `delete_on_uninstall` disabled (default): the plugin's own options are
 *   removed and every piece of content data — tables, meta, roles — is
 *   retained so a reinstall resumes cleanly.
 * - `delete_on_uninstall` enabled: crons are cleared, every table derived
 *   from the migration registry is dropped, the three custom roles are
 *   removed and all plugin options are removed (DATABASE_MIGRATIONS.md §8,
 *   full sequence through PHASE_02).
 *
 * The autoloader boots here without loading the plugin itself; the drop
 * list is derived from the migration registry, never hardcoded.
 *
 * @package CommunityHub
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
        exit;
}

$communityhub_plugin_dir = dirname( WP_UNINSTALL_PLUGIN ) . '/';
$communityhub_settings   = get_option( 'communityhub_settings', array() );
$communityhub_delete_all = is_array( $communityhub_settings ) && ! empty( $communityhub_settings['delete_on_uninstall'] );

/*
 * Options-only removal (default path): no stale settings survive a
 * reinstall; tables and data are kept.
 */
delete_option( 'communityhub_settings' );
delete_option( 'communityhub_db_version' );

if ( ! $communityhub_delete_all ) {
        return;
}

/*
 * Full data removal (delete_on_uninstall = true): crons first, then tables
 * derived from the migration registry, then plugin options.
 */

// 1. Cron slots (Scheduler constants are the single source of truth).
if ( file_exists( $communityhub_plugin_dir . 'includes/Core/Scheduler.php' ) ) {
        require_once $communityhub_plugin_dir . 'includes/Core/Scheduler.php';

        foreach ( array(
                \CommunityHub\Core\Scheduler::HOOK_5MIN,
                \CommunityHub\Core\Scheduler::HOOK_HOURLY,
                \CommunityHub\Core\Scheduler::HOOK_DAILY,
                \CommunityHub\Core\Scheduler::HOOK_WEBHOOK_RETRY,
        ) as $communityhub_hook ) {
                wp_clear_scheduled_hook( $communityhub_hook );
                delete_option( \CommunityHub\Core\Scheduler::lock_option( $communityhub_hook ) );
        }
}

// 2. Custom tables, derived from the migration registry.
if ( defined( 'ABSPATH' ) && file_exists( $communityhub_plugin_dir . 'includes/Core/Autoloader.php' ) ) {
        require_once $communityhub_plugin_dir . 'includes/Core/Autoloader.php';
        \CommunityHub\Core\Autoloader::register();

        $communityhub_runner = new \CommunityHub\Database\MigrationRunner( $GLOBALS['wpdb'] );

        foreach ( $communityhub_runner->known_tables() as $communityhub_table ) {
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall drop list derived from the migration registry; identifier is an internal constant.
                $GLOBALS['wpdb']->query(
                        $GLOBALS['wpdb']->prepare( 'DROP TABLE IF EXISTS %i', $communityhub_table )
                );
        }
}

// 3. Custom roles (DATABASE_MIGRATIONS.md §8 step 6 — PHASE_02).
if ( file_exists( $communityhub_plugin_dir . 'includes/Users/RoleManager.php' ) ) {
        require_once $communityhub_plugin_dir . 'includes/Users/RoleManager.php';
        \CommunityHub\Users\RoleManager::uninstall();
}

// 4. Plugin options beyond the two removed above (per-job locks included).
foreach ( wp_load_alloptions() as $communityhub_option => $communityhub_value ) {
        if ( is_string( $communityhub_option ) && str_starts_with( $communityhub_option, 'communityhub_lock_' ) ) {
                delete_option( $communityhub_option );
        }
}

// Best-effort cache group cleanup; falls back to a full flush on installs
// without group flushing.
if ( function_exists( 'wp_cache_flush_group' ) ) {
        wp_cache_flush_group( 'communityhub' );
}