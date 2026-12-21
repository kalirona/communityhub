<?php
/**
 * CommunityHub — Rate limit result.
 *
 * Immutable value object returned by RateLimiter::check() carrying the
 * enforcement decision plus the data controllers need for the
 * `X-RateLimit-Remaining` / `X-RateLimit-Reset` headers
 * (REST_API_SPECIFICATION.md §2, SECURITY_GUIDELINES.md §9).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Security;

defined( 'ABSPATH' ) || exit;

final class LimitResult {

	/**
	 * Whether the action is allowed within the window.
	 *
	 * @var bool
	 */
	private bool $allowed;

	/**
	 * Hits recorded inside the current window (including this one).
	 *
	 * @var int
	 */
	private int $hits;

	/**
	 * Requests still allowed inside the current window (never negative).
	 *
	 * @var int
	 */
	private int $remaining;

	/**
	 * Unix timestamp at which the window resets.
	 *
	 * @var int
	 */
	private int $reset_at;

	/**
	 * Constructor.
	 *
	 * @param bool $allowed   Whether the action is allowed.
	 * @param int  $hits      Hits inside the window (including this one).
	 * @param int  $remaining Requests still allowed (never negative).
	 * @param int  $reset_at  Unix timestamp of the window reset.
	 */
	public function __construct( bool $allowed, int $hits, int $remaining, int $reset_at ) {
		$this->allowed   = $allowed;
		$this->hits      = $hits;
		$this->remaining = $remaining;
		$this->reset_at  = $reset_at;
	}

	/**
	 * Whether the action is allowed within the window.
	 *
	 * @return bool
	 */
	public function allowed(): bool {
		return $this->allowed;
	}

	/**
	 * Hits recorded inside the current window (including this one).
	 *
	 * @return int
	 */
	public function hits(): int {
		return $this->hits;
	}

	/**
	 * Requests still allowed inside the current window (never negative).
	 *
	 * @return int
	 */
	public function remaining(): int {
		return $this->remaining;
	}

	/**
	 * Unix timestamp at which the window resets.
	 *
	 * @return int
	 */
	public function reset_at(): int {
		return $this->reset_at;
	}

	/**
	 * Seconds until the window resets (never negative).
	 *
	 * @return int
	 */
	public function retry_after(): int {
		return max( 0, $this->reset_at - time() );
	}
}
