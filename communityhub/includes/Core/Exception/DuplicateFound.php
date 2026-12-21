<?php
/**
 * CommunityHub — Duplicate found exception.
 *
 * Thrown when a write would violate a unique constraint that maps to a
 * business rule (already following, already friends, pending request exists).
 * Mapped by REST controllers to `communityhub_duplicate` (409)
 * (REST_API_SPECIFICATION.md §2).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core\Exception;

defined( 'ABSPATH' ) || exit;

final class DuplicateFound extends CommunityHubException {

	/**
	 * Constructor.
	 *
	 * @param string $message Optional exception message.
	 */
	public function __construct( string $message = '' ) {
		parent::__construct( '' !== $message ? $message : __( 'That record already exists.', 'communityhub' ) );
	}

	/**
	 * The REST error code.
	 *
	 * @return string
	 */
	public function error_code(): string {
		return 'communityhub_duplicate';
	}

	/**
	 * The HTTP status.
	 *
	 * @return int
	 */
	public function http_status(): int {
		return 409;
	}
}
