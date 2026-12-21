<?php
/**
 * CommunityHub — Centralized sanitization helpers.
 *
 * Implements the SECURITY_GUIDELINES.md §4 input validation and
 * sanitization matrix as static, side-effect-free helpers. Controllers use
 * these for anything the REST arg schema cannot express; reading raw
 * superglobals outside controllers and processors remains forbidden
 * (architecture invariant 2).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Security;

defined( 'ABSPATH' ) || exit;

final class Sanitize {

	/**
	 * Plain text fields.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function text( $value ): string {
		return sanitize_text_field( (string) $value );
	}

	/**
	 * Long text (bios, notes).
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function textarea( $value ): string {
		return sanitize_textarea_field( (string) $value );
	}

	/**
	 * Rich text (activity, topics, replies) with the plugin allowed set.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function rich( $value ): string {
		return wp_kses_post( (string) $value );
	}

	/**
	 * Usernames (strict mode).
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function username( $value ): string {
		return sanitize_user( (string) $value, true );
	}

	/**
	 * Email addresses: sanitized and format-verified; empty when invalid.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function email( $value ): string {
		$email = sanitize_email( (string) $value );

		return is_email( $email ) ? $email : '';
	}

	/**
	 * URLs (previews, online_url, social fields): raw-escaped with an http(s)
	 * scheme allow-list; empty when the scheme is not allowed.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function url( $value ): string {
		$url = esc_url_raw( (string) $value, array( 'http', 'https' ) );

		return '' === $url ? '' : $url;
	}

	/**
	 * Integer ids, counts, limits.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	public static function int( $value ): int {
		return absint( $value );
	}

	/**
	 * Boolean values (checkboxes, toggles).
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	public static function bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			$normalized = strtolower( trim( $value ) );

			return in_array( $normalized, array( '1', 'true', 'on', 'yes' ), true );
		}

		return 1 === (int) $value;
	}

	/**
	 * Enum values: match against a registry whitelist, fall back to the
	 * default otherwise.
	 *
	 * @param mixed        $value   Raw value.
	 * @param list<string> $allowed Allowed values.
	 * @param string       $default Fallback value.
	 * @return string
	 */
	public static function enum( $value, array $allowed, string $default ): string {
		$normalized = (string) $value;

		return in_array( $normalized, $allowed, true ) ? $normalized : $default;
	}

	/**
	 * String lists (attachments, types[]): array check then per-item
	 * sanitizer, reindexed.
	 *
	 * @param mixed         $value  Raw value.
	 * @param callable|null $item   Optional per-item sanitizer (default text()).
	 * @return list<string>
	 */
	public static function string_list( $value, ?callable $item = null ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$sanitizer = $item ?? static function ( $raw ): string {
			return sanitize_text_field( (string) $raw );
		};

		$clean = array_map( $sanitizer, $value );
		$clean = array_filter( $clean, static function ( $raw ): bool {
			return '' !== $raw && null !== $raw;
		} );

		return array_values( array_map( 'strval', $clean ) );
	}

	/**
	 * JSON payloads (attachments, details): schema-validated per payload type
	 * upstream, re-encoded here. Accepts arrays or JSON strings; empty string
	 * when nothing valid remains.
	 *
	 * @param mixed $value Raw value (array or JSON string).
	 * @return string JSON, or '' when the input holds no valid structure.
	 */
	public static function json_array( $value ): string {
		if ( is_string( $value ) && '' !== $value ) {
			$decoded = json_decode( $value, true );

			$value = is_array( $decoded ) ? $decoded : array();
		}

		if ( ! is_array( $value ) ) {
			return '';
		}

		$encoded = wp_json_encode( $value );

		return is_string( $encoded ) ? $encoded : '';
	}

	/**
	 * Search terms: text-sanitized with a length cap before LIKE-escaping.
	 *
	 * @param mixed $value     Raw value.
	 * @param int   $max_chars Length cap (default 100).
	 * @return string
	 */
	public static function search_term( $value, int $max_chars = 100 ): string {
		$term = sanitize_text_field( (string) $value );

		return mb_substr( $term, 0, $max_chars );
	}
}
