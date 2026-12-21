<?php
/**
 * CommunityHub — Suspended account exception.
 *
 * Thrown when an authentication or participation action targets a suspended
 * account (PHASE_15 sets the flag; the gate is enforced everywhere it
 * matters). Maps to `communityhub_auth_suspended` (403) in the
 * REST_API_SPECIFICATION.md §2 catalog.
 *
 * @package CommunityHub
 */

namespace CommunityHub\Users;

use CommunityHub\Core\Exception\CommunityHubException;

defined( 'ABSPATH' ) || exit;

final class SuspendedAccount extends CommunityHubException {

        /**
         * The REST error code.
         *
         * @return string
         */
        public function error_code(): string {
                return 'communityhub_auth_suspended';
        }

        /**
         * The HTTP status.
         *
         * @return int
         */
        public function http_status(): int {
                return 403;
        }
}