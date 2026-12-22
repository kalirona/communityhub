<?php
/**
 * CommunityHub — Plugin singleton bootstrap.
 *
 * Builds the ServiceContainer, registers the infrastructure factories,
 * constructs the Kernel with the ordered module registry, and runs the
 * register/boot passes. Activation and deactivation are exposed as static
 * callbacks for register_activation_hook/register_deactivation_hook
 * (TECHNICAL_ARCHITECTURE.md §5).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core;

use CommunityHub\Admin\AdminModule;
use CommunityHub\Database\DatabaseModule;
use CommunityHub\Database\MigrationRunner;
use CommunityHub\Profiles\ProfilesModule;
use CommunityHub\Rest\RestModule;
use CommunityHub\Security\SecurityModule;
use CommunityHub\Users\UsersModule;

defined( 'ABSPATH' ) || exit;

final class Plugin {

        /**
         * The single plugin instance.
         *
         * @var Plugin|null
         */
        private static ?Plugin $instance = null;

        /**
         * The shared service container.
         *
         * @var ServiceContainer|null
         */
        private ?ServiceContainer $container = null;

        /**
         * The kernel with the ordered module registry.
         *
         * @var Kernel|null
         */
        private ?Kernel $kernel = null;

        /**
         * Whether run() has completed.
         *
         * @var bool
         */
        private bool $ran = false;

        /**
         * Access the singleton instance.
         *
         * @return Plugin
         */
        public static function instance(): Plugin {
                if ( null === self::$instance ) {
                        self::$instance = new self();
                }

                return self::$instance;
        }

        /**
         * Private constructor: use instance().
         */
        private function __construct() {}

        /**
         * Not cloneable.
         *
         * @return void
         */
        private function __clone() {}

        /**
         * Not unserializeable.
         *
         * @return void
         * @throws \RuntimeException Always — the singleton must not be restored.
         */
        public function __wakeup() {
                throw new \RuntimeException( 'CommunityHub\Plugin must not be unserialized.' );
        }

        /**
         * Whether run() has completed and the container/kernel are available.
         *
         * @return bool
         */
        public function is_booted(): bool {
                return $this->ran;
        }

        /**
         * The shared service container.
         *
         * @return ServiceContainer
         * @throws \RuntimeException When the plugin has not been booted yet.
         */
        public function container(): ServiceContainer {
                if ( null === $this->container ) {
                        throw new \RuntimeException( 'CommunityHub container accessed before run().' );
                }

                return $this->container;
        }

        /**
         * The kernel holding the module registry.
         *
         * @return Kernel
         * @throws \RuntimeException When the plugin has not been booted yet.
         */
        public function kernel(): Kernel {
                if ( null === $this->kernel ) {
                        throw new \RuntimeException( 'CommunityHub kernel accessed before run().' );
                }

                return $this->kernel;
        }

        /**
         * Build the container, register modules, then run the registration
         * and boot passes. Idempotent.
         *
         * @return void
         */
        public function run(): void {
                if ( $this->ran ) {
                        return;
                }

                $this->container = new ServiceContainer();
                $this->kernel    = new Kernel( $this->container );
                $this->register_modules();
                $this->kernel->run();

                $this->ran = true;
        }

        /**
         * Register feature modules in dependency order (TECHNICAL_ARCHITECTURE.md
         * §4/§5): Core services first, then the database layer, security, the
         * membership services, the profile/social-graph module (PHASE_03), REST
         * and admin. Every module registers its factories before any module
         * boots.
         *
         * @return void
         */
        private function register_modules(): void {
                $this->kernel->register_module( new CoreModule() );
                $this->kernel->register_module( new DatabaseModule() );
                $this->kernel->register_module( new SecurityModule() );
                $this->kernel->register_module( new UsersModule() );
                $this->kernel->register_module( new ProfilesModule() );
                $this->kernel->register_module( new RestModule() );
                $this->kernel->register_module( new AdminModule() );
        }

        /**
         * Activation callback (register_activation_hook).
         *
         * Runs the environment check, seeds the settings option with the full
         * schema defaults, executes the migration chain, fans out module
         * activation (cron slots, roles, capability sync) and flushes rewrite
         * rules.
         *
         * @return void
         */
        public static function activate(): void {
                // Belt-and-braces gate: never run activation work on unmet floors.
                if ( ! Compatibility::floors_ok() ) {
                        return;
                }

                self::instance()->run();

                /*
                 * Seed the single settings option with the full schema defaults
                 * (FEATURE_SPECIFICATION.md §1). add_option() never overwrites an
                 * existing option on reactivation; missing keys fall back to the
                 * schema defaults at read time.
                 */
                add_option(
                        Settings::OPTION,
                        self::instance()->container()->get( Settings::class )->defaults()
                );

                $runner = self::instance()->container()->get( MigrationRunner::class );
                $runner->run_all();

                self::instance()->kernel()->activate_modules();

                flush_rewrite_rules();
        }

        /**
         * Deactivation callback (register_deactivation_hook).
         *
         * Flushes rewrite rules and fans out module deactivation. All data —
         * tables, options, meta — is retained (PHASE_00 §13/§14 contract).
         *
         * @return void
         */
        public static function deactivate(): void {
                self::instance()->run();

                self::instance()->kernel()->deactivate_modules();

                flush_rewrite_rules();
        }
}
