<?php
/**
 * CommunityHub — Abstract migration.
 *
 * Shared dbDelta helpers plus guarded ALTER checks (PHASE_00 §5):
 * table/column/index existence probes so every migration stays idempotent,
 * and guarded ALTER TABLE helpers for the structural changes dbDelta cannot
 * handle (DATABASE_MIGRATIONS.md §2).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Database;

defined( 'ABSPATH' ) || exit;

abstract class AbstractMigration implements MigrationInterface {

	/**
	 * The wpdb handle. Identifiers in probes use the %i placeholder;
	 * DDL strings are built from internal, non-user-input names only.
	 *
	 * @var \wpdb
	 */
	protected \wpdb $db;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $db The wpdb handle.
	 */
	public function __construct( \wpdb $db ) {
		$this->db = $db;
	}

	/**
	 * Unprefixed table names this migration creates or changes. The runner
	 * aggregates them for MigrationRunner::known_tables() (DATABASE_MIGRATIONS
	 * .md §8 uninstall drop list).
	 *
	 * @return list<string> Unprefixed table names.
	 */
	public function tables(): array {
		return array();
	}

	/**
	 * The fully prefixed table name for an internal, unprefixed table name.
	 *
	 * @param string $table Unprefixed table name (internal constant).
	 * @return string
	 */
	protected function full_table( string $table ): string {
		return $this->db->prefix . $table;
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Unprefixed table name (internal constant).
	 * @return bool
	 */
	protected function table_exists( string $table ): bool {
		$full  = $this->full_table( $table );
		$found = $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $full ) );

		return $full === $found;
	}

	/**
	 * Whether a column exists on a table.
	 *
	 * @param string $table  Unprefixed table name (internal constant).
	 * @param string $column Column name (internal constant).
	 * @return bool
	 */
	protected function column_exists( string $table, string $column ): bool {
		$rows = $this->db->get_results(
			$this->db->prepare( 'SHOW COLUMNS FROM %i', $this->full_table( $table ) ),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return false;
		}

		foreach ( $rows as $row ) {
			if ( isset( $row['Field'] ) && strcasecmp( (string) $row['Field'], $column ) === 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an index exists on a table.
	 *
	 * @param string $table  Unprefixed table name (internal constant).
	 * @param string $index  Index name (internal constant).
	 * @return bool
	 */
	protected function index_exists( string $table, string $index ): bool {
		$rows = $this->db->get_results(
			$this->db->prepare( 'SHOW INDEX FROM %i', $this->full_table( $table ) ),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return false;
		}

		foreach ( $rows as $row ) {
			if ( isset( $row['Key_name'] ) && strcasecmp( (string) $row['Key_name'], $index ) === 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Run a CREATE TABLE statement through dbDelta (idempotent by design).
	 *
	 * @param string $sql Complete CREATE TABLE statement ending with the
		*                     charset/collate suffix (DATABASE_MIGRATIONS.md §2).
	 * @return void
	 */
	protected function create_table( string $sql ): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Add a column when it is missing (guarded ALTER; re-runs are no-ops).
	 *
	 * @param string $table      Unprefixed table name (internal constant).
	 * @param string $column     Column name (internal constant).
	 * @param string $definition Full column definition, e.g.
	 *                           "new_col VARCHAR(40) NOT NULL DEFAULT ''".
	 * @return void
	 */
	protected function add_column_if_missing( string $table, string $column, string $definition ): void {
		if ( $this->column_exists( $table, $column ) ) {
			return;
		}

		$this->db->query(
			$this->db->prepare(
				'ALTER TABLE %i ADD COLUMN ' . $definition,
				$this->full_table( $table )
			)
		);
	}

	/**
	 * Add an index when it is missing (guarded ALTER; re-runs are no-ops).
	 *
	 * @param string $table      Unprefixed table name (internal constant).
	 * @param string $index      Index name (internal constant, <= 40 chars).
	 * @param string $definition Index definition, e.g. "idx_new (col_a, col_b)".
	 * @return void
	 */
	protected function add_index_if_missing( string $table, string $index, string $definition ): void {
		if ( $this->index_exists( $table, $index ) ) {
			return;
		}

		$this->db->query(
			$this->db->prepare(
				'ALTER TABLE %i ADD INDEX ' . $definition,
				$this->full_table( $table )
			)
		);
	}
}
