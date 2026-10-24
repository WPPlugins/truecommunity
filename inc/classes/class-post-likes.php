<?php
/**
 * Post Likes handler.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use WP_REST_Controller;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use Compro\Classes\Notifications;
use Compro\Classes\Activity_Logs;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Post_Likes.
 * Handles post likes (like/unlike) functionality and REST API endpoints.
 */
class Post_Likes extends WP_REST_Controller {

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
	protected $rest_base = 'post-likes';

	/**
	 * Number of likers per page for pagination.
	 *
	 * @var int
	 */
	protected $likers_per_page = 2;

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		$this->setup_hooks();
		$this->likers_per_page = defined( 'COMPRO_STORIES_LIKERS_PER_PAGE' ) ? \COMPRO_STORIES_LIKERS_PER_PAGE : 2;
	}

	/**
	 * Register WordPress hooks for post likes.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Register REST API routes
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		
		// Clean up likes data when post is deleted
		add_action( 'before_delete_post', array( $this, 'delete_post_reaction_data' ) );
		
		// Clean up likes data when user is deleted
		add_action( 'delete_user', array( $this, 'delete_user_reaction_data' ) );
	}

	/**
	 * Register the routes for the objects of the controller.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<post_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'toggle_reaction' ),
					'permission_callback' => array( $this, 'toggle_reaction_permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'type' => array(
							'description' => __( 'Object type the like belongs to.', 'truecommunity' ),
							'type'        => 'string',
							'enum'        => array( 'post', 'comment' ),
							'default'     => 'post',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_post_likers' ),
					'permission_callback' => array( $this, 'get_post_likers_permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'type' => array(
							'description' => __( 'Object type the like belongs to.', 'truecommunity' ),
							'type'        => 'string',
							'enum'        => array( 'post', 'comment' ),
							'default'     => 'post',
						),
						'per_page' => array(
							'description' => __( 'Number of items per page.', 'truecommunity' ),
							'type'        => 'integer',
							'default'     => 100,
						),
						'last_item_id' => array(
							'description' => __( 'Last like ID for cursor-based pagination.', 'truecommunity' ),
							'type'        => 'integer',
							'default'     => 0,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<post_id>[\d]+)/status',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_reaction_status' ),
					'permission_callback' => array( $this, 'get_reaction_status_permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'type' => array(
							'description' => __( 'Object type the like belongs to.', 'truecommunity' ),
							'type'        => 'string',
							'enum'        => array( 'post', 'comment' ),
							'default'     => 'post',
						),
					),
				),
			)
		);

	}

	/**
	 * Check if a given request has access to toggle reaction.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function toggle_reaction_permissions_check( $request ) {
		return Post_Access::get_instance()->check_request( isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0, isset( $request['type'] ) ? sanitize_key( $request['type'] ) : 'post' );
	}

	/**
	 * Check if a given request has access to get reaction status.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function get_reaction_status_permissions_check( $request ) {
		return Post_Access::get_instance()->check_request( isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0, isset( $request['type'] ) ? sanitize_key( $request['type'] ) : 'post' );
	}

	/**
	 * Check if a given request has access to get post likers.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function get_post_likers_permissions_check( $request ) {
		return Post_Access::get_instance()->check_request( isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0, isset( $request['type'] ) ? sanitize_key( $request['type'] ) : 'post' );
	}

	/**
	 * Toggle reaction (like/unlike) for a post.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function toggle_reaction( $request ) {
		$post_id = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;
		$type = isset( $request['type'] ) ? sanitize_key( $request['type'] ) : 'post';

		if ( ! $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Verify the post or comment exists based on type
		if ( 'comment' === $type ) {
			$comment = get_comment( $post_id );
			if ( ! $comment ) {
				return new \WP_Error(
					'rest_comment_not_found',
					__( 'Comment not found.', 'truecommunity' ),
					array( 'status' => 404 )
				);
			}
		} else {
			$post = get_post( $post_id );
			if ( ! $post ) {
				return new \WP_Error(
					'rest_post_not_found',
					__( 'Post not found.', 'truecommunity' ),
					array( 'status' => 404 )
				);
			}
		}

		global $wpdb;

		$reaction_table = $wpdb->prefix . 'compro_post_likes';
		$count_table = $wpdb->prefix . 'compro_post_likes_count';

		$user_id = get_current_user_id();

		// Check if user already reacted to this post
		$cache_key = compro_cache_key( 'Post_Likes::toggle_reaction', array( $post_id, $user_id, $type ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE post_id = %d AND user_id = %d AND type = %s",
					$reaction_table,
					$post_id,
					$user_id,
					$type
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing_reaction = $cached;

		$is_liked = false;
		$action = '';
		$new_reaction = null;

		if ( $existing_reaction ) {
			// Unlike: Delete the reaction
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->delete(
				$reaction_table,
				array( 'id' => (int) $existing_reaction->id ),
				array( '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

			// Decrease count
			$this->update_reaction_count( $post_id, $type, -1 );
			$action = 'unliked';
		} else {
			// Like: Insert new reaction
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->insert(
				$reaction_table,
				array(
					'post_id'    => $post_id,
					'user_id'    => $user_id,
					'ip_address' => '',
					'type'       => $type,
				),
				array( '%d', '%d', '%s', '%s' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

			// Get the inserted record to retrieve timestamps using insert_id
			$insert_id = $wpdb->insert_id;
			if ( $insert_id ) {
				$cache_key = compro_cache_key( 'Post_Likes::toggle_reaction:2', array( $insert_id ) );
				$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
				if ( ! $found ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
					$cached = $wpdb->get_row(
						$wpdb->prepare(
							"SELECT created_at, updated_at FROM %i WHERE id = %d",
							$reaction_table,
							$insert_id
						)
					);
					wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
				}
				$new_reaction = $cached;
			}

			// Increase count
			$this->update_reaction_count( $post_id, $type, 1 );
			$is_liked = true;
			$action = 'liked';

			$this->maybe_notify_like( $post_id, $type, $user_id );
		}

		$this->log_like_toggled( $post_id, $type, $user_id, $action );

		// Get updated count
		$count = $this->get_like_count( $post_id, $type );

		// Get current user info with timestamps
		$user_info = $user_id > 0 ? $this->format_user_info( $user_id, null, $new_reaction ) : null;

		// Get metadata for likers
		$meta = $this->get_likers_meta( $post_id, $type, 0, $this->likers_per_page );
		if ( is_wp_error( $meta ) ) {
			// If error, set basic metadata
			$meta = array(
				'totalItems' => 0,
				'has_more'    => false,
			);
		}

		$response_data = array(
			'item'	=> $user_info,
			'meta'	=> $meta,
		);

		$response = rest_ensure_response( $response_data );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Get reaction status for a post.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_reaction_status( $request ) {
		$post_id = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;
		$type = isset( $request['type'] ) ? sanitize_key( $request['type'] ) : 'post';

		if ( ! $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Verify the post or comment exists based on type
		if ( 'comment' === $type ) {
			$comment = get_comment( $post_id );
			if ( ! $comment ) {
				return new \WP_Error(
					'rest_comment_not_found',
					__( 'Comment not found.', 'truecommunity' ),
					array( 'status' => 404 )
				);
			}
		} else {
			$post = get_post( $post_id );
			if ( ! $post ) {
				return new \WP_Error(
					'rest_post_not_found',
					__( 'Post not found.', 'truecommunity' ),
					array( 'status' => 404 )
				);
			}
		}

		global $wpdb;

		$reaction_table = $wpdb->prefix . 'compro_post_likes';

		$user_id = get_current_user_id();

		// Check if user already reacted to this post
		$cache_key = compro_cache_key( 'Post_Likes::get_reaction_status', array( $post_id, $user_id, $type ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE post_id = %d AND user_id = %d AND type = %s",
					$reaction_table,
					$post_id,
					$user_id,
					$type
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing_reaction = $cached;

		$is_liked = ! empty( $existing_reaction );
		$count = $this->get_like_count( $post_id, $type );

		$response_data = array(
			'post_id'  => $post_id,
			'is_liked' => $is_liked,
			'count'    => $count,
		);

		$response = rest_ensure_response( $response_data );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Fetch users who liked a post with pagination (without REST API).
	 *
	 * @param int    $post_id Post ID.
	 * @param string $type    Post type.
	 * @param int    $last_item_id Optional. Last like ID for cursor-based pagination.
	 * @param int    $per_page Number of items per page. Default to class property likers_per_page.
	 * @return array|WP_Error Array with users, total, total_pages, per_page on success, or WP_Error on failure.
	 */
	public function fetch_post_likers( int $post_id, string $type = 'post', int $last_item_id = 0, int $per_page = 0 ) {
		// Use class property if $per_page is not provided
		if ( ! $per_page ) {
			$per_page = $this->likers_per_page;
		}
		if ( ! $post_id ) {
			return new \WP_Error(
				'invalid_post_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Verify the post or comment exists based on type
		if ( 'comment' === $type ) {
			$comment = get_comment( $post_id );
			if ( ! $comment ) {
				return new \WP_Error(
					'comment_not_found',
					__( 'Comment not found.', 'truecommunity' ),
					array( 'status' => 404 )
				);
			}
		} else {
			$post = get_post( $post_id );
			if ( ! $post ) {
				return new \WP_Error(
					'post_not_found',
					__( 'Post not found.', 'truecommunity' ),
					array( 'status' => 404 )
				);
			}
		}

		$likers = $this->build_likers_list( $post_id, $type, $last_item_id, $per_page );

		// Get metadata using get_likers_meta method
		$meta = $this->get_likers_meta( $post_id, $type, $last_item_id, $per_page );
		if ( is_wp_error( $meta ) ) {
			// If error, return basic metadata
			$meta = array(
				'total_items' => 0,
				'has_more'    => false,
			);
		}

		return array(
			'items'	=> $likers,
			'meta'  => $meta,
		);
	}

	/**
	 * Get pagination meta information for post likers.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $type    Post type.
	 * @param int    $last_item_id Optional. Last like ID for cursor-based pagination.
	 * @param int    $per_page Number of items per page. Default to class property likers_per_page.
	 * @return array|WP_Error Array with total_items and has_more on success, or WP_Error on failure.
	 */
	public function get_likers_meta( int $post_id, string $type = 'post', int $last_item_id = 0, int $per_page = 0 ) {
		// Use class property if $per_page is not provided
		if ( ! $per_page ) {
			$per_page = $this->likers_per_page;
		}

		if ( ! $post_id ) {
			return new \WP_Error(
				'invalid_post_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Verify the post or comment exists based on type
		if ( 'comment' === $type ) {
			$comment = get_comment( $post_id );
			if ( ! $comment ) {
				return new \WP_Error(
					'comment_not_found',
					__( 'Comment not found.', 'truecommunity' ),
					array( 'status' => 404 )
				);
			}
		} else {
			$post = get_post( $post_id );
			if ( ! $post ) {
				return new \WP_Error(
					'post_not_found',
					__( 'Post not found.', 'truecommunity' ),
					array( 'status' => 404 )
				);
			}
		}

		// Get total count
		$total_items = $this->get_like_count( $post_id, $type );

		// Calculate has_more based on last_item_id
		$has_more = false;
		$current_page_last_item_id = null;
		
		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			// Check if there are more items before the last_item_id
			// We fetch per_page + 1 to see if there are more items available
			$check_likers = $this->query_build( $post_id, $type, $last_item_id, $per_page + 1 );

			// If we got more than per_page items, there are more available
			$has_more = count( $check_likers ) > $per_page;
			
			// If has_more is true, get the last like id from the current page
			if ( $has_more && ! empty( $check_likers ) && count( $check_likers ) > $per_page ) {
				// The per_page-th item (index per_page - 1) is the last like id of the current page
				$current_page_last_item_id = isset( $check_likers[ $per_page - 1 ]->id ) ? (int) $check_likers[ $per_page - 1 ]->id : null;
			}
		} else {
			// If last_item_id is empty, check if total items are more than per_page
			$has_more = $total_items > $per_page;
			
			// If has_more is true, fetch the current page to get the last like id
			if ( $has_more ) {
				$check_likers = $this->query_build( $post_id, $type, 0, $per_page );
				
				if ( ! empty( $check_likers ) ) {
					// Get the last like id from the current page (last item in array)
					$last_liker = end( $check_likers );
					$current_page_last_item_id = isset( $last_liker->id ) ? (int) $last_liker->id : null;
				}
			}
		}

		$return_array = array(
			'totalItems' => (int) $total_items,
			'has_more'    => (bool) $has_more,
			'is_liked'   => $this->is_post_liked( $post_id, $type ),
			'recent_like_users' => $this->build_likers_list( $post_id, $type, 0, 3 ),
		);
		
		// Include last_item_id if has_more is true
		if ( $has_more && ! empty( $current_page_last_item_id ) ) {
			$return_array['last_item_id'] = $current_page_last_item_id;
		}

		return $return_array;
	}

	/**
	 * Build and execute query to fetch post likers.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $type Post type.
	 * @param int    $last_item_id Optional. Last like ID for cursor-based pagination.
	 * @param int    $per_page Number of items per page.
	 * @return array Query results.
	 */
	private function query_build( int $post_id, string $type, int $last_item_id = 0, int $per_page = 0 ): array {
		global $wpdb;

		$reaction_table = $wpdb->prefix . 'compro_post_likes';
		if ( ! $per_page ) {
			$per_page = $this->likers_per_page;
		}

		// Use cursor-based pagination with last_item_id if provided, otherwise get first page
		if ( ! empty( $last_item_id ) ) {
			// Get user IDs with timestamps who liked the post (most recent first)
			// Get the most recent reaction for each user using GROUP BY
			$cache_key = compro_cache_key( 'Post_Likes::query_build', array( $post_id, $type, $last_item_id, $per_page ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT id,user_id
						FROM %i
						WHERE post_id = %d AND type = %s AND id < %d
						ORDER BY created_at DESC
						LIMIT %d",
						$reaction_table,
						$post_id,
						$type,
						$last_item_id,
						$per_page
					)
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$user_likes = compro_cache_copy( $cached );
		} else {
			// Use cursor-based pagination with last_item_id
			// Get user IDs with timestamps who liked the post before the given last_item_id
			$cache_key = compro_cache_key( 'Post_Likes::query_build:2', array( $post_id, $type, $per_page ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT id, user_id
						FROM %i
						WHERE post_id = %d AND type = %s
						ORDER BY created_at DESC
						LIMIT %d",
						$reaction_table,
						$post_id,
						$type,
						$per_page
					)
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$user_likes = compro_cache_copy( $cached );
		}

		return $user_likes ? $user_likes : array();
	}

	/**
	 * Build likers list from query results.
	 *
	 * @param int    $post_id      Post ID.
	 * @param string $type         Post type.
	 * @param int    $last_item_id Last like ID for cursor-based pagination.
	 * @param int    $per_page     Number of items per page.
	 * @return array Array of formatted user info.
	 */
	private function build_likers_list( int $post_id, string $type, int $last_item_id = 0, int $per_page = 0 ): array {
		$user_likes = $this->query_build( $post_id, $type, $last_item_id, $per_page );

		$likers = array();
		foreach ( $user_likes as $user_like ) {
			$user_info = $this->format_user_info( $user_like->user_id, null, $user_like );
			if ( $user_info ) {
				$likers[] = $user_info;
			}
		}

		return $likers;
	}

	/**
	 * Get users who liked a post with pagination (REST API endpoint).
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_post_likers( $request ) {
		$post_id = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;
		$type = isset( $request['type'] ) ? sanitize_key( $request['type'] ) : 'post';
		$per_page = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : $this->likers_per_page;
		$last_item_id = isset( $request['last_item_id'] ) && ! empty( $request['last_item_id'] ) ? absint( $request['last_item_id'] ) : 0;

		$result = $this->fetch_post_likers( $post_id, $type, $last_item_id, $per_page );

		if ( is_wp_error( $result ) ) {
			// Convert error codes for REST API
			$error_code = $result->get_error_code();
			$rest_error_code = 'rest_' . $error_code;
			return new \WP_Error(
				$rest_error_code,
				$result->get_error_message(),
				$result->get_error_data()
			);
		}

		$response = rest_ensure_response( $result );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Log a like or unlike action.
	 *
	 * @param int    $post_id Post or comment ID.
	 * @param string $type    Entity type ('post' or 'comment').
	 * @param int    $user_id ID of the user who performed the action.
	 * @param string $action  'liked' or 'unliked'.
	 */
	private function log_like_toggled( int $post_id, string $type, int $user_id, string $action ): void {
		if ( $user_id <= 0 ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $user_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $user_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;

		if ( 'comment' === $type ) {
			$comment        = get_comment( $post_id );
			$target_label   = __( 'comment', 'truecommunity' );
			$target_url     = $comment ? $community_base_url . '/posts/' . (int) $comment->comment_post_ID : '';
			$target_user_id = $comment ? (int) $comment->user_id : 0;
		} else {
			$link_target    = compro_resolve_story_target( $post_id );
			$target_label   = $link_target['title'] ?: __( 'post', 'truecommunity' );
			$target_url     = $community_base_url . '/posts/' . $link_target['id'];
			$target_user_id = (int) get_post_field( 'post_author', $post_id );
		}

		$is_like = 'liked' === $action;

		Activity_Logs::log( array(
			'user_id'         => $target_user_id ?: $user_id,
			'actor_id'        => $user_id,
			'module_type'     => 'like',
			'activity_type'   => $is_like ? 'post_liked' : 'post_unliked',
			'activity_action' => $action,
			'target_type'     => $type,
			'target_id'       => $post_id,
			/* translators: {{actor}} and {{item}} are link tokens replaced at render time */
			'message'         => $is_like
				? __( '{{actor}} liked {{item}}', 'truecommunity' )
				: __( '{{actor}} unliked {{item}}', 'truecommunity' ),
			'visibility'      => $is_like ? 'public' : 'private',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Activity log column name, not a meta query.
			'meta_value'      => array(
				'actor'  => array( 'label' => $actor_name, 'url' => $actor_url ),
				'target' => array( 'label' => $target_label, 'url' => $target_url ),
			),
		) );
	}

	/**
	 * Send a like notification to the content owner, if applicable.
	 *
	 * @param int    $post_id  Post or comment ID.
	 * @param string $type     'post' or 'comment'.
	 * @param int    $user_id  ID of the user who liked the content.
	 */
	private function maybe_notify_like( int $post_id, string $type, int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;

		if ( 'comment' === $type ) {
			$comment      = get_comment( $post_id );
			$recipient_id = $comment ? (int) $comment->user_id : 0;
			$entity_url   = $comment ? $community_base_url . '/posts/' . (int) $comment->comment_post_ID : '';
		} else {
			$recipient_id = (int) get_post_field( 'post_author', $post_id );
			$entity_url   = $community_base_url . '/posts/' . compro_resolve_story_target( $post_id )['id'];
		}

		if ( ! $recipient_id || $recipient_id === $user_id ) {
			return;
		}

		$actor_name     = get_the_author_meta( 'display_name', $user_id );
		$actor_username = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $user_id );
		$actor_url      = $community_base_url . '/u/' . $actor_username;
		$entity_label   = 'comment' === $type
			? __( 'comment', 'truecommunity' )
			: __( 'post', 'truecommunity' );

		Notifications::add( array(
			'recipient_user_id' => $recipient_id,
			'actor_user_id'     => $user_id,
			'type'              => 'like',
			'entity_type'       => $type,
			'entity_id'         => $post_id,
			/* translators: {{actor}} and {{item}} are link tokens replaced at render time */
			'title'             => __( '{{actor}} liked your {{item}}', 'truecommunity' ),
			'meta_data'         => array(
				'actor' => array( 'label' => $actor_name, 'url' => $actor_url ),
				'item'  => array( 'label' => $entity_label, 'url' => $entity_url ),
			),
		) );
	}

	/**
	 * Update reaction count for a post.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $type    Post type.
	 * @param int    $increment Increment value (1 to increase, -1 to decrease).
	 * @return void
	 */
	private function update_reaction_count( int $post_id, string $type, int $increment ): void {
		global $wpdb;

		$count_table = $wpdb->prefix . 'compro_post_likes_count';

		// Get current count from count table
		$cache_key = compro_cache_key( 'Post_Likes::update_reaction_count', array( $post_id, $type ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT count FROM %i WHERE post_id = %d AND type = %s",
					$count_table,
					$post_id,
					$type
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$current_count = $cached;

		$current_count = $current_count ? (int) $current_count : 0;

		// Calculate new count
		$new_count = max( 0, $current_count + $increment );

		// Check if record exists
		$cache_key = compro_cache_key( 'Post_Likes::update_reaction_count:2', array( $post_id, $type ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE post_id = %d AND type = %s",
					$count_table,
					$post_id,
					$type
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing = $cached;

		if ( $existing ) {
			// Update existing record
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->update(
				$count_table,
				array( 'count' => $new_count ),
				array(
					'post_id' => $post_id,
					'type'    => $type,
				),
				array( '%d' ),
				array( '%d', '%s' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		} else {
			// Insert new record
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->insert(
				$count_table,
				array(
					'post_id' => $post_id,
					'type'    => $type,
					'count'   => $new_count,
				),
				array( '%d', '%s', '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		}
	}

	/**
	 * Get like count for a post.
	 *
	 * @param int $post_id Post ID.
	 * @param string $type Post type. Default 'post'.
	 * @return int Like count.
	 */
	public function get_like_count( int $post_id, string $type = 'post' ): int {
		global $wpdb;

		$reaction_table = $wpdb->prefix . 'compro_post_likes_count';

		$cache_key = compro_cache_key( 'Post_Likes::get_like_count', array( $post_id, $type ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT count FROM %i WHERE post_id = %d AND type = %s",
					$reaction_table,
					$post_id,
					$type
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$count = $cached;

		return $count ? (int) $count : 0;
	}

	/**
	 * Get total count of distinct users who liked a post.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $type    Post type.
	 * @return int Total count of distinct likers.
	 */
	public function get_total_likers_count( int $post_id, string $type = 'post' ): int {
		global $wpdb;

		$reaction_table = $wpdb->prefix . 'compro_post_likes';

		$cache_key = compro_cache_key( 'Post_Likes::get_total_likers_count', array( $post_id, $type ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT user_id) FROM %i WHERE post_id = %d AND user_id > 0 AND type = %s",
					$reaction_table,
					$post_id,
					$type
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$total = $cached;

		return $total ? (int) $total : 0;
	}

	/**
	 * Check if current user has liked a post.
	 *
	 * @param int $post_id Post ID.
	 * @param string $type Post type. Default 'post'.
	 * @return bool True if post is liked, false otherwise.
	 */
	public function is_post_liked( int $post_id, string $type = 'post' ): bool {
		global $wpdb;

		$reaction_table = $wpdb->prefix . 'compro_post_likes';

		// Get user ID (0 if not logged in)
		$user_id = get_current_user_id();

		// Check if user already reacted to this post
		$cache_key = compro_cache_key( 'Post_Likes::is_post_liked', array( $post_id, $user_id, $type ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE post_id = %d AND user_id = %d AND type = %s",
					$reaction_table,
					$post_id,
					$user_id,
					$type
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing_reaction = $cached;

		return ! empty( $existing_reaction );
	}


	/**
	 * Format user information into a standardized array.
	 *
	 * @param int      $user_id User ID.
	 * @param \WP_User $user    Optional. User object. If not provided, will be fetched.
	 * @param object   $reaction Optional. Reaction object with created_at and updated_at properties.
	 * @return array|null User information array or null if user doesn't exist.
	 */
	private function format_user_info( int $user_id, $user = null, $reaction = null ): ?array {
		if ( ! $user ) {
			$user = get_userdata( $user_id );
		}

		if ( ! $user ) {
			return null;
		}

		$user_data = array(
			'id'           => $user_id,
			'display_name' => $user->display_name,
			'user_email'   => compro_current_user_can_see_email( (int) $user->ID ) ? $user->user_email : '',
			'user_url'     => $user->user_url,
			'description'  => get_user_meta( $user_id, 'description', true ),
			'avatar_url'   => get_avatar_url( $user_id, array( 'size' => 96 ) ),
			'avatar_urls'  => array(
				'20'  => get_avatar_url( $user_id, array( 'size' => 20 ) ),
				'48'  => get_avatar_url( $user_id, array( 'size' => 48 ) ),
				'96'  => get_avatar_url( $user_id, array( 'size' => 96 ) ),
			),
			'friend'       => Members::get_instance()->get_friendship_data( $user_id ),
		);

		// Add like timestamps if reaction object is provided
		if ( $reaction && isset( $reaction->created_at ) && ! empty( $reaction->created_at ) ) {
			$user_data['created_at'] = $reaction->created_at;
		}
		if ( $reaction && isset( $reaction->updated_at ) && ! empty( $reaction->updated_at ) ) {
			$user_data['updated_at'] = $reaction->updated_at;
		}

		return $user_data;
	}

	/**
	 * Delete reaction data when a post is deleted.
	 *
	 * @param int $post_id Post ID being deleted.
	 * @return void
	 */
	public function delete_post_reaction_data( int $post_id ): void {
		global $wpdb;

		$reaction_table = $wpdb->prefix . 'compro_post_likes';
		$count_table = $wpdb->prefix . 'compro_post_likes_count';

		// Delete all reactions for this post (all types)
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete(
			$reaction_table,
			array( 'post_id' => $post_id ),
			array( '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		// Delete all count records for this post (all types)
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete(
			$count_table,
			array( 'post_id' => $post_id ),
			array( '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

	/**
	 * Delete reaction data when a user is deleted.
	 *
	 * @param int $user_id User ID being deleted.
	 * @return void
	 */
	public function delete_user_reaction_data( int $user_id ): void {
		global $wpdb;

		$reaction_table = $wpdb->prefix . 'compro_post_likes';
		$count_table = $wpdb->prefix . 'compro_post_likes_count';

		// Get all post IDs and types that this user has reacted to
		$cache_key = compro_cache_key( 'Post_Likes::delete_user_reaction_data', array( $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT DISTINCT post_id, type FROM %i WHERE user_id = %d",
					$reaction_table,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$post_reactions = compro_cache_copy( $cached );

		// Delete all reactions for this user
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete(
			$reaction_table,
			array( 'user_id' => $user_id ),
			array( '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		// Update reaction counts for all affected posts and types
		if ( ! empty( $post_reactions ) ) {
			foreach ( $post_reactions as $post_reaction ) {
				$post_id = $post_reaction->post_id;
				$type = $post_reaction->type;

				// Recalculate count for this post and type
				$cache_key = compro_cache_key( 'Post_Likes::delete_user_reaction_data:2', array( $post_id, $type ) );
				$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
				if ( ! $found ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
					$cached = $wpdb->get_var(
						$wpdb->prepare(
							"SELECT COUNT(*) FROM %i WHERE post_id = %d AND type = %s",
							$reaction_table,
							$post_id,
							$type
						)
					);
					wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
				}
				$count = $cached;

				// Update or insert count
				$cache_key = compro_cache_key( 'Post_Likes::delete_user_reaction_data:3', array( $post_id, $type ) );
				$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
				if ( ! $found ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
					$cached = $wpdb->get_var(
						$wpdb->prepare(
							"SELECT id FROM %i WHERE post_id = %d AND type = %s",
							$count_table,
							$post_id,
							$type
						)
					);
					wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
				}
				$existing = $cached;

				if ( $existing ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
					$wpdb->update(
						$count_table,
						array( 'count' => (int) $count ),
						array(
							'post_id' => $post_id,
							'type'    => $type,
						),
						array( '%d' ),
						array( '%d', '%s' )
					);
					wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
					$wpdb->insert(
						$count_table,
						array(
							'post_id' => $post_id,
							'type'    => $type,
							'count'   => (int) $count,
						),
						array( '%d', '%s', '%d' )
					);
					wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
				}
			}
		}
	}

	/**
	 * Batch-load the data get_likers_meta() reads for many posts or comments.
	 *
	 * Fills the same cache keys the single-item queries use, so a list response
	 * runs a few queries in total instead of several per item.
	 *
	 * @param int[]  $post_ids Post or comment IDs.
	 * @param string $type     'post' or 'comment'.
	 * @return void
	 */
	public function prime_likers_meta( array $post_ids, string $type = 'post' ): void {
		global $wpdb;

		$like_table  = $wpdb->prefix . 'compro_post_likes';
		$count_table = $wpdb->prefix . 'compro_post_likes_count';
		$user_id     = get_current_user_id();
		$recent      = 3;
		$per_page    = (int) $this->likers_per_page;

		$count_parts = function ( $id ) use ( $type ) {
			return array( $id, $type );
		};
		$ids = compro_cache_missing_ids( 'Post_Likes::get_like_count', $post_ids, $count_parts );
		if ( empty( $ids ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; results are stored in the object cache by compro_cache_prime().
		$counts = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT post_id, count FROM %i WHERE type = %s AND post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( $count_table, $type ), $ids )
			)
		);
		$values = array();
		foreach ( (array) $counts as $row ) {
			$values[ (int) $row->post_id ] = $row->count;
		}
		compro_cache_prime( 'Post_Likes::get_like_count', $ids, $values, $count_parts );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; results are stored in the object cache by compro_cache_prime().
		$liked = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE user_id = %d AND type = %s AND post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( $like_table, $user_id, $type ), $ids )
			)
		);
		$values = array();
		foreach ( (array) $liked as $row ) {
			if ( ! isset( $values[ (int) $row->post_id ] ) ) {
				$values[ (int) $row->post_id ] = $row;
			}
		}
		compro_cache_prime(
			'Post_Likes::is_post_liked',
			$ids,
			$values,
			function ( $id ) use ( $user_id, $type ) {
				return array( $id, $user_id, $type );
			}
		);

		// One query fills both the recent-likers list and the first likers page.
		$limit   = max( $recent, $per_page );
		$grouped = compro_cache_top_rows_per_post(
			function ( $id ) use ( $wpdb, $like_table, $type, $limit ) {
				return $wpdb->prepare(
					'SELECT id, user_id, post_id FROM %i WHERE post_id = %d AND type = %s ORDER BY created_at DESC LIMIT %d',
					$like_table,
					$id,
					$type,
					$limit
				);
			},
			$ids
		);

		$user_ids = array();
		foreach ( $grouped as $post_id => $rows ) {
			foreach ( $rows as $row ) {
				$user_ids[] = (int) $row->user_id;
				unset( $row->post_id );
			}
		}

		foreach ( array_unique( array( $recent, $per_page ) ) as $size ) {
			$values = array();
			foreach ( $grouped as $post_id => $rows ) {
				$values[ $post_id ] = array_slice( $rows, 0, $size );
			}
			compro_cache_prime(
				'Post_Likes::query_build:2',
				$ids,
				$values,
				function ( $id ) use ( $type, $size ) {
					return array( $id, $type, $size );
				},
				array()
			);
		}

		if ( $user_ids ) {
			cache_users( array_unique( $user_ids ) );
		}
	}
}
