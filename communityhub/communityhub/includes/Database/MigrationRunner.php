<?php
/**
 * CommunityHub — Migration runner.
 *
 * Scans includes/Migrations/, orders migrations by (version, sequence), runs
 * pending up() calls, updates communityhub_db_version and logs every applied
 * migration to the audit log with action db.migration (DATABASE_MIGRATIONS.md
 * §1). Idempotent: a second run performs zero DDL.
 *
 * @package CommunityHub
 */

namespace CommunityHub\Database;

defined( 'ABSPATH' ) || exit;

final class MigrationRunner {

	/**
	 * The wpdb handle.
	 *
	 * @var \wpdb
	 */
	private \wpdb $db;

	/**
	 * Lazily loaded migration instances, sorted by (version, sequence).
	 *
	 * @var list<MigrationInterface>|null
	 */
	private ?array $migrations = null;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $db The wpdb handle.
	 */
	public function __construct( \wpdb $db ) {
		$this->db = $db;
	}

	/**
	 * The stored DB version ('' when the plugin has never migrated).
	 *
	 * @return string
	 */
	public function db_version(): string {
		$stored = get_option( 'communityhub_db_version', '' );

		return is_string( $stored ) ? $stored : '';
	}

	/**
	 * Run pending migrations only when the stored DB version is older than
	 * the target COMMUNITYHUB_DB_VERSION (safe upgrade path).
	 *
	 * @return void
	 */
	public function maybe_run(): void {
		if ( version_compare( $this->db_version(), COMMUNITYHUB_DB_VERSION, '>=' ) ) {
			return;
		}

		$this->run_all();
	}

	/**
	 * Run every pending migration in order, then advance the stored DB
	 * version to the target. Re-running performs zero DDL: no migration is
	 * pending and dbDelta is idempotent by contract.
	 *
	 * @return void
	 */
	public function run_all(): void {
		foreach ( $this->pending() as $migration ) {
			$start       = microtime( true );
			$migration->up();
			$duration_ms = (int) round( ( microtime( true ) - $start ) * 1000 );

			$this->log_migration( $migration, $duration_ms );
		}

		/*
		 * WP 6.6 accepts 'on'|'off'|'auto' (and deprecates booleans) for the
		 * autoload parameter; WP 6.5 expects a boolean. Keep both matrix legs
		 * of TESTING_STRATEGY.md §2 notice-free.
		 */
		$autoload = version_compare( get_bloginfo( 'version' ), '6.6', '>=' ) ? 'on' : true;
		update_option( 'communityhub_db_version', COMMUNITYHUB_DB_VERSION, $autoload );
	}

	/**
	 * Migrations whose version has not been applied yet, in execution order.
	 *
	 * @return list<MigrationInterface>
	 */
	public function pending(): array {
		$applied_version = $this->db_version();
		$pending         = array();

		foreach ( $this->all() as $migration ) {
			if ( version_compare( $applied_version, $migration->version(), '>=' ) ) {
				continue;
			}

			$pending[] = $migration;
		}

		return $pending;
	}

	/**
	 * All registered migrations, sorted by (version, sequence).
	 *
	 * @return list<MigrationInterface>
	 */
	public function all(): array {
		if ( null !== $this->migrations ) {
			return $this->migrations;
		}

		$migrations = array();

		foreach ( $this->scan_migration_files() as $class_name ) {
			if ( ! class_exists( $class_name ) ) {
				continue;
			}

			if ( ! in_array( MigrationInterface::class, class_implements( $class_name ), true ) ) {
				continue;
			}

			$migrations[] = new $class_name( $this->db );
		}

		usort(
			$migrations,
			static function ( MigrationInterface $a, MigrationInterface $b ): int {
				$by_version = version_compare( $a->version(), $b->version() );

				return 0 !== $by_version ? $by_version : $a->sequence() <=> $b->sequence();
			}
		);

		$this->migrations = $migrations;

		return $this->migrations;
	}

	/**
	 * All custom tables the plugin owns (prefixed), aggregated from the
	 * migrations. The uninstall lifecycle derives its drop list from this
	 * method (DATABASE_MIGRATIONS.md §8).
	 *
	 * @return list<string> Prefixed table names.
	 */
	public function known_tables(): array {
		$tables = array();

		foreach ( $this->all() as $migration ) {
			foreach ( $migration->tables() as $table ) {
				$tables[ $this->db->prefix . $table ] = true;
			}
		}

		return array_keys( $tables );
	}

	/**
	 * Migration class names discovered in includes/Migrations/.
	 *
	 * @return list<string> Fully qualified class names.
	 */
	private function scan_migration_files(): array {
		$files = glob( COMMUNITYHUB_PLUGIN_DIR . 'includes/Migrations/Migration_*.php' );

		if ( ! is_array( $files ) ) {
			return array();
		}

		sort( $files );

		$classes = array();

		foreach ( $files as $file ) {
			$class_name = 'CommunityHub\\Migrations\\' . basename( $file, '.php' );

			if ( preg_match( '/^Migration_[0-9_]+$/', basename( $file, '.php' ) ) ) {
				$classes[] = $class_name;
			}
		}

		return $classes;
	}

	/**
	 * Write the db.migration audit row for an applied migration.
	 *
	 * Structured context only — label, version, duration, result. Never
	 * content or secrets (SECURITY_GUIDELINES.md §13). The row is skipped
	 * when the audit table does not exist yet (first migration of a fresh
	 * install creates it).
	 *
	 * @param MigrationInterface $migration   The applied migration.
	 * @param int                $duration_ms Execution time in milliseconds.
	 * @return void
	 */
	private function log_migration( MigrationInterface $migration, int $duration_ms ): void {
		$audit_table = $this->db->prefix . 'communityhub_audit_log';
		$found       = $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $audit_table ) );

		if ( $found !== $audit_table ) {
			return;
		}

		$this->db->insert(
			$audit_table,
			array(
				'user_id'    => get_current_user_id(),
				'action'     => 'db.migration',
				'object_type' => 'migration',
				'object_id'  => 0,
				'details'    => wp_json_encode(
					array(
						'label'       => $migration->label(),
						'version'     => $migration->version(),
						'sequence'    => $migration->sequence(),
						'duration_ms' => $duration_ms,
						'result'      => 'applied',
					)
				),
				'ip'         => '',
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
		);
	}
}
