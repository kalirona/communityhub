<?php
/**
 * CommunityHub — Module contract.
 *
 * Every feature module implements this interface (TECHNICAL_ARCHITECTURE.md
 * §5): factories are registered in the container during register(), runtime
 * hooks are wired in boot(), and activation/deactivation fan out through the
 * Kernel in dependency order.
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core;

defined( 'ABSPATH' ) || exit;

interface ModuleInterface {

	/**
	 * Register factories in the container (no side effects, no hooks).
	 *
	 * @param ServiceContainer $container The shared service container.
	 * @return void
	 */
	public function register( ServiceContainer $container ): void;

	/**
	 * Wire runtime behavior: hooks, REST routes, assets. Called after every
	 * module has registered its factories.
	 *
	 * @return void
	 */
	public function boot(): void;

	/**
	 * Per-module activation work. Invoked in dependency order on plugin
	 * activation.
	 *
	 * @return void
	 */
	public static function activate(): void;

	/**
	 * Per-module cleanup on deactivation. No data loss is allowed here.
	 *
	 * @return void
	 */
	public static function deactivate(): void;
}
