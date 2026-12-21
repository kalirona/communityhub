<?php
/**
 * CommunityHub — Users module.
 *
 * Registers the PHASE_02 membership services (RoleManager, AuthService,
 * VerificationService, MemberQuery, FormRenderer), the auth/me REST
 * controllers and the frontend auth pages. Activation installs the three
 * roles and re-syncs the capability registry (Policy remains the single
 * source of truth for grants).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Users;

use CommunityHub\Core\AssetLoader;
use CommunityHub\Core\ModuleInterface;
use CommunityHub\Core\Plugin;
use CommunityHub\Core\ServiceContainer;
use CommunityHub\Core\Settings;
use CommunityHub\Frontend\AuthPages;
use CommunityHub\REST\AuthController;
use CommunityHub\REST\MeController;
use CommunityHub\Security\AuditLogger;
use CommunityHub\Security\Policy;
use CommunityHub\Security\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class UsersModule implements ModuleInterface {

        /**
         * Register factories (no hooks, no side effects).
         *
         * @param ServiceContainer $container The shared service container.
         * @return void
         */
        public function register( ServiceContainer $container ): void {
                $container->singleton(
                        RoleManager::class,
                        static fn( ServiceContainer $c ): RoleManager => new RoleManager()
                );

                $container->singleton(
                        VerificationService::class,
                        static fn( ServiceContainer $c ): VerificationService => new VerificationService( $c->get( Settings::class ) )
                );

                $container->singleton(
                        AuthService::class,
                        static fn( ServiceContainer $c ): AuthService => new AuthService(
                                $c->get( Settings::class ),
                                $c->get( RateLimiter::class ),
                                $c->get( AuditLogger::class ),
                                $c->get( VerificationService::class ),
                                $c->get( RoleManager::class )
                        )
                );

                $container->singleton(
                        MemberQuery::class,
                        static fn( ServiceContainer $c ): MemberQuery => new MemberQuery()
                );

                $container->singleton(
                        FormRenderer::class,
                        static fn( ServiceContainer $c ): FormRenderer => new FormRenderer()
                );

                $container->singleton(
                        AuthPages::class,
                        static fn( ServiceContainer $c ): AuthPages => new AuthPages(
                                $c->get( AuthService::class ),
                                $c->get( VerificationService::class ),
                                $c->get( FormRenderer::class ),
                                $c->get( AssetLoader::class )
                        )
                );

                $container->singleton(
                        AuthController::class,
                        static fn( ServiceContainer $c ): AuthController => new AuthController(
                                $c->get( AuthService::class ),
                                $c->get( VerificationService::class ),
                                $c->get( Policy::class ),
                                $c->get( RateLimiter::class )
                        )
                );

                $container->singleton(
                        MeController::class,
                        static fn( ServiceContainer $c ): MeController => new MeController(
                                $c->get( VerificationService::class ),
                                $c->get( Policy::class ),
                                $c->get( RateLimiter::class )
                        )
                );
        }

        /**
         * Wire runtime behavior: REST routes and the frontend auth pages.
         *
         * @return void
         */
        public function boot(): void {
                $container = Plugin::instance()->container();

                add_action(
                        'rest_api_init',
                        static function () use ( $container ): void {
                                $container->get( AuthController::class )->register_routes();
                                $container->get( MeController::class )->register_routes();
                        },
                        10,
                        0
                );

                $container->get( AuthPages::class )->boot();
        }

        /**
         * Activation: install the roles and re-sync the capability registry.
         *
         * @return void
         */
        public static function activate(): void {
                $container = Plugin::instance()->container();

                $container->get( RoleManager::class )->install();
                $container->get( Policy::class )->sync_capabilities();
        }

        /**
         * Deactivation (none — roles and users are retained).
         *
         * @return void
         */
        public static function deactivate(): void {}
}