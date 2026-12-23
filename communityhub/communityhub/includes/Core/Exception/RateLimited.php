<?php
/**
 * CommunityHub — Rate limited exception.
 *
 * Thrown when a RateLimiter window is exhausted. Mapped by REST controllers
 * to `communityhub_rate_limited` (429) with `X-RateLimit-Remaining` and
 * `X-RateLimit-Reset` headers (REST_API_SPECIFICATION.md §2,
 * SECURITY_GUIDELINES.md §9).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core\Exception;

defined( 'ABSPATH' ) || exit;

final class RateLimited extends CommunityHubException {

	/**
	 * Unix timestamp at which the current window resets.
	 *
	 * @var int
	 */
	private int $reset_at;

	/**
	 * Constructor.
	 *
	 * @param int    $reset_at Unix timestamp of the window reset.
	 * @param string $message  Optional exception message.
	 */
	public function __construct( int $reset_at = 0, string $message = '' ) {
		$this->reset_at = $reset_at;

		parent::__construct( '' !== $message ? $message : __( 'Too many requests. Please slow down and try again later.', 'communityhub' ) );
	}

	/**
	 * The REST error code.
	 *
	 * @return string
	 */
	public function error_code(): string {
		return 'communityhub_rate_limited';
	}

	/**
	 * The HTTP status.
	 *
	 * @return int
	 */
	public function http_status(): int {
		return 429;
	}

	/**
	 * Unix timestamp at which the current window resets.
	 *
	 * @return int
	 */
	public function reset_at(): int {
		return $this->reset_at;
	}
}
