<?php
/**
 * CommunityHub — Member query.
 *
 * Role-scoped, paginated member queries built on WP_User_Query
 * (PHASE_02 §2; reused by the member directory in PHASE_03). Sort keys come
 * from a whitelisted map, search terms are length-capped and the page size
 * is hard-capped at 50 so no route can trigger an unbounded user scan
 * (PERFORMANCE_GUIDELINES.md §2).
 *
 * @package CommunityHub
 */

namespace CommunityHub\Users;

defined( 'ABSPATH' ) || exit;

final class MemberQuery {

        /**
         * Hard cap on per_page (PERFORMANCE_GUIDELINES.md §2).
         *
         * @var int
         */
        public const MAX_PER_PAGE = 50;

        /**
         * Whitelisted sort map: public sort key => WP_User_Query orderby.
         *
         * @var array<string, string>
         */
        private const SORT_MAP = array(
                'display_name' => 'display_name',
                'registered'   => 'registered',
                'user_login'   => 'user_login',
        );

        /**
         * Whitelisted order directions.
         *
         * @var list<string>
         */
        private const ORDER_MAP = array( 'asc', 'desc' );

        /**
         * Run a member query.
         *
         * @param array{role?: string, search?: string, sort?: string, order?: string, page?: int, per_page?: int} $args Query args.
         * @return array{members: list<array<string, mixed>>, total: int, pages: int, page: int, per_page: int}
         */
        public function query( array $args = array() ): array {
                $page    = max( 1, isset( $args['page'] ) ? (int) $args['page'] : 1 );
                $per_page = min( self::MAX_PER_PAGE, max( 1, isset( $args['per_page'] ) ? (int) $args['per_page'] : 20 ) );

                $sort = isset( self::SORT_MAP[ (string) ( $args['sort'] ?? '' ) ] )
                        ? (string) $args['sort']
                        : 'display_name';

                $order = in_array( strtolower( (string) ( $args['order'] ?? '' ) ), self::ORDER_MAP, true )
                        ? strtolower( (string) $args['order'] )
                        : 'asc';

                $wp_args = array(
                        'number'  => $per_page,
                        'paged'   => $page,
                        'orderby' => self::SORT_MAP[ $sort ],
                        'order'   => strtoupper( $order ),
                        'fields'  => 'all_with_meta',
                );

                $role = (string) ( $args['role'] ?? '' );

                if ( '' !== $role ) {
                        $wp_args['role'] = $role;
                }

                $search = \CommunityHub\Security\Sanitize::search_term( (string) ( $args['search'] ?? '' ), 60 );

                if ( '' !== $search ) {
                        $wp_args['search'] = '*' . $search . '*';
                        $wp_args['search_columns'] = array( 'user_login', 'user_email', 'display_name' );
                }

                $wp_query = new \WP_User_Query( $wp_args );
                $total    = (int) $wp_query->get_total();
                $members  = array();

                foreach ( $wp_query->get_results() as $user ) {
                        if ( ! $user instanceof \WP_User ) {
                                continue;
                        }

                        $members[] = array(
                                'id'           => (int) $user->ID,
                                'username'     => $user->user_login,
                                'display_name' => $user->display_name,
                                'roles'        => array_values( $user->roles ),
                                'registered'   => $user->user_registered,
                        );
                }

                return array(
                        'members'  => $members,
                        'total'    => $total,
                        'pages'    => (int) ceil( $total / $per_page ),
                        'page'     => $page,
                        'per_page' => $per_page,
                );
        }
}