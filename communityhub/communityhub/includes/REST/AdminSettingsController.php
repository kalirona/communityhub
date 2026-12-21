<?php
/**
 * CommunityHub — Admin settings REST controller.
 *
 * GET/PATCH `/communityhub/v1/admin/settings` per REST_API_SPECIFICATION.md
 * §4.12. GET returns the full schema with current values; PATCH validates
 * through Settings::save() (unknown keys rejected, `communityhub_validation_failed`
 * with a fields map on failure), persists the values, invalidates the L1
 * cache and audits `settings.updated` with structured before/after flags
 * (SECURITY_GUIDELINES.md §13). Both routes resolve permission through
 * Policy against `communityhub_manage_settings`; PATCH is rate limited per
 * user with the `communityhub/admin_settings/rate_limit` filter.
 *
 * @package CommunityHub
 */

namespace CommunityHub\REST;

use CommunityHub\Core\Settings;
use CommunityHub\Security\AuditLogger;
use CommunityHub\Security\Policy;
use CommunityHub\Security\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class AdminSettingsController extends BaseController {

	/**
	 * The settings service.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The audit logger.
	 *
	 * @var AuditLogger
	 */
	private AuditLogger $audit;

	/**
	 * Constructor.
	 *
	 * @param Settings    $settings     The settings service.
	 * @param AuditLogger $audit        The audit logger.
	 * @param Policy      $policy       The authorization policy.
	 * @param RateLimiter $rate_limiter The rate limiter.
	 */
	public function __construct(
		Settings $settings,
		AuditLogger $audit,
		Policy $policy,
		RateLimiter $rate_limiter
	) {
		$this->settings = $settings;
		$this->audit    = $audit;

		parent::__construct( $policy, $rate_limiter );
	}

	/**
	 * Register the admin settings routes (called on rest_api_init).
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$this->register_route(
			'/admin/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => fn( $request ) => $this->handle(
						fn() => $this->get_settings( $request )
					),
					'permission_callback' => $this->permission( 'communityhub_manage_settings' ),
					'args'                => array(),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => $this->rate_limited(
						'admin_settings',
						array(
							'max'    => 30,
							'window' => HOUR_IN_SECONDS,
						),
						fn( $request ) => $this->handle(
							fn() => $this->save_settings( $request )
						)
					),
					'permission_callback' => $this->permission( 'communityhub_manage_settings' ),
					'args'                => array(
						'settings' => array(
							'type'              => 'object',
							'required'          => true,
							'validate_callback' => static function ( $value ): bool {
								return is_array( $value );
							},
						),
					),
				),
			)
		);
	}

	/**
	 * GET handler: the full settings map plus the schema (typed metadata for
	 * the React settings screen).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array<string, mixed>
	 */
	private function get_settings( $request ): array {
		unset( $request );

		return array(
			'settings' => $this->settings->all(),
			'schema'   => $this->settings->schema(),
		);
	}

	/**
	 * PATCH handler: validate, save through the single chokepoint, audit the
	 * change and report the updated map plus per-key before/after flags.
	 *
	 * @param WP_REST_Request $request The request (settings param is a partial map).
	 * @return array<string, mixed>
	 */
	private function save_settings( $request ): array {
		$values = $request->get_param( 'settings' );

		$result = $this->settings->save( is_array( $values ) ? $values : array() );

		if ( ! empty( $result['changed'] ) ) {
			$this->audit->log(
				AuditLogger::ACTION_SETTINGS_UPDATED,
				array(
					'object_type' => 'settings',
					'details'     => array( 'changed' => $result['changed'] ),
					'ip'          => $this->client_ip(),
				)
			);
		}

		return array(
			'settings' => $result['saved'],
			'updated'  => $result['changed'],
		);
	}

	/**
	 * The sanitized client IP for audit rows (controllers may read
	 * superglobals per SECURITY_GUIDELINES.md §4; the raw value is validated,
	 * never persisted — the audit row stores it after validation).
	 *
	 * @return string
	 */
	private function client_ip(): string {
		$raw = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';

		return filter_var( $raw, FILTER_VALIDATE_IP ) ? $raw : '';
	}
}