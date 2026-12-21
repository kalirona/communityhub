<?php
/**
 * CommunityHub — Role manager.
 *
 * Installs and upgrade-syncs the three CommunityHub roles with the exact
 * capability grants of USER_ROLES_AND_PERMISSIONS.md §1–§2. The grants are
 * derived from the single source of truth — Policy::registry() — so the
 * capability registry and the role objects can never drift apart. Roles are
 * created on plugin activation (UsersModule::activate()) and re-synced on
 * every plugin upgrade (missing capabilities are added idempotently; no
 * capability is ever removed here to avoid stripping custom grants).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Users;

use CommunityHub\Security\Policy;

defined( 'ABSPATH' ) || exit;

final class RoleManager {

        /**
         * The custom roles in dependency order (member first, manager last).
         *
         * @var list<string>
         */
        public const ROLES = array( 'communityhub_member', 'communityhub_moderator', 'communityhub_community_manager' );

        /**
         * Base capabilities every CommunityHub role carries (USER_ROLES_AND_PERMISSIONS.md §1).
         *
         * @var list<string>
         */
        private const BASE_CAPS = array( 'read' );

        /**
         * Human-readable display names per role.
         *
         * @var array<string, string>
         */
        private const DISPLAY_NAMES = array(
                'communityhub_member'            => 'Community Member',
                'communityhub_moderator'         => 'Community Moderator',
                'communityhub_community_manager' => 'Community Manager',
        );

        /**
         * Install the three roles. Idempotent: existing roles are re-synced
         * through upgrade_sync() instead of being recreated.
         *
         * @return void
         */
        public function install(): void {
                foreach ( self::ROLES as $role_name ) {
                        if ( null === get_role( $role_name ) ) {
                                add_role(
                                        $role_name,
                                        self::DISPLAY_NAMES[ $role_name ],
                                        $this->capabilities_for( $role_name )
                                );
                        }
                }

                $this->upgrade_sync();
        }

        /**
         * Idempotent upgrade sync: every registry capability granted to a
         * role by the Policy registry is present on the role; missing caps are
         * added. Never removes capabilities (custom grants are preserved).
         *
         * @return void
         */
        public function upgrade_sync(): void {
                foreach ( self::ROLES as $role_name ) {
                        $role = get_role( $role_name );

                        if ( null === $role ) {
                                continue;
                        }

                        foreach ( $this->capabilities_for( $role_name ) as $capability ) {
                                if ( empty( $role->capabilities[ $capability ] ) ) {
                                        $role->add_cap( $capability );
                                }
                        }
                }

                // Administrators receive every registry grant aimed at them explicitly.
                foreach ( Policy::registry() as $capability => $roles ) {
                        if ( ! in_array( 'administrator', $roles, true ) ) {
                                continue;
                        }

                        $admin = get_role( 'administrator' );

                        if ( null !== $admin && empty( $admin->capabilities[ $capability ] ) ) {
                                $admin->add_cap( $capability );
                        }
                }
        }

        /**
         * Remove the three custom roles (uninstall path only —
         * DATABASE_MIGRATIONS.md §8 step 6).
         *
         * @return void
         */
        public static function uninstall(): void {
                foreach ( self::ROLES as $role_name ) {
                        remove_role( $role_name );
                }
        }

        /**
         * Whether a role name is one of the CommunityHub roles.
         *
         * @param string $role_name Role name.
         * @return bool
         */
        public static function is_community_role( string $role_name ): bool {
                return in_array( $role_name, self::ROLES, true );
        }

        /**
         * The capability set for one role: base caps plus every registry
         * grant aimed at that role (Policy::registry() is the single source
         * of truth).
         *
         * @param string $role_name Role name.
         * @return list<string>
         */
        private function capabilities_for( string $role_name ): array {
                $capabilities = self::BASE_CAPS;

                foreach ( Policy::registry() as $capability => $roles ) {
                        if ( Policy::registry_grants( $capability, $role_name ) ) {
                                $capabilities[] = $capability;
                        }
                }

                return array_values( array_unique( $capabilities ) );
        }
}