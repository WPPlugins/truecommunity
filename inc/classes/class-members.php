<?php
/**
 * Members handler.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use Compro\Classes\Activity_Logs;
use WP_REST_Controller;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Members.
 * Handles members functionality and REST API endpoints.
 */
class Members extends WP_REST_Controller {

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
	protected $rest_base = 'members';

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register WordPress hooks for members.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Register REST API routes
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		// Presence: every community REST call stamps the caller as active.
		add_filter( 'rest_pre_dispatch', array( $this, 'stamp_presence' ), 10, 3 );
		// Logging out drops the member from the roster right away.
		add_action( 'wp_logout', array( $this, 'clear_presence' ) );
	}

	/**
	 * Meta key holding the last active timestamp.
	 *
	 * User meta is network wide, so each site keeps its own key on multisite.
	 *
	 * @return string
	 */
	public static function presence_meta_key(): string {
		return is_multisite() ? 'compro_last_active_' . get_current_blog_id() : 'compro_last_active';
	}

	/**
	 * Stamp the current user as active on community REST requests.
	 *
	 * Writes at most once a minute per user so a busy page costs one meta read.
	 *
	 * @param mixed            $result  Dispatch result to short-circuit with.
	 * @param \WP_REST_Server  $server  REST server instance.
	 * @param \WP_REST_Request $request Current request.
	 * @return mixed Untouched dispatch result.
	 */
	public function stamp_presence( $result, $server, $request ) {
		$user_id = get_current_user_id();
		$route   = (string) $request->get_route();

		if ( ! $user_id || 0 !== strpos( $route, '/' . $this->namespace ) ) {
			return $result;
		}

		// The roster card polls itself on a timer, so stamping on its own read
		// would keep an abandoned tab "online" for as long as it stays open.
		if ( '/' . $this->namespace . '/' . $this->rest_base . '/online' === $route ) {
			return $result;
		}

		$key  = self::presence_meta_key();
		$rows = get_user_meta( $user_id, $key, false );

		// Concurrent first requests can each add a row; a duplicate would count
		// the member twice in the online query, so collapse it here.
		if ( count( $rows ) > 1 ) {
			delete_user_meta( $user_id, $key );
			$rows = array();
		}

		$last = $rows ? (int) $rows[0] : 0;

		if ( time() - $last >= MINUTE_IN_SECONDS ) {
			update_user_meta( $user_id, $key, time() );
		}

		return $result;
	}

	/**
	 * Register the routes for the objects of the controller.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// GET /members/all
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/all',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_all_members' ),
					'permission_callback' => array( $this, 'get_all_members_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
			)
		);

		// GET /members/online
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/online',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_online_members' ),
					'permission_callback' => array( $this, 'get_all_members_permissions_check' ),
					'args'                => array(
						'per_page' => array(
							'description'       => __( 'Maximum number of members to return.', 'truecommunity' ),
							'type'              => 'integer',
							'default'           => 8,
							'sanitize_callback' => 'absint',
						),
						'window' => array(
							'description'       => __( 'How many minutes count as online.', 'truecommunity' ),
							'type'              => 'integer',
							'default'           => 5,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// GET /members/friends
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/friends',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_friends' ),
					'permission_callback' => array( $this, 'get_friends_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
			)
		);

		// GET /members/blocked-users
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/blocked-users',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_blocked_users' ),
					'permission_callback' => array( $this, 'get_blocked_users_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
			)
		);

		// GET /members/pending-requests
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/pending-requests',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_pending_requests' ),
					'permission_callback' => array( $this, 'get_pending_requests_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
			)
		);

		// GET /members/sent-requests
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/sent-requests',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_sent_requests' ),
					'permission_callback' => array( $this, 'get_sent_requests_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
			)
		);

		// POST /members/relationship
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/relationship',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update_relationship' ),
					'permission_callback' => array( $this, 'update_relationship_permissions_check' ),
					'args'                => array(
						'member_id'          => array(
							'description'       => __( 'Target member user ID.', 'truecommunity' ),
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'relationship_type'  => array(
							'description'       => __( 'Relationship action type (addFriend, unfriend, acceptRequest, rejectRequest, cancelRequest, blockUser, unblockUser).', 'truecommunity' ),
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
			)
		);
	}

	/**
	 * Check if request has access to update member relationship.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error True if allowed, WP_Error otherwise.
	 */
	public function update_relationship_permissions_check( $request ) {
		$logged_in = compro_rest_logged_in_check();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		$current_user_id = get_current_user_id();
		$member_id       = absint( $request->get_param( 'member_id' ) );
		if ( $member_id <= 0 || $member_id === $current_user_id || ! get_userdata( $member_id ) || ! is_user_member_of_blog( $member_id ) ) {
			return new \WP_Error(
				'compro_invalid_member_id',
				__( 'Invalid member id.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$relationship_type = strtolower( trim( (string) $request->get_param( 'relationship_type' ) ) );
		$allowed_types     = array( 'addfriend', 'unfriend', 'acceptrequest', 'rejectrequest', 'cancelrequest', 'blockuser', 'unblockuser' );
		if ( ! in_array( $relationship_type, $allowed_types, true ) ) {
			return new \WP_Error(
				'compro_invalid_relationship_type',
				__( 'Invalid relationship type.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// A block stops every action except the blocker lifting it.
		if ( 'unblockuser' !== $relationship_type && is_wp_error( $this->check_if_user_blocked( $current_user_id, $member_id, 'friend' ) ) ) {
			return new \WP_Error(
				'compro_relationship_blocked',
				__( 'Relationship row not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		if ( in_array( $relationship_type, array( 'addfriend', 'blockuser' ), true ) ) {
			return true;
		}

		$existing = $this->get_relationship_row( $current_user_id, $member_id, 'friend' );
		if ( ! $existing ) {
			return new \WP_Error(
				'compro_relationship_not_found',
				__( 'Relationship row not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// Each action is only valid for a specific row state and direction.
		$row_status   = (string) $existing->status;
		$is_recipient = ( (int) $existing->friend_user_id === $current_user_id );
		$is_sender    = ( (int) $existing->user_id === $current_user_id );

		switch ( $relationship_type ) {
			case 'acceptrequest':
			case 'rejectrequest':
				// Only the recipient of a pending request may accept or reject it.
				$is_valid_state = ( 'pending' === $row_status && $is_recipient );
				break;
			case 'cancelrequest':
				// Only the sender of a pending request may cancel it.
				$is_valid_state = ( 'pending' === $row_status && $is_sender );
				break;
			case 'unfriend':
				$is_valid_state = ( 'approved' === $row_status );
				break;
			case 'unblockuser':
				// Only the user who created the block may remove it.
				$is_valid_state = ( 'blocked' === $row_status && (int) $existing->blocked_by === $current_user_id );
				break;
			default:
				$is_valid_state = false;
		}

		if ( ! $is_valid_state ) {
			return new \WP_Error(
				'compro_relationship_not_allowed',
				__( 'This action is not allowed for the current relationship.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Relationship row between two users in either direction.
	 *
	 * @param int    $user_a User A.
	 * @param int    $user_b User B.
	 * @param string $type   Relationship type.
	 * @return object|null
	 */
	protected function get_relationship_row( int $user_a, int $user_b, string $type = 'friend' ) {
		global $wpdb;
		$cache_key = compro_cache_key( 'Members::update_relationship', array( $type, $user_a, $user_b ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT *
					 FROM %i
					 WHERE type = %s
					   AND (
							( user_id = %d AND friend_user_id = %d )
						 OR ( user_id = %d AND friend_user_id = %d )
					   )
					 LIMIT 1",
					$wpdb->prefix . 'compro_friends',
					$type,
					$user_a,
					$user_b,
					$user_b,
					$user_a
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return $cached;
	}

	/**
	 * Check if either user is blocked by the other.
	 *
	 * @param int $current_user_id Current user ID.
	 * @param int $member_id Member user ID.
	 * @param string $type Relationship type (default: 'friend').
	 * @return WP_Error|false Returns WP_Error if blocked, false otherwise.
	 */
	protected function check_if_user_blocked( $current_user_id, $member_id, $type = 'friend' ) {
		global $wpdb;
		$table = $wpdb->prefix . 'compro_friends';

		$cache_key = compro_cache_key( 'Members::check_if_user_blocked', array( $type, $current_user_id, $member_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT *
					 FROM %i
					 WHERE type = %s
					   AND status = %s
					   AND (
							( user_id = %d AND friend_user_id = %d )
						 OR ( user_id = %d AND friend_user_id = %d )
					   )
					 LIMIT 1",
					$table,
					(string) $type,
					'blocked',
					(int) $current_user_id,
					(int) $member_id,
					(int) $member_id,
					(int) $current_user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$blocked_check = $cached;

		if ( $blocked_check ) {
			// Check who blocked whom
			$is_current_user_blocked = ( (int) $blocked_check->blocked_by === (int) $member_id );
			$is_member_blocked = ( (int) $blocked_check->blocked_by === (int) $current_user_id );

			if ( $is_current_user_blocked ) {
				return new \WP_Error(
					'compro_user_blocked',
					__( 'You have been blocked by this user.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}

			if ( $is_member_blocked ) {
				return new \WP_Error(
					'compro_user_blocked',
					__( 'This user is blocked. Please unblock them first.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
		}

		return false;
	}

	/**
	 * Update relationship between current user and a member.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_relationship( $request ) {
		$current_user_id = get_current_user_id();
		$type = 'friend';

		$format_relationship_item = static function ( $row ) {
			if ( ! $row ) {
				return null;
			}

			return array(
				'id'             => isset( $row->id ) ? (int) $row->id : 0,
				'user_id'        => isset( $row->user_id ) ? (int) $row->user_id : 0,
				'friend_user_id' => isset( $row->friend_user_id ) ? (int) $row->friend_user_id : 0,
				'type'           => isset( $row->type ) ? (string) $row->type : '',
				'status'         => isset( $row->status ) ? (string) $row->status : '',
				'blocked_by'     => ( isset( $row->blocked_by ) && null !== $row->blocked_by ) ? (int) $row->blocked_by : null,
				'updated_at'     => isset( $row->updated_at ) ? (string) $row->updated_at : '',
			);
		};

		// Target, action type, block and row-state rules are enforced in update_relationship_permissions_check().
		$member_id         = absint( $request->get_param( 'member_id' ) );
		$relationship_type = strtolower( trim( (string) $request->get_param( 'relationship_type' ) ) );

		global $wpdb;
		$table    = $wpdb->prefix . 'compro_friends';
		$now      = current_time( 'mysql' );
		$existing = $this->get_relationship_row( $current_user_id, $member_id, $type );

		if ( $relationship_type === 'addfriend' ) {
			// If row already exists, just return it.
			if ( $existing ) {
				return rest_ensure_response(
					array(
						'success'     => true,
						'action_type' => 'add',
						'item'        => $format_relationship_item( $existing ),
					)
				);
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$ok = $wpdb->insert(
				$table,
				array(
					'user_id'        => (int) $current_user_id,
					'friend_user_id' => (int) $member_id,
					'type'           => (string) $type,
					'status'         => 'pending',
					'updated_at'     => $now,
				),
				array( '%d', '%d', '%s', '%s', '%s' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

			if ( false === $ok ) {
				return new \WP_Error(
					'compro_db_error',
					__( 'Failed to create relationship.', 'truecommunity' ),
					array( 'status' => 500 )
				);
			}

			$created = null;
			if ( ! empty( $wpdb->insert_id ) ) {
				$cache_key = compro_cache_key( 'Members::update_relationship:2', array( $wpdb->insert_id ) );
				$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
				if ( ! $found ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
					$cached = $wpdb->get_row(
						$wpdb->prepare(
							"SELECT * FROM %i WHERE id = %d LIMIT 1",
							$table,
							(int) $wpdb->insert_id
						)
					);
					wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
				}
				$created = $cached;
			}

			if ( ! $created ) {
				$cache_key = compro_cache_key( 'Members::update_relationship:3', array( $current_user_id, $member_id, $type ) );
				$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
				if ( ! $found ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
					$cached = $wpdb->get_row(
						$wpdb->prepare(
							"SELECT * FROM %i WHERE user_id = %d AND friend_user_id = %d AND type = %s LIMIT 1",
							$table,
							(int) $current_user_id,
							(int) $member_id,
							(string) $type
						)
					);
					wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
				}
				$created = $cached;
			}

			$this->log_relationship_updated( $relationship_type, $current_user_id, $member_id );
			$this->notify_relationship( $relationship_type, $current_user_id, $member_id );

			return rest_ensure_response(
				array(
					'success'     => true,
					'action_type' => 'add',
					'item'        => $format_relationship_item( $created ),
				)
			);
		}

		// Delete actions: unfriend, rejectrequest, cancelrequest, unblockuser
		if ( $relationship_type === 'unfriend' || $relationship_type === 'rejectrequest' || $relationship_type === 'cancelrequest' || $relationship_type === 'unblockuser' ) {
			$existing_item = $format_relationship_item( $existing );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$deleted = $wpdb->delete(
				$table,
				array(
					'id' => (int) $existing->id,
				),
				array( '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

			if ( false === $deleted ) {
				return new \WP_Error(
					'compro_db_error',
					__( 'Failed to delete relationship.', 'truecommunity' ),
					array( 'status' => 500 )
				);
			}

			$this->log_relationship_updated( $relationship_type, $current_user_id, $member_id );

			return rest_ensure_response(
				array(
					'success'     => true,
					'action_type' => 'delete',
					'item'        => $existing_item,
				)
			);
		}

		// Update actions: acceptrequest -> approved, blockuser -> blocked
		if ( $relationship_type === 'acceptrequest' ) {
			$update_data   = array(
				'status'     => 'approved',
				'updated_at' => $now,
			);
			$update_format = array( '%s', '%s' );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$updated = $wpdb->update(
				$table,
				$update_data,
				array(
					'id' => (int) $existing->id,
				),
				$update_format,
				array( '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

			if ( false === $updated ) {
				return new \WP_Error(
					'compro_db_error',
					__( 'Failed to update relationship.', 'truecommunity' ),
					array( 'status' => 500 )
				);
			}

			$cache_key = compro_cache_key( 'Members::update_relationship:4', array( $existing->id ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT * FROM %i WHERE id = %d LIMIT 1",
						$table,
						(int) $existing->id
					)
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$updated_item = $cached;

			$this->log_relationship_updated( $relationship_type, $current_user_id, $member_id );
			$this->notify_relationship( $relationship_type, $current_user_id, $member_id );

			return rest_ensure_response(
				array(
					'success'     => true,
					'action_type' => 'update',
					'item'        => $format_relationship_item( $updated_item ? $updated_item : $existing ),
				)
			);
		}

		if ( $relationship_type === 'blockuser' ) {
			// If there is no relationship row yet, create it as blocked.
			if ( ! $existing ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$ok = $wpdb->insert(
					$table,
					array(
						'user_id'        => (int) $current_user_id,
						'friend_user_id' => (int) $member_id,
						'type'           => (string) $type,
						'status'         => 'blocked',
						'blocked_by'     => (int) $current_user_id,
						'updated_at'     => $now,
					),
					array( '%d', '%d', '%s', '%s', '%d', '%s' )
				);
				wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

				if ( false === $ok ) {
					return new \WP_Error(
						'compro_db_error',
						__( 'Failed to create relationship.', 'truecommunity' ),
						array( 'status' => 500 )
					);
				}

				$cache_key = compro_cache_key( 'Members::update_relationship:5', array( $current_user_id, $member_id, $type ) );
				$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
				if ( ! $found ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
					$cached = $wpdb->get_row(
						$wpdb->prepare(
							"SELECT * FROM %i WHERE user_id = %d AND friend_user_id = %d AND blocked_by = %d AND type = %s LIMIT 1",
							$table,
							(int) $current_user_id,
							(int) $member_id,
							(int) $current_user_id,
							(string) $type
						)
					);
					wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
				}
				$created = $cached;

				$this->log_relationship_updated( $relationship_type, $current_user_id, $member_id );

				return rest_ensure_response(
					array(
						'success'     => true,
						'action_type' => 'add',
						'item'        => $format_relationship_item( $created ),
					)
				);
			}

			$update_data   = array(
				'status'     => 'blocked',
				'updated_at' => $now,
				'blocked_by' => (int) $current_user_id,
			);
			$update_format = array( '%s', '%s', '%d' );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$updated = $wpdb->update(
				$table,
				$update_data,
				array(
					'id' => (int) $existing->id,
				),
				$update_format,
				array( '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

			if ( false === $updated ) {
				return new \WP_Error(
					'compro_db_error',
					__( 'Failed to update relationship.', 'truecommunity' ),
					array( 'status' => 500 )
				);
			}

			$cache_key = compro_cache_key( 'Members::update_relationship:6', array( $existing->id ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT * FROM %i WHERE id = %d LIMIT 1",
						$table,
						(int) $existing->id
					)
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$updated_item = $cached;

			$this->log_relationship_updated( $relationship_type, $current_user_id, $member_id );

			return rest_ensure_response(
				array(
					'success'     => true,
					'action_type' => 'update',
					'item'        => $format_relationship_item( $updated_item ? $updated_item : $existing ),
				)
			);
		}

		// Should not reach here due to allowed_types check.
		return new \WP_Error(
			'compro_invalid_relationship_type',
			__( 'Invalid relationship type.', 'truecommunity' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Get collection parameters for the members.
	 *
	 * @return array Collection parameters.
	 */
	public function get_collection_params() {
		return array(
			'per_page'       => array(
				'description'       => __( 'Maximum number of items to be returned in result set.', 'truecommunity' ),
				'type'              => 'integer',
				'default'           => \Compro\Classes\Settings\General::get_content_per_page(),
				'minimum'           => 1,
				'maximum'           => 100,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'page'           => array(
				'description' => __( 'Current page of the collection.', 'truecommunity' ),
				'type'        => 'integer',
				'default'     => 1,
				'minimum'     => 1,
			),
			'search'         => array(
				'description' => __( 'Limit results to those matching a string.', 'truecommunity' ),
				'type'        => 'string',
			),
			'search_title'   => array(
				'description' => __( 'Limit results to those matching a string in title.', 'truecommunity' ),
				'type'        => 'string',
			),
			'search_content' => array(
				'description' => __( 'Limit results to those matching a string in content.', 'truecommunity' ),
				'type'        => 'string',
			),
			'last_item_id'    => array(
				'description' => __( 'Get items before this user ID (cursor pagination).', 'truecommunity' ),
				'type'        => 'integer',
			),
		);
	}

	/**
	 * Check if a given request has access to get all members.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function get_all_members_permissions_check( $request ) {
		return is_user_logged_in();
	}

	/**
	 * Get all members.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_all_members( $request ) {
		$result = $this->get_members_data( $request );

		return rest_ensure_response(
			array(
				'items' => $result['items'],
				'meta'  => $result['meta'],
			)
		);
	}

	/**
	 * Check if a given request has access to get friends.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function get_friends_permissions_check( $request ) {
		return is_user_logged_in();
	}

	/**
	 * Get friends.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_friends( $request ) {
		$result = $this->get_members_data( $request, 'friends' );

		return rest_ensure_response(
			array(
				'items' => $result['items'],
				'meta'  => $result['meta'],
			)
		);
	}

	/**
	 * Check if a given request has access to get blocked users.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function get_blocked_users_permissions_check( $request ) {
		return is_user_logged_in();
	}

	/**
	 * Get blocked users.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_blocked_users( $request ) {
		$result = $this->get_members_data( $request, 'blocked_users' );

		return rest_ensure_response(
			array(
				'items' => $result['items'],
				'meta'  => $result['meta'],
			)
		);
	}

	/**
	 * Check if a given request has access to get pending requests.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function get_pending_requests_permissions_check( $request ) {
		return is_user_logged_in();
	}

	/**
	 * Get pending requests.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_pending_requests( $request ) {
		$result = $this->get_members_data( $request, 'pending_requests' );

		return rest_ensure_response(
			array(
				'items' => $result['items'],
				'meta'  => $result['meta'],
			)
		);
	}

	/**
	 * Check if a given request has access to get sent requests.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function get_sent_requests_permissions_check( $request ) {
		return is_user_logged_in();
	}

	/**
	 * Get sent requests.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_sent_requests( $request ) {
		$result = $this->get_members_data( $request, 'sent_requests' );

		return rest_ensure_response(
			array(
				'items' => $result['items'],
				'meta'  => $result['meta'],
			)
		);
	}

	/**
	 * Get members data based on type.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @param string         $type    Type of members to get (all, friends, blocked_users, pending_requests, sent_requests).
	 * @return array Array of formatted user data.
	 */
	protected function get_members_data( $request, $type = 'all' ) {
		$per_page     = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : \Compro\Classes\Settings\General::get_content_per_page();
		$search       = isset( $request['search'] ) ? sanitize_text_field( $request['search'] ) : '';
		$search_title = isset( $request['search_title'] ) ? sanitize_text_field( $request['search_title'] ) : '';
		$search_content = isset( $request['search_content'] ) ? sanitize_text_field( $request['search_content'] ) : '';
		$last_user_id = isset( $request['last_item_id'] ) ? absint( $request['last_item_id'] ) : 0;

		$query_args = array(
			'search'       => $search,
			'type'         => $type,
			'last_user_id' => $last_user_id,
		);

		// Raw rows with the joined friendship columns
		$user_query    = $this->build_user_query( $per_page, $query_args );
		$query_results = (array) $user_query->get_results();

		if ( empty( $query_results ) ) {
			$total = $this->get_members_total( $query_args );

			return array(
				'items' => array(),
				'meta'  => array(
					'total'       => $total,
					'total_items' => $total,
					'has_more'    => false,
				),
			);
		}

		$formatted_users = array();

		foreach ( $query_results as $user ) {
			$formatted_users[] = $this->format_user_data( $user );
		}

		$meta_data = $this->get_members_metadata( $last_user_id, $per_page, $query_args );

		$total = isset( $meta_data['total_items'] ) ? $meta_data['total_items'] : 0;

		$meta = array(
			'total'       => $total,
			'total_items' => $total,
			'has_more'    => isset( $meta_data['has_more'] ) ? $meta_data['has_more'] : false,
		);
		if ( isset( $meta_data['last_item_id'] ) && ! empty( $meta_data['last_item_id'] ) && $meta['has_more'] ) {
			$meta['last_item_id'] = $meta_data['last_item_id'];
		}

		return [
			'items' => $formatted_users,
			'meta'  => $meta,
		];
	}

	/**
	 * Normalize the shared member-list args, dropping the cursor so counting and
	 * paging always describe the same set of members.
	 *
	 * @param array $args Optional. Arguments array with keys: 'search', 'type'.
	 * @return array Normalized args.
	 */
	private function normalize_members_args( array $args = array() ): array {
		return array(
			'search' => isset( $args['search'] ) ? $args['search'] : '',
			'type'   => isset( $args['type'] ) ? $args['type'] : 'all',
		);
	}

	/**
	 * Get total count of members matching the current filters.
	 *
	 * @param array $args Optional. Arguments array with keys: 'search', 'type'.
	 * @return int Total count of members.
	 */
	private function get_members_total( array $args = array() ): int {
		$query = $this->build_user_query( 1, $this->normalize_members_args( $args ) );

		return (int) $query->get_total();
	}

	/**
	 * Get metadata data for users (can be used without API request).
	 *
	 * @param int   $last_item_id Optional. Last user ID to calculate has_more.
	 * @param int   $per_page     Optional. Number of users per page.
	 * @param array $args         Optional. Arguments array with keys: 'search', 'type'.
	 * @return array Array with 'total_items', 'has_more', 'last_item_id' on success.
	 */
	public function get_members_metadata( int $last_item_id = 0, int $per_page = 20, array $args = array() ): array {
		$meta_args = $this->normalize_members_args( $args );

		$total = $this->get_members_total( $meta_args );

		$has_more             = false;
		$current_page_last_id = null;

		// per_page = -1 returns every member, so there is never a next page.
		if ( $per_page < 1 ) {
			return array(
				'total_items' => $total,
				'has_more'    => false,
			);
		}

		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			$query_args  = array_merge( $meta_args, array( 'last_user_id' => $last_item_id ) );
			$check_query = $this->build_user_query( $per_page + 1, $query_args );
			$has_more    = count( $check_query->results ) > $per_page;

			if ( $has_more && ! empty( $check_query->results ) && count( $check_query->results ) > $per_page ) {
				$current_page_last_id = isset( $check_query->results[ $per_page - 1 ]->ID )
					? (int) $check_query->results[ $per_page - 1 ]->ID
					: null;
			}
		} else {
			$has_more = $total > $per_page;

			if ( $has_more ) {
				$check_query = $this->build_user_query( $per_page, $meta_args );
				$check_results = $check_query->results;
				if ( ! empty( $check_results ) ) {
					$last_user            = end( $check_results );
					$current_page_last_id = isset( $last_user->ID ) ? (int) $last_user->ID : null;
				}
			}
		}

		$return_array = array(
			'total_items' => $total,
			'has_more'    => $has_more,
		);

		if ( $has_more && ! empty( $current_page_last_id ) ) {
			$return_array['last_item_id'] = $current_page_last_id;
		}

		return $return_array;
	}

	/**
	 * Build query for users with optional search parameters.
	 *
	 * @param int   $per_page   Users per page.
	 * @param array $args Optional. Arguments array with keys: 'search', 'last_user_id'.
	 * @return WP_User_Query Query object.
	 */
	private function build_user_query( $per_page, $args = array() ) {
		// Extract search parameters from array
		$search = isset( $args['search'] ) ? $args['search'] : '';
		$last_user_id = isset( $args['last_user_id'] ) && ! empty( $args['last_user_id'] ) ? absint( $args['last_user_id'] ) : 0;
		$type = isset( $args['type'] ) ? $args['type'] : 'all';

		// Build user query arguments
		// Array fields make WP_User_Query return raw rows incl. the joined columns; no cache since friendship changes don't bust it.
		$query_args = array(
			'number'        => $per_page,
			'orderby'       => 'ID',
			'order'         => 'DESC',
			'fields'        => array( 'ID' ),
			'cache_results' => false,
		);
		
		// Pass member list "type" through to WP_User_Query so filters can read it.
		// (Use a namespaced key to avoid conflicts with core query vars.)
		$query_args['compro_members_type'] = $type;
		$query_args['last_user_id'] = $last_user_id;

		// Add filter to join friends table
		add_filter( 'pre_user_query', array( $this, 'filter_users_join_friends' ), 10, 1 );
		add_filter( 'pre_user_query', array( $this, 'filter_where_condition' ), 10, 1 );

		// Add search query if provided
		if ( ! empty( $search ) ) {
			$query_args['search']         = '*' . esc_attr( $search ) . '*';
			$query_args['search_columns'] = compro_user_search_columns();
		}

		// Get users
		$user_query = new \WP_User_Query( $query_args );

		// Remove filters after query
		remove_filter( 'pre_user_query', array( $this, 'filter_users_join_friends' ), 10 );
		remove_filter( 'pre_user_query', array( $this, 'filter_where_condition' ), 10 );

		return $user_query;
	}

	/**
	 * Format user data for response.
	 *
	 * @param WP_User $user User object.
	 * @return array Formatted user data.
	 */
	protected function format_user_data( $user ) {
		$avatar_url = get_avatar_url( $user->ID, array( 'size' => 96 ) );
		$user_url   = get_author_posts_url( $user->ID );

		$formatted_data = array(
			'id'          => $user->ID,
			'name'        => $user->display_name,
			'username'    => isset( $user->compro_username ) ? $user->compro_username : '',
			'avatar'      => $avatar_url ? $avatar_url : '',
			'email'       => compro_current_user_can_see_email( (int) $user->ID ) ? $user->user_email : '',
			'url'         => $user_url ? $user_url : '',
			'date'        => $user->user_registered,
			'friend'      => $user->fs_id ? array(
				'id'         => $user->fs_id,
				'user_id'    => $user->fs_user_id,
				'friend_id'  => $user->fs_friend_id,
				'status'     => $user->fs_status,
				'updated_at' => $user->fs_updated_at,
			) : null,
			
		);

		return $formatted_data;
	}

	/**
	 * Members seen in the last few minutes.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function get_online_members( $request ) {
		$per_page = max( 1, min( 20, (int) $request->get_param( 'per_page' ) ) );
		$window   = max( 1, min( 60, (int) $request->get_param( 'window' ) ) );

		$roster = $this->get_online_roster( $per_page, $window );
		$profile = User_Profile::get_instance();
		$items   = array();

		foreach ( $roster['ids'] as $user_id ) {
			$user = get_userdata( $user_id );

			if ( ! $user ) {
				continue;
			}

			$items[] = array(
				'id'       => (int) $user->ID,
				'name'     => $user->display_name,
				'username' => $profile->user_id_to_username( (int) $user->ID ),
				'avatar'   => get_avatar_url( $user->ID, array( 'size' => 96 ) ),
				'is_self'  => (int) $user->ID === get_current_user_id(),
			);
		}

		return rest_ensure_response(
			array(
				'items' => $items,
				'meta'  => array(
					'total'  => $roster['total'],
					'window' => $window,
				),
			)
		);
	}

	/**
	 * The online roster: the newest active user IDs plus how many there are.
	 *
	 * Every open tab polls this, and on a busy community the count runs over a
	 * large usermeta set, so the result is shared for half a minute — presence
	 * is soft data and a slightly stale roster is better than a query storm.
	 *
	 * @param int $per_page How many IDs to return.
	 * @param int $window   Minutes that still count as online.
	 * @return array{ids: int[], total: int}
	 */
	private function get_online_roster( int $per_page, int $window ): array {
		// A transient, not wp_cache: without a persistent object cache the
		// roster has to survive between requests to be worth anything.
		// The salt changes on logout so a departing member does not linger in a
		// roster that was cached seconds earlier.
		$salt      = (string) get_site_transient( 'compro_online_salt' );
		$transient = 'compro_online_' . md5( (string) self::presence_meta_key() . "|{$per_page}|{$window}|{$salt}" );
		$cached    = get_transient( $transient );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		$key   = self::presence_meta_key();
		$since = time() - ( $window * MINUTE_IN_SECONDS );

		// Counted straight off usermeta and grouped by user: WP_User_Query would
		// join the same rows and count a member twice if a stamp ever doubled up.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached in the transient below.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT user_id FROM {$wpdb->usermeta}
				WHERE meta_key = %s AND CAST( meta_value AS UNSIGNED ) >= %d
				GROUP BY user_id
				ORDER BY MAX( CAST( meta_value AS UNSIGNED ) ) DESC
				LIMIT %d",
				$key,
				$since,
				$per_page
			)
		);

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT( DISTINCT user_id ) FROM {$wpdb->usermeta}
				WHERE meta_key = %s AND CAST( meta_value AS UNSIGNED ) >= %d",
				$key,
				$since
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$roster = array(
			'ids'   => array_map( 'intval', (array) $ids ),
			'total' => $total,
		);

		set_transient( $transient, $roster, 30 );

		return $roster;
	}

	/**
	 * WordPress filter callback to join friends table with users query.
	 * This modifies the SQL query generated by WP_User_Query.
	 *
	 * @param WP_User_Query $query The query object.
	 * @return WP_User_Query Modified query.
	 */
	public function filter_users_join_friends( $query ) {
		global $wpdb;
		$current_user_id = get_current_user_id();

		if ( $current_user_id <= 0 ) {
			return $query;
		}

		$friends_table = $wpdb->prefix . 'compro_friends';
		// Read the type that was passed into WP_User_Query args (see build_user_query()).
		// Example values: all, friends, blocked_users, pending_requests, sent_requests
		$type = isset( $query->query_vars['compro_members_type'] ) ? $query->query_vars['compro_members_type'] : 'all';
		
		
		if ( $type === 'all' ) {
			// Join friends table to get friendship data
			// Friendship can be stored in either direction (user_id/friend_user_id),
			// so match the other user regardless of which side current user is on.
			// Single JOIN optimized for both friendship data and blocked check
			$query->query_from .= $wpdb->prepare(
				" LEFT JOIN %i AS f1 ON ( ( {$wpdb->users}.ID = f1.friend_user_id AND f1.user_id = %d ) OR ( {$wpdb->users}.ID = f1.user_id AND f1.friend_user_id = %d ) )",
				$friends_table,
				$current_user_id,
				$current_user_id,
			);
		}

		if ( $type === 'friends' ) {
			// Join friends table to get friendship data
			// Friendship can be stored in either direction (user_id/friend_user_id),
			// so match the other user regardless of which side current user is on.
			$query->query_from .= $wpdb->prepare(
				// Support both legacy numeric statuses ('2') and new varchar statuses ('approved').
				" LEFT JOIN %i AS f1 ON ( ( {$wpdb->users}.ID = f1.friend_user_id AND f1.user_id = %d ) OR ( {$wpdb->users}.ID = f1.user_id AND f1.friend_user_id = %d ) ) AND f1.status = %s",
				$friends_table,
				$current_user_id,
				$current_user_id,
				'approved'
			);
		}

		if ( $type === 'pending_requests' ) {
			// Join friends table to get friendship data
			// Join where current user is user_id and user table's ID equals friend_user_id
			$query->query_from .= $wpdb->prepare(
				// Support both legacy numeric statuses ('2') and new varchar statuses ('approved').
				" LEFT JOIN %i AS f1 ON {$wpdb->users}.ID = f1.user_id AND f1.friend_user_id = %d AND f1.status = %s",
				$friends_table,
				$current_user_id,
				'pending'
			);
		}

		if ( $type === 'sent_requests' ) {
			// Join friends table to get friendship data
			// Join where current user is user_id and user table's ID equals friend_user_id
			$query->query_from .= $wpdb->prepare(
				// Support both legacy numeric statuses ('2') and new varchar statuses ('approved').
				" LEFT JOIN %i AS f1 ON {$wpdb->users}.ID = f1.friend_user_id AND f1.user_id = %d AND f1.status = %s",
				$friends_table,
				$current_user_id,
				'pending'
			);
		}

		if ( $type === 'blocked_users' ) {
			// Join friends table to get friendship data for blocked users list.
			// Join the relationship in either direction, but only if it was blocked by the current user.
			// Support both legacy numeric statuses ('3') and new varchar statuses ('blocked').
			$query->query_from .= $wpdb->prepare(
				" LEFT JOIN %i AS f1 ON ( ( {$wpdb->users}.ID = f1.friend_user_id AND f1.user_id = %d ) OR ( {$wpdb->users}.ID = f1.user_id AND f1.friend_user_id = %d ) ) AND f1.status = %s AND f1.blocked_by = %d",
				$friends_table,
				$current_user_id,
				$current_user_id,
				'blocked',
				$current_user_id
			);
		}

		// Make sure we have user table fields - if query_fields is empty or doesn't have user data, add it
		$query->query_fields = "SQL_CALC_FOUND_ROWS {$wpdb->users}.*";
		// Add friendship columns to SELECT
		$query->query_fields .= ", f1.id AS fs_id, f1.user_id AS fs_user_id, f1.friend_user_id AS fs_friend_id, f1.status AS fs_status, f1.updated_at AS fs_updated_at";
		// Add community username from compro_users
		$compro_users_table = $wpdb->base_prefix . 'compro_users';
		$query->query_from .= " LEFT JOIN {$compro_users_table} AS su ON {$wpdb->users}.ID = su.user_id";
		$query->query_fields .= ', su.user_name AS compro_username';

		return $query;
	}

	/**
	 * WordPress filter callback to add custom WHERE clause for cursor-based pagination.
	 * This modifies the SQL query generated by WP_User_Query.
	 *
	 * @param WP_User_Query $query The query object.
	 * @return WP_User_Query Modified query.
	 */
	public function filter_where_condition( $query ) {
		// Add WHERE condition: ID < last_user_id
		global $wpdb;

		$current_user_id = get_current_user_id();
		$type = isset( $query->query_vars['compro_members_type'] ) ? $query->query_vars['compro_members_type'] : 'all';

		// Check if last_user_id is set in query vars
		if ( isset( $query->query_vars['last_user_id'] ) && ! empty( $query->query_vars['last_user_id'] ) ) {
			$last_user_id = absint( $query->query_vars['last_user_id'] );
			$query->query_where .= $wpdb->prepare( " AND {$wpdb->users}.ID < %d", $last_user_id );
		}

		// Exclude blocked users for 'all' type
		// Exclude users who blocked the current user (not users blocked BY current user)
		// If current user blocked someone, they can still see them
		// Only hide users who blocked the current user
		// Using single JOIN with WHERE condition is more efficient than double JOIN
		if ( $type === 'all' ) {
			// Exclude if relationship exists, status is blocked, and blocked_by is the user in results
			// (meaning that user blocked the current user)
			$query->query_where .= $wpdb->prepare(
				" AND NOT ( f1.id IS NOT NULL AND f1.status = %s AND f1.blocked_by = {$wpdb->users}.ID )",
				'blocked'
			);
		}

		// Restrict relationship rows to current user (direction depends on list type).
		if ( $type === 'friends' ) {
			$query->query_where .= $wpdb->prepare( " AND ( f1.user_id = %d OR f1.friend_user_id = %d )", $current_user_id, $current_user_id );
		}
		
		if ( $type === 'pending_requests' ) {
			$query->query_where .= $wpdb->prepare( " AND f1.friend_user_id = %d", $current_user_id );
		}

		if ( $type === 'sent_requests' ) {
			$query->query_where .= $wpdb->prepare( " AND f1.user_id = %d", $current_user_id );
		}

		if ( $type === 'blocked_users' ) {
			$query->query_where .= $wpdb->prepare( " AND f1.blocked_by = %d", $current_user_id );
		}

		return $query;
	}

	/**
	 * Log a relationship action to the activity log.
	 *
	 * @param string $relationship_type The action performed.
	 * @param int    $actor_id          User who performed the action.
	 * @param int    $member_id         Target user.
	 * @return void
	 */
	private function log_relationship_updated( string $relationship_type, int $actor_id, int $member_id ): void {
		$user_profile    = \Compro\Classes\User_Profile::get_instance();
		$actor_username  = $user_profile->user_id_to_username( $actor_id );
		$member_username = $user_profile->user_id_to_username( $member_id );

		$actor_data  = get_userdata( $actor_id );
		$member_data = get_userdata( $member_id );
		$actor_name  = $actor_data ? $actor_data->display_name : '';
		$member_name = $member_data ? $member_data->display_name : '';

		$community_base = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG . '/u/';
		$actor_url      = $community_base . $actor_username;
		$member_url     = $community_base . $member_username;

		$map = array(
			'addfriend'     => array( 'friend_request_sent',      'public',  __( '{{actor}} sent a friend request to {{item}}',      'truecommunity' ) ),
			'acceptrequest' => array( 'friend_request_accepted',  'public',  __( '{{actor}} accepted {{item}}\'s friend request',     'truecommunity' ) ),
			'unfriend'      => array( 'friend_removed',           'private', __( '{{actor}} unfriended {{item}}',                     'truecommunity' ) ),
			'rejectrequest' => array( 'friend_request_rejected',  'private', __( '{{actor}} rejected a friend request from {{item}}', 'truecommunity' ) ),
			'cancelrequest' => array( 'friend_request_cancelled', 'private', __( '{{actor}} cancelled a friend request to {{item}}',  'truecommunity' ) ),
			'blockuser'     => array( 'user_blocked',             'private', __( '{{actor}} blocked {{item}}',                        'truecommunity' ) ),
			'unblockuser'   => array( 'user_unblocked',           'private', __( '{{actor}} unblocked {{item}}',                     'truecommunity' ) ),
		);

		if ( ! isset( $map[ $relationship_type ] ) ) {
			return;
		}

		list( $activity_type, $visibility, $message ) = $map[ $relationship_type ];

		Activity_Logs::log(
			array(
				'user_id'         => $member_id,
				'actor_id'        => $actor_id,
				'module_type'     => 'members',
				'activity_type'   => $activity_type,
				'activity_action' => $relationship_type,
				'target_type'     => 'user',
				'target_id'       => $member_id,
				'message'         => $message,
				'visibility'      => $visibility,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Activity log column name, not a meta query.
				'meta_value'      => array(
					'actor'  => array( 'label' => $actor_name, 'url' => $actor_url ),
					'target' => array( 'label' => $member_name, 'url' => $member_url ),
				),
			)
		);
	}

	/**
	 * Create an in-app notification for the other party of a relationship action.
	 *
	 * @param string $relationship_type The action performed.
	 * @param int    $actor_id          User who performed the action.
	 * @param int    $member_id         The other party who receives the notification.
	 * @return void
	 */
	private function notify_relationship( string $relationship_type, int $actor_id, int $member_id ): void {
		// Only these actions notify the other party; the rest stay silent.
		$map = array(
			'addfriend'     => array( 'friend_request',          __( '{{actor}} sent you a {{request}}', 'truecommunity' ) ),
			'acceptrequest' => array( 'friend_request_accepted', __( '{{actor}} accepted your {{request}}', 'truecommunity' ) ),
		);

		if ( ! isset( $map[ $relationship_type ] ) || $actor_id === $member_id ) {
			return;
		}

		list( $type, $title ) = $map[ $relationship_type ];

		$actor_data = get_userdata( $actor_id );
		if ( ! $actor_data ) {
			return;
		}

		$actor_username = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $actor_id );
		$actor_url      = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG . '/u/' . $actor_username;

		// Link the "friend request" phrase to the tab where the recipient acts on it.
		$members_base = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG . '/members';
		$request_url  = 'friend_request' === $type
			? $members_base . '/pending-requests'
			: $members_base . '/friends';

		Notifications::add(
			array(
				'recipient_user_id' => $member_id,
				'actor_user_id'     => $actor_id,
				'type'              => $type,
				'entity_type'       => 'user',
				'entity_id'         => $actor_id,
				'title'             => $title,
				'meta_data'         => array(
					'actor'   => array( 'label' => $actor_data->display_name, 'url' => $actor_url ),
					'request' => array( 'label' => __( 'friend request', 'truecommunity' ), 'url' => $request_url ),
				),
			)
		);
	}

	/**
	 * Get the relationship between a user and the current user, in the same shape as format_user_data().
	 *
	 * @param int $user_id    User to look up.
	 * @param int $viewer_id  Optional. Viewer ID. Defaults to the current user.
	 * @return array|null Relationship data, or null when there is none.
	 */
	public function get_friendship_data( int $user_id, int $viewer_id = 0 ): ?array {
		global $wpdb;

		$viewer_id = $viewer_id > 0 ? $viewer_id : get_current_user_id();

		if ( $user_id <= 0 || $viewer_id <= 0 || $user_id === $viewer_id ) {
			return null;
		}

		$table = $wpdb->prefix . 'compro_friends';

		// Friendship is stored in a single row in either direction.
		$cache_key = compro_cache_key( 'Members::get_friendship_data', array( $viewer_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row( $wpdb->prepare(
				"SELECT * FROM %i
				 WHERE ( user_id = %d AND friend_user_id = %d ) OR ( user_id = %d AND friend_user_id = %d )
				 LIMIT 1",
				$table,
				$viewer_id,
				$user_id,
				$user_id,
				$viewer_id
			) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$row = $cached;

		if ( ! $row ) {
			return null;
		}

		return array(
			'id'         => (int) $row->id,
			'user_id'    => (int) $row->user_id,
			'friend_id'  => (int) $row->friend_user_id,
			'status'     => $row->status,
			'updated_at' => $row->updated_at,
		);
	}

	/**
	 * Drop a member from the online roster when they log out.
	 *
	 * Logging out ends the session network wide, so every site's stamp goes.
	 *
	 * @param int $user_id User logging out.
	 * @return void
	 */
	public function clear_presence( $user_id ): void {
		$user_id = (int) $user_id;

		if ( ! $user_id ) {
			return;
		}

		// Invalidate every cached roster variant.
		set_site_transient( 'compro_online_salt', (string) time(), DAY_IN_SECONDS );

		if ( ! is_multisite() ) {
			delete_user_meta( $user_id, self::presence_meta_key() );
			return;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Meta cache cleared below.
		$keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s",
				$user_id,
				$wpdb->esc_like( 'compro_last_active_' ) . '%'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		foreach ( (array) $keys as $key ) {
			delete_user_meta( $user_id, $key );
		}
	}
}
