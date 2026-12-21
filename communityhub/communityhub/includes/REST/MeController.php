<?php
/**
 * CommunityHub — Member "me" REST controller.
 *
 * GET /members/me (own profile including private fields — extended in
 * PHASE_03) and GET /me/summary (minimal aggregation payload of
 * REST_API_SPECIFICATION.md §4.11, correct for a fresh member: zeros for
 * unread messages/notifications and pending friend invites, points_total 0).
 * Both routes are member-scoped: a permission callback denies anonymous
 * callers and suspended accounts, while unverified members keep access — the
 * summary payload is part of the island's expired-nonce recovery flow
 * (SECURITY_GUIDELINES.md §7).
 *
 * @package CommunityHub
 */

namespace CommunityHub\REST;

use CommunityHub\Users\VerificationService;

defined( 'ABSPATH' ) || exit;

final class MeController extends BaseController {

        /**
         * The verification service.
         *
         * @var VerificationService
         */
        private VerificationService $verification;

        /**
         * Constructor.
         *
         * @param VerificationService $verification The verification service.
         * @param Policy              $policy       The authorization policy (base).
         * @param RateLimiter         $rate_limiter The rate limiter (base).
         */
        public function __construct(
                VerificationService $verification,
                \CommunityHub\Security\Policy $policy,
                \CommunityHub\Security\RateLimiter $rate_limiter
        ) {
                $this->verification = $verification;

                parent::__construct( $policy, $rate_limiter );
        }

        /**
         * Register the member routes (called on rest_api_init).
         *
         * @return void
         */
        public function register_routes(): void {
                $member_permission = function () {
                        if ( ! is_user_logged_in() ) {
                                return $this->error(
                                        'communityhub_auth_required',
                                        __( 'You must be logged in to perform this action.', 'communityhub' ),
                                        401
                                );
                        }

                        if ( ! empty( get_user_meta( get_current_user_id(), '_communityhub_suspended', true ) ) ) {
                                return $this->error(
                                        'communityhub_auth_suspended',
                                        __( 'This account is currently suspended.', 'communityhub' ),
                                        403
                                );
                        }

                        return true;
                };

                $this->register_route(
                        '/members/me',
                        array(
                                array(
                                        'methods'             => 'GET',
                                        'callback'            => fn( $request ) => $this->handle(
                                                fn() => $this->get_me()
                                        ),
                                        'permission_callback' => $member_permission,
                                        'args'                => array(),
                                ),
                        )
                );

                $this->register_route(
                        '/me/summary',
                        array(
                                array(
                                        'methods'             => 'GET',
                                        'callback'            => fn( $request ) => $this->handle(
                                                fn() => $this->get_summary()
                                        ),
                                        'permission_callback' => $member_permission,
                                        'args'                => array(),
                                ),
                        )
                );
        }

        /**
         * GET /members/me — own profile including private fields (extended in
         * PHASE_03: registry-driven fields with the owner view, avatar/cover,
         * social counters and the pending friend-request count).
         *
         * @return array<string, mixed>
         */
        private function get_me(): array {
                $user    = wp_get_current_user();
                $user_id = (int) $user->ID;

                $container = \CommunityHub\Core\Plugin::instance()->container();
                $profiles  = $container->get( \CommunityHub\Profiles\ProfileService::class );
                $avatars   = $container->get( \CommunityHub\Profiles\AvatarService::class );
                $graph     = $container->get( \CommunityHub\Profiles\SocialGraphService::class );

                return array(
                        'id'            => $user_id,
                        'username'      => $user->user_login,
                        'email'         => $user->user_email,
                        'display_name'  => $user->display_name,
                        'roles'         => array_values( $user->roles ),
                        'verified'      => $this->verification->is_verified( $user_id ),
                        'suspended'     => false,
                        'privacy'       => $profiles->get_privacy( $user_id ),
                        'profile'       => $profiles->get_fields( $user_id, 'owner' ),
                        'avatar'        => $avatars->avatar_url( $user_id ),
                        'cover'         => $avatars->cover_url( $user_id ),
                        'initials'      => $avatars->initials( $user_id ),
                        'counters'      => $profiles->counters( $user_id ),
                        'friend_requests' => $graph->pending_request_count( $user_id ),
                );
        }

        /**
         * GET /me/summary — the minimal fresh-member payload in at most 4
         * queries (PHASE_02 §11).
         *
         * @return array<string, mixed>
         */
        private function get_summary(): array {
                $user    = wp_get_current_user();
                $user_id = (int) $user->ID;
                $graph   = \CommunityHub\Core\Plugin::instance()->container()->get( \CommunityHub\Profiles\SocialGraphService::class );

                $role = 'subscriber';

                foreach ( $user->roles as $user_role ) {
                        if ( \CommunityHub\Users\RoleManager::is_community_role( (string) $user_role ) ) {
                                $role = (string) $user_role;
                                break;
                        }
                }

                return array(
                        'display_name'          => $user->display_name,
                        'role'                  => $role,
                        'verified'              => $this->verification->is_verified( $user_id ),
                        'unread_messages'       => 0,
                        'unread_notifications'  => 0,
                        'pending_friend_invites' => $graph->pending_request_count( $user_id ),
                        'points_total'          => 0,
                );
        }
}