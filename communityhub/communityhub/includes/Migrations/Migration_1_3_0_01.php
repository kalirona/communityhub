<?php
/**
 * CommunityHub — Migration 1.3.0 #01: social graph tables.
 *
 * Creates the two social graph tables exactly per DATABASE_SCHEMA.md
 * §3.9–§3.10 (PHASE_03 §7): communityhub_relationships (follow/friend/block/
 * mute rows with the symmetric-friend rule of DB-012) and
 * communityhub_friend_requests (pending/accepted/declined/cancelled
 * lifecycle). The SQL obeys every dbDelta rule of DATABASE_MIGRATIONS.md §2:
 * one field per line, two spaces after PRIMARY KEY, KEY (never INDEX), no
 * backticks, and a get_charset_collate() suffix.
 *
 * After a successful run `communityhub_db_version` advances to 1.3.0.
 *
 * @package CommunityHub
 */

namespace CommunityHub\Migrations;

use CommunityHub\Database\AbstractMigration;

defined( 'ABSPATH' ) || exit;

final class Migration_1_3_0_01 extends AbstractMigration {

	/**
	 * The DB version this migration belongs to.
	 *
	 * @return string
	 */
	public function version(): string {
		return '1.3.0';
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
		return 'Social graph';
	}

	/**
	 * Unprefixed table names created by this migration.
	 *
	 * @return list<string>
	 */
	public function tables(): array {
		return array(
			'communityhub_relationships',
			'communityhub_friend_requests',
		);
	}

	/**
	 * Create the social graph tables. dbDelta is idempotent: re-runs on an
	 * identical schema issue no DDL.
	 *
	 * @return void
	 */
	public function up(): void {
		$this->create_table( $this->relationships_schema() );
		$this->create_table( $this->friend_requests_schema() );
	}

	/**
	 * CREATE TABLE for wp_communityhub_relationships (DATABASE_SCHEMA.md §3.9).
	 *
	 * Follow/block/mute rows are one-directional; `friend` rows are created
	 * symmetrically (two rows) on acceptance (DB-012).
	 *
	 * @return string
	 */
	private function relationships_schema(): string {
		return 'CREATE TABLE ' . $this->full_table( 'communityhub_relationships' ) . " (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	user_id bigint(20) unsigned NOT NULL DEFAULT 0,
	target_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
	type varchar(20) NOT NULL,
	created_at datetime NOT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY pair_type (user_id, target_user_id, type),
	KEY reverse (target_user_id, type)
) " . $this->db->get_charset_collate() . ';';
	}

	/**
	 * CREATE TABLE for wp_communityhub_friend_requests (DATABASE_SCHEMA.md
	 * §3.10). `message` is capped at 190 chars so the column fits every
	 * index-friendly engine configuration.
	 *
	 * @return string
	 */
	private function friend_requests_schema(): string {
		return 'CREATE TABLE ' . $this->full_table( 'communityhub_friend_requests' ) . " (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	requester_id bigint(20) unsigned NOT NULL DEFAULT 0,
	recipient_id bigint(20) unsigned NOT NULL DEFAULT 0,
	status varchar(20) NOT NULL DEFAULT 'pending',
	message varchar(190) NULL,
	created_at datetime NOT NULL,
	responded_at datetime NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY pair (requester_id, recipient_id),
	KEY inbox (recipient_id, status)
) " . $this->db->get_charset_collate() . ';';
	}
}