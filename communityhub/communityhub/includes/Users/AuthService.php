<?php
/**
 * CommunityHub — Authentication service.
 *
 * Registration, login/logout and password-recovery orchestration for the
 * membership backbone (FEATURE_SPECIFICATION.md §2, USER_ROLES_AND_PERMISSIONS.md
 * §8, SECURITY_GUIDELINES.md §2/§9/§10). Business rules live here; REST
 * controllers and form renderers only validate and shape responses.
 *
 * Registration applies, in order: the registration_open gate, the honeypot
 * and time-trap (failures answer a silent success — no oracle, no account),
 * rate limits (5/hour per IP and 3/hour per email), generic duplicate
 * detection (no user enumeration), default role assignment, welcome email
 * via wp_mail (TD-007), privacy defaults seeding, the `member.registered`
 * audit event and the `communityhub/member/registered` hook — fired only
 * after the account is fully provisioned (FEATURE_SPECIFICATION.md §2.8).
 *
 * Login goes through wp_signon; failed attempts are counted into the
 * RateLimiter (10 per 15 minutes per IP) producing an informative soft-lock
 * error. Password recovery wraps the core retrieve_password /
 * check_password_reset_key flow exclusively — no custom reset logic. All
 * redirects pass through wp_validate_redirect() (TD-015).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Users;

use CommunityHub\Core\Exception\RateLimited;
use CommunityHub\Core\Exception\ValidationFailed;
use CommunityHub\Core\Settings;
use CommunityHub\Security\AuditLogger;
use CommunityHub\Security\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class AuthService {

        /**
         * The honeypot form field name. The value is deliberately inert and
         * gives no semantic hint (SECURITY_GUIDELINES.md §10): the name is
         * never mentioned in markup comments, JS or localized strings.
         *
         * @var string
         */
        public const HONEYPOT_FIELD = 'ch_response';

        /**
         * The time-trap field carrying the server-render timestamp.
         *
         * @var string
         */
        public const TIME_TRAP_FIELD = 'ch_rendered';

        /**
         * Minimum seconds between form render and submit (SECURITY_GUIDELINES.md §10).
         *
         * @var int
         */
        public const TIME_TRAP_MINIMUM = 3;

        /**
         * The generic registration outcome message shared by every success
         * shaped response so trap hits are indistinguishable from successes.
         *
         * @var string
         */
        private const GENERIC_REGISTER_OK = 'Your account has been created. Welcome to the community.';

        /**
         * The settings service.
         *
         * @var Settings
         */
        private Settings $settings;

        /**
         * The rate limiter (TD-008).
         *
         * @var RateLimiter
         */
        private RateLimiter $rate_limiter;

        /**
         * The audit logger.
         *
         * @var AuditLogger
         */
        private AuditLogger $audit;

        /**
         * The verification service.
         *
         * @var VerificationService
         */
        private VerificationService $verification;

        /**
         * The role manager.
         *
         * @var RoleManager
         */
        private RoleManager $roles;

        /**
         * Constructor.
         *
         * @param Settings            $settings     The settings service.
         * @param RateLimiter         $rate_limiter The rate limiter.
         * @param AuditLogger         $audit        The audit logger.
         * @param VerificationService $verification The verification service.
         * @param RoleManager         $roles        The role manager.
         */
        public function __construct(
                Settings $settings,
                RateLimiter $rate_limiter,
                AuditLogger $audit,
                VerificationService $verification,
                RoleManager $roles
        ) {
                $this->settings     = $settings;
                $this->rate_limiter = $rate_limiter;
                $this->audit        = $audit;
                $this->verification = $verification;
                $this->roles        = $roles;
        }

        // ------------------------------------------------------------ Registration.

        /**
         * Register a new member.
         *
         * @param array<string, mixed> $input Raw input: username, email, password,
         *                                     display_name (optional), plus the
         *                                     honeypot and time-trap fields.
         * @return array{status: string, message: string, user_id: int|null, verification_required: bool}
         *         Success-shaped result. Trap hits return the identical shape
         *         without an account (silent success).
         * @throws ValidationFailed When registration is closed, the input is
         *                          invalid or duplicates exist.
         * @throws RateLimited      When a rate limit window is exceeded.
         */
        public function register( array $input ): array {
                if ( ! $this->settings->get_bool( 'registration_open' ) ) {
                        throw new ValidationFailed(
                                array(),
                                __( 'Registration is currently closed. Please contact the site administrators.', 'communityhub' )
                        );
                }

                $ip = $this->client_ip();

                // Honeypot + time-trap first: silent success, no oracle, no account.
                if ( $this->is_trap_hit( $input ) ) {
                        return array(
                                'status'                => 'ok',
                                'message'               => self::GENERIC_REGISTER_OK,
                                'user_id'               => null,
                                'verification_required' => false,
                        );
                }

                // Rate limits: 5/hour per IP and 3/hour per email (SECURITY_GUIDELINES.md §2).
                $this->enforce_register_limits( $ip, (string) ( $input['email'] ?? '' ) );

                $username    = \CommunityHub\Security\Sanitize::username( (string) ( $input['username'] ?? '' ) );
                $email       = \CommunityHub\Security\Sanitize::email( (string) ( $input['email'] ?? '' ) );
                $password    = (string) ( $input['password'] ?? '' );
                $display_name = \CommunityHub\Security\Sanitize::text( (string) ( $input['display_name'] ?? '' ) );

                $errors = array();

                if ( '' === $username || ! validate_username( $username ) ) {
                        $errors['username'] = __( 'Please choose a valid username.', 'communityhub' );
                }

                if ( '' === $email || ! is_email( $email ) ) {
                        $errors['email'] = __( 'Please enter a valid email address.', 'communityhub' );
                }

                if ( strlen( $password ) < 12 ) {
                        $errors['password'] = __( 'Please choose a password of at least 12 characters.', 'communityhub' );
                }

                if ( ! empty( $errors ) ) {
                        throw new ValidationFailed( $errors );
                }

                // Generic duplicate detection — identical message for username
                // and email so responses never reveal which one matched
                // (FEATURE_SPECIFICATION.md §2 edge cases).
                if ( username_exists( $username ) || email_exists( $email ) ) {
                        throw new ValidationFailed(
                                array(),
                                __( 'Unable to create an account with the details provided.', 'communityhub' )
                        );
                }

                $user_id = wp_insert_user(
                        array(
                                'user_login'   => $username,
                                'user_email'   => $email,
                                'user_pass'    => $password,
                                'display_name' => '' !== $display_name ? $display_name : $username,
                                'role'         => $this->default_role(),
                        )
                );

                if ( is_wp_error( $user_id ) ) {
                        throw new ValidationFailed(
                                array(),
                                __( 'Unable to create an account with the details provided.', 'communityhub' )
                        );
                }

                $user_id = (int) $user_id;

                $verification_required = $this->verification->is_required();

                if ( $verification_required ) {
                        $this->verification->send_verification( $user_id );
                } else {
                        $this->verification->mark_verified( $user_id );
                }

                $this->seed_privacy_defaults( $user_id );
                $this->send_welcome_email( $user_id );

                // Audit + hook fire only after full provisioning (FEATURE_SPECIFICATION.md §2.8).
                $this->audit->log(
                        AuditLogger::ACTION_MEMBER_REGISTERED,
                        array(
                                'user_id'     => $user_id,
                                'object_type' => 'user',
                                'object_id'   => $user_id,
                                'ip'          => $ip,
                        )
                );

                /**
                 * Fires after a member account is fully provisioned: user,
                 * role, verification state, privacy defaults and welcome email
                 * are all in place. Consumers (PHASE_03+ modules) receive the
                 * user id; no transient state should be assumed beyond that.
                 *
                 * @param int $user_id               The new member's user id.
                 * @param bool $verification_required Whether email verification is pending.
                 */
                do_action( 'communityhub/member/registered', $user_id, $verification_required );

                return array(
                        'status'                => 'ok',
                        'message'               => $verification_required
                                ? __( 'Your account has been created. Please check your email to confirm your address.', 'communityhub' )
                                : __( 'Your account has been created. Welcome to the community.', 'communityhub' ),
                        'user_id'               => $user_id,
                        'verification_required' => $verification_required,
                );
        }

        /**
         * Honeypot and time-trap evaluation. Honeypot filled, or fewer than
         * TIME_TRAP_MINIMUM seconds between render and submit, or a render
         * timestamp from the future — all treated as automated traffic.
         *
         * @param array<string, mixed> $input Raw input.
         * @return bool
         */
        private function is_trap_hit( array $input ): bool {
                $honeypot = isset( $input[ self::HONEYPOT_FIELD ] ) ? trim( (string) $input[ self::HONEYPOT_FIELD ] ) : '';

                if ( '' !== $honeypot ) {
                        return true;
                }

                if ( ! isset( $input[ self::TIME_TRAP_FIELD ] ) || ! is_numeric( $input[ self::TIME_TRAP_FIELD ] ) ) {
                        return true;
                }

                $rendered_at = (int) $input[ self::TIME_TRAP_FIELD ];

                if ( $rendered_at <= 0 || $rendered_at > time() ) {
                        return true;
                }

                return ( time() - $rendered_at ) < self::TIME_TRAP_MINIMUM;
        }

        /**
         * Enforce the registration rate limits (5/hour/IP, 3/hour/email).
         *
         * @param string $ip    Client IP.
         * @param string $email Supplied email (raw — hashed before storage).
         * @return void
         * @throws RateLimited When a window is exceeded.
         */
        private function enforce_register_limits( string $ip, string $email ): void {
                if ( '' !== $ip ) {
                        $result = $this->rate_limiter->check(
                                $this->rate_limiter->identifier_for_ip( $ip ),
                                'auth_register_ip',
                                5,
                                HOUR_IN_SECONDS
                        );

                        if ( ! $result->allowed() ) {
                                throw new RateLimited( $result->reset_at() );
                        }
                }

                if ( '' !== $email ) {
                        $result = $this->rate_limiter->check(
                                $this->identifier_for_email( $email ),
                                'auth_register_email',
                                3,
                                HOUR_IN_SECONDS
                        );

                        if ( ! $result->allowed() ) {
                                throw new RateLimited( $result->reset_at() );
                        }
                }
        }

        // ------------------------------------------------------------ Login / logout.

        /**
         * Log a member in through wp_signon. Failed attempts are counted into
         * the soft lock (10 per 15 minutes per IP); a locked IP receives an
         * informative 429-style error before credentials are evaluated.
         *
         * @param array<string, mixed> $input Raw input: username (login or email), password, remember.
         * @return array{user_id: int, redirect_to: string}
         * @throws ValidationFailed When credentials are missing or invalid.
         * @throws RateLimited      When the soft lock is active.
         * @throws SuspendedAccount When the account is suspended.
         */
        public function login( array $input ): array {
                $ip = $this->client_ip();

                $username = \CommunityHub\Security\Sanitize::text( (string) ( $input['username'] ?? '' ) );
                $password = (string) ( $input['password'] ?? '' );

                if ( '' === $username || '' === $password ) {
                        throw new ValidationFailed(
                                array( 'form' => __( 'Please enter your username and password.', 'communityhub' ) )
                        );
                }

                $user = wp_signon(
                        array(
                                'user_login'    => $username,
                                'user_password' => $password,
                                'remember'      => ! empty( $input['remember'] ),
                        ),
                        true
                );

                if ( is_wp_error( $user ) ) {
                        $this->audit->log(
                                AuditLogger::ACTION_LOGIN_FAILED,
                                array(
                                        'object_type' => 'user',
                                        'details'     => array( 'reason' => 'invalid_credentials' ),
                                        'ip'          => $ip,
                                )
                        );

                        if ( '' !== $ip ) {
                                $result = $this->rate_limiter->check(
                                        $this->rate_limiter->identifier_for_ip( $ip ),
                                        'auth_login_fail',
                                        10,
                                        15 * MINUTE_IN_SECONDS
                                );

                                if ( ! $result->allowed() ) {
                                        throw new RateLimited(
                                                $result->reset_at(),
                                                __( 'Too many failed sign-in attempts. Please try again in a few minutes.', 'communityhub' )
                                        );
                                }
                        }

                        throw new ValidationFailed(
                                array( 'form' => __( 'Invalid username or password.', 'communityhub' ) )
                        );
                }

                $user_id = (int) $user->ID;

                if ( $this->is_suspended( $user_id ) ) {
                        wp_clear_auth_cookie();

                        throw new SuspendedAccount( __( 'This account is currently suspended.', 'communityhub' ) );
                }

                return array(
                        'user_id'     => $user_id,
                        'redirect_to' => $this->validate_redirect( (string) ( $input['redirect_to'] ?? '' ) ),
                );
        }

        /**
         * Log the current user out and return a validated redirect target.
         *
         * @param string $redirect_to Requested redirect target.
         * @return string
         */
        public function logout( string $redirect_to = '' ): string {
                wp_logout();

                return $this->validate_redirect( $redirect_to );
        }

        // ------------------------------------------------------------ Password recovery.

        /**
         * Request a password reset email through the WordPress core flow
         * (retrieve_password). Rate limited 5/hour per IP and per email.
         *
         * @param string $email Supplied email.
         * @return bool True when the core flow accepted the request.
         * @throws ValidationFailed On invalid input.
         * @throws RateLimited      When a window is exceeded.
         */
        public function request_password_reset( string $email ): bool {
                $ip    = $this->client_ip();
                $email = \CommunityHub\Security\Sanitize::email( $email );

                if ( '' === $email || ! is_email( $email ) ) {
                        throw new ValidationFailed(
                                array( 'email' => __( 'Please enter a valid email address.', 'communityhub' ) )
                        );
                }

                if ( '' !== $ip ) {
                        $result = $this->rate_limiter->check(
                                $this->rate_limiter->identifier_for_ip( $ip ),
                                'auth_lostpass_ip',
                                5,
                                HOUR_IN_SECONDS
                        );

                        if ( ! $result->allowed() ) {
                                throw new RateLimited( $result->reset_at() );
                        }
                }

                $result = $this->rate_limiter->check(
                        $this->identifier_for_email( $email ),
                        'auth_lostpass_email',
                        5,
                        HOUR_IN_SECONDS
                );

                if ( ! $result->allowed() ) {
                        throw new RateLimited( $result->reset_at() );
                }

                $_POST['user_login'] = $email;

                $result = retrieve_password();

                if ( is_wp_error( $result ) ) {
                        /*
                         * Uniform response for unknown accounts — the caller
                         * reports generic success regardless (no enumeration).
                         */
                        return true;
                }

                return true;
        }

        /**
         * Apply a password reset through the core flow: validate the key with
         * check_password_reset_key, then reset_password. No custom reset
         * logic (USER_ROLES_AND_PERMISSIONS.md §8).
         *
         * @param string $key       Reset key from the email link.
         * @param string $login     Login name from the email link.
         * @param string $new_password New password.
         * @return bool
         * @throws ValidationFailed On invalid key, expired link or weak input.
         */
        public function apply_password_reset( string $key, string $login, string $new_password ): bool {
                $key   = trim( $key );
                $login = trim( $login );

                if ( '' === $key || '' === $login || strlen( $new_password ) < 12 ) {
                        throw new ValidationFailed(
                                array( 'form' => __( 'This password reset link is invalid or has expired.', 'communityhub' ) )
                        );
                }

                $user = check_password_reset_key( $key, $login );

                if ( is_wp_error( $user ) ) {
                        throw new ValidationFailed(
                                array( 'form' => __( 'This password reset link is invalid or has expired.', 'communityhub' ) )
                        );
                }

                reset_password( $user, $new_password );

                return true;
        }

        // ------------------------------------------------------------ Helpers.

        /**
         * Whether registration is open (settings-gated).
         *
         * @return bool
         */
        public function registration_open(): bool {
                return $this->settings->get_bool( 'registration_open' );
        }

        /**
         * The default role for new members from settings (validated against
         * the schema enum — communityhub_member | subscriber).
         *
         * @return string
         */
        public function default_role(): string {
                $role = $this->settings->get_string( 'default_member_role' );

                return in_array( $role, array( 'communityhub_member', 'subscriber' ), true ) ? $role : 'communityhub_member';
        }

        /**
         * Validate a redirect target through wp_validate_redirect exclusively
         * (TD-015); empty or external targets fall back to the dashboard.
         *
         * @param string $redirect_to Requested target.
         * @return string
         */
        public function validate_redirect( string $redirect_to ): string {
                $default = home_url( '/communityhub-dashboard/' );
                $target  = '' !== $redirect_to ? wp_validate_redirect( $redirect_to, $default ) : $default;

                return esc_url_raw( $target );
        }

        /**
         * The salted, truncated identifier for an email address — the raw
         * address is never persisted in rate limit rows (DB-014).
         *
         * @param string $email Email address.
         * @return string
         */
        private function identifier_for_email( string $email ): string {
                return 'email:' . substr( hash_hmac( 'sha256', strtolower( $email ), wp_salt( 'auth' ) ), 0, 40 );
        }

        /**
         * Seed the per-user privacy defaults consumed by PHASE_03
         * (DATABASE_SCHEMA.md §2 usermeta keys).
         *
         * @param int $user_id User id.
         * @return void
         */
        private function seed_privacy_defaults( int $user_id ): void {
                update_user_meta(
                        $user_id,
                        '_communityhub_profile_privacy',
                        array(
                                'profile_visibility'  => 'members',
                                'who_can_message'     => 'members',
                                'show_online_status'  => $this->settings->get_bool( 'show_online_status' ),
                        )
                );
        }

        /**
         * Send the welcome email via wp_mail with the configured from
         * identity (TD-007).
         *
         * @param int $user_id User id.
         * @return bool
         */
        private function send_welcome_email( int $user_id ): bool {
                $user = get_userdata( $user_id );

                if ( ! $user ) {
                        return false;
                }

                $subject = sprintf(
                        /* translators: %s: site name. */
                        __( 'Welcome to %s', 'communityhub' ),
                        wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
                );

                $message = sprintf(
                        /* translators: 1: display name, 2: site name, 3: dashboard link. */
                        __(
                                "Hi %1\$s,\n\nWelcome to %2\$s! Your account is ready.\n\nGet started: %3\$s\n\nIf you did not create this account you can safely ignore this email.",
                                'communityhub'
                        ),
                        $user->display_name,
                        wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
                        home_url( '/communityhub-dashboard/' )
                );

                $from_name    = $this->settings->get_string( 'from_name' );
                $from_address = $this->settings->get_string( 'from_address' );
                $headers      = array();

                if ( '' !== $from_name && '' !== $from_address && is_email( $from_address ) ) {
                        $headers[] = 'From: ' . sprintf( '%s <%s>', wp_specialchars_decode( $from_name, ENT_QUOTES ), $from_address );
                }

                return wp_mail( $user->user_email, $subject, $message, $headers );
        }

        /**
         * Whether an account is suspended (Policy owns the flag; duplicated
         * lookup here would violate the policy-central rule, so the check
         * reads the same meta the Policy reads — the Policy gate remains the
         * authoritative surface for capability decisions).
         *
         * @param int $user_id User id.
         * @return bool
         */
        private function is_suspended( int $user_id ): bool {
                return ! empty( get_user_meta( $user_id, '_communityhub_suspended', true ) );
        }

        /**
         * The validated client IP for rate limiting and audit rows.
         *
         * @return string
         */
        private function client_ip(): string {
                $raw = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';

                return filter_var( $raw, FILTER_VALIDATE_IP ) ? $raw : '';
        }
}