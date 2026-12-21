<?php
/**
 * PHPStan bootstrap: canonical plugin constants so static analysis resolves
 * them without loading WordPress (TECHNICAL_ARCHITECTURE.md §9 naming).
 *
 * @package CommunityHub
 */

if ( ! defined( 'COMMUNITYHUB_VERSION' ) ) {
	define( 'COMMUNITYHUB_VERSION', '1.0.0-alpha.1' );
}
if ( ! defined( 'COMMUNITYHUB_PLUGIN_FILE' ) ) {
	define( 'COMMUNITYHUB_PLUGIN_FILE', __FILE__ );
}
if ( ! defined( 'COMMUNITYHUB_PLUGIN_DIR' ) ) {
	define( 'COMMUNITYHUB_PLUGIN_DIR', __DIR__ . '/../' );
}
if ( ! defined( 'COMMUNITYHUB_PLUGIN_URL' ) ) {
	define( 'COMMUNITYHUB_PLUGIN_URL', '' );
}
if ( ! defined( 'COMMUNITYHUB_DB_VERSION' ) ) {
	define( 'COMMUNITYHUB_DB_VERSION', '1.0.0' );
}
if ( ! defined( 'COMMUNITYHUB_MIN_PHP' ) ) {
	define( 'COMMUNITYHUB_MIN_PHP', '8.2' );
}
if ( ! defined( 'COMMUNITYHUB_MIN_WP' ) ) {
	define( 'COMMUNITYHUB_MIN_WP', '6.5' );
}
