<?php
/**
 * CommunityHub — REST base controller.
 *
 * Route helpers enforcing the invariants of REST_API_SPECIFICATION.md: every
 * route carries a permission_callback (invariant 4), errors map to the
 * `communityhub_{context}_{reason}` catalog (§2), rate-limited routes return
 * `X-RateLimit-Remaining` / `X-RateLimit-Reset` headers and every response
 * is sent `Cache-Control: no-cache` (§6). Controllers validate and shape
 * responses here; business rules stay in services (TECHNICAL_ARCHITECTURE.md
 * §7).
 *
 * @package CommunityHub
 */

namespace CommunityHub\REST;

use CommunityHub\Core\Exception\CommunityHubException;
use CommunityHub\Core\Exception\RateLimited;
use CommunityHub\Core\Exception\ValidationFailed;
use CommunityHub\Core\Plugin;
use CommunityHub\Security\LimitResult;
use CommunityHub\Security\Policy;
use CommunityHub\Security\RateLimiter;

defined( 'ABSPATH' ) || exit;

abstract class BaseController {

	/**
	 * The REST namespace for every CommunityHub route.
	 *
	 * @var string
	 */
	public const NAMESPACE_NAME = 'communityhub/v1';

	/**
	 * The authorization policy (the only sanctioned capability surface).
	 *
	 * @var Policy
	 */
	protected Policy $policy;

	/**
	 * The rate limiter for route middleware.
	 *
	 * @var RateLimiter
	 */
	protected RateLimiter $rate_limiter;

	/**
	 * Constructor.
	 *
	 * @param Policy      $policy      The authorization policy.
	 * @param RateLimiter $rate_limiter The rate limiter.
	 */
	public function __construct( Policy $policy, RateLimiter $rate_limiter ) {
		$this->policy       = $policy;
		$this->rate_limiter = $rate_limiter;
	}

	/**
	 * Register one route with one or more method handlers. Every handler
	 * MUST define a permission_callback (invariant 4) — registration fails
	 * fast otherwise.
	 *
	 * @param string                       $route    Route path (leading slash, relative to the namespace).
	 * @param array<array<string, mixed>>  $handlers One handler array per method group.
	 * @return void
	 */
	protected function register_route( string $route, array $handlers ): void {
		foreach ( $handlers as $handler ) {
			if ( empty( $handler['permission_callback'] ) || ! is_callable( $handler['permission_callback'] ) ) {
				_doing_it_wrong(
					__METHOD__,
					esc_html(
						sprintf(
							/* translators: %s: route path. */
							__( 'Route %s registered without a callable permission_callback (invariant 4).', 'communityhub' ),
							$route
						)
					),
					'1.0.0'
				);
				return;
			}
		}

		register_rest_route( self::NAMESPACE_NAME, $route, $handlers );
	}

	/**
	 * The permission callback for a capability: anonymous requests answer
	 * 401 `communityhub_auth_required`, authenticated-but-denied requests
	 * answer 403 `communityhub_auth_forbidden` (REST_API_SPECIFICATION.md
	 * §2).
	 *
	 * @param string $capability Capability resolved through Policy.
	 * @return callable
	 */
	protected function permission( string $capability ): callable {
		return function () use ( $capability ) {
			if ( ! is_user_logged_in() ) {
				return $this->error(
					'communityhub_auth_required',
					__( 'You must be logged in to perform this action.', 'communityhub' ),
					401
				);
			}

			if ( ! $this->policy->can( $capability ) ) {
				return $this->error(
					'communityhub_auth_forbidden',
					__( 'You are not allowed to perform this action.', 'communityhub' ),
					403
				);
			}

			return true;
		};
	}

	/**
	 * Build a catalog-compliant WP_Error.
	 *
	 * @param string                   $code    Error code (`communityhub_{context}_{reason}`).
	 * @param string                   $message Human-readable message.
	 * @param int                      $status  HTTP status.
	 * @param array<string, mixed>|null $extra  Extra data merged under `data` (e.g. fields).
	 * @return WP_Error
	 */
	protected function error( string $code, string $message, int $status, ?array $extra = null ): WP_Error {
		$data = array( 'status' => $status );

		if ( is_array( $extra ) ) {
			$data = array_merge( $data, $extra );
		}

		return new WP_Error( $code, $message, $data );
	}

	/**
	 * Map a typed service exception to the catalog. Unknown throwables map
	 * to `communityhub_server_error` (500) and are logged when WP_DEBUG is
	 * on (TECHNICAL_ARCHITECTURE.md §16).
	 *
	 * @param \Throwable $e The thrown error.
	 * @return WP_Error
	 */
	protected function to_wp_error( \Throwable $e ): WP_Error {
		if ( $e instanceof ValidationFailed ) {
			return $this->error( $e->error_code(), $e->getMessage(), $e->http_status(), array( 'fields' => $e->fields() ) );
		}

		if ( $e instanceof CommunityHubException ) {
			return $this->error( $e->error_code(), $e->getMessage(), $e->http_status() );
		}

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- WP_DEBUG-gated error handling per TECHNICAL_ARCHITECTURE.md §16.
			error_log(
				sprintf( '[communityhub] unhandled %s: %s', get_class( $e ), $e->getMessage() )
			);
		}

		return $this->error(
			'communityhub_server_error',
			__( 'An unexpected error occurred. Please try again.', 'communityhub' ),
			500
		);
	}

	/**
	 * Run a handler body, mapping typed exceptions to catalog errors.
	 *
	 * @param callable $work Handler body returning the response payload.
	 * @return WP_REST_Response|WP_Error
	 */
	protected function handle( callable $work ) {
		try {
			$response = rest_ensure_response( $work() );

			if ( $response instanceof WP_REST_Response ) {
				$this->no_cache( $response );
			}

			return $response;
		} catch ( \Throwable $e ) {
			return $this->to_wp_error( $e );
		}
	}

	/**
	 * Wrap a handler with rate limiting. The action slug doubles as the
	 * filter suffix: `communityhub/{action}/rate_limit` may override the
	 * default max/window config (SECURITY_GUIDELINES.md §9). Denied requests
	 * answer 429 `communityhub_rate_limited` with the rate limit headers;
	 * allowed responses carry the same headers.
	 *
	 * @param string   $action  Rate limit action slug (e.g. admin_settings).
	 * @param array{max: int, window: int} $config Default max/window pair.
	 * @param callable $handler Handler receiving the request.
	 * @return callable
	 */
	protected function rate_limited( string $action, array $config, callable $handler ): callable {
		return function ( $request ) use ( $action, $config, $handler ) {
			$filtered = apply_filters( "communityhub/{$action}/rate_limit", $config );

			$max    = isset( $filtered['max'] ) && is_numeric( $filtered['max'] ) ? (int) $filtered['max'] : (int) $config['max'];
			$window = isset( $filtered['window'] ) && is_numeric( $filtered['window'] ) ? (int) $filtered['window'] : (int) $config['window'];

			$result = $this->check_rate( $action, $max, $window );

			if ( ! $result->allowed() ) {
				return $this->rate_limited_response( $result );
			}

			$response = $handler( $request );

			if ( $response instanceof WP_REST_Response ) {
				$response->header( 'X-RateLimit-Remaining', (string) $result->remaining() );
				$response->header( 'X-RateLimit-Reset', (string) $result->reset_at() );
			}

			return $response;
		};
	}

	/**
	 * Record one rate limit hit for the current caller (user identifier for
	 * members, salt-hashed IP for guests — TD-008/DB-014).
	 *
	 * @param string $action Rate limit action slug.
	 * @param int    $max    Maximum hits inside the window.
	 * @param int    $window Window length in seconds.
	 * @return LimitResult
	 */
	private function check_rate( string $action, int $max, int $window ): LimitResult {
		$identifier = is_user_logged_in()
			? $this->rate_limiter->identifier_for_user( get_current_user_id() )
			: $this->rate_limiter->identifier_for_ip( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );

		return $this->rate_limiter->check( $identifier, $action, $max, $window );
	}

	/**
	 * The 429 response with the catalog code and the rate limit headers.
	 *
	 * @param LimitResult $result The denied limit result.
	 * @return WP_REST_Response
	 */
	private function rate_limited_response( LimitResult $result ): WP_REST_Response {
		$exception = new RateLimited( $result->reset_at() );

		$response = new WP_REST_Response(
			array(
				'code'    => $exception->error_code(),
				'message' => $exception->getMessage(),
				'data'    => array( 'status' => $exception->http_status() ),
			),
			$exception->http_status()
		);

		$response->header( 'X-RateLimit-Remaining', (string) max( 0, $result->remaining() ) );
		$response->header( 'X-RateLimit-Reset', (string) $result->reset_at() );

		return $this->no_cache( $response );
	}

	/**
	 * Mark a response uncacheable (REST_API_SPECIFICATION.md §6).
	 *
	 * @param WP_REST_Response $response The response.
	 * @return WP_REST_Response
	 */
	protected function no_cache( WP_REST_Response $response ): WP_REST_Response {
		$response->header( 'Cache-Control', 'no-cache' );

		return $response;
	}
}