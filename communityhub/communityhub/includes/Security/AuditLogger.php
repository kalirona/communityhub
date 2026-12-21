<?php
/**
 * CommunityHub — Security audit logger.
 *
 * Writes the SECURITY_GUIDELINES.md §13 event catalog to
 * `wp_communityhub_audit_log` with fields user_id, action, object_type,
 * object_id, details (JSON context), ip and a GMT created_at. `details`
 * carries structured context (ids, before/after flags, counts) — never
 * content bodies or secrets: a recursive redaction drops sensitive keys at
 * every nesting depth. Retention pruning rides the daily cron
 * (audit_retention_days setting).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Security;

defined( 'ABSPATH' ) || exit;

final class AuditLogger {

	/**
	 * Failed login counted toward the soft lock.
	 *
	 * @var string
	 */
	public const ACTION_LOGIN_FAILED = 'auth.login_failed';

	/**
	 * Account fully provisioned.
	 *
	 * @var string
	 */
	public const ACTION_MEMBER_REGISTERED = 'member.registered';

	/**
	 * Settings change via PATCH /admin/settings (or moderation settings).
	 *
	 * @var string
	 */
	public const ACTION_SETTINGS_UPDATED = 'settings.updated';

	/**
	 * Content hidden via moderation.
	 *
	 * @var string
	 */
	public const ACTION_MODERATION_HIDDEN = 'moderation.hidden';

	/**
	 * Content restored via moderation.
	 *
	 * @var string
	 */
	public const ACTION_MODERATION_RESTORED = 'moderation.restored';

	/**
	 * Topic locked via moderation.
	 *
	 * @var string
	 */
	public const ACTION_MODERATION_LOCKED = 'moderation.locked';

	/**
	 * Topic unlocked via moderation.
	 *
	 * @var string
	 */
	public const ACTION_MODERATION_UNLOCKED = 'moderation.unlocked';

	/**
	 * Staff resolved or dismissed a report.
	 *
	 * @var string
	 */
	public const ACTION_MODERATION_REPORT_RESOLVED = 'moderation.report_resolved';

	/**
	 * Moderator viewed a reported message body.
	 *
	 * @var string
	 */
	public const ACTION_MODERATION_MESSAGE_EXPOSED = 'moderation.message_exposed';

	/**
	 * Template import completed.
	 *
	 * @var string
	 */
	public const ACTION_TEMPLATE_IMPORTED = 'template.imported';

	/**
	 * Template import rolled back.
	 *
	 * @var string
	 */
	public const ACTION_TEMPLATE_ROLLED_BACK = 'template.rolled_back';

	/**
	 * GDPR export executed.
	 *
	 * @var string
	 */
	public const ACTION_GDPR_EXPORTED = 'gdpr.exported';

	/**
	 * GDPR erasure executed.
	 *
	 * @var string
	 */
	public const ACTION_GDPR_ERASED = 'gdpr.erased';

	/**
	 * Integration configuration changed.
	 *
	 * @var string
	 */
	public const ACTION_INTEGRATION_CONFIGURED = 'integration.configured';

	/**
	 * Migration applied by the runner.
	 *
	 * @var string
	 */
	public const ACTION_DB_MIGRATION = 'db.migration';

	/**
	 * Case-insensitive detail keys removed from every logged context
	 * (SECURITY_GUIDELINES.md §13 — never content bodies or secrets).
	 *
	 * @var list<string>
	 */
	private const REDACTED_KEYS = array(
		'password',
		'token',
		'secret',
		'content',
		'body',
		'message',
		'email',
	);

	/**
	 * The wpdb handle. Table names in queries are internal constants; values
	 * are prepared or bound through wpdb insert APIs.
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
	 * The prefixed audit table name.
	 *
	 * @return string
	 */
	private function table(): string {
		return $this->db->prefix . 'communityhub_audit_log';
	}

	/**
	 * Whether the audit table exists (first migrations may run before it).
	 *
	 * @return bool
	 */
	private function table_exists(): bool {
		$found = $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->table() ) );

		return $found === $this->table();
	}

	/**
	 * Write one audit row. Returns false when the table does not exist so
	 * callers can degrade gracefully instead of fatalling.
	 *
	 * @param string $action  Audit action name (catalog constants).
	 * @param array  $context Optional context: user_id, object_type, object_id,
	 *                        details (array), ip.
	 * @return bool
	 */
	public function log( string $action, array $context = array() ): bool {
		if ( ! $this->table_exists() ) {
			return false;
		}

		$user_id = isset( $context['user_id'] ) && is_numeric( $context['user_id'] ) ? (int) $context['user_id'] : get_current_user_id();
		$details = isset( $context['details'] ) && is_array( $context['details'] ) ? $this->redact( $context['details'] ) : array();

		$inserted = $this->db->insert(
			$this->table(),
			array(
				'user_id'     => $user_id,
				'action'      => $action,
				'object_type' => isset( $context['object_type'] ) ? sanitize_text_field( (string) $context['object_type'] ) : '',
				'object_id'   => isset( $context['object_id'] ) && is_numeric( $context['object_id'] ) ? (int) $context['object_id'] : 0,
				'details'     => (string) wp_json_encode( $details ),
				'ip'          => isset( $context['ip'] ) ? sanitize_text_field( (string) $context['ip'] ) : '',
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		return false !== $inserted;
	}

	/**
	 * The full documented action catalog (SECURITY_GUIDELINES.md §13).
	 *
	 * @return list<string>
	 */
	public function catalog(): array {
		return array(
			self::ACTION_LOGIN_FAILED,
			self::ACTION_MEMBER_REGISTERED,
			self::ACTION_SETTINGS_UPDATED,
			self::ACTION_MODERATION_HIDDEN,
			self::ACTION_MODERATION_RESTORED,
			self::ACTION_MODERATION_LOCKED,
			self::ACTION_MODERATION_UNLOCKED,
			self::ACTION_MODERATION_REPORT_RESOLVED,
			self::ACTION_MODERATION_MESSAGE_EXPOSED,
			self::ACTION_TEMPLATE_IMPORTED,
			self::ACTION_TEMPLATE_ROLLED_BACK,
			self::ACTION_GDPR_EXPORTED,
			self::ACTION_GDPR_ERASED,
			self::ACTION_INTEGRATION_CONFIGURED,
			self::ACTION_DB_MIGRATION,
		);
	}

	/**
	 * Delete rows older than the retention window. Wired to
	 * `communityhub/cron/daily` with the audit_retention_days setting.
	 *
	 * @param int $days Retention window in days.
	 * @return int Number of deleted rows.
	 */
	public function prune( int $days ): int {
		if ( ! $this->table_exists() || $days < 1 ) {
			return 0;
		}

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching -- retention DELETE on the audit table; nothing to cache.
		$sql = $this->db->prepare(
			'DELETE FROM %i WHERE created_at < %s',
			$this->table(),
			$cutoff
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching -- retention DELETE; nothing to cache.
		$deleted = $this->db->query( is_string( $sql ) ? $sql : '' );

		return $deleted > 0 ? (int) $deleted : 0;
	}

	/**
	 * Recursively remove sensitive keys from a details payload.
	 *
	 * @param mixed $details Details payload (array expected).
	 * @return mixed Redacted payload.
	 */
	private function redact( $details ) {
		if ( ! is_array( $details ) ) {
			return $details;
		}

		$clean = array();

		foreach ( $details as $key => $value ) {
			if ( is_string( $key ) && in_array( strtolower( $key ), self::REDACTED_KEYS, true ) ) {
				continue;
			}

			$clean[ $key ] = is_array( $value ) ? $this->redact( $value ) : $value;
		}

		return $clean;
	}
}