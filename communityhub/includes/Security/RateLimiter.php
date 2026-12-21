<?php
/**
 * CommunityHub — Rate limiter (TD-008).
 *
 * Fixed-window limiter that is object-cache-first with the durable
 * `wp_communityhub_rate_limits` fallback so limits hold on default installs
 * (no external object cache). Identifiers are `user:{id}` for members and
 * `ip:{salt-hash}` for guests — raw IP addresses are never persisted
 * (TD-008, DB-014, DATABASE_SCHEMA.md §3.20, SECURITY_GUIDELINES.md §9). The
 * 5-minute cron sweeps expired durable windows.
 *
 * Cache-path increments bypass the database (TD-008: "on cache miss
 * reads/creates the durable window row"); a cache flush therefore resumes
 * from the durable row, which may under-count by the number of cache-path
 * hits — a documented, accepted trade-off of the hybrid design.
 *
 * @package CommunityHub
 */

namespace CommunityHub\Security;

defined( 'ABSPATH' ) || exit;

final class RateLimiter {

	/**
	 * The cache group for rate limit counters (TECHNICAL_ARCHITECTURE.md §11).
	 *
	 * @var string
	 */
	private const CACHE_GROUP = 'communityhub';

	/**
	 * The wpdb handle. Table and column names in queries are internal
	 * constants; values are prepared.
	 *
	 * @var \wpdb
	 */
	private \wpdb $db;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $db The wpdb handle.
	 */
	public function __construct( \wpdb $db ) {
		$this->db = $db;
	}

	/**
	 * The prefixed durable table name.
	 *
	 * @return string
	 */
	private function table(): string {
		return $this->db->prefix . 'communityhub_rate_limits';
	}

	/**
	 * The aligned fixed-window start (unix seconds) for a window length.
	 *
	 * @param int $window Window length in seconds.
	 * @return int
	 */
	public function window_start( int $window ): int {
		return (int) ( floor( time() / $window ) * $window );
	}

	/**
	 * The identifier for a user (verbatim, per SECURITY_GUIDELINES.md §9).
	 *
	 * @param int $user_id User id.
	 * @return string
	 */
	public function identifier_for_user( int $user_id ): string {
		return 'user:' . $user_id;
	}

	/**
	 * The salted HMAC identifier for an IP address — the raw IP is never
	 * persisted (DB-014). Result is `ip:` plus 40 hex characters (43 total,
	 * well inside the 120-character column).
	 *
	 * @param string $ip Raw IP address.
	 * @return string
	 */
	public function identifier_for_ip( string $ip ): string {
		return 'ip:' . substr( hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ), 0, 40 );
	}

	/**
	 * The object-cache key for one (identifier, action, window) triple.
	 *
	 * @param string $identifier   Rate limit identifier.
	 * @param string $action       Rate limit action.
	 * @param int    $window_start Aligned window start (unix seconds).
	 * @return string
	 */
	private function cache_key( string $identifier, string $action, int $window_start ): string {
		return 'rate_limit/' . md5( $identifier . '|' . $action . '|' . $window_start );
	}

	/**
	 * Record one hit and evaluate the fixed window. Cache-first: the counter
	 * lives in the object cache; on a cache miss the durable window row is
	 * upserted atomically and seeds the cache (TD-008).
	 *
	 * @param string $identifier Rate limit identifier (user:{id} | ip:{salt-hash}).
	 * @param string $action     Rate limit action slug.
	 * @param int    $max        Maximum hits allowed inside the window.
	 * @param int    $window     Window length in seconds.
	 * @return LimitResult
	 */
	public function check( string $identifier, string $action, int $max, int $window ): LimitResult {
		$window_start = $this->window_start( $window );
		$reset_at     = $window_start + $window;
		$key          = $this->cache_key( $identifier, $action, $window_start );

		$cached = wp_cache_get( $key, self::CACHE_GROUP );
		$hits   = is_int( $cached ) ? $cached + 1 : null;

		if ( null !== $hits ) {
			// Cache path: fast counter, no database round trip.
			wp_cache_set( $key, $hits, self::CACHE_GROUP, max( 60, $reset_at - time() + 60 ) );
		} else {
			// Cache miss: durable upsert (atomic per statement) seeds the cache.
			$hits = $this->durable_increment( $identifier, $action, $window_start );

			wp_cache_set( $key, $hits, self::CACHE_GROUP, max( 60, $reset_at - time() + 60 ) );
		}

		return new LimitResult(
			$hits <= $max,
			$hits,
			max( 0, $max - $hits ),
			$reset_at
		);
	}

	/**
	 * Atomically upsert the durable window row and return the new hit count.
	 *
	 * @param string $identifier   Rate limit identifier.
	 * @param string $action       Rate limit action.
	 * @param int    $window_start Aligned window start (unix seconds).
	 * @return int
	 */
	private function durable_increment( string $identifier, string $action, int $window_start ): int {
		$table   = $this->table();
		$starts  = gmdate( 'Y-m-d H:i:s', $window_start );
		$queried = false;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- built via prepare below; identifiers and values are internal constants or prepared inputs.
		$sql = $this->db->prepare(
			'INSERT INTO %i (identifier, action, window_start, hits) VALUES (%s, %s, %s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1',
			$table,
			$identifier,
			$action,
			$starts
		);

		if ( is_string( $sql ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic upsert on the durable rate limit table; caching the counter row would defeat the fallback.
			$queried = (bool) $this->db->query( $sql );
		}

		if ( ! $queried ) {
			return 1;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-back of the just-upserted row; not cacheable by design.
		$sql = $this->db->prepare(
			'SELECT hits FROM %i WHERE identifier = %s AND action = %s AND window_start = %s',
			$table,
			$identifier,
			$action,
			$starts
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-back of the just-upserted row.
		$hits = $this->db->get_var( is_string( $sql ) ? $sql : '' );

		return null === $hits ? 1 : max( 1, (int) $hits );
	}

	/**
	 * Delete durable rows whose window ended longer than the given threshold
	 * ago. Wired to `communityhub/cron/5min` (SECURITY_GUIDELINES.md §9).
	 * The scan rides the UNIQUE key's trailing window_start column on a table
	 * that only holds recent windows.
	 *
	 * @param int $older_than_seconds Delete rows older than this many seconds.
	 * @return int Number of deleted rows.
	 */
	public function sweep( int $older_than_seconds = 86400 ): int {
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $older_than_seconds );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching -- maintenance DELETE on the durable rate limit table; nothing to cache.
		$sql = $this->db->prepare(
			'DELETE FROM %i WHERE window_start < %s',
			$this->table(),
			$cutoff
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching -- maintenance DELETE; nothing to cache.
		$deleted = $this->db->query( is_string( $sql ) ? $sql : '' );

		return $deleted > 0 ? (int) $deleted : 0;
	}
}
