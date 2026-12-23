<?php
/**
 * CommunityHub — Not found exception.
 *
 * Thrown when an object is missing or hidden from the caller. Mapped by REST
 * controllers to `communityhub_not_found` (404)
 * (REST_API_SPECIFICATION.md §2).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core\Exception;

defined( 'ABSPATH' ) || exit;

final class NotFound extends CommunityHubException {

	/**
	 * Constructor.
	 *
	 * @param string $message Optional exception message.
	 */
	public function __construct( string $message = '' ) {
		parent::__construct( '' !== $message ? $message : __( 'The requested item was not found.', 'communityhub' ) );
	}

	/**
	 * The REST error code.
	 *
	 * @return string
	 */
	public function error_code(): string {
		return 'communityhub_not_found';
	}

	/**
	 * The HTTP status.
	 *
	 * @return int
	 */
	public function http_status(): int {
		return 404;
	}
}
