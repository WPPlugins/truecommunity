<?php
/**
 * User Mention handler.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use WP_REST_Controller;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class User_Mention.
 * Handles user mention functionality and REST API endpoints.
 */
class User_Mention extends WP_REST_Controller {

	use Singleton;

	/**
	 * The namespace of this controller's route.
	 *
	 * @var string
	 */
	protected $namespace = COMPRO_REST_NAMESPACE;

	/**
	 * The base of this controller's route.
	 *
	 * @var string
	 */
	protected $rest_base = 'user-mention';

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register WordPress hooks for user mentions.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Register REST API routes
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the routes for the objects of the controller.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'search_users' ),
					'permission_callback' => array( $this, 'search_users_permissions_check' ),
					'args'                => array(
						'query' => array(
							'description' => __( 'Search query for users.', 'truecommunity' ),
							'type'        => 'string',
							'required'    => false,
							'default'     => '',
						),
						'limit' => array(
							'description' => __( 'Maximum number of users to return.', 'truecommunity' ),
							'type'        => 'integer',
							'default'     => 10,
							'minimum'     => 1,
							'maximum'     => 50,
						),
						'entity_type' => array(
							'description' => __( 'Limit results to members of this entity type.', 'truecommunity' ),
							'type'        => 'string',
							'required'    => false,
							'default'     => '',
							'enum'        => array( '', 'group', 'course' ),
						),
						'entity_id'   => array(
							'description' => __( 'Entity ID to limit results to.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => false,
							'default'     => 0,
						),
						'user_id'     => array(
							'description' => __( 'Return only this user (mention tooltip lookup).', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => false,
							'default'     => 0,
						),
						'username'    => array(
							'description' => __( 'Return only the user with this community username.', 'truecommunity' ),
							'type'        => 'string',
							'required'    => false,
							'default'     => '',
						),
					),
				),
			)
		);
	}

	/**
	 * Check if a given request has access to search users.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function search_users_permissions_check( $request ) {
		$logged_in = compro_rest_logged_in_check();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		// Entity scoped search: only members of that group/course may list its members.
		$entity    = $this->get_entity_member_table( sanitize_key( (string) $request['entity_type'] ) );
		$entity_id = absint( $request['entity_id'] );
		if ( ! empty( $entity ) && $entity_id > 0 && ! $this->is_active_member( $entity, $entity_id, get_current_user_id() ) && ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You are not a member of this group or course.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * IDs of users who have blocked the given user.
	 *
	 * @param int $user_id User ID.
	 * @return int[]
	 */
	protected function get_blocker_ids( int $user_id ): array {
		global $wpdb;
		$cache_key = compro_cache_key( 'User_Mention::get_blocker_ids', array( $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT blocked_by FROM %i WHERE status = 'blocked' AND blocked_by <> %d AND ( user_id = %d OR friend_user_id = %d )",
					$wpdb->prefix . 'compro_friends',
					$user_id,
					$user_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return array_map( 'absint', (array) $cached );
	}

	/**
	 * Search users for mentions.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function search_users( $request ) {
		$query       = isset( $request['query'] ) ? sanitize_text_field( $request['query'] ) : '';
		$limit       = isset( $request['limit'] ) ? absint( $request['limit'] ) : 10;
		$entity_type = isset( $request['entity_type'] ) ? sanitize_key( $request['entity_type'] ) : '';
		$entity_id   = isset( $request['entity_id'] ) ? absint( $request['entity_id'] ) : 0;
		$entity      = $this->get_entity_member_table( $entity_type );

		// Entity membership is enforced in search_users_permissions_check().
		if ( empty( $entity ) || $entity_id <= 0 ) {
			$entity    = array();
			$entity_id = 0;
		}

		// Build user query arguments
		$args = array(
			'number'  => $limit,
			'orderby' => 'display_name',
			'order'   => 'ASC',
		);

		// Pass entity context through to WP_User_Query so the join filter can read it.
		if ( ! empty( $entity ) ) {
			$args['compro_member_table']  = $entity['table'];
			$args['compro_member_column'] = $entity['column'];
			$args['compro_entity_id']     = $entity_id;
		}

		// Tooltip lookup of a single mentioned user.
		$lookup_id       = isset( $request['user_id'] ) ? absint( $request['user_id'] ) : 0;
		$lookup_username = isset( $request['username'] ) ? sanitize_user( $request['username'] ) : '';
		if ( ! $lookup_id && '' !== $lookup_username ) {
			$lookup_id = (int) User_Profile::get_instance()->username_to_user_id( $lookup_username );
			if ( ! $lookup_id ) {
				return rest_ensure_response( array() );
			}
		}
		if ( $lookup_id > 0 ) {
			$args['include'] = array( $lookup_id );
		}

		// Users who blocked the viewer are never suggested or looked up.
		$blocker_ids = $this->get_blocker_ids( get_current_user_id() );
		if ( $lookup_id > 0 && in_array( $lookup_id, $blocker_ids, true ) ) {
			return rest_ensure_response( array() );
		}
		// Fetch a few extra rows; blockers are dropped below.
		$args['number'] = $limit + count( $blocker_ids );

		// Add search query if provided
		if ( ! empty( $query ) ) {
			$args['search']         = '*' . esc_attr( $query ) . '*';
			$args['search_columns'] = compro_user_search_columns();
		}

		// Exclude current user if needed (optional - you might want to include them)
		// $args['exclude'] = array( get_current_user_id() );

		// Get users
		if ( ! empty( $entity ) ) {
			add_action( 'pre_user_query', array( $this, 'filter_users_by_entity_membership' ) );
		}

		$user_query = new \WP_User_Query( $args );
		$users = $user_query->get_results();

		if ( ! empty( $entity ) ) {
			remove_action( 'pre_user_query', array( $this, 'filter_users_by_entity_membership' ) );
		}

		// Format users for response
		$formatted_users = array();
		foreach ( $users as $user ) {
			if ( in_array( (int) $user->ID, $blocker_ids, true ) ) {
				continue;
			}
			if ( count( $formatted_users ) >= $limit ) {
				break;
			}
			$avatar_url = get_avatar_url( $user->ID, array( 'size' => 32 ) );

			// Build the community profile URL (community-slug/u/<username>).
			// The community username is mapped from the user ID in the
			// compro_users table.
			$community_username = User_Profile::get_instance()->user_id_to_username( $user->ID );
			$user_url           = '';
			if ( ! empty( $community_username ) ) {
				$user_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG . '/u/' . $community_username;
			}

			$formatted_users[] = array(
				'id'          => $user->ID,
				'label'       => $user->display_name,
				// Community username, never the WordPress login name.
				'username'    => (string) $community_username,
				'avatar'      => $avatar_url ? $avatar_url : '',
				'email'       => compro_current_user_can_see_email( (int) $user->ID ) ? $user->user_email : '',
				'url'         => $user_url,
			);
		}

		// Return response
		return rest_ensure_response( $formatted_users );
	}

	/**
	 * Map an entity type to its members table and entity column.
	 *
	 * @param string $entity_type Entity type: 'group' or 'course'.
	 * @return array Array with 'table' and 'column' keys, empty array when unsupported.
	 */
	protected function get_entity_member_table( string $entity_type ): array {
		global $wpdb;

		$map = array(
			'group'  => array( 'table' => $wpdb->prefix . 'compro_group_members', 'column' => 'group_id' ),
			'course' => array( 'table' => $wpdb->prefix . 'compro_course_members', 'column' => 'course_id' ),
		);

		return isset( $map[ $entity_type ] ) ? $map[ $entity_type ] : array();
	}

	/**
	 * Check whether a user is an active member of the given entity.
	 *
	 * @param array $entity    Entity table map from get_entity_member_table().
	 * @param int   $entity_id Entity ID.
	 * @param int   $user_id   User ID.
	 * @return bool True when the user has an active membership row.
	 */
	protected function is_active_member( array $entity, int $entity_id, int $user_id ): bool {
		if ( empty( $entity ) || $entity_id <= 0 || $user_id <= 0 ) {
			return false;
		}

		global $wpdb;

		$cache_key = compro_cache_key( 'User_Mention::is_active_member', array( $entity['column'], $entity_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT member_id FROM %i WHERE %i = %d AND member_id = %d AND status = %s LIMIT 1',
					$entity['table'],
					$entity['column'],
					$entity_id,
					$user_id,
					'active'
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$membership = $cached;

		return ! empty( $membership );
	}

	/**
	 * Restrict a mention user query to active members of the requested entity.
	 *
	 * @param \WP_User_Query $query User query object.
	 * @return void
	 */
	public function filter_users_by_entity_membership( $query ): void {
		global $wpdb;

		$table     = isset( $query->query_vars['compro_member_table'] ) ? (string) $query->query_vars['compro_member_table'] : '';
		$column    = isset( $query->query_vars['compro_member_column'] ) ? (string) $query->query_vars['compro_member_column'] : '';
		$entity_id = isset( $query->query_vars['compro_entity_id'] ) ? (int) $query->query_vars['compro_entity_id'] : 0;

		if ( empty( $table ) || empty( $column ) || $entity_id <= 0 ) {
			return;
		}

		// Table and column come from an internal whitelist and are quoted as identifiers.
		$query->query_from  .= $wpdb->prepare( " INNER JOIN %i AS compro_mention_members ON compro_mention_members.member_id = {$wpdb->users}.ID ", $table );
		$query->query_where .= $wpdb->prepare(
			' AND compro_mention_members.%i = %d AND compro_mention_members.status = %s ',
			$column,
			$entity_id,
			'active'
		);
	}
}

