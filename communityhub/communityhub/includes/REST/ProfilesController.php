<?php
/**
 * CommunityHub — Profiles REST controller.
 *
 * The PHASE_03 §8 member routes: directory, profile, privacy, avatar and
 * cover endpoints plus the activity stub and the social graph lists. Every
 * route carries a permission callback (invariant 4); privacy decisions run
 * through Policy::can_view_profile() / can_view_member_in_directory() — the
 * single decision points of USER_ROLES_AND_PERMISSIONS.md §9.
 *
 * @package CommunityHub
 */

namespace CommunityHub\REST;

use CommunityHub\Profiles\AvatarService;
use CommunityHub\Profiles\DirectoryQuery;
use CommunityHub\Profiles\FieldRegistry;
use CommunityHub\Profiles\OnlineStatus;
use CommunityHub\Profiles\ProfileService;
use CommunityHub\Profiles\SocialGraphService;
use CommunityHub\Security\Policy;

defined( 'ABSPATH' ) || exit;

final class ProfilesController extends BaseController {

	/**
	 * The profile service.
	 *
	 * @var ProfileService
	 */
	private ProfileService $profiles;

	/**
	 * The field registry.
	 *
	 * @var FieldRegistry
	 */
	private FieldRegistry $fields;

	/**
	 * The avatar service.
	 *
	 * @var AvatarService
	 */
	private AvatarService $avatars;

	/**
	 * The directory query.
	 *
	 * @var DirectoryQuery
	 */
	private DirectoryQuery $directory;

	/**
	 * The social graph service.
	 *
	 * @var SocialGraphService
	 */
	private SocialGraphService $graph;

	/**
	 * The online status service.
	 *
	 * @var OnlineStatus
	 */
	private OnlineStatus $online;

	/**
	 * Constructor.
	 *
	 * @param ProfileService     $profiles    The profile service.
	 * @param FieldRegistry      $fields      The field registry.
	 * @param AvatarService      $avatars     The avatar service.
	 * @param DirectoryQuery     $directory   The directory query.
	 * @param SocialGraphService $graph       The social graph service.
	 * @param OnlineStatus       $online      The online status service.
	 * @param Policy             $policy      The authorization policy (base).
	 * @param RateLimiter        $rate_limiter The rate limiter (base).
	 */
	public function __construct(
		ProfileService $profiles,
		FieldRegistry $fields,
		AvatarService $avatars,
		DirectoryQuery $directory,
		SocialGraphService $graph,
		OnlineStatus $online,
		Policy $policy,
		\CommunityHub\Security\RateLimiter $rate_limiter
	) {
		$this->profiles  = $profiles;
		$this->fields    = $fields;
		$this->avatars   = $avatars;
		$this->directory = $directory;
		$this->graph     = $graph;
		$this->online    = $online;

		parent::__construct( $policy, $rate_limiter );
	}

	/**
	 * Register the member routes (called on rest_api_init).
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$id_args = array(
			'id' => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
		);

		$directory_args = array(
			'search'   => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'sort'     => array(
				'type'              => 'string',
				'enum'              => array( 'newest', 'active', 'name', 'points' ),
				'default'           => 'name',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'online'   => array(
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
			'location' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'page'     => array(
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
			),
		);

		// Settings-defined custom-field filters (PHASE_03 §8).
		foreach ( $this->fields->custom_fields() as $key => $definition ) {
			$directory_args[ 'field_' . $key ] = array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			);
		}

		$this->register_route(
			'/members',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => fn( $request ) => $this->handle(
						fn() => $this->get_directory( $request )
					),
					'permission_callback' => static function (): bool {
						return true;
					},
					'args'                => $directory_args,
				),
			)
		);

		$this->register_route(
			'/members/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => fn( $request ) => $this->handle(
						fn() => $this->get_profile( (int) $request['id'] )
					),
					'permission_callback' => static function (): bool {
						return true;
					},
					'args'                => $id_args,
				),
			)
		);

		$member_permission = function () {
			if ( ! is_user_logged_in() ) {
				return $this->error(
					'communityhub_auth_required',
					__( 'You must be logged in to perform this action.', 'communityhub' ),
					401
				);
			}

			if ( ! empty( get_user_meta( get_current_user_id(), '_communityhub_suspended', true ) ) ) {
				return $this->error(
					'communityhub_auth_suspended',
					__( 'This account is currently suspended.', 'communityhub' ),
					403
				);
			}

			return true;
		};

		$this->register_route(
			'/members/me',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => fn( $request ) => $this->handle(
						fn() => $this->update_me( $request )
					),
					'permission_callback' => $member_permission,
					'args'                => array(
						'fields' => array(
							'type'              => 'object',
							'required'          => true,
							'sanitize_callback' => null,
						),
					),
				),
			)
		);

		$this->register_route(
			'/members/me/privacy',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => fn( $request ) => $this->handle(
						fn() => $this->update_privacy( $request )
					),
					'permission_callback' => $member_permission,
					'args'                => array(
						'profile_visibility' => array(
							'type'              => 'string',
							'enum'              => ProfileService::VISIBILITY_LEVELS,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'who_can_message'    => array(
							'type'              => 'string',
							'enum'              => ProfileService::MESSAGING_LEVELS,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'show_online_status' => array(
							'type'              => 'boolean',
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
						'field_privacy'      => array(
							'type'              => 'object',
							'sanitize_callback' => null,
						),
					),
				),
			)
		);

		foreach ( array(
			'avatar' => 'upload_avatar',
			'cover'  => 'upload_cover',
		) as $asset => $method ) {
			$this->register_route(
				'/members/me/' . $asset,
				array(
					array(
						'methods'             => 'POST',
						'callback'            => $this->rate_limited(
							'member_upload',
							array(
								'max'    => 30,
								'window' => HOUR_IN_SECONDS,
							),
							fn( $request ) => $this->handle(
								fn() => $this->$method( $request )
							)
						),
						'permission_callback' => $member_permission,
						'args'                => array(),
					),
				)
			);
		}

		$this->register_route(
			'/members/(?P<id>[\d]+)/activity',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => fn( $request ) => $this->handle(
						fn() => $this->get_activity_stub( (int) $request['id'] )
					),
					'permission_callback' => static function (): bool {
						return true;
					},
					'args'                => $id_args,
				),
			)
		);

		foreach ( array( 'friends', 'followers', 'following' ) as $list ) {
			$this->register_route(
				'/members/(?P<id>[\d]+)/' . $list,
				array(
					array(
						'methods'             => 'GET',
						'callback'            => fn( $request ) => $this->handle(
							fn() => $this->get_graph_list( $list, (int) $request['id'] )
						),
						'permission_callback' => static function (): bool {
							return true;
						},
						'args'                => $id_args,
					),
				)
			);
		}
	}

	/**
	 * GET /members — the privacy-filtered directory (guest+). Response
	 * headers carry X-WP-Total / X-WP-TotalPages (REST_API_SPECIFICATION.md
	 * §1).
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response
	 */
	private function get_directory( \WP_REST_Request $request ) {
		$field_filters = array();

		foreach ( array_keys( $this->fields->custom_fields() ) as $key ) {
			$value = (string) $request->get_param( 'field_' . $key );

			if ( '' !== $value ) {
				$field_filters[ $key ] = $value;
			}
		}

		$result = $this->directory->query(
			array(
				'search'        => (string) $request->get_param( 'search' ),
				'sort'          => (string) $request->get_param( 'sort' ),
				'online'        => (bool) $request->get_param( 'online' ),
				'location'      => (string) $request->get_param( 'location' ),
				'field_filters' => $field_filters,
				'page'          => (int) $request->get_param( 'page' ),
				'viewer_id'     => get_current_user_id(),
				'viewer_is_admin' => current_user_can( 'manage_options' ),
			)
		);

		$response = rest_ensure_response( $result );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) $result['pages'] );

		return $this->no_cache( $response );
	}

	/**
	 * GET /members/{id} — the public profile per the target's privacy level.
	 * Missing members answer 404; denied privacy answers 403
	 * `communityhub_privacy_blocked` (the §10 contract).
	 *
	 * @param int $target_id Profile owner.
	 * @return array<string, mixed>
	 */
	private function get_profile( int $target_id ): array {
		if ( ! get_userdata( $target_id ) ) {
			throw new \CommunityHub\Core\Exception\NotFound( __( 'That member does not exist.', 'communityhub' ) );
		}

		if ( ! $this->policy->can_view_profile( $target_id ) ) {
			throw new \CommunityHub\Core\Exception\PrivacyBlocked( __( 'This profile is not available.', 'communityhub' ) );
		}

		$viewer_id = get_current_user_id();
		$privacy   = $this->profiles->get_privacy( $target_id );

		$payload = array(
			'id'           => $target_id,
			'username'     => (string) get_userdata( $target_id )->user_login,
			'display_name' => (string) get_userdata( $target_id )->display_name,
			'fields'       => $this->profiles->get_fields( $target_id, $this->viewer_level( $target_id, $viewer_id ) ),
			'avatar'       => $this->avatars->avatar_url( $target_id ),
			'cover'        => $this->avatars->cover_url( $target_id ),
			'initials'     => $this->avatars->initials( $target_id ),
			'counters'     => $this->profiles->counters( $target_id ),
			'online'       => $privacy['show_online_status'] ? $this->online->is_online( $target_id ) : null,
			'registered'   => (string) get_userdata( $target_id )->user_registered,
		);

		if ( $viewer_id > 0 && $viewer_id !== $target_id ) {
			$payload['relationship'] = $this->graph->relationship( $viewer_id, $target_id );
		}

		return $payload;
	}

	/**
	 * PATCH /members/me — registry-validated update of own profile fields.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return array<string, mixed>
	 */
	private function update_me( \WP_REST_Request $request ): array {
		$user_id = get_current_user_id();
		$fields  = (array) $request->get_param( 'fields' );

		$stored = $this->profiles->update_profile( $user_id, $fields );

		return array(
			'id'     => $user_id,
			'stored' => $stored,
			'fields' => $this->profiles->get_fields( $user_id, 'owner' ),
		);
	}

	/**
	 * PATCH /members/me/privacy — profile visibility, messaging rule, online
	 * status and field-level privacy.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return array<string, mixed>
	 */
	private function update_privacy( \WP_REST_Request $request ): array {
		$user_id = get_current_user_id();

		$privacy = array(
			'field_privacy' => (array) ( $request->get_param( 'field_privacy' ) ?? array() ),
		);

		foreach ( array( 'profile_visibility', 'who_can_message', 'show_online_status' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$privacy[ $key ] = $request->get_param( $key );
			}
		}

		return array(
			'id'       => $user_id,
			'privacy'  => $this->profiles->update_privacy( $user_id, $privacy ),
		);
	}

	/**
	 * POST /members/me/avatar — UploadGuard processing plus the 512x512 crop.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return array<string, mixed>
	 */
	private function upload_avatar( \WP_REST_Request $request ): array {
		$file = (array) ( $request->get_file_params()['file'] ?? array() );

		return $this->avatars->upload_avatar( get_current_user_id(), $file );
	}

	/**
	 * POST /members/me/cover — UploadGuard processing plus the 1600x400 fit.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return array<string, mixed>
	 */
	private function upload_cover( \WP_REST_Request $request ): array {
		$file = (array) ( $request->get_file_params()['file'] ?? array() );

		return $this->avatars->upload_cover( get_current_user_id(), $file );
	}

	/**
	 * GET /members/{id}/activity — the PHASE_04 stub: an empty list with the
	 * note header until the activity engine ships (PHASE_03 §8).
	 *
	 * @param int $target_id Profile owner.
	 * @return \WP_REST_Response
	 */
	private function get_activity_stub( int $target_id ) {
		if ( ! get_userdata( $target_id ) ) {
			throw new \CommunityHub\Core\Exception\NotFound( __( 'That member does not exist.', 'communityhub' ) );
		}

		if ( ! $this->policy->can_view_profile( $target_id ) ) {
			throw new \CommunityHub\Core\Exception\PrivacyBlocked( __( 'This profile is not available.', 'communityhub' ) );
		}

		$response = rest_ensure_response( array() );
		$response->header( 'X-WP-Total', '0' );
		$response->header(
			'X-CommunityHub-Note',
			__( 'The activity engine arrives with the next release; this list is empty until then.', 'communityhub' )
		);

		return $this->no_cache( $response );
	}

	/**
	 * GET /members/{id}/friends|followers|following — the social graph lists,
	 * filtered by profile privacy for the viewer.
	 *
	 * @param string $list     List slug.
	 * @param int    $target_id Profile owner.
	 * @return array<string, mixed>
	 */
	private function get_graph_list( string $list, int $target_id ): array {
		if ( ! get_userdata( $target_id ) ) {
			throw new \CommunityHub\Core\Exception\NotFound( __( 'That member does not exist.', 'communityhub' ) );
		}

		if ( ! $this->policy->can_view_profile( $target_id ) ) {
			throw new \CommunityHub\Core\Exception\PrivacyBlocked( __( 'This profile is not available.', 'communityhub' ) );
		}

		$ids = match ( $list ) {
			'friends'   => $this->graph->friends( $target_id ),
			'followers' => $this->graph->followers( $target_id ),
			default     => $this->graph->following( $target_id ),
		};

		$viewer_id = get_current_user_id();
		$visible   = array_values(
			array_filter(
				$ids,
				fn( int $member_id ): bool => $this->policy->can_view_profile( $member_id )
			)
		);

		if ( ! empty( $visible ) ) {
			cache_users( $visible );
		}

		$members = array();

		foreach ( $visible as $member_id ) {
			$user = get_userdata( $member_id );

			if ( ! $user ) {
				continue;
			}

			$members[] = array(
				'id'           => (int) $user->ID,
				'username'     => (string) $user->user_login,
				'display_name' => (string) $user->display_name,
				'avatar'       => $this->avatars->avatar_url( (int) $user->ID ),
			);
		}

		$response = rest_ensure_response(
			array(
				'members'  => $members,
				'total'    => count( $members ),
				'viewer_id' => $viewer_id,
			)
		);
		$response->header( 'X-WP-Total', (string) count( $members ) );

		return $this->no_cache( $response );
	}

	/**
	 * The viewer level for privacy-filtered field reads: owner, admin,
	 * member or guest (USER_ROLES_AND_PERMISSIONS.md §5).
	 *
	 * @param int $target_id Profile owner.
	 * @param int $viewer_id  Viewer id.
	 * @return string
	 */
	private function viewer_level( int $target_id, int $viewer_id ): string {
		if ( 0 === $viewer_id ) {
			return 'guest';
		}

		if ( $viewer_id === $target_id ) {
			return 'owner';
		}

		if ( $this->policy->is_community_admin( $viewer_id ) ) {
			return 'admin';
		}

		return 'member';
	}
}
