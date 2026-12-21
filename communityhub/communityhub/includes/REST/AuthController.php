<?php
/**
 * CommunityHub — Auth REST controller.
 *
 * Guest-facing authentication routes under `communityhub/v1`
 * (REST_API_SPECIFICATION.md §4.1): POST /auth/register, POST
 * /auth/verify-email, POST /auth/lost-password, POST /auth/reset-password.
 * Every route defines a permission_callback (invariant 4). Guests submit
 * with the `wp_rest` nonce exposed via window.CommunityHub.nonce. Errors map
 * to the §2 catalog through the typed service exceptions.
 *
 * @package CommunityHub
 */

namespace CommunityHub\REST;

use CommunityHub\Users\AuthService;
use CommunityHub\Users\VerificationService;

defined( 'ABSPATH' ) || exit;

final class AuthController extends BaseController {

        /**
         * The auth service.
         *
         * @var AuthService
         */
        private AuthService $auth;

        /**
         * The verification service.
         *
         * @var VerificationService
         */
        private VerificationService $verification;

        /**
         * Constructor.
         *
         * @param AuthService         $auth         The auth service.
         * @param VerificationService $verification The verification service.
         * @param Policy              $policy       The authorization policy (base).
         * @param RateLimiter         $rate_limiter The rate limiter (base).
         */
        public function __construct(
                AuthService $auth,
                VerificationService $verification,
                \CommunityHub\Security\Policy $policy,
                \CommunityHub\Security\RateLimiter $rate_limiter
        ) {
                $this->auth         = $auth;
                $this->verification = $verification;

                parent::__construct( $policy, $rate_limiter );
        }

        /**
         * Register the auth routes (called on rest_api_init).
         *
         * @return void
         */
        public function register_routes(): void {
                /*
                 * Guest permission: routes are public; abuse is bounded by the
                 * honeypot, the time-trap and the rate limits enforced inside
                 * the services (SECURITY_GUIDELINES.md §2). Logged-in callers
                 * are rejected for register (accounts belong to guests).
                 */
                $guest = static fn() => true;

                $this->register_route(
                        '/auth/register',
                        array(
                                array(
                                        'methods'             => 'POST',
                                        'callback'            => fn( $request ) => $this->handle(
                                                fn() => $this->register( $request )
                                        ),
                                        'permission_callback' => $guest,
                                        'args'                => array(
                                                'username' => array(
                                                        'type'              => 'string',
                                                        'required'          => true,
                                                        'sanitize_callback' => 'sanitize_user',
                                                ),
                                                'email' => array(
                                                        'type'              => 'string',
                                                        'required'          => true,
                                                        'sanitize_callback' => 'sanitize_email',
                                                ),
                                                'password' => array(
                                                        'type'              => 'string',
                                                        'required'          => true,
                                                ),
                                                'display_name' => array(
                                                        'type'              => 'string',
                                                        'required'          => false,
                                                        'sanitize_callback' => 'sanitize_text_field',
                                                ),
                                                AuthService::HONEYPOT_FIELD => array(
                                                        'type'              => 'string',
                                                        'required'          => false,
                                                        'sanitize_callback' => 'sanitize_text_field',
                                                ),
                                                AuthService::TIME_TRAP_FIELD => array(
                                                        'type'              => 'string',
                                                        'required'          => false,
                                                        'validate_callback' => static fn( $value ) => is_numeric( $value ) || '' === $value,
                                                ),
                                        ),
                                ),
                        )
                );

                $this->register_route(
                        '/auth/verify-email',
                        array(
                                array(
                                        'methods'             => 'POST',
                                        'callback'            => fn( $request ) => $this->handle(
                                                fn() => $this->verify_email( $request )
                                        ),
                                        'permission_callback' => $guest,
                                        'args'                => array(
                                                'user_id' => array(
                                                        'type'              => 'integer',
                                                        'required'          => true,
                                                        'sanitize_callback' => 'absint',
                                                ),
                                                'token' => array(
                                                        'type'              => 'string',
                                                        'required'          => true,
                                                        'sanitize_callback' => 'sanitize_text_field',
                                                ),
                                        ),
                                ),
                        )
                );

                $this->register_route(
                        '/auth/lost-password',
                        array(
                                array(
                                        'methods'             => 'POST',
                                        'callback'            => $this->rate_limited(
                                                'auth_lostpass_rest',
                                                array(
                                                        'max'    => 10,
                                                        'window' => HOUR_IN_SECONDS,
                                                ),
                                                fn( $request ) => $this->handle(
                                                        fn() => $this->lost_password( $request )
                                                )
                                        ),
                                        'permission_callback' => $guest,
                                        'args'                => array(
                                                'email' => array(
                                                        'type'              => 'string',
                                                        'required'          => true,
                                                        'sanitize_callback' => 'sanitize_email',
                                                ),
                                        ),
                                ),
                        )
                );

                $this->register_route(
                        '/auth/reset-password',
                        array(
                                array(
                                        'methods'             => 'POST',
                                        'callback'            => fn( $request ) => $this->handle(
                                                fn() => $this->reset_password( $request )
                                        ),
                                        'permission_callback' => $guest,
                                        'args'                => array(
                                                'key' => array(
                                                        'type'              => 'string',
                                                        'required'          => true,
                                                        'sanitize_callback' => 'sanitize_text_field',
                                                ),
                                                'login' => array(
                                                        'type'              => 'string',
                                                        'required'          => true,
                                                        'sanitize_callback' => 'sanitize_user',
                                                ),
                                                'password' => array(
                                                        'type'              => 'string',
                                                        'required'          => true,
                                                ),
                                        ),
                                ),
                        )
                );
        }

        /**
         * POST /auth/register handler.
         *
         * @param WP_REST_Request $request The request.
         * @return array<string, mixed>
         */
        private function register( $request ): array {
                $result = $this->auth->register(
                        array(
                                'username'     => (string) $request->get_param( 'username' ),
                                'email'        => (string) $request->get_param( 'email' ),
                                'password'     => (string) $request->get_param( 'password' ),
                                'display_name' => (string) $request->get_param( 'display_name' ),
                                AuthService::HONEYPOT_FIELD   => (string) $request->get_param( AuthService::HONEYPOT_FIELD ),
                                AuthService::TIME_TRAP_FIELD  => (string) $request->get_param( AuthService::TIME_TRAP_FIELD ),
                        )
                );

                return array(
                        'status'                => $result['status'],
                        'message'               => $result['message'],
                        'user_id'               => $result['user_id'],
                        'verification_required' => $result['verification_required'],
                );
        }

        /**
         * POST /auth/verify-email handler.
         *
         * @param WP_REST_Request $request The request.
         * @return array<string, mixed>
         */
        private function verify_email( $request ): array {
                $user_id = (int) $request->get_param( 'user_id' );
                $token   = (string) $request->get_param( 'token' );

                $verified = $this->verification->verify( $user_id, $token );

                return array(
                        'status'  => $verified ? 'verified' : 'failed',
                        'message' => $verified
                                ? __( 'Your email address has been confirmed. You can now sign in.', 'communityhub' )
                                : __( 'This verification link is invalid or has expired. Please request a new one.', 'communityhub' ),
                );
        }

        /**
         * POST /auth/lost-password handler — uniform success regardless of
         * account existence (no enumeration).
         *
         * @param WP_REST_Request $request The request.
         * @return array<string, mixed>
         */
        private function lost_password( $request ): bool {
                $this->auth->request_password_reset( (string) $request->get_param( 'email' ) );

                return array(
                        'status'  => 'ok',
                        'message' => __( 'If an account exists for that address, a password reset email has been sent.', 'communityhub' ),
                );
        }

        /**
         * POST /auth/reset-password handler.
         *
         * @param WP_REST_Request $request The request.
         * @return array<string, mixed>
         */
        private function reset_password( $request ): array {
                $this->auth->apply_password_reset(
                        (string) $request->get_param( 'key' ),
                        (string) $request->get_param( 'login' ),
                        (string) $request->get_param( 'password' )
                );

                return array(
                        'status'  => 'ok',
                        'message' => __( 'Your password has been updated. You can now sign in.', 'communityhub' ),
                );
        }
}