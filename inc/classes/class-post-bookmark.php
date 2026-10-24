<?php
/**
 * Post Bookmark handler.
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
 * Class Post_Bookmark.
 * Handles post bookmark functionality and REST API endpoints.
 */
class Post_Bookmark extends WP_REST_Controller {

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
	protected $rest_base = 'post-bookmark';

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register WordPress hooks for post bookmarks.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Register REST API routes
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		
		// Clean up bookmark data when post is deleted
		add_action( 'before_delete_post', array( $this, 'delete_post_bookmark_data' ) );
		
		// Clean up bookmark data when user is deleted
		add_action( 'delete_user', array( $this, 'delete_user_bookmark_data' ) );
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
					'callback'            => array( $this, 'toggle_bookmark' ),
					'permission_callback' => array( $this, 'toggle_bookmark_permissions_check' ),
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
					'callback'            => array( $this, 'get_bookmark_status' ),
					'permission_callback' => array( $this, 'get_bookmark_status_permissions_check' ),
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
					'callback'            => array( $this, 'get_bookmarked_posts' ),
					'permission_callback' => array( $this, 'get_bookmarked_posts_permissions_check' ),
					'args'                => array(
						'per_page' => array(
							'description' => __( 'Maximum number of items to be returned in result set.', 'truecommunity' ),
							'type'        => 'integer',
							'default'     => 10,
							'minimum'     => 1,
							'maximum'     => 100,
						),
						'last_item_id' => array(
							'description' => __( 'Last bookmark id for cursor pagination.', 'truecommunity' ),
							'type'        => 'integer',
							'default'     => 0,
							'minimum'     => 0,
						),
					),
				),
			)
		);
	}

	/**
	 * Check if a given request has access to toggle bookmark.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function toggle_bookmark_permissions_check( $request ) {
		return Post_Access::get_instance()->check_request( isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0, 'post' );
	}

	/**
	 * Check if a given request has access to get bookmark status.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function get_bookmark_status_permissions_check( $request ) {
		return Post_Access::get_instance()->check_request( isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0, 'post' );
	}

	/**
	 * Check if a given request has access to get bookmarked posts.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function get_bookmarked_posts_permissions_check( $request ) {
		// Only logged in users can view their bookmarked posts
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to view bookmarked posts.', 'truecommunity' ),
				array( 'status' => 401 )
			);
		}
		return true;
	}

	/**
	 * Toggle bookmark (add/remove) for a post.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function toggle_bookmark( $request ) {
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

		$bookmark_table = $wpdb->prefix . 'compro_post_bookmark';

		// Get user ID
		$user_id = get_current_user_id();

		if ( ! $user_id ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to bookmark posts.', 'truecommunity' ),
				array( 'status' => 401 )
			);
		}

		// Check if user already bookmarked this post
		$cache_key = compro_cache_key( 'Post_Bookmark::toggle_bookmark', array( $post_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE post_id = %d AND user_id = %d",
					$bookmark_table,
					$post_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing_bookmark = $cached;

		$is_bookmarked = false;
		$action = '';

		if ( $existing_bookmark ) {
			// Remove bookmark: Delete the bookmark
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->delete(
				$bookmark_table,
				array(
					'post_id' => $post_id,
					'user_id' => $user_id,
				),
				array( '%d', '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

			$action = 'removed';
		} else {
			// Add bookmark: Insert new bookmark
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->insert(
				$bookmark_table,
				array(
					'post_id'  => $post_id,
					'user_id'  => $user_id,
				),
				array( '%d', '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

			$is_bookmarked = true;
			$action = 'added';
		}

		$story_response = Stories::get_instance()->get_story_by_id( $post_id, new \WP_REST_Request() );
		$post_data      = ( $story_response instanceof \WP_REST_Response ) ? $story_response->get_data() : $story_response;

		$response_data = array(
			'post'         => $post_data,
			'post_id'       => $post_id,
			'is_bookmarked' => $is_bookmarked,
			'action'        => $action,
			'message'       => $is_bookmarked ? __( 'Post bookmarked successfully.', 'truecommunity' ) : __( 'Bookmark removed successfully.', 'truecommunity' ),
		);

		$response = rest_ensure_response( $response_data );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Get bookmark status for a post.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_bookmark_status( $request ) {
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

		$bookmark_table = $wpdb->prefix . 'compro_post_bookmark';

		// Get user ID (0 if not logged in)
		$user_id = get_current_user_id();

		$is_bookmarked = false;

		if ( $user_id ) {
			// Check if user bookmarked this post
			$cache_key = compro_cache_key( 'Post_Bookmark::get_bookmark_status', array( $post_id, $user_id ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT * FROM %i WHERE post_id = %d AND user_id = %d",
						$bookmark_table,
						$post_id,
						$user_id
					)
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$existing_bookmark = $cached;

			$is_bookmarked = ! empty( $existing_bookmark );
		}

		$response_data = array(
			'post_id'       => $post_id,
			'is_bookmarked' => $is_bookmarked,
		);

		$response = rest_ensure_response( $response_data );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Get bookmarked posts for the current user.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_bookmarked_posts( $request ) {
		$user_id = get_current_user_id();

		if ( ! $user_id ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to view bookmarked posts.', 'truecommunity' ),
				array( 'status' => 401 )
			);
		}

		$per_page     = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : 10;
		$last_item_id = isset( $request['last_item_id'] ) ? absint( $request['last_item_id'] ) : 0;

		$query_args = array(
			'user_id'      => $user_id,
			'last_item_id' => $last_item_id,
		);

		// Fetch current page of bookmark rows.
		$rows = $this->build_query( $per_page, $query_args );

		// Build items by preparing each bookmarked post with full story data.
		$items   = array();
		$stories = Stories::get_instance();

		foreach ( $rows as $row ) {
			$post = get_post( (int) $row->post_id );
			if ( ! $post || 'publish' !== $post->post_status ) {
				continue;
			}

			// Skip posts the viewer lost access to after bookmarking them.
			if ( true !== Post_Access::get_instance()->current_user_can_view( (int) $post->ID ) ) {
				continue;
			}

			$story_request = new \WP_REST_Request();
			$prepared      = $stories->prepare_item_for_response( $post, $story_request );

			if ( $prepared instanceof \WP_REST_Response ) {
				$items[] = $prepared->get_data();
			} elseif ( is_array( $prepared ) ) {
				$items[] = $prepared;
			}
		}

		// Build pagination/meta info.
		$meta = $this->get_meta( $last_item_id, $per_page, $query_args );

		$response = rest_ensure_response(
			array(
				'items' => $items,
				'meta'  => $meta,
			)
		);
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Build query for bookmark rows ordered by post id DESC (newest post first).
	 *
	 * @param int   $per_page Number of bookmark rows to return.
	 * @param array $args     {
	 *     Optional query arguments.
	 *
	 *     @type int $user_id      User whose bookmarks to fetch. Defaults to current user.
	 *     @type int $last_item_id Cursor (post id); returns rows with post_id < cursor.
	 * }
	 * @return array Array of row objects, each with `id` and `post_id`.
	 */
	public function build_query( int $per_page, array $args = array() ): array {
		global $wpdb;

		$user_id      = isset( $args['user_id'] ) ? absint( $args['user_id'] ) : get_current_user_id();
		$last_item_id = isset( $args['last_item_id'] ) ? absint( $args['last_item_id'] ) : 0;

		if ( ! $user_id ) {
			return array();
		}

		$bookmark_table = $wpdb->prefix . 'compro_post_bookmark';

		if ( $last_item_id > 0 ) {
			$cache_key = compro_cache_key( 'Post_Bookmark::build_query', array( $user_id, $last_item_id, $per_page ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT id, post_id FROM %i WHERE user_id = %d AND post_id < %d ORDER BY post_id DESC LIMIT %d",
						$bookmark_table,
						$user_id,
						$last_item_id,
						$per_page
					)
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			return (array) compro_cache_copy( $cached );
		}

		$cache_key = compro_cache_key( 'Post_Bookmark::build_query:2', array( $user_id, $per_page ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, post_id FROM %i WHERE user_id = %d ORDER BY post_id DESC LIMIT %d",
					$bookmark_table,
					$user_id,
					$per_page
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return (array) compro_cache_copy( $cached );
	}

	/**
	 * Get pagination meta (total, has_more, last_item_id cursor).
	 *
	 * @param int   $last_item_id Current cursor (bookmark id) from the request.
	 * @param int   $per_page     Number of rows per page.
	 * @param array $args         {
	 *     Optional query arguments.
	 *
	 *     @type int $user_id User whose bookmarks to count. Defaults to current user.
	 * }
	 * @return array {
	 *     @type int  $total        Total bookmark rows for this user.
	 *     @type bool $has_more     Whether more rows exist past this page.
	 *     @type int  $last_item_id (Optional) Cursor of the last item on this page when has_more is true.
	 * }
	 */
	public function get_meta( int $last_item_id, int $per_page, array $args = array() ): array {
		global $wpdb;

		$user_id = isset( $args['user_id'] ) ? absint( $args['user_id'] ) : get_current_user_id();

		$bookmark_table = $wpdb->prefix . 'compro_post_bookmark';

		$cache_key = compro_cache_key( 'Post_Bookmark::get_meta', array( $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE user_id = %d",
					$bookmark_table,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$total = (int) $cached;

		// Fetch per_page + 1 rows from this cursor to detect has_more and
		// capture the cursor of the last item on the current page.
		$rows = $this->build_query(
			$per_page + 1,
			array(
				'user_id'      => $user_id,
				'last_item_id' => $last_item_id,
			)
		);

		$has_more = count( $rows ) > $per_page;

		$meta = array(
			'total'    => $total,
			'has_more' => $has_more,
		);

		if ( $has_more ) {
			$current_page_last_row = $rows[ $per_page - 1 ];
			$meta['last_item_id']  = (int) $current_page_last_row->post_id;
		}

		return $meta;
	}

	/**
	 * Check if a post is bookmarked by a user.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID. Defaults to current user.
	 * @return bool True if bookmarked, false otherwise.
	 */
	public function is_post_bookmarked( int $post_id, int $user_id = 0 ): bool {
		if ( ! $user_id ) {
			$user_id = get_current_user_id();
		}

		if ( ! $user_id ) {
			return false;
		}

		global $wpdb;

		$bookmark_table = $wpdb->prefix . 'compro_post_bookmark';

		$cache_key = compro_cache_key( 'Post_Bookmark::is_post_bookmarked', array( $post_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE post_id = %d AND user_id = %d LIMIT 1",
					$bookmark_table,
					$post_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$bookmark = $cached;

		return ! empty( $bookmark );
	}

	/**
	 * Get bookmarked post IDs for a user.
	 *
	 * @param int $user_id User ID. Defaults to current user.
	 * @return array Array of post IDs.
	 */
	public function get_user_bookmarked_post_ids( int $user_id = 0 ): array {
		if ( ! $user_id ) {
			$user_id = get_current_user_id();
		}

		if ( ! $user_id ) {
			return array();
		}

		global $wpdb;

		$bookmark_table = $wpdb->prefix . 'compro_post_bookmark';

		$cache_key = compro_cache_key( 'Post_Bookmark::get_user_bookmarked_post_ids', array( $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM %i WHERE user_id = %d ORDER BY created_at DESC",
					$bookmark_table,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$post_ids = $cached;

		return array_map( 'intval', $post_ids );
	}

	/**
	 * Get bookmark updated_at for a post.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID. Defaults to current user.
	 * @return string|null Bookmark updated_at timestamp or null if not bookmarked.
	 */
	public function get_bookmark_updated_at( int $post_id, int $user_id = 0 ): ?string {
		if ( ! $user_id ) {
			$user_id = get_current_user_id();
		}

		if ( ! $user_id ) {
			return null;
		}

		global $wpdb;

		$bookmark_table = $wpdb->prefix . 'compro_post_bookmark';

		$cache_key = compro_cache_key( 'Post_Bookmark::get_bookmark_updated_at', array( $post_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT updated_at FROM %i WHERE post_id = %d AND user_id = %d LIMIT 1",
					$bookmark_table,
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
	 * Delete bookmark data when a post is deleted.
	 *
	 * @param int $post_id Post ID being deleted.
	 * @return void
	 */
	public function delete_post_bookmark_data( int $post_id ): void {
		global $wpdb;

		$bookmark_table = $wpdb->prefix . 'compro_post_bookmark';

		// Delete all bookmarks for this post
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete(
			$bookmark_table,
			array( 'post_id' => $post_id ),
			array( '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

	/**
	 * Delete bookmark data when a user is deleted.
	 *
	 * @param int $user_id User ID being deleted.
	 * @return void
	 */
	public function delete_user_bookmark_data( int $user_id ): void {
		global $wpdb;

		$bookmark_table = $wpdb->prefix . 'compro_post_bookmark';

		// Delete all bookmarks for this user
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete(
			$bookmark_table,
			array( 'user_id' => $user_id ),
			array( '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

	/**
	 * Batch-load the current user's bookmark status for many posts.
	 *
	 * Fills the cache keys read by is_post_bookmarked() and get_bookmark_updated_at().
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
		$ids = compro_cache_missing_ids( 'Post_Bookmark::is_post_bookmarked', $post_ids, $parts );
		if ( empty( $ids ) ) {
			return;
		}

		global $wpdb;

		$table        = $wpdb->prefix . 'compro_post_bookmark';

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

		compro_cache_prime( 'Post_Bookmark::is_post_bookmarked', $ids, $found_ids, $parts );
		compro_cache_prime( 'Post_Bookmark::get_bookmark_updated_at', $ids, $updated_at, $parts );
	}
}
