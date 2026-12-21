<?php
/**
 * CommunityHub — Class autoloader.
 *
 * Maps the CommunityHub\\ namespace to the includes/ directory without
 * Composer at runtime (AD-002): CommunityHub\\{Module}\\{Class} resolves to
 * includes/{Module}/{Class}.php, one class per file.
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core;

defined( 'ABSPATH' ) || exit;

final class Autoloader {

	/**
	 * Whether the SPL autoloader has already been registered.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/**
	 * Register the SPL autoloader. Idempotent.
	 *
	 * @return void
	 */
	public static function register() {
		if ( self::$registered ) {
			return;
		}

		spl_autoload_register( array( self::class, 'load' ) );
		self::$registered = true;
	}

	/**
	 * Resolve a CommunityHub\\ class name to its file and include it.
	 *
	 * Files are required once; classes outside the plugin namespace are
	 * ignored so other autoloaders keep working.
	 *
	 * @param string $class_name Fully qualified class name.
	 * @return void
	 */
	public static function load( $class_name ) {
		if ( 0 !== strpos( $class_name, 'CommunityHub\\\\' ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( 'CommunityHub\\\\' ) );
		$file     = COMMUNITYHUB_PLUGIN_DIR . 'includes/' . str_replace( '\\\\', '/', $relative ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
}
