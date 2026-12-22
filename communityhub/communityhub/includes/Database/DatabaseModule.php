<?php
/**
 * CommunityHub — Database module.
 *
 * Registers the MigrationRunner as the single database service; feature
 * repositories receive the wpdb handle directly (TECHNICAL_ARCHITECTURE.md
 * §7). Activation performs no work here — the runner is driven by
 * Plugin::activate() and the admin-init upgrade check.
 *
 * @package CommunityHub
 */

namespace CommunityHub\Database;

defined( 'ABSPATH' ) || exit;

final class DatabaseModule implements \CommunityHub\Core\ModuleInterface {

	/**
	 * Register factories (no hooks, no side effects).
	 *
	 * @param \CommunityHub\Core\ServiceContainer $container The shared service container.
	 * @return void
	 */
	public function register( \CommunityHub\Core\ServiceContainer $container ): void {
		$container->singleton(
			MigrationRunner::class,
			static fn( \CommunityHub\Core\ServiceContainer $c ): MigrationRunner => new MigrationRunner( $GLOBALS['wpdb'] )
		);
	}

	/**
	 * Wire runtime behavior (none for the database module).
	 *
	 * @return void
	 */
	public function boot(): void {}

	/**
	 * Activation (none — migrations run through the plugin lifecycle).
	 *
	 * @return void
	 */
	public static function activate(): void {}

	/**
	 * Deactivation (none — data is retained).
	 *
	 * @return void
	 */
	public static function deactivate(): void {}
}
