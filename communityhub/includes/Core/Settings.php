<?php
/**
 * CommunityHub — Settings service.
 *
 * The single settings array every module reads through typed accessors
 * (FEATURE_SPECIFICATION.md §1, TECHNICAL_ARCHITECTURE.md §5–§6). Writes go
 * through save() — the single chokepoint that validates against the schema,
 * rejects unknown keys, persists the merged map, reports before/after flags
 * and invalidates the L1 cache (group `communityhub`, 300 s TTL per
 * TECHNICAL_ARCHITECTURE.md §11; degrades to per-request caching on default
 * installs per PERFORMANCE_GUIDELINES.md §3).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Core;

use CommunityHub\Core\Exception\ValidationFailed;

defined( 'ABSPATH' ) || exit;

final class Settings {

	/**
	 * The single option name holding every setting.
	 *
	 * @var string
	 */
	public const OPTION = 'communityhub_settings';

	/**
	 * L1 cache key inside the `communityhub` group.
	 *
	 * @var string
	 */
	private const CACHE_KEY = 'settings';

	/**
	 * L1 cache TTL in seconds (TECHNICAL_ARCHITECTURE.md §11).
	 *
	 * @var int
	 */
	private const CACHE_TTL = 300;

	/**
	 * The canonical schema. Every key documents its type, admin UI group,
	 * default, enum whitelist, numeric minimum, label and description. The
	 * rate_limits entry is edited later via PATCH /moderation/settings
	 * (PHASE_15); here it ships with the defaults of SECURITY_GUIDELINES.md
	 * §9.
	 *
	 * @return array<string, array{type: string, group: string, default: mixed, enum: list<string>|null, min: int|null, label: string, description: string}>
	 */
	public function schema(): array {
		return array(
			'registration_open'           => array(
				'type'        => 'bool',
				'group'       => 'community',
				'default'     => true,
				'enum'        => null,
				'min'         => null,
				'label'       => __( 'Open registration', 'communityhub' ),
				'description' => __( 'Allow visitors to create community accounts.', 'communityhub' ),
			),
			'default_member_role'         => array(
				'type'        => 'string',
				'group'       => 'community',
				'default'     => 'communityhub_member',
				'enum'        => array( 'communityhub_member', 'subscriber' ),
				'min'         => null,
				'label'       => __( 'Default member role', 'communityhub' ),
				'description' => __( 'Role assigned on registration. Subscribers have no community participation rights.', 'communityhub' ),
			),
			'enable_friends'              => array(
				'type'        => 'bool',
				'group'       => 'features',
				'default'     => true,
				'enum'        => null,
				'min'         => null,
				'label'       => __( 'Friendships', 'communityhub' ),
				'description' => __( 'Enable friend requests in addition to following.', 'communityhub' ),
			),
			'enable_groups'               => array(
				'type'        => 'bool',
				'group'       => 'features',
				'default'     => true,
				'enum'        => null,
				'min'         => null,
				'label'       => __( 'Groups', 'communityhub' ),
				'description' => __( 'Enable community groups.', 'communityhub' ),
			),
			'enable_forums'               => array(
				'type'        => 'bool',
				'group'       => 'features',
				'default'     => true,
				'enum'        => null,
				'min'         => null,
				'label'       => __( 'Forums', 'communityhub' ),
				'description' => __( 'Enable discussion forums.', 'communityhub' ),
			),
			'enable_events'               => array(
				'type'        => 'bool',
				'group'       => 'features',
				'default'     => true,
				'enum'        => null,
				'min'         => null,
				'label'       => __( 'Events', 'communityhub' ),
				'description' => __( 'Enable the events module with RSVPs.', 'communityhub' ),
			),
			'enable_gamification'         => array(
				'type'        => 'bool',
				'group'       => 'features',
				'default'     => true,
				'enum'        => null,
				'min'         => null,
				'label'       => __( 'Gamification', 'communityhub' ),
				'description' => __( 'Points, badges, levels, leaderboards and the daily reward.', 'communityhub' ),
			),
			'enable_privatemsg'           => array(
				'type'        => 'bool',
				'group'       => 'features',
				'default'     => true,
				'enum'        => null,
				'min'         => null,
				'label'       => __( 'Private messaging', 'communityhub' ),
				'description' => __( 'Enable one-to-one member messaging.', 'communityhub' ),
			),
			'reactions_set'               => array(
				'type'        => 'string[]',
				'group'       => 'features',
				'default'     => array( 'like', 'love', 'celebrate', 'insightful', 'funny' ),
				'enum'        => null,
				'min'         => null,
				'label'       => __( 'Reaction set', 'communityhub' ),
				'description' => __( 'Comma-separated reaction types offered on activity posts.', 'communityhub' ),
			),
			'edit_window_minutes'         => array(
				'type'        => 'int',
				'group'       => 'features',
				'default'     => 15,
				'enum'        => null,
				'min'         => 1,
				'label'       => __( 'Edit window (minutes)', 'communityhub' ),
				'description' => __( 'How long members may edit their own activity posts and comments.', 'communityhub' ),
			),
			'max_groups_per_user'         => array(
				'type'        => 'int',
				'group'       => 'features',
				'default'     => 10,
				'enum'        => null,
				'min'         => 1,
				'label'       => __( 'Max groups per user', 'communityhub' ),
				'description' => __( 'Cap on groups a member may create or join.', 'communityhub' ),
			),
			'enable_link_previews'        => array(
				'type'        => 'bool',
				'group'       => 'features',
				'default'     => true,
				'enum'        => null,
				'min'         => null,
				'label'       => __( 'Link previews', 'communityhub' ),
				'description' => __( 'Server-side link previews in activity posts (TD-004 kill switch).', 'communityhub' ),
			),
			'email_verification_required' => array(
				'type'        => 'bool',
				'group'       => 'privacy_email',
				'default'     => false,
				'enum'        => null,
				'min'         => null,
				'label'       => __( 'Require email verification', 'communityhub' ),
				'description' => __( 'New accounts must confirm a verification link within 24 hours.', 'communityhub' ),
			),
			'show_online_status'          => array(
				'type'        => 'bool',
				'group'       => 'privacy_email',
				'default'     => true,
				'enum'        => null,
				'min'         => null,
				'label'       => __( 'Show online status', 'communityhub' ),
				'description' => __( 'Site default for the online indicator; members can override it.', 'communityhub' ),
			),
			'digest_schedule'             => array(
				'type'        => 'string',
				'group'       => 'privacy_email',
				'default'     => 'off',
				'enum'        => array( 'off', 'daily', 'weekly' ),
				'min'         => null,
				'label'       => __( 'Notification digest', 'communityhub' ),
				'description' => __( 'Admin default for the email notification digest.', 'communityhub' ),
			),
			'notification_retention_days' => array(
				'type'        => 'int',
				'group'       => 'privacy_email',
				'default'     => 90,
				'enum'        => null,
				'min'         => 1,
				'label'       => __( 'Notification retention (days)', 'communityhub' ),
				'description' => __( 'Read notifications are pruned after this many days.', 'communityhub' ),
			),
			'event_max_guests'            => array(
				'type'        => 'int',
				'group'       => 'privacy_email',
				'default'     => 2,
				'enum'        => null,
				'min'         => 0,
				'label'       => __( 'Max guests per RSVP', 'communityhub' ),
				'description' => __( 'Additional guests a member may bring to an event.', 'communityhub' ),
			),
			'audit_retention_days'        => array(
				'type'        => 'int',
				'group'       => 'moderation',
				'default'     => 180,
				'enum'        => null,
				'min'         => 1,
				'label'       => __( 'Audit log retention (days)', 'communityhub' ),
				'description' => __( 'Security audit rows are pruned after this many days.', 'communityhub' ),
			),
			'rate_limits'                 => array(
				'type'        => 'array',
				'group'       => 'moderation',
				'default'     => $this->rate_limit_defaults(),
				'enum'        => null,
				'min'         => null,
				'label'       => __( 'Rate limits', 'communityhub' ),
				'description' => __( 'Per-action max/window pairs (edited via moderation settings).', 'communityhub' ),
			),
			'from_name'                   => array(
				'type'        => 'string',
				'group'       => 'privacy_email',
				'default'     => get_bloginfo( 'name' ),
				'enum'        => null,
				'min'         => null,
				'label'       => __( 'From name', 'communityhub' ),
				'description' => __( 'Sender name for community emails (TD-007).', 'communityhub' ),
			),
			'from_address'                => array(
				'type'        => 'string',
				'group'       => 'privacy_email',
				'default'     => get_option( 'admin_email' ),
				'enum'        => null,
				'min'         => null,
				'label'       => __( 'From address', 'communityhub' ),
				'description' => __( 'Sender address for community emails (TD-007).', 'communityhub' ),
			),
			'theme_mode'                  => array(
				'type'        => 'string',
				'group'       => 'appearance',
				'default'     => 'auto',
				'enum'        => array( 'light', 'dark', 'auto' ),
				'min'         => null,
				'label'       => __( 'Design mode', 'communityhub' ),
				'description' => __( 'Light, dark or follow the visitor system preference (FR-DS-03).', 'communityhub' ),
			),
			'delete_on_uninstall'         => array(
				'type'        => 'bool',
				'group'       => 'advanced',
				'default'     => false,
				'enum'        => null,
				'min'         => null,
				'label'       => __( 'Delete data on uninstall', 'communityhub' ),
				'description' => __( 'Remove all CommunityHub data when the plugin is uninstalled.', 'communityhub' ),
			),
			'profile_custom_fields'       => array(
				'type'        => 'array',
				'group'       => 'features',
				'default'     => array(),
				'enum'        => null,
				'min'         => null,
				'label'       => __( 'Profile custom fields', 'communityhub' ),
				'description' => __( 'Settings-defined profile field registry: text, textarea, select and url fields with per-field privacy (PHASE_03).', 'communityhub' ),
			),
		);
	}

	/**
	 * The rate_limits defaults seeded from SECURITY_GUIDELINES.md §9. Keys are
	 * action slugs; each pair is (max, window seconds). Values are editable
	 * later via PATCH /moderation/settings (PHASE_15).
	 *
	 * @return array<string, array{max: int, window: int}>
	 */
	private function rate_limit_defaults(): array {
		return array(
			'activity_post'  => array(
				'max'    => 20,
				'window' => 900,
			),
			'activity_comment' => array(
				'max'    => 30,
				'window' => 900,
			),
			'message_send'   => array(
				'max'    => 30,
				'window' => 900,
			),
			'reaction'       => array(
				'max'    => 200,
				'window' => 3600,
			),
			'follow'         => array(
				'max'    => 100,
				'window' => 3600,
			),
			'rsvp'           => array(
				'max'    => 10,
				'window' => 900,
			),
			'search'         => array(
				'max'    => 60,
				'window' => 60,
			),
			'link_preview'   => array(
				'max'    => 20,
				'window' => 3600,
			),
			'register_ip'    => array(
				'max'    => 5,
				'window' => 3600,
			),
			'register_email' => array(
				'max'    => 3,
				'window' => 3600,
			),
			'login_fail'     => array(
				'max'    => 10,
				'window' => 900,
			),
			'password_reset' => array(
				'max'    => 5,
				'window' => 3600,
			),
		);
	}

	/**
	 * The full defaults map (dynamic from_name/from_address resolved at call
	 * time — TD-007). Missing options fall back to these values.
	 *
	 * @return array<string, mixed>
	 */
	public function defaults(): array {
		$defaults = array();

		foreach ( $this->schema() as $key => $entry ) {
			$defaults[ $key ] = $entry['default'];
		}

		return $defaults;
	}

	/**
	 * The merged raw map: defaults overridden by whatever is stored in the
	 * option (partial stored maps keep their defaults for missing keys).
	 *
	 * @return array<string, mixed>
	 */
	private function raw(): array {
		$cached = wp_cache_get( self::CACHE_KEY, 'communityhub' );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$values = array_merge( $this->defaults(), $stored );

		wp_cache_set( self::CACHE_KEY, $values, 'communityhub', self::CACHE_TTL );

		return $values;
	}

	/**
	 * Schema-cast value for a known key; the schema default when the key is
	 * unknown.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public function get( string $key ) {
		$schema = $this->schema();

		if ( ! isset( $schema[ $key ] ) ) {
			return null;
		}

		return $this->cast( $key, $this->raw()[ $key ] ?? null, $schema[ $key ] );
	}

	/**
	 * Boolean accessor.
	 *
	 * @param string $key Setting key.
	 * @return bool
	 */
	public function get_bool( string $key ): bool {
		return (bool) $this->get( $key );
	}

	/**
	 * Integer accessor.
	 *
	 * @param string $key Setting key.
	 * @return int
	 */
	public function get_int( string $key ): int {
		return (int) $this->get( $key );
	}

	/**
	 * String accessor.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	public function get_string( string $key ): string {
		return (string) $this->get( $key );
	}

	/**
	 * String list accessor.
	 *
	 * @param string $key Setting key.
	 * @return list<string>
	 */
	public function get_string_array( string $key ): array {
		$value = $this->get( $key );

		return is_array( $value ) ? array_values( $value ) : array();
	}

	/**
	 * Generic array accessor.
	 *
	 * @param string $key Setting key.
	 * @return array<string, mixed>
	 */
	public function get_array( string $key ): array {
		$value = $this->get( $key );

		return is_array( $value ) ? $value : array();
	}

	/**
	 * Every schema key with its merged, schema-cast value.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$schema = $this->schema();
		$raw    = $this->raw();
		$values = array();

		foreach ( $schema as $key => $entry ) {
			$values[ $key ] = $this->cast( $key, $raw[ $key ] ?? null, $entry );
		}

		return $values;
	}

	/**
	 * Validate a partial values map against the schema without writing.
	 *
	 * @param array<string, mixed> $values Candidate values (partial map).
	 * @return array<string, string> Field => message map; empty when valid.
	 */
	public function validate( array $values ): array {
		$schema = $this->schema();
		$errors = array();

		foreach ( $values as $key => $value ) {
			if ( ! isset( $schema[ $key ] ) ) {
				$errors[ $key ] = sprintf(
					/* translators: %s: setting key. */
					__( 'Unknown setting key: %s', 'communityhub' ),
					(string) $key
				);
				continue;
			}

			$message = $this->validate_value( (string) $key, $schema[ $key ], $value );

			if ( null !== $message ) {
				$errors[ $key ] = $message;
			}
		}

		return $errors;
	}

	/**
	 * The single write chokepoint. Validates, casts, merges over the current
	 * values, persists the full map when something changed, reports
	 * before/after flags per changed key and invalidates the L1 cache. No-op
	 * saves never rewrite the option.
	 *
	 * @param array<string, mixed> $values Partial map of settings to save.
	 * @return array{saved: array<string, mixed>, changed: array<string, array{before: mixed, after: mixed}>}
	 * @throws ValidationFailed When validation fails (fields map attached).
	 */
	public function save( array $values ): array {
		$errors = $this->validate( $values );

		if ( ! empty( $errors ) ) {
			throw new ValidationFailed( $errors );
		}

		$schema  = $this->schema();
		$current = $this->all();
		$changed = array();
		$updated = $current;

		foreach ( $values as $key => $value ) {
			$entry = $schema[ $key ];
			$after = $this->cast( $key, $value, $entry );
			$before = $current[ $key ];

			if ( ! $this->values_equal( $before, $after ) ) {
				$changed[ $key ] = array(
					'before' => $before,
					'after'  => $after,
				);
				$updated[ $key ] = $after;
			}
		}

		if ( ! empty( $changed ) ) {
			update_option( self::OPTION, $updated );
		}

		$this->flush();

		/**
		 * Fires after a settings save completed. Modules may react (e.g. to
		 * schedule changes). The event carries the changed map and the full
		 * saved values.
		 *
		 * @param array<string, array{before: mixed, after: mixed}> $changed Changed keys with before/after flags.
		 * @param array<string, mixed>                              $saved   Full merged settings after the save.
		 */
		do_action( 'communityhub/settings/updated', $changed, $updated );

		return array(
			'saved'   => $updated,
			'changed' => $changed,
		);
	}

	/**
	 * Invalidate the L1 cache. Called on every save and by WP-CLI
	 * `communityhub cache flush`.
	 *
	 * @return void
	 */
	public function flush(): void {
		wp_cache_delete( self::CACHE_KEY, 'communityhub' );
	}

	/**
	 * Whether two schema-cast values are equal (arrays compared structurally).
	 *
	 * @param mixed $before Current value.
	 * @param mixed $after  Candidate value.
	 * @return bool
	 */
	private function values_equal( $before, $after ): bool {
		if ( is_array( $before ) || is_array( $after ) ) {
			return wp_json_encode( $before ) === wp_json_encode( $after );
		}

		return $before === $after;
	}

	/**
	 * Cast a raw value to the schema type for storage/reading. Storage casts
	 * apply light sanitization so the option stays clean even without a REST
	 * round trip.
	 *
	 * @param string               $key   Setting key.
	 * @param mixed                $value Raw value.
	 * @param array<string, mixed> $entry Schema entry.
	 * @return mixed
	 */
	private function cast( string $key, $value, array $entry ) {
		$type = (string) ( $entry['type'] ?? 'string' );

		switch ( $type ) {
			case 'bool':
				return $this->cast_bool( $value );
			case 'int':
				return (int) $value;
			case 'string[]':
				if ( ! is_array( $value ) ) {
					return array();
				}

				return array_values(
					array_filter(
						array_map(
							static function ( $item ): string {
								return sanitize_text_field( (string) $item );
							},
							$value
						),
						static function ( string $item ): bool {
							return '' !== $item;
						}
					)
				);
			case 'array':
				return is_array( $value ) ? $value : array();
			case 'string':
			default:
				return sanitize_text_field( (string) $value );
		}
	}

	/**
	 * Boolean cast: true/1/'1'/'true' are true, everything else false.
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	private function cast_bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) ) {
			return 1 === $value;
		}

		if ( is_string( $value ) ) {
			$normalized = strtolower( trim( $value ) );

			return in_array( $normalized, array( '1', 'true', 'on', 'yes' ), true );
		}

		return false;
	}

	/**
	 * Validate a single candidate value against a schema entry.
	 *
	 * @param string               $key   Setting key (used for key-specific rules).
	 * @param array<string, mixed> $entry Schema entry.
	 * @param mixed                $value Candidate value.
	 * @return string|null Error message, or null when the value is valid.
	 */
	private function validate_value( string $key, array $entry, $value ): ?string {
		$type = (string) ( $entry['type'] ?? 'string' );

		switch ( $type ) {
			case 'bool':
				if ( ! is_bool( $value ) && ! is_int( $value ) && ! is_string( $value ) ) {
					return $this->type_message( 'bool' );
				}
				break;
			case 'int':
				if ( ! is_int( $value ) && ( ! is_string( $value ) || ! preg_match( '/^-?\\d+$/', $value ) ) ) {
					return $this->type_message( 'int' );
				}

				if ( null !== $entry['min'] && (int) $value < (int) $entry['min'] ) {
					return sprintf(
						/* translators: %d: minimum value. */
						__( 'Value must be at least %d.', 'communityhub' ),
						(int) $entry['min']
					);
				}
				break;
			case 'string':
				if ( ! is_string( $value ) ) {
					return $this->type_message( 'string' );
				}

				$enum = $entry['enum'] ?? null;

				if ( is_array( $enum ) && ! in_array( $value, $enum, true ) ) {
					return sprintf(
						/* translators: %s: comma-separated allowed values. */
						__( 'Value must be one of: %s.', 'communityhub' ),
						implode( ', ', $enum )
					);
				}
				break;
			case 'string[]':
				if ( ! is_array( $value ) ) {
					return $this->type_message( 'string[]' );
				}

				foreach ( $value as $item ) {
					if ( ! is_scalar( $item ) || '' === trim( (string) $item ) ) {
						return $this->type_message( 'string[]' );
					}
				}
				break;
			case 'array':
				if ( ! is_array( $value ) ) {
					return $this->type_message( 'array' );
				}

				// The profile custom-field registry has its own entry
				// structure validated by FieldRegistry (PHASE_03).
				if ( 'profile_custom_fields' === $key && ! \CommunityHub\Core\Plugin::instance()->is_booted() ) {
					// Fallback before boot: structural check only.
					foreach ( $value as $entry ) {
						if ( ! is_array( $entry ) ) {
							return __( 'Each custom field must be an object.', 'communityhub' );
						}
					}

					break;
				}

				if ( 'profile_custom_fields' === $key ) {
					$registry = \CommunityHub\Profiles\FieldRegistry::class;

					if ( \CommunityHub\Core\Plugin::instance()->container()->has( $registry ) ) {
						return \CommunityHub\Core\Plugin::instance()->container()->get( $registry )->validate_custom_fields_setting( $value );
					}
				}

				foreach ( $value as $pair ) {
					if ( ! is_array( $pair ) || ! isset( $pair['max'], $pair['window'] ) ) {
						return __( 'Each entry must provide max and window values.', 'communityhub' );
					}

					if ( ! is_int( $pair['max'] ) || $pair['max'] < 1 || ! is_int( $pair['window'] ) || $pair['window'] < 1 ) {
						return __( 'Max and window must be positive integers.', 'communityhub' );
					}
				}
				break;
		}

		// Address-shaped setting: a non-empty from_address must be a real
		// email address (TD-007).
		if ( 'from_address' === $key && '' !== $value && ! is_email( (string) $value ) ) {
			return __( 'Value must be a valid email address.', 'communityhub' );
		}

		return null;
	}

	/**
	 * The type-violation message including the expected type name (tests
	 * assert the type appears in the message).
	 *
	 * @param string $type Expected schema type.
	 * @return string
	 */
	private function type_message( string $type ): string {
		return sprintf(
			/* translators: %s: expected value type. */
			__( 'Value expects type %s.', 'communityhub' ),
			$type
		);
	}
}
