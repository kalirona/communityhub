<?php
/**
 * CommunityHub — Typed exception base.
 *
 * Services throw typed exceptions (TECHNICAL_ARCHITECTURE.md §16); REST
 * controllers map them to the `communityhub_{context}_{reason}` codes of
 * REST_API_SPECIFICATION.md §2 through BaseController::to_wp_error(). Each
 * subclass owns its error code and HTTP status so the mapping is data, not
 * logic.
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core\Exception;

defined( 'ABSPATH' ) || exit;

abstract class CommunityHubException extends \RuntimeException {

	/**
	 * The REST error code (REST_API_SPECIFICATION.md §2 catalog).
	 *
	 * @return string
	 */
	abstract public function error_code(): string;

	/**
	 * The HTTP status the code maps to.
	 *
	 * @return int
	 */
	abstract public function http_status(): int;

	/**
	 * Field-level errors, used by validation failures and surfaced in the
	 * REST error payload under `data.fields`. Empty by default.
	 *
	 * @return array<string, string>
	 */
	public function fields(): array {
		return array();
	}
}
