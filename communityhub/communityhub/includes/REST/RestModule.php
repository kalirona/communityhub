<?php
/**
 * CommunityHub — REST module.
 *
 * Registers the REST controllers and wires route registration to
 * rest_api_init. Every controller route carries a permission_callback
 * enforced by BaseController (invariant 4) and uses the
 * `communityhub_{context}_{reason}` error catalog of
 * REST_API_SPECIFICATION.md §2.
 *
 * @package CommunityHub
 */

namespace CommunityHub\REST;

use CommunityHub\Core\ModuleInterface;
use CommunityHub\Core\Plugin;
use CommunityHub\Core\ServiceContainer;
use CommunityHub\Core\Settings;
use CommunityHub\Security\AuditLogger;
use CommunityHub\Security\Policy;
use CommunityHub\Security\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class RestModule implements ModuleInterface {

	/**
	 * Register factories (no hooks, no side effects).
	 *
	 * @param ServiceContainer $container The shared service container.
	 * @return void
	 */
	public function register( ServiceContainer $container ): void {
		$container->singleton(
			AdminSettingsController::class,
			static fn( ServiceContainer $c ): AdminSettingsController => new AdminSettingsController(
				$c->get( Settings::class ),
				$c->get( AuditLogger::class ),
				$c->get( Policy::class ),
				$c->get( RateLimiter::class )
			)
		);
	}

	/**
	 * Wire runtime behavior: register routes on rest_api_init.
	 *
	 * @return void
	 */
	public function boot(): void {
		$container = Plugin::instance()->container();

		add_action(
			'rest_api_init',
			static function () use ( $container ): void {
				$container->get( AdminSettingsController::class )->register_routes();
			},
			10,
			0
		);
	}

	/**
	 * Activation (none — routes are stateless).
	 *
	 * @return void
	 */
	public static function activate(): void {}

	/**
	 * Deactivation (none — routes are stateless).
	 *
	 * @return void
	 */
	public static function deactivate(): void {}
}