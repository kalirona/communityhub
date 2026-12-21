<?php
/**
 * CommunityHub — Migration contract.
 *
 * The canonical migration interface (DATABASE_MIGRATIONS.md §1). Migrations
 * are forward-only and idempotent: up() must check existence before any
 * create/alter so re-runs are no-ops.
 *
 * @package CommunityHub
 */

namespace CommunityHub\Database;

defined( 'ABSPATH' ) || exit;

interface MigrationInterface {

	/**
	 * The DB version this migration belongs to (e.g. '1.0.0').
	 *
	 * @return string
	 */
	public function version(): string;

	/**
	 * Order of this migration within its version (01, 02, ...).
	 *
	 * @return int
	 */
	public function sequence(): int;

	/**
	 * Human-readable label, used in the db.migration audit row.
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * Apply the migration. Must be idempotent.
	 *
	 * @return void
	 */
	public function up(): void;
}
