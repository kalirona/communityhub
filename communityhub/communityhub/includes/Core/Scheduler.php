<?php
/**
 * CommunityHub — Scheduler.
 *
 * One WP-Cron slot per frequency (TECHNICAL_ARCHITECTURE.md §12,
 * PERFORMANCE_GUIDELINES.md §7): `communityhub/cron/5min`, hourly, daily and
 * `communityhub/cron/webhook_retry`. Module work subscribes to these hooks
 * with add_action; the Scheduler owns the schedules, the per-job durable
 * lock options (overlapping runs are skipped, never stacked), self-healing
 * scheduling and the deactivation cleanup. Jobs batch and checkpoint inside
 * their subscribers — the slot itself only locks and dispatches.
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core;

defined( 'ABSPATH' ) || exit;

final class Scheduler {

	/**
	 * 5-minute slot: rate-limit sweep, online heartbeat.
	 *
	 * @var string
	 */
	public const HOOK_5MIN = 'communityhub/cron/5min';

	/**
	 * Hourly slot: link previews, reminders, badge re-evaluation.
	 *
	 * @var string
	 */
	public const HOOK_HOURLY = 'communityhub/cron/hourly';

	/**
	 * Daily slot: digests, rollovers, pruning, recurrence materialization.
	 *
	 * @var string
	 */
	public const HOOK_DAILY = 'communityhub/cron/daily';

	/**
	 * 15-minute slot: failed outbound webhook retries.
	 *
	 * @var string
	 */
	public const HOOK_WEBHOOK_RETRY = 'communityhub/cron/webhook_retry';

	/**
	 * A running job is considered fresh for this many seconds; an older lock
	 * is treated as stale (crashed run) and overridden.
	 *
	 * @var int
	 */
	private const LOCK_STALE_SECONDS = 900;

	/**
	 * The managed slots: hook => recurrence name.
	 *
	 * @return array<string, string>
	 */
	public function slots(): array {
		return array(
			self::HOOK_5MIN          => 'communityhub_5min',
			self::HOOK_HOURLY        => 'hourly',
			self::HOOK_DAILY         => 'daily',
			self::HOOK_WEBHOOK_RETRY => 'communityhub_15min',
		);
	}

	/**
	 * The durable lock option name for a hook (`communityhub_lock_` + the
	 * hook slug, i.e. the last path segment).
	 *
	 * @param string $hook Cron hook name.
	 * @return string
	 */
	public static function lock_option( string $hook ): string {
		$slug = substr( $hook, (int) strrpos( $hook, '/' ) + 1 );

		return 'communityhub_lock_' . $slug;
	}

	/**
	 * Wire runtime behavior: custom recurrences, the per-slot dispatchers and
	 * self-healing (re-schedules any missing slot so stray clears are
	 * repaired on the next request).
	 *
	 * @return void
	 */
	public function boot(): void {
		add_filter( 'cron_schedules', array( $this, 'register_schedules' ) );

		foreach ( $this->slots() as $hook => $recurrence ) {
			add_action( $hook, function () use ( $hook ): void {
				$this->run_slot( $hook );
			}, 10, 0 );

			// Self-heal: restore a slot that vanished from the cron option.
			if ( false === wp_next_scheduled( $hook ) ) {
				$this->schedule( $hook, $recurrence );
			}
		}
	}

	/**
	 * Register the custom recurrence intervals.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules WP-Cron schedules.
	 * @return array<string, array{interval: int, display: string}>
	 */
	public function register_schedules( array $schedules ): array {
		if ( ! isset( $schedules['communityhub_5min'] ) ) {
			$schedules['communityhub_5min'] = array(
				'interval' => 300,
				'display'  => __( 'Every 5 minutes (CommunityHub)', 'communityhub' ),
			);
		}

		if ( ! isset( $schedules['communityhub_15min'] ) ) {
			$schedules['communityhub_15min'] = array(
				'interval' => 900,
				'display'  => __( 'Every 15 minutes (CommunityHub)', 'communityhub' ),
			);
		}

		return $schedules;
	}

	/**
	 * Schedule one slot unless it is already scheduled (idempotent).
	 *
	 * @param string $hook       Cron hook name.
	 * @param string $recurrence Recurrence name.
	 * @return void
	 */
	private function schedule( string $hook, string $recurrence ): void {
		if ( false !== wp_next_scheduled( $hook ) ) {
			return;
		}

		$interval = $this->interval_for( $recurrence );

		wp_schedule_event( time() + $interval, $recurrence, $hook );
	}

	/**
	 * The first-run offset for a recurrence (one full interval out).
	 *
	 * @param string $recurrence Recurrence name.
	 * @return int
	 */
	private function interval_for( string $recurrence ): int {
		switch ( $recurrence ) {
			case 'communityhub_5min':
				return 300;
			case 'communityhub_15min':
				return 900;
			case 'daily':
				return DAY_IN_SECONDS;
			case 'hourly':
			default:
				return HOUR_IN_SECONDS;
		}
	}

	/**
	 * Schedule all four slots (activation). Idempotent.
	 *
	 * @return void
	 */
	public function activate(): void {
		foreach ( $this->slots() as $hook => $recurrence ) {
			$this->schedule( $hook, $recurrence );
		}
	}

	/**
	 * Unschedule all four slots and release any held locks (deactivation).
	 * All plugin data is retained.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		foreach ( $this->slots() as $hook => $recurrence ) {
			unset( $recurrence );

			wp_clear_scheduled_hook( $hook );

			delete_option( self::lock_option( $hook ) );
		}
	}

	/**
	 * Run one slot under its durable lock: a fresh lock skips the run
		* (overlap protection), a stale lock (crashed run) is overridden, and the
		* lock is released after completion even when subscribers throw.
		*
		* @param string $hook Cron hook name.
		* @return void
		*/
	public function run_slot( string $hook ): void {
		$lock  = self::lock_option( $hook );
		$held  = get_option( $lock );
		$stamp = is_numeric( $held ) ? (int) $held : 0;

		if ( $stamp > 0 && ( time() - $stamp ) < self::LOCK_STALE_SECONDS ) {
			// A fresh lock means a run is in progress; skip, never stack.
			return;
		}

		/*
		 * WP 6.6 accepts 'on'|'off'|'auto' (and deprecates booleans) for the
		 * autoload parameter; WP 6.5 expects a boolean. Keep both matrix legs
		 * of TESTING_STRATEGY.md §2 notice-free.
		 */
		$autoload = version_compare( get_bloginfo( 'version' ), '6.6', '>=' ) ? 'off' : false;

		update_option( $lock, time(), $autoload );

		try {
			/**
			 * Fires for one scheduled slot. Module work subscribes here with
			 * add_action; subscribers batch (500 rows), checkpoint progress
			 * and stay resumable across runs.
			 *
			 * @param string $hook The slot hook that fired.
			 */
			do_action( $hook, $hook );
		} finally {
			delete_option( $lock );
		}
	}

	/**
	 * Whether a slot is currently scheduled.
	 *
	 * @param string $hook Cron hook name.
	 * @return bool
	 */
	public function is_scheduled( string $hook ): bool {
		return false !== wp_next_scheduled( $hook );
	}

	/**
	 * The next run timestamp for a slot, or null when unscheduled.
	 *
	 * @param string $hook Cron hook name.
	 * @return int|null
	 */
	public function next_run( string $hook ): ?int {
		$next = wp_next_scheduled( $hook );

		return false === $next ? null : (int) $next;
	}

	/**
	 * Introspection for the admin dashboard system status.
	 *
	 * @return array<string, array{hook: string, recurrence: string, next_run: int|null, scheduled: bool}>
	 */
	public function events(): array {
		$events = array();

		foreach ( $this->slots() as $hook => $recurrence ) {
			$next = $this->next_run( $hook );

			$events[ $hook ] = array(
				'hook'       => $hook,
				'recurrence' => $recurrence,
				'next_run'   => $next,
				'scheduled'  => null !== $next,
			);
		}

		return $events;
	}
}
