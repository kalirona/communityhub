<?php
/**
 * CommunityHub — Security module.
 *
 * Registers the Policy, RateLimiter and AuditLogger services and subscribes
 * their cron work: the rate-limit window sweep rides the 5-minute slot and
 * audit retention pruning rides the daily slot (SECURITY_GUIDELINES.md §9
 * and §13). Activation syncs the capability registry to the roles.
 *
 * @package CommunityHub
 */

namespace CommunityHub\Security;

use CommunityHub\Core\ModuleInterface;
use CommunityHub\Core\Scheduler;
use CommunityHub\Core\ServiceContainer;
use CommunityHub\Core\Settings;
use CommunityHub\Core\Plugin;

defined( 'ABSPATH' ) || exit;

final class SecurityModule implements ModuleInterface {

	/**
	 * Register factories (no hooks, no side effects).
	 *
	 * @param ServiceContainer $container The shared service container.
	 * @return void
	 */
	public function register( ServiceContainer $container ): void {
		$container->singleton(
			Policy::class,
			static fn( ServiceContainer $c ): Policy => new Policy( $c->get( Settings::class ) )
		);

		$container->singleton(
			RateLimiter::class,
			static fn( ServiceContainer $c ): RateLimiter => new RateLimiter( $GLOBALS['wpdb'] )
		);

		$container->singleton(
			AuditLogger::class,
			static fn( ServiceContainer $c ): AuditLogger => new AuditLogger( $GLOBALS['wpdb'] )
		);
	}

	/**
	 * Wire runtime behavior: cron subscriptions for the sweep and the audit
	 * retention prune.
	 *
	 * @return void
	 */
	public function boot(): void {
		$container = Plugin::instance()->container();

		add_action(
			Scheduler::HOOK_5MIN,
			static function () use ( $container ): void {
				$container->get( RateLimiter::class )->sweep();
			},
			10,
			0
		);

		add_action(
			Scheduler::HOOK_DAILY,
			static function () use ( $container ): void {
				$days = (int) $container->get( Settings::class )->get_int( 'audit_retention_days' );

				$container->get( AuditLogger::class )->prune( $days );
			},
			10,
			0
		);
	}

	/**
	 * Activation: grant the capability registry to its roles.
	 *
	 * @return void
	 */
	public static function activate(): void {
		Plugin::instance()->container()->get( Policy::class )->sync_capabilities();
	}

	/**
	 * Deactivation (none — capabilities are retained).
	 *
	 * @return void
	 */
	public static function deactivate(): void {}
}
