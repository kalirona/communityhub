<?php
/**
 * CommunityHub — WP-CLI commands.
 *
 * `wp communityhub migrate` applies pending migrations (the safe upgrade
 * path, DATABASE_MIGRATIONS.md §1) and `wp communityhub cache flush`
 * invalidates the plugin cache group including the settings L1 cache. The
 * `communityhub counters rebuild` command is reserved for later phases
 * (DATABASE_SCHEMA.md §8).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core;

use CommunityHub\Database\MigrationRunner;

defined( 'ABSPATH' ) || exit;

final class Cli {

	/**
	 * Register the command namespace. No-op outside WP-CLI.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}

		\WP_CLI::add_command( 'communityhub migrate', array( self::class, 'migrate' ) );
		\WP_CLI::add_command( 'communityhub cache flush', array( self::class, 'cache_flush' ) );
	}

	/**
	 * Apply pending migrations and report the resulting DB version.
	 *
	 * ## EXAMPLES
		*
		*     wp communityhub migrate
		*
		* @return void
		*/
	public static function migrate(): void {
		$plugin = Plugin::instance();
		$plugin->run();

		if ( ! $plugin->is_booted() ) {
			\WP_CLI::error( 'CommunityHub failed to boot.' );
			return;
		}

		$runner = $plugin->container()->get( MigrationRunner::class );
		$pending = $runner->pending();

		$runner->maybe_run();

		\WP_CLI::success(
			sprintf(
				/* translators: 1: number of migrations applied, 2: database version. */
				__( 'CommunityHub migrations complete (%1$d applied). Database version: %2$s.', 'communityhub' ),
				count( $pending ),
				(string) get_option( 'communityhub_db_version' )
			)
		);
	}

	/**
	 * Flush the plugin cache group (settings L1 included). On installs
	 * without group-flush support the whole object cache is flushed as a
	 * documented fallback.
	 *
	 * ## EXAMPLES
		*
		*     wp communityhub cache flush
		*
		* @return void
		*/
	public static function cache_flush(): void {
		$flushed = false;

		if ( function_exists( 'wp_cache_flush_group' ) ) {
			$flushed = (bool) wp_cache_flush_group( 'communityhub' );
		}

		if ( ! $flushed && function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}

		Plugin::instance()->run();
		Plugin::instance()->container()->get( Settings::class )->flush();

		\WP_CLI::success( __( 'CommunityHub cache flushed.', 'communityhub' ) );
	}
}
