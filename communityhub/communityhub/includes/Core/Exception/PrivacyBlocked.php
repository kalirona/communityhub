<?php
/**
 * CommunityHub — Privacy blocked exception.
 *
 * Thrown when a target's privacy settings (or a block) deny the action.
 * Mapped by REST controllers to `communityhub_privacy_blocked` (403)
 * (REST_API_SPECIFICATION.md §2).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core\Exception;

defined( 'ABSPATH' ) || exit;

final class PrivacyBlocked extends CommunityHubException {

	/**
	 * Constructor.
	 *
	 * @param string $message Optional exception message.
	 */
	public function __construct( string $message = '' ) {
		parent::__construct( '' !== $message ? $message : __( 'This member\'s privacy settings do not allow that.', 'communityhub' ) );
	}

	/**
	 * The REST error code.
	 *
	 * @return string
	 */
	public function error_code(): string {
		return 'communityhub_privacy_blocked';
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
