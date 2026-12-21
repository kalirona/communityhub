<?php
/**
 * CommunityHub — Migration 1.0.0 #01: core infrastructure tables.
 *
 * Creates the four shared infrastructure tables exactly per
 * DATABASE_SCHEMA.md §3.18–§3.21 (PHASE_00 §7): communityhub_reports,
 * communityhub_audit_log, communityhub_rate_limits, communityhub_online_users.
 * The SQL obeys every dbDelta rule of DATABASE_MIGRATIONS.md §2: one field per
 * line, two spaces after PRIMARY KEY, KEY (never INDEX), no backticks, and a
 * get_charset_collate() suffix.
 *
 * @package CommunityHub
 */

namespace CommunityHub\Migrations;

use CommunityHub\Database\AbstractMigration;

defined( 'ABSPATH' ) || exit;

final class Migration_1_0_0_01 extends AbstractMigration {

	/**
	 * The DB version this migration belongs to.
	 *
	 * @return string
	 */
	public function version(): string {
		return '1.0.0';
	}

	/**
	 * Order within the version.
	 *
	 * @return int
	 */
	public function sequence(): int {
		return 1;
	}

	/**
	 * Human-readable label used in the db.migration audit row.
	 *
	 * @return string
	 */
	public function label(): string {
		return 'Core infrastructure tables';
	}

	/**
	 * Unprefixed table names created by this migration.
	 *
	 * @return list<string>
	 */
	public function tables(): array {
		return array(
			'communityhub_reports',
			'communityhub_audit_log',
			'communityhub_rate_limits',
			'communityhub_online_users',
		);
	}

	/**
	 * Create the infrastructure tables. dbDelta is idempotent: re-runs on an
	 * identical schema issue no DDL.
	 *
	 * @return void
	 */
	public function up(): void {
		$this->create_table( $this->reports_schema() );
		$this->create_table( $this->audit_log_schema() );
		$this->create_table( $this->rate_limits_schema() );
		$this->create_table( $this->online_users_schema() );
	}

	/**
	 * CREATE TABLE for wp_communityhub_reports (DATABASE_SCHEMA.md §3.18).
	 *
	 * @return string
	 */
	private function reports_schema(): string {
		return 'CREATE TABLE ' . $this->full_table( 'communityhub_reports' ) . " (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	reporter_id bigint(20) unsigned NOT NULL DEFAULT 0,
	object_type varchar(20) NOT NULL,
	object_id bigint(20) unsigned NOT NULL DEFAULT 0,
	reason varchar(40) NOT NULL,
	details text NULL,
	status varchar(20) NOT NULL DEFAULT 'pending',
	assigned_to bigint(20) unsigned NOT NULL DEFAULT 0,
	resolution_note text NULL,
	created_at datetime NOT NULL,
	resolved_at datetime NULL,
	PRIMARY KEY  (id),
	KEY queue (status, created_at),
	KEY object (object_type, object_id)
) " . $this->db->get_charset_collate() . ';';
	}

	/**
	 * CREATE TABLE for wp_communityhub_audit_log (DATABASE_SCHEMA.md §3.19).
	 *
	 * @return string
	 */
	private function audit_log_schema(): string {
		return 'CREATE TABLE ' . $this->full_table( 'communityhub_audit_log' ) . " (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	user_id bigint(20) unsigned NOT NULL DEFAULT 0,
	action varchar(60) NOT NULL,
	object_type varchar(30) NULL,
	object_id bigint(20) unsigned NOT NULL DEFAULT 0,
	details longtext NULL,
	ip varchar(45) NULL,
	created_at datetime NOT NULL,
	PRIMARY KEY  (id),
	KEY time (created_at),
	KEY user (user_id),
	KEY object (object_type, object_id)
) " . $this->db->get_charset_collate() . ';';
	}

	/**
	 * CREATE TABLE for wp_communityhub_rate_limits (DATABASE_SCHEMA.md §3.20).
	 *
	 * @return string
	 */
	private function rate_limits_schema(): string {
		return 'CREATE TABLE ' . $this->full_table( 'communityhub_rate_limits' ) . " (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	identifier varchar(120) NOT NULL DEFAULT '',
	action varchar(60) NOT NULL DEFAULT '',
	window_start datetime NOT NULL,
	hits int unsigned NOT NULL DEFAULT 0,
	PRIMARY KEY  (id),
	UNIQUE KEY window (identifier, action, window_start)
) " . $this->db->get_charset_collate() . ';';
	}

	/**
	 * CREATE TABLE for wp_communityhub_online_users (DATABASE_SCHEMA.md §3.21).
	 * No auto-increment: user_id is the primary key by design.
	 *
	 * @return string
	 */
	private function online_users_schema(): string {
		return 'CREATE TABLE ' . $this->full_table( 'communityhub_online_users' ) . " (
	user_id bigint(20) unsigned NOT NULL DEFAULT 0,
	last_active datetime NOT NULL,
	is_online tinyint(1) NOT NULL DEFAULT 1,
	PRIMARY KEY  (user_id),
	KEY last_active (last_active)
) " . $this->db->get_charset_collate() . ';';
	}
}