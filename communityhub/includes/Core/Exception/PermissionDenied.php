<?php
/**
 * CommunityHub — Permission denied exception.
 *
 * Thrown when a policy decision denies an authenticated action. Mapped by
 * REST controllers to `communityhub_auth_forbidden` (403)
 * (REST_API_SPECIFICATION.md §2).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core\Exception;

defined( 'ABSPATH' ) || exit;

final class PermissionDenied extends CommunityHubException {

	/**
	 * Constructor.
	 *
	 * @param string $message Optional exception message.
	 */
	public function __construct( string $message = '' ) {
		parent::__construct( '' !== $message ? $message : __( 'You are not allowed to perform this action.', 'communityhub' ) );
	}

	/**
	 * The REST error code.
	 *
	 * @return string
	 */
	public function error_code(): string {
		return 'communityhub_auth_forbidden';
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
