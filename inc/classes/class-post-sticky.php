<?php
/**
 * Post Sticky handler.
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
 * Class Post_Sticky.
 * Handles post sticky functionality and REST API endpoints.
 */
class Post_Sticky extends WP_REST_Controller {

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
	protected $rest_base = 'post-sticky';

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register WordPress hooks for post sticky.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Register REST API routes
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		
		// Clean up sticky data when post is deleted
		add_action( 'before_delete_post', array( $this, 'delete_post_sticky_data' ) );
		
		// Clean up sticky data when user is deleted
		add_action( 'delete_user', array( $this, 'delete_user_sticky_data' ) );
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
					'callback'            => array( $this, 'toggle_sticky' ),
					'permission_callback' => array( $this, 'toggle_sticky_permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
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
					'callback'            => array( $this, 'get_sticky_status' ),
					'permission_callback' => array( $this, 'get_sticky_status_permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_sticky_posts' ),
					'permission_callback' => array( $this, 'get_sticky_posts_permissions_check' ),
					'args'                => array(
						'per_page' => array(
							'description' => __( 'Maximum number of items to be returned in result set.', 'truecommunity' ),
							'type'        => 'integer',
							'default'     => 10,
							'minimum'     => 1,
							'maximum'     => 100,
						),
						'page' => array(
							'description' => __( 'Current page of the collection.', 'truecommunity' ),
							'type'        => 'integer',
							'default'     => 1,
							'minimum'     => 1,
						),
					),
				),
			)
		);
	}

	/**
	 * Check if a given request has access to toggle sticky.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function toggle_sticky_permissions_check( $request ) {
		return Post_Access::get_instance()->check_request( isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0, 'post' );
	}

	/**
	 * Check if a given request has access to get sticky status.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function get_sticky_status_permissions_check( $request ) {
		return Post_Access::get_instance()->check_request( isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0, 'post' );
	}

	/**
	 * Check if a given request has access to get sticky posts.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function get_sticky_posts_permissions_check( $request ) {
		// Only logged in users can view their sticky posts
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to view sticky posts.', 'truecommunity' ),
				array( 'status' => 401 )
			);
		}
		return true;
	}

	/**
	 * Toggle sticky (add/remove) for a post.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function toggle_sticky( $request ) {
		$post_id = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;

		if ( ! $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Verify the post exists
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Post not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		global $wpdb;

		$sticky_table = $wpdb->prefix . 'compro_post_sticky';

		// Get user ID
		$user_id = get_current_user_id();

		if ( ! $user_id ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to sticky posts.', 'truecommunity' ),
				array( 'status' => 401 )
			);
		}

		// Check if user already stickied this post
		$cache_key = compro_cache_key( 'Post_Sticky::toggle_sticky', array( $post_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE post_id = %d AND user_id = %d",
					$sticky_table,
					$post_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing_sticky = $cached;

		$is_sticky = false;
		$action = '';

		if ( $existing_sticky ) {
			// Remove sticky: Delete the sticky
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->delete(
				$sticky_table,
				array(
					'post_id' => $post_id,
					'user_id' => $user_id,
				),
				array( '%d', '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

			$action = 'removed';
		} else {
			// Add sticky: Insert new sticky
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->insert(
				$sticky_table,
				array(
					'post_id'  => $post_id,
					'user_id'  => $user_id,
				),
				array( '%d', '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

			$is_sticky = true;
			$action = 'added';
		}

		$response_data = array(
			'post_id'       => $post_id,
			'is_sticky' => $is_sticky,
			'action'        => $action,
			'message'       => $is_sticky ? __( 'Post stickied successfully.', 'truecommunity' ) : __( 'Sticky removed successfully.', 'truecommunity' ),
		);

		$response = rest_ensure_response( $response_data );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Get sticky status for a post.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_sticky_status( $request ) {
		$post_id = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;

		if ( ! $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Verify the post exists
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Post not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		global $wpdb;

		$sticky_table = $wpdb->prefix . 'compro_post_sticky';

		// Get user ID (0 if not logged in)
		$user_id = get_current_user_id();

		$is_sticky = false;

		if ( $user_id ) {
			// Check if user stickied this post
			$cache_key = compro_cache_key( 'Post_Sticky::get_sticky_status', array( $post_id, $user_id ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT * FROM %i WHERE post_id = %d AND user_id = %d",
						$sticky_table,
						$post_id,
						$user_id
					)
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$existing_sticky = $cached;

			$is_sticky = ! empty( $existing_sticky );
		}

		$response_data = array(
			'post_id'       => $post_id,
			'is_sticky' => $is_sticky,
		);

		$response = rest_ensure_response( $response_data );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Get sticky posts for the current user.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_sticky_posts( $request ) {
		$user_id = get_current_user_id();

		if ( ! $user_id ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to view sticky posts.', 'truecommunity' ),
				array( 'status' => 401 )
			);
		}

		$per_page = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : 10;
		$page = isset( $request['page'] ) ? absint( $request['page'] ) : 1;
		$offset = ( $page - 1 ) * $per_page;

		global $wpdb;

		$sticky_table = $wpdb->prefix . 'compro_post_sticky';

		// Get sticky post IDs
		$cache_key = compro_cache_key( 'Post_Sticky::get_sticky_posts', array( $user_id, $per_page, $offset ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM %i WHERE user_id = %d ORDER BY created_at DESC LIMIT %d OFFSET %d",
					$sticky_table,
					$user_id,
					$per_page,
					$offset
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$sticky_post_ids = $cached;

		// Get total count
		$cache_key = compro_cache_key( 'Post_Sticky::get_sticky_posts:2', array( $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE user_id = %d",
					$sticky_table,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$total = $cached;

		$posts = array();
		if ( ! empty( $sticky_post_ids ) ) {
			$query_args = array(
				'post__in'       => $sticky_post_ids,
				'orderby'        => 'post__in', // Maintain the order from sticky table
				'posts_per_page' => $per_page,
				'post_status'    => 'publish',
			);

			$query = new \WP_Query( $query_args );

			if ( $query->have_posts() ) {
				while ( $query->have_posts() ) {
					$query->the_post();
					$post = get_post();

					// Skip posts the viewer lost access to after pinning them.
					if ( true !== Post_Access::get_instance()->current_user_can_view( (int) $post->ID ) ) {
						continue;
					}

					$posts[] = array(
						'id'        => $post->ID,
						'title'     => compro_plain_title( $post->ID ),
						'content'   => get_the_content( null, false, $post->ID ),
						'excerpt'   => get_the_excerpt( $post->ID ),
						'date'      => get_the_date( 'c', $post->ID ),
						'permalink' => get_permalink( $post->ID ),
						'author'    => array(
							'id'   => $post->post_author,
							'name' => get_the_author_meta( 'display_name', $post->post_author ),
						),
					);
				}
				wp_reset_postdata();
			}
		}

		$response_data = array(
			'posts'      => $posts,
			'total'      => (int) $total,
			'per_page'   => $per_page,
			'page'       => $page,
			'total_pages' => (int) ceil( $total / $per_page ),
		);

		$response = rest_ensure_response( $response_data );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Check if a post is stickied by a user.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID. Defaults to current user.
	 * @return bool True if stickied, false otherwise.
	 */
	public function is_post_sticky( int $post_id, int $user_id = 0 ): bool {
		if ( ! $user_id ) {
			$user_id = get_current_user_id();
		}

		if ( ! $user_id ) {
			return false;
		}

		global $wpdb;

		$sticky_table = $wpdb->prefix . 'compro_post_sticky';

		$cache_key = compro_cache_key( 'Post_Sticky::is_post_sticky', array( $post_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE post_id = %d AND user_id = %d LIMIT 1",
					$sticky_table,
					$post_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$sticky = $cached;

		return ! empty( $sticky );
	}

	/**
	 * Get stickied post IDs for a user.
	 *
	 * @param int $user_id User ID. Defaults to current user.
	 * @return array Array of post IDs.
	 */
	public function get_user_sticky_post_ids( int $user_id = 0 ): array {
		if ( ! $user_id ) {
			$user_id = get_current_user_id();
		}

		if ( ! $user_id ) {
			return array();
		}

		global $wpdb;

		$sticky_table = $wpdb->prefix . 'compro_post_sticky';

		$cache_key = compro_cache_key( 'Post_Sticky::get_user_sticky_post_ids', array( $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM %i WHERE user_id = %d ORDER BY created_at DESC",
					$sticky_table,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$post_ids = $cached;

		return array_map( 'intval', $post_ids );
	}

	/**
	 * Get sticky updated_at for a post.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID. Defaults to current user.
	 * @return string|null Sticky updated_at timestamp or null if not stickied.
	 */
	public function get_sticky_updated_at( int $post_id, int $user_id = 0 ): ?string {
		if ( ! $user_id ) {
			$user_id = get_current_user_id();
		}

		if ( ! $user_id ) {
			return null;
		}

		global $wpdb;

		$sticky_table = $wpdb->prefix . 'compro_post_sticky';

		$cache_key = compro_cache_key( 'Post_Sticky::get_sticky_updated_at', array( $post_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT updated_at FROM %i WHERE post_id = %d AND user_id = %d LIMIT 1",
					$sticky_table,
					$post_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$updated_at = $cached;

		return $updated_at ? $updated_at : null;
	}

	/**
	 * Delete sticky data when a post is deleted.
	 *
	 * @param int $post_id Post ID being deleted.
	 * @return void
	 */
	public function delete_post_sticky_data( int $post_id ): void {
		global $wpdb;

		$sticky_table = $wpdb->prefix . 'compro_post_sticky';

		// Delete all sticky for this post
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete(
			$sticky_table,
			array( 'post_id' => $post_id ),
			array( '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

	/**
	 * Delete sticky data when a user is deleted.
	 *
	 * @param int $user_id User ID being deleted.
	 * @return void
	 */
	public function delete_user_sticky_data( int $user_id ): void {
		global $wpdb;

		$sticky_table = $wpdb->prefix . 'compro_post_sticky';

		// Delete all sticky for this user
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete(
			$sticky_table,
			array( 'user_id' => $user_id ),
			array( '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

	/**
	 * Batch-load the current user's sticky status for many posts.
	 *
	 * Fills the cache keys read by is_post_sticky() and get_sticky_updated_at().
	 *
	 * @param int[] $post_ids Post IDs.
	 * @return void
	 */
	public function prime_post_status( array $post_ids ): void {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}

		$parts = function ( $id ) use ( $user_id ) {
			return array( $id, $user_id );
		};
		$ids = compro_cache_missing_ids( 'Post_Sticky::is_post_sticky', $post_ids, $parts );
		if ( empty( $ids ) ) {
			return;
		}

		global $wpdb;

		$table        = $wpdb->prefix . 'compro_post_sticky';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; results are stored in the object cache by compro_cache_prime().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, post_id, updated_at FROM %i WHERE user_id = %d AND post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( $table, $user_id ), $ids )
			)
		);

		$found_ids  = array();
		$updated_at = array();
		foreach ( (array) $rows as $row ) {
			$post_id = (int) $row->post_id;
			if ( ! isset( $found_ids[ $post_id ] ) ) {
				$found_ids[ $post_id ]  = $row->id;
				$updated_at[ $post_id ] = $row->updated_at;
			}
		}

		compro_cache_prime( 'Post_Sticky::is_post_sticky', $ids, $found_ids, $parts );
		compro_cache_prime( 'Post_Sticky::get_sticky_updated_at', $ids, $updated_at, $parts );
	}
}
