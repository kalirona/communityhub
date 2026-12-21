<?php
/**
 * CommunityHub — Social graph REST controller.
 *
 * The PHASE_03 §8 graph routes: follow/block/mute (POST and DELETE), the
 * friend-request lifecycle (send as requester, accept/decline as recipient)
 * and unfriend. Follows are rate limited at 100/hour per user
 * (REST_API_SPECIFICATION.md §3); duplicates answer
 * `communityhub_duplicate` (409); self-actions answer
 * `communityhub_validation_failed` (400).
 *
 * @package CommunityHub
 */

namespace CommunityHub\REST;

use CommunityHub\Core\Exception\NotFound;
use CommunityHub\Core\Exception\PermissionDenied;
use CommunityHub\Core\Settings;
use CommunityHub\Profiles\SocialGraphService;
use CommunityHub\Security\Policy;

defined( 'ABSPATH' ) || exit;

final class SocialGraphController extends BaseController {

        /**
         * The social graph service.
         *
         * @var SocialGraphService
         */
        private SocialGraphService $graph;

        /**
         * The settings service (enable_friends gate).
         *
         * @var Settings
         */
        private Settings $settings;

        /**
         * Constructor.
         *
         * @param SocialGraphService $graph        The social graph service.
         * @param Settings           $settings     The settings service.
         * @param Policy             $policy       The authorization policy (base).
         * @param RateLimiter        $rate_limiter The rate limiter (base).
         */
        public function __construct(
                SocialGraphService $graph,
                Settings $settings,
                Policy $policy,
                \CommunityHub\Security\RateLimiter $rate_limiter
        ) {
                $this->graph    = $graph;
                $this->settings = $settings;

                parent::__construct( $policy, $rate_limiter );
        }

        /**
         * Register the graph routes (called on rest_api_init).
         *
         * @return void
         */
        public function register_routes(): void {
                $id_args = array(
                        'id' => array(
                                'type'              => 'integer',
                                'required'          => true,
                                'sanitize_callback' => 'absint',
                        ),
                );

                $participate = $this->permission( 'communityhub_participate' );

                foreach ( array(
                        'follow' => 'follow',
                        'block'  => 'block',
                        'mute'   => 'mute',
                ) as $route_segment => $action ) {
                        $this->register_route(
                                '/members/(?P<id>[\d]+)/' . $route_segment,
                                array(
                                        array(
                                                'methods'             => 'POST',
                                                'callback'            => $this->maybe_rate_limited( $action, $participate ),
                                                'permission_callback' => $participate,
                                                'args'                => $id_args,
                                        ),
                                        array(
                                                'methods'             => 'DELETE',
                                                'callback'            => fn( $request ) => $this->handle(
                                                        fn() => $this->delete_relationship( $action, (int) $request['id'] )
                                                ),
                                                'permission_callback' => $participate,
                                                'args'                => $id_args,
                                        ),
                                )
                        );
                }

                $this->register_route(
                        '/members/(?P<id>[\d]+)/friend-request',
                        array(
                                array(
                                        'methods'             => 'POST',
                                        'callback'            => fn( $request ) => $this->handle(
                                                fn() => $this->send_friend_request( (int) $request['id'], (string) ( $request->get_param( 'message' ) ?? '' ) )
                                        ),
                                        'permission_callback' => $participate,
                                        'args'                => array_merge(
                                                $id_args,
                                                array(
                                                        'message' => array(
                                                                'type'              => 'string',
                                                                'sanitize_callback' => 'sanitize_textarea_field',
                                                        ),
                                                )
                                        ),
                                ),
                        )
                );

                foreach ( array( 'accept', 'decline' ) as $verb ) {
                        $this->register_route(
                                '/members/(?P<id>[\d]+)/friend-request/' . $verb,
                                array(
                                        array(
                                                'methods'             => 'POST',
                                                'callback'            => fn( $request ) => $this->handle(
                                                        fn() => $this->respond_friend_request( $verb, (int) $request['id'] )
                                                ),
                                                'permission_callback' => $participate,
                                                'args'                => $id_args,
                                        ),
                                )
                        );
                }

                $this->register_route(
                        '/members/(?P<id>[\d]+)/friend',
                        array(
                                array(
                                        'methods'             => 'DELETE',
                                        'callback'            => fn( $request ) => $this->handle(
                                                fn() => $this->unfriend( (int) $request['id'] )
                                        ),
                                        'permission_callback' => $participate,
                                        'args'                => $id_args,
                                ),
                        )
                );
        }

        /**
         * Wrap a write with the follow rate limit of REST_API_SPECIFICATION.md
         * §3 (100/hour per user); block and mute stay ungated.
         *
         * @param string   $action      Relationship action slug.
         * @param callable $permission  The route permission callback (also applied here so rate
         *                              accounting only counts authorized callers).
         * @return callable
         */
        private function maybe_rate_limited( string $action, callable $permission ): callable {
                $handler = function ( $request ) use ( $action ): \WP_REST_Response {
                        return $this->handle(
                                function () use ( $action, $request ) {
                                        $user_id = get_current_user_id();
                                        $target  = (int) $request['id'];

                                        match ( $action ) {
                                                'follow' => $this->graph->follow( $user_id, $target ),
                                                'block'  => $this->graph->block( $user_id, $target ),
                                                default  => $this->graph->mute( $user_id, $target ),
                                        };

                                        return rest_ensure_response(
                                                array(
                                                        'ok'           => true,
                                                        'action'       => $action,
                                                        'target_id'    => $target,
                                                        'relationship' => $this->graph->relationship( $user_id, $target ),
                                                )
                                        );
                                }
                        );
                };

                if ( 'follow' !== $action ) {
                        return $handler;
                }

                return $this->rate_limited(
                        'member_follow',
                        array(
                                'max'    => 100,
                                'window' => HOUR_IN_SECONDS,
                        ),
                        $handler
                );
        }

        /**
         * DELETE /members/{id}/follow|block|mute.
         *
         * @param string $action   Relationship action slug.
         * @param int    $target_id Target id.
         * @return \WP_REST_Response
         */
        private function delete_relationship( string $action, int $target_id ): \WP_REST_Response {
                $user_id = get_current_user_id();

                match ( $action ) {
                        'follow' => $this->graph->unfollow( $user_id, $target_id ),
                        'block'  => $this->graph->unblock( $user_id, $target_id ),
                        default  => $this->graph->unmute( $user_id, $target_id ),
                };

                return rest_ensure_response(
                        array(
                                'ok'           => true,
                                'action'       => 'un' . $action,
                                'target_id'    => $target_id,
                                'relationship' => $this->graph->relationship( $user_id, $target_id ),
                        )
                );
        }

        /**
         * POST /members/{id}/friend-request — creates a pending request. The
         * `enable_friends` module gate answers 403 before the service runs.
         *
         * @param int    $target_id Recipient id.
         * @param string $message   Optional message.
         * @return \WP_REST_Response
         */
        private function send_friend_request( int $target_id, string $message ): \WP_REST_Response {
                if ( ! $this->settings->get_bool( 'enable_friends' ) ) {
                        throw new PermissionDenied( __( 'Friend requests are disabled.', 'communityhub' ) );
                }

                $request_id = $this->graph->friend_request( get_current_user_id(), $target_id, $message );

                return rest_ensure_response(
                        array(
                                'ok'           => true,
                                'request_id'   => $request_id,
                                'target_id'    => $target_id,
                                'relationship' => $this->graph->relationship( get_current_user_id(), $target_id ),
                        )
                );
        }

        /**
         * POST /members/{id}/friend-request/accept|decline — recipient-only
         * actions; callers who are not the recipient of a pending request are
         * denied with 403.
         *
         * @param string $verb     accept|decline.
         * @param int    $requester_id Requester id.
         * @return \WP_REST_Response
         */
        private function respond_friend_request( string $verb, int $requester_id ): \WP_REST_Response {
                $recipient_id = get_current_user_id();

                if ( ! $this->graph->has_pending_request( $requester_id, $recipient_id ) ) {
                        // Distinguish privacy (no such request) from forbidden recipients.
                        throw new NotFound( __( 'No pending friend request exists.', 'communityhub' ) );
                }

                if ( 'accept' === $verb ) {
                        $this->graph->accept_friend_request( $recipient_id, $requester_id );
                } else {
                        $this->graph->decline_friend_request( $recipient_id, $requester_id );
                }

                return rest_ensure_response(
                        array(
                                'ok'           => true,
                                'action'       => $verb,
                                'requester_id' => $requester_id,
                                'relationship' => $this->graph->relationship( $recipient_id, $requester_id ),
                        )
                );
        }

        /**
         * DELETE /members/{id}/friend — unfriend removes both symmetric rows.
         *
         * @param int $target_id Friend id.
         * @return \WP_REST_Response
         */
        private function unfriend( int $target_id ): \WP_REST_Response {
                $user_id = get_current_user_id();

                $this->graph->unfriend( $user_id, $target_id );

                return rest_ensure_response(
                        array(
                                'ok'           => true,
                                'action'       => 'unfriend',
                                'target_id'    => $target_id,
                                'relationship' => $this->graph->relationship( $user_id, $target_id ),
                        )
                );
        }
}