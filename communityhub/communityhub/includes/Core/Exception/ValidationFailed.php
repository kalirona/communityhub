<?php
/**
 * CommunityHub — Validation failed exception.
 *
 * Thrown when input violates the schema or business rules. Carries a
 * field-level error map surfaced by REST controllers as
 * `communityhub_validation_failed` (400) with `data.fields`
 * (REST_API_SPECIFICATION.md §2).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core\Exception;

defined( 'ABSPATH' ) || exit;

final class ValidationFailed extends CommunityHubException {

	/**
	 * Field name => human-readable error message.
	 *
	 * @var array<string, string>
	 */
	private array $fields;

	/**
	 * Constructor.
	 *
	 * @param array<string, string> $fields  Field => message map.
	 * @param string                $message Optional exception message.
	 */
	public function __construct( array $fields = array(), string $message = '' ) {
		$this->fields = $fields;

		parent::__construct( '' !== $message ? $message : __( 'One or more values are invalid.', 'communityhub' ) );
	}

	/**
	 * The REST error code.
	 *
	 * @return string
	 */
	public function error_code(): string {
		return 'communityhub_validation_failed';
	}

	/**
	 * The HTTP status.
	 *
	 * @return int
	 */
	public function http_status(): int {
		return 400;
	}

	/**
	 * The field => message error map.
	 *
	 * @return array<string, string>
	 */
	public function fields(): array {
		return $this->fields;
	}
}
