<?php
/**
 * CommunityHub — Authorization policy service.
 *
 * Centralizes every authorization decision (TECHNICAL_ARCHITECTURE.md §7,
 * USER_ROLES_AND_PERMISSIONS.md §2/§9, CODING_STANDARDS.md §1.3): raw
 * `current_user_can()` calls appear ONLY inside this class — controllers,
 * render callbacks and services call Policy methods. The capability
 * registry mirrors USER_ROLES_AND_PERMISSIONS.md §2; group-scoped permission
 * logic arrives with PHASE_09 and object-level methods fill in per module
 * phase (each carries a conservative default until then).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Security;

use CommunityHub\Core\Settings;
use CommunityHub\Users\VerificationService;

defined( 'ABSPATH' ) || exit;

final class Policy {

        /**
         * The capability registry: capability => roles granted. Roles are synced
         * by sync_capabilities() on activation and on plugin upgrade; the three
         * community roles themselves are created by the RoleManager (PHASE_02)
         * which re-runs this sync.
         *
         * @var array<string, list<string>>
         */
        private const CAPABILITIES = array(
                'communityhub_participate'        => array( 'communityhub_member', 'communityhub_moderator', 'communityhub_community_manager', 'administrator' ),
                'communityhub_moderate'           => array( 'communityhub_moderator', 'communityhub_community_manager', 'administrator' ),
                'communityhub_view_reports'       => array( 'communityhub_moderator', 'communityhub_community_manager', 'administrator' ),
                'communityhub_manage_groups'      => array( 'communityhub_community_manager', 'administrator' ),
                'communityhub_manage_forums'      => array( 'communityhub_community_manager', 'administrator' ),
                'communityhub_manage_events'      => array( 'communityhub_community_manager', 'administrator' ),
                'communityhub_manage_gamification' => array( 'communityhub_community_manager', 'administrator' ),
                'communityhub_manage_settings'    => array( 'administrator' ),
                'communityhub_view_audit_log'     => array( 'communityhub_community_manager', 'administrator' ),
                'communityhub_manage_privacy'     => array( 'administrator' ),
        );

        /**
         * The user meta flag marking a suspended account (set by PHASE_15
         * moderation; checked defensively by every policy method).
         *
         * @var string
         */
        private const SUSPENDED_META = '_communityhub_suspended';

        /**
         * The settings service (edit window, module toggles).
         *
         * @var Settings
         */
        private Settings $settings;

        /**
         * Constructor.
         *
         * @param Settings $settings The settings service.
         */
        public function __construct( Settings $settings ) {
                $this->settings = $settings;
        }

        /**
         * Grant every registry capability to its roles. Idempotent and cheap:
         * roles already carrying the capability are skipped (no writes on
         * re-runs). The three custom roles arrive in PHASE_02 — get_role() simply
         * returns null for them until then and the sync is repeated by the
         * RoleManager.
         *
         * @return void
         */
        public function sync_capabilities(): void {
                foreach ( self::CAPABILITIES as $capability => $roles ) {
                        foreach ( $roles as $role_name ) {
                                $role = get_role( $role_name );

                                if ( null === $role || ! empty( $role->capabilities[ $capability ] ) ) {
                                        continue;
                                }

                                $role->add_cap( $capability );
                        }
                }
        }

        /**
         * Whether the capability registry grants the capability to a role.
         *
         * @param string $capability Capability name.
         * @param string $role_name  Role name.
         * @return bool
         */
        public static function registry_grants( string $capability, string $role_name ): bool {
                $roles = self::CAPABILITIES[ $capability ] ?? array();

                return in_array( $role_name, $roles, true );
        }

        /**
         * The full capability registry (introspection for tests and tooling).
         *
         * @return array<string, list<string>>
         */
        public static function registry(): array {
                return self::CAPABILITIES;
        }

        /**
         * Whether the current user holds a CommunityHub capability. This is the
         * ONLY place a raw current_user_cap style check may appear
         * (CODING_STANDARDS.md §1.3 — review-blocking rule).
         *
         * Two setting-gated gates run before the capability map: suspended
         * accounts are denied everything, and while `email_verification_required`
         * is on, unverified members are denied `communityhub_participate`
         * (PHASE_02 §2; the verification flag lives in usermeta).
         *
         * @param string $capability Capability name.
         * @return bool
         */
        public function can( string $capability ): bool {
                $user_id = get_current_user_id();

                if ( $user_id > 0 && $this->is_suspended( $user_id ) ) {
                        return false;
                }

                if ( 'communityhub_participate' === $capability
                        && $user_id > 0
                        && $this->settings->get_bool( 'email_verification_required' )
                        && 1 !== (int) get_user_meta( $user_id, VerificationService::META_VERIFIED, true ) ) {
                        return false;
                }

                return current_user_can( $capability );
        }

        /**
         * Whether the user account is suspended (PHASE_15 sets the flag; every
         * policy method treats suspended members as read-only).
         *
         * @param int $user_id User id.
         * @return bool
         */
        public function is_suspended( int $user_id ): bool {
                return ! empty( get_user_meta( $user_id, self::SUSPENDED_META, true ) );
        }

        /**
         * Whether the current user may view a member profile — the single
         * decision point of USER_ROLES_AND_PERMISSIONS.md §9. Implements the §5
         * privacy matrix (guest/member/moderator/administrator x
         * public/members/private) plus the §6 block effects (mutual invisibility;
         * mute never hides profiles) and the PHASE_02 suspension gate:
         *
         * - The owner always sees their own profile; suspended owners are
         *   read-only everywhere, so a suspended viewer is denied targets other
         *   than themselves.
         * - Missing targets are denied.
         * - Administrators bypass private-profile denial (§12.8 of PHASE_03).
         * - `public` is viewable by everybody, `members` only by logged-in
         *   viewers, `private` only by the owner and administrators.
         * - A block in either direction denies the view (§6).
         *
         * @param int $target_id Profile owner user id.
         * @return bool
         */
        public function can_view_profile( int $target_id ): bool {
                if ( 0 === $target_id || ! get_userdata( $target_id ) ) {
                        return false;
                }

                if ( $this->is_suspended( $target_id ) ) {
                        return false;
                }

                $viewer_id = get_current_user_id();

                if ( $viewer_id > 0 && $viewer_id !== $target_id && $this->is_suspended( $viewer_id ) ) {
                        return false;
                }

                if ( $viewer_id === $target_id ) {
                        return true;
                }

                if ( $this->is_community_admin( $viewer_id ) ) {
                        return true;
                }

                $visibility = $this->profile_visibility( $target_id );

                if ( 'public' === $visibility ) {
                        // Blocks still hide even public profiles (§6 mutual invisibility).
                        return $viewer_id <= 0 || ! $this->graph()->blocked_between( $viewer_id, $target_id );
                }

                if ( 'members' === $visibility ) {
                        return $viewer_id > 0 && ! $this->graph()->blocked_between( $viewer_id, $target_id );
                }

                // private: owner (handled above) and administrators only.
                return false;
        }

        /**
         * The effective profile visibility of a target, read from the scalar
         * mirror meta with the `members` schema default (ProfileService keeps
         * the array meta and the mirror in sync).
         *
         * @param int $target_id Profile owner user id.
         * @return string One of public|members|private.
         */
        private function profile_visibility( int $target_id ): string {
                $visibility = (string) get_user_meta( $target_id, '_communityhub_profile_visibility', true );

                return in_array( $visibility, array( 'public', 'members', 'private' ), true ) ? $visibility : 'members';
        }

        /**
         * The social graph service, resolved lazily at call time: Policy is
         * constructed by the Security module while Profiles registers later; by
         * the time a Policy decision runs, every module factory exists.
         *
         * @return \CommunityHub\Profiles\SocialGraphService
         */
        private function graph(): \CommunityHub\Profiles\SocialGraphService {
                /**
                 * Filters the social graph service used for block evaluation — test
                 * doubles and headless contexts may swap it.
                 *
                 * @param \CommunityHub\Profiles\SocialGraphService|null $graph Null until the container resolves it.
                 */
                $graph = apply_filters( 'communityhub/policy/graph_service', null );

                if ( $graph instanceof \CommunityHub\Profiles\SocialGraphService ) {
                        return $graph;
                }

                return \CommunityHub\Core\Plugin::instance()->container()->get( \CommunityHub\Profiles\SocialGraphService::class );
        }

        /**
         * Whether the current user may view an activity item. Conservative
         * default until PHASE_04 implements visibility + group + block rules:
         * public items are readable, own items always, everything else denied.
         *
         * @param array<string, mixed> $activity Activity row (visibility, user_id keys).
         * @return bool
         */
        public function can_view_activity( array $activity ): bool {
                $visibility = isset( $activity['visibility'] ) ? (string) $activity['visibility'] : 'public';
                $owner_id   = isset( $activity['user_id'] ) ? (int) $activity['user_id'] : 0;

                if ( 'public' === $visibility ) {
                        return true;
                }

                return $owner_id === get_current_user_id();
        }

        /**
         * Whether the current user may edit an activity item: ownership inside
         * the edit window plus participation rights. Moderation-side edits land
         * in PHASE_04/PHASE_15.
         *
         * @param array<string, mixed> $activity Activity row (user_id, created_at keys).
         * @return bool
         */
        public function can_edit_activity( array $activity ): bool {
                $owner_id = isset( $activity['user_id'] ) ? (int) $activity['user_id'] : 0;

                if ( $owner_id !== get_current_user_id() || ! $this->can( 'communityhub_participate' ) ) {
                        return false;
                }

                if ( $this->is_suspended( $owner_id ) ) {
                        return false;
                }

                $window  = $this->settings->get_int( 'edit_window_minutes' );
                $created = isset( $activity['created_at'] ) ? (string) $activity['created_at'] : '';
                $parsed  = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $created, new \DateTimeZone( 'UTC' ) );

                if ( false === $parsed || 0 === $window ) {
                        return false;
                }

                return ( time() - $parsed->getTimestamp() ) <= $window * MINUTE_IN_SECONDS;
        }

        /**
         * Whether the current user may delete an activity item: owners (within
         * or outside the edit window) or moderators.
         *
         * @param array<string, mixed> $activity Activity row (user_id key).
         * @return bool
         */
        public function can_delete_activity( array $activity ): bool {
                $owner_id = isset( $activity['user_id'] ) ? (int) $activity['user_id'] : 0;

                if ( $owner_id === get_current_user_id() && $this->can( 'communityhub_participate' ) ) {
                        return ! $this->is_suspended( $owner_id );
                }

                return $this->can( 'communityhub_moderate' );
        }

        /**
         * Whether the current user may post inside a group. Conservative default
         * until PHASE_09 implements the §4 algorithm: denied.
         *
         * @param int $group_id Group post id.
         * @return bool
         */
        public function can_post_in_group( int $group_id ): bool {
                unset( $group_id );

                return false;
        }

        /**
         * Group-scoped permission check. Conservative default until PHASE_09
         * implements the §4 table: denied.
         *
         * @param int    $group_id Group post id.
         * @param string $action   Group action slug.
         * @return bool
         */
        public function group_permission( int $group_id, string $action ): bool {
                unset( $group_id, $action );

                return false;
        }

        /**
         * Whether the current user may message a recipient. Conservative default
         * until PHASE_11 implements privacy + block/mute rules: participants may
         * message existing, non-suspended members while the module is enabled.
         *
         * @param int $recipient_id Recipient user id.
         * @return bool
         */
        public function can_message( int $recipient_id ): bool {
                if ( ! $this->can( 'communityhub_participate' ) ) {
                        return false;
                }

                if ( ! $this->settings->get_bool( 'enable_privatemsg' ) ) {
                        return false;
                }

                if ( 0 === $recipient_id || $recipient_id === get_current_user_id() ) {
                        return false;
                }

                return false !== get_userdata( $recipient_id ) && ! $this->is_suspended( $recipient_id );
        }

        /**
         * Whether a member may appear in the directory for the current viewer —
         * the single decision point of USER_ROLES_AND_PERMISSIONS.md §9. The
         * directory slice is stricter than the profile view: private profiles
         * are excluded for everybody (§5), members visibility is hidden from
         * guests, suspended accounts never list, and blocked pairs are mutually
         * invisible (§6).
         *
         * @param int $target_id Member user id.
         * @return bool
         */
        public function can_view_member_in_directory( int $target_id ): bool {
                if ( 0 === $target_id || ! get_userdata( $target_id ) ) {
                        return false;
                }

                if ( $this->is_suspended( $target_id ) ) {
                        return false;
                }

                $viewer_id = get_current_user_id();

                if ( $viewer_id === $target_id ) {
                        return true;
                }

                $visibility = $this->profile_visibility( $target_id );

                if ( 'private' === $visibility ) {
                        return false;
                }

                if ( 'members' === $visibility && $viewer_id <= 0 && ! $this->is_community_admin( $viewer_id ) ) {
                        return false;
                }

                if ( $viewer_id > 0 && $this->graph()->blocked_between( $viewer_id, $target_id ) ) {
                        return false;
                }

                return true;
        }

        /**
         * Whether a user id belongs to an administrator. Raw capability checks
         * for arbitrary user ids live here (inside Policy) to keep the
         * CODING_STANDARDS.md §1.3 rule intact: callers never call
         * user_can()/current_user_can() directly.
         *
         * @param int $user_id User id.
         * @return bool
         */
        public function is_community_admin( int $user_id ): bool {
                if ( $user_id <= 0 ) {
                        return false;
                }

                return user_can( $user_id, 'manage_options' );
        }

        /**
         * Whether the current user may moderate a specific object. Conservative
         * default until PHASE_15: the moderate capability decides.
         *
         * @param string $object_type Object type slug.
         * @param int    $object_id   Object id.
         * @return bool
         */
        public function can_moderate_object( string $object_type, int $object_id ): bool {
                unset( $object_type, $object_id );

                return $this->can( 'communityhub_moderate' );
        }

        /**
         * Whether the current user may report an object. Conservative default
         * until PHASE_15 (visible + not self): participants may report.
         *
         * @param string $object_type Object type slug.
         * @param int    $object_id   Object id.
         * @return bool
         */
        public function can_report( string $object_type, int $object_id ): bool {
                unset( $object_type, $object_id );

                return $this->can( 'communityhub_participate' );
        }
}
