<?php
/**
 * CommunityHub — Asset loader.
 *
 * Conditional asset strategy (TECHNICAL_ARCHITECTURE.md §13,
 * PERFORMANCE_GUIDELINES.md §5): every CSS/JS handle is registered up front
 * on init and enqueued only where it is used. Admin React bundles enqueue
 * strictly per admin page hook suffix; the frontend island loader registers
 * for the islands arriving in PHASE_02+ and is enqueued from render
 * callbacks only.
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core;

defined( 'ABSPATH' ) || exit;

final class AssetLoader {

        /**
         * The admin React bundle script handle.
         *
         * @var string
         */
        public const ADMIN_SCRIPT = 'communityhub-admin';

        /**
         * The admin stylesheet handle.
         *
         * @var string
         */
        public const ADMIN_STYLE = 'communityhub-admin';

        /**
         * The frontend island loader script handle.
         *
         * @var string
         */
        public const ISLAND_LOADER = 'communityhub-islands';

        /**
         * The frontend islands shipped by the plugin. Islands live at
         * assets/js/islands/{name}.js and are imported dynamically by the
         * loader; PHASE_02 ships auth-forms, PHASE_03 ships profile-forms
         * (TECHNICAL_ARCHITECTURE.md §13).
         *
         * @var list<string>
         */
        public const ISLANDS = array( 'auth-forms', 'profile-forms' );

        /**
         * Register all handles. Safe to call repeatedly; wp_register_script()
         * overwrites cleanly.
         *
         * @return void
         */
        public function register_all(): void {
                $admin_src = COMMUNITYHUB_PLUGIN_URL . 'assets/admin-build/index.js';

                if ( file_exists( COMMUNITYHUB_PLUGIN_DIR . 'assets/admin-build/index.js' ) ) {
                        wp_register_script(
                                self::ADMIN_SCRIPT,
                                $admin_src,
                                array(
                                        'react',
                                        'react-dom',
                                        'react-jsx-runtime',
                                        'wp-api-fetch',
                                        'wp-components',
                                        'wp-element',
                                        'wp-i18n',
                                ),
                                COMMUNITYHUB_VERSION,
                                true
                        );
                }

                if ( file_exists( COMMUNITYHUB_PLUGIN_DIR . 'assets/css/admin.css' ) ) {
                        wp_register_style(
                                self::ADMIN_STYLE,
                                COMMUNITYHUB_PLUGIN_URL . 'assets/css/admin.css',
                                array(),
                                COMMUNITYHUB_VERSION
                        );
                }

                if ( file_exists( COMMUNITYHUB_PLUGIN_DIR . 'assets/js/island-loader.js' ) ) {
                        wp_register_script(
                                self::ISLAND_LOADER,
                                COMMUNITYHUB_PLUGIN_URL . 'assets/js/island-loader.js',
                                array(),
                                COMMUNITYHUB_VERSION,
                                array(
                                        'in_footer' => true,
                                        'strategy'  => 'defer',
                                )
                        );
                }
        }

        /**
         * Enqueue the admin bundle for one hook suffix. Only CommunityHub page
         * hooks enqueue anything (PERFORMANCE_GUIDELINES.md §5).
         *
         * @param string      $hook_suffix Current admin page hook suffix.
         * @param list<string> $page_hooks  The CommunityHub page hook suffixes.
         * @return void
         */
        public function enqueue_admin( string $hook_suffix, array $page_hooks ): void {
                if ( ! in_array( $hook_suffix, $page_hooks, true ) ) {
                        return;
                }

                if ( wp_script_is( self::ADMIN_SCRIPT, 'registered' ) ) {
                        wp_enqueue_script( self::ADMIN_SCRIPT );
                }

                if ( wp_style_is( self::ADMIN_STYLE, 'registered' ) ) {
                        wp_enqueue_style( self::ADMIN_STYLE );
                }
        }

        /**
         * Enqueue the frontend island loader (called from render callbacks when
         * an island-bearing block renders — PHASE_02+).
         *
         * @return void
         */
        public function enqueue_islands(): void {
                if ( wp_script_is( self::ISLAND_LOADER, 'registered' ) ) {
                        wp_enqueue_script( self::ISLAND_LOADER );
                }
        }
}
