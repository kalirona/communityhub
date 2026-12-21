<?php
/**
 * CommunityHub — Environment compatibility checks.
 *
 * Centralizes version-dependent behavior (TECHNICAL_ARCHITECTURE.md §20/§21):
 * runtime floors, environment type and block-theme detection. Used by the
 * bootstrap gate, the Kernel and later phases' block-API differences.
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core;

defined( 'ABSPATH' ) || exit;

final class Compatibility {

	/**
	 * Whether PHP meets the plugin floor (COMMUNITYHUB_MIN_PHP).
	 *
	 * @return bool
	 */
	public static function php_ok(): bool {
		return version_compare( PHP_VERSION, COMMUNITYHUB_MIN_PHP, '>=' );
	}

	/**
	 * Whether WordPress meets the plugin floor (COMMUNITYHUB_MIN_WP).
	 *
	 * @return bool
	 */
	public static function wp_ok(): bool {
		return version_compare( get_bloginfo( 'version' ), COMMUNITYHUB_MIN_WP, '>=' );
	}

	/**
	 * Whether both runtime floors are met.
	 *
	 * @return bool
	 */
	public static function floors_ok(): bool {
		return self::php_ok() && self::wp_ok();
	}

	/**
	 * The current WordPress environment type (wp_get_environment_type).
	 *
	 * Falls back to 'production' on unexpected WordPress builds without the
	 * function, keeping behavior conservative.
	 *
	 * @return string One of local|development|staging|production.
	 */
	public static function environment(): string {
		if ( ! function_exists( 'wp_get_environment_type' ) ) {
			return 'production';
		}

		$environment = wp_get_environment_type();

		return is_string( $environment ) && '' !== $environment ? $environment : 'production';
	}

	/**
	 * Whether the active theme is a block (FSE) theme.
	 *
	 * @return bool
	 */
	public static function is_block_theme(): bool {
		return function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
	}
}
