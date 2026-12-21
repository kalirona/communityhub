<?php
/**
 * CommunityHub — Email verification service.
 *
 * Optional account email verification (FEATURE_SPECIFICATION.md §2.6,
 * SECURITY_GUIDELINES.md §2): a 24-hour, single-use token is generated per
 * user; only a SHA-256 hash of the token is persisted in the
 * `_communityhub_email_token` usermeta key together with its expiry, so a
 * database leak never exposes live tokens. Comparison uses hash_equals and
 * expiry is enforced server-side (the token value is never trusted from the
 * client beyond transport). A verified account is flagged in
 * `_communityhub_email_verified`; while the `email_verification_required`
 * setting is on, unverified members lack `communityhub_participate` (gate in
 * Policy).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Users;

use CommunityHub\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class VerificationService {

        /**
         * Usermeta key holding the hashed token + expiry. Value shape:
         * array{hash: string, expires: int}. The plaintext token is never
         * stored (SECURITY_GUIDELINES.md §2).
         *
         * @var string
         */
        public const META_TOKEN = '_communityhub_email_token';

        /**
         * Usermeta key holding the verified flag (int 1 once verified).
         *
         * @var string
         */
        public const META_VERIFIED = '_communityhub_email_verified';

        /**
         * Token lifetime in seconds (24 hours, server-side enforced).
         *
         * @var int
         */
        public const TOKEN_TTL = 86400;

        /**
         * The settings service (from_name/from_address, feature flag).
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
         * Whether verification is currently enforced by the site settings.
         *
         * @return bool
         */
        public function is_required(): bool {
                return $this->settings->get_bool( 'email_verification_required' );
        }

        /**
         * Whether a user has a verified email address. Accounts created while
         * verification was off are treated as verified (the gate only applies
         * to accounts that actually hold a pending token requirement — the
         * flag is set true on provisioning when verification is off).
         *
         * @param int $user_id User id.
         * @return bool
         */
        public function is_verified( int $user_id ): bool {
                if ( $user_id <= 0 ) {
                        return false;
                }

                return 1 === (int) get_user_meta( $user_id, self::META_VERIFIED, true );
        }

        /**
         * Mark a user verified without a token (used when the setting is off
         * at provisioning time, and for re-sending flows that skip verification).
         *
         * @param int $user_id User id.
         * @return void
         */
        public function mark_verified( int $user_id ): void {
                update_user_meta( $user_id, self::META_VERIFIED, 1 );
        }

        /**
         * Generate a token, persist its hash with a 24-hour expiry and email
         * the verification link. Returns the plaintext token so the caller
         * (registration flow) can build the link — the plaintext value exists
         * only in memory and in the email body, never at rest.
         *
         * @param int $user_id User id.
         * @return bool True when the token was stored and the email accepted for delivery.
         */
        public function send_verification( int $user_id ): bool {
                $user = get_userdata( $user_id );

                if ( ! $user ) {
                        return false;
                }

                $token = wp_generate_password( 48, false, false );
                $hash  = $this->hash_token( $token, $user_id );

                update_user_meta(
                        $user_id,
                        self::META_TOKEN,
                        array(
                                'hash'    => $hash,
                                'expires' => time() + self::TOKEN_TTL,
                        )
                );

                $verify_url = add_query_arg(
                        array(
                                'communityhub_verify' => absint( $user_id ),
                                'communityhub_token'  => rawurlencode( $token ),
                        ),
                        home_url( '/communityhub/verify/' )
                );

                $subject = sprintf(
                        /* translators: %s: site name. */
                        __( 'Confirm your email address on %s', 'communityhub' ),
                        wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
                );

                $message = sprintf(
                        /* translators: 1: user display name, 2: site name, 3: verification link. */
                        __(
                                "Hi %1\$s,\n\nWelcome to %2\$s. Please confirm your email address to unlock community participation:\n\n%3\$s\n\nThis link expires in 24 hours and can be used once. If you did not create this account you can safely ignore this email.",
                                'communityhub'
                        ),
                        $user->display_name,
                        wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
                        $verify_url
                );

                return $this->send_email( $user->user_email, $subject, $message );
        }

        /**
         * Consume a verification token: single use, hash_equals comparison,
         * server-side expiry check. On success the token meta is deleted and
         * the verified flag is set.
         *
         * @param int    $user_id User id from the verification link.
         * @param string $token   Plaintext token from the verification link.
         * @return bool True when the token was valid and consumed.
         */
        public function verify( int $user_id, string $token ): bool {
                if ( $user_id <= 0 || '' === $token ) {
                        return false;
                }

                $stored = get_user_meta( $user_id, self::META_TOKEN, true );

                if ( ! is_array( $stored ) || empty( $stored['hash'] ) || empty( $stored['expires'] ) ) {
                        return false;
                }

                // Single use: consume the row before any other check so a
                // token cannot be replayed even between the checks below.
                delete_user_meta( $user_id, self::META_TOKEN );

                if ( (int) $stored['expires'] < time() ) {
                        return false;
                }

                if ( ! hash_equals( (string) $stored['hash'], $this->hash_token( $token, $user_id ) ) ) {
                        return false;
                }

                $this->mark_verified( $user_id );

                return true;
        }

        /**
         * The salted hash for a token — user id is mixed into the salt so the
         * same token text cannot verify a different account.
         *
         * @param string $token   Plaintext token.
         * @param int    $user_id User id the token belongs to.
         * @return string
         */
        private function hash_token( string $token, int $user_id ): string {
                return hash( 'sha256', $user_id . '|' . $token . '|' . wp_salt( 'nonce' ) );
        }

        /**
         * Send a transactional email through wp_mail with the configured
         * from_name/from_address (TD-007). Failures return false and are
         * logged by wp_mail itself; no secrets are included in emails.
         *
         * @param string $to      Recipient email.
         * @param string $subject Subject.
         * @param string $message Body.
         * @return bool
         */
        private function send_email( string $to, string $subject, string $message ): bool {
                $from_name    = $this->settings->get_string( 'from_name' );
                $from_address = $this->settings->get_string( 'from_address' );
                $headers      = array();

                if ( '' !== $from_name && '' !== $from_address && is_email( $from_address ) ) {
                        $headers[] = 'From: ' . sprintf( '%s <%s>', wp_specialchars_decode( $from_name, ENT_QUOTES ), $from_address );
                }

                return wp_mail( $to, $subject, $message, $headers );
        }
}