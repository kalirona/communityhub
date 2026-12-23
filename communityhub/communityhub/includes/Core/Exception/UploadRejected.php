<?php
/**
 * CommunityHub — Upload rejected exception.
 *
 * Thrown by UploadGuard when a file violates the SECURITY_GUIDELINES.md §8
 * rules (type, size, real-MIME, re-encode failure). Mapped by REST
 * controllers to `communityhub_upload_rejected` (400)
 * (REST_API_SPECIFICATION.md §2).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core\Exception;

defined( 'ABSPATH' ) || exit;

final class UploadRejected extends CommunityHubException {

	/**
	 * Constructor.
	 *
	 * @param string $message Optional exception message.
	 */
	public function __construct( string $message = '' ) {
		parent::__construct( '' !== $message ? $message : __( 'The uploaded file was rejected.', 'communityhub' ) );
	}

	/**
	 * The REST error code.
	 *
	 * @return string
	 */
	public function error_code(): string {
		return 'communityhub_upload_rejected';
	}

	/**
	 * The HTTP status.
	 *
	 * @return int
	 */
	public function http_status(): int {
		return 400;
	}
}
