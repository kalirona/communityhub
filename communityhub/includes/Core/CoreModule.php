<?php
/**
 * CommunityHub — Core module.
 *
 * Registers the Settings, Scheduler and AssetLoader services and boots the
 * runtime pieces they own: custom cron recurrences and dispatchers, the
 * init-time asset registration and the WP-CLI commands. Activation
 * schedules the four cron slots; deactivation clears them
 * (TECHNICAL_ARCHITECTURE.md §12).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core;

defined( 'ABSPATH' ) || exit;

final class CoreModule implements ModuleInterface {

	/**
	 * Register factories (no hooks, no side effects).
	 *
	 * @param ServiceContainer $container The shared service container.
	 * @return void
	 */
	public function register( ServiceContainer $container ): void {
		$container->singleton(
			Settings::class,
			static fn( ServiceContainer $c ): Settings => new Settings()
		);

		$container->singleton(
			Scheduler::class,
			static fn( ServiceContainer $c ): Scheduler => new Scheduler()
		);

		$container->singleton(
			AssetLoader::class,
			static fn( ServiceContainer $c ): AssetLoader => new AssetLoader()
		);
	}

	/**
	 * Wire runtime behavior.
	 *
	 * @return void
	 */
	public function boot(): void {
		$container = Plugin::instance()->container();

		$container->get( Scheduler::class )->boot();
		$container->get( AssetLoader::class );

		add_action( 'init', array( $container->get( AssetLoader::class ), 'register_all' ), 10 );

		Cli::register();
	}

	/**
	 * Activation: schedule the four cron slots.
	 *
	 * @return void
	 */
	public static function activate(): void {
		Plugin::instance()->container()->get( Scheduler::class )->activate();
	}

	/**
	 * Deactivation: clear all four cron slots (data retained).
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		Plugin::instance()->container()->get( Scheduler::class )->deactivate();
	}
}
