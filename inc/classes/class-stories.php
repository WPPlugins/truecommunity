<?php
/**
 * Stories handler.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use Compro\Traits\Stories\Fulltext_Search;
use WP_REST_Controller;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use Compro\Classes\Post_Likes;
use Compro\Classes\Post_Bookmark;
use Compro\Classes\Post_Sticky;
use Compro\Classes\Post_Reactions;
use Compro\Classes\Post_Comment;
use Compro\Classes\Email;
use Compro\Classes\Notifications;
use Compro\Classes\Activity_Logs;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Stories.
 * Handles stories functionality including image uploads and REST API endpoints.
 */
class Stories extends WP_REST_Controller {

	use Singleton;
	use Fulltext_Search;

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
	protected $rest_base = 'stories';

	/**
	 * Current search query for filter methods.
	 *
	 * @var string
	 */
	protected $current_search_query = '';

	/**
	 * Current search title flag for filter methods.
	 *
	 * @var bool
	 */
	protected $current_search_title = false;

	/**
	 * Current search content flag for filter methods.
	 *
	 * @var bool
	 */
	protected $current_search_content = false;

	/**
	 * Current search comment flag for filter methods.
	 *
	 * @var bool
	 */
	protected $current_search_comment = false;

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register WordPress hooks for stories.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Clean up visibility data when user or post is deleted
		add_action( 'delete_user', array( $this, 'delete_user_visibility_data' ) );
		add_action( 'before_delete_post', array( $this, 'delete_post_visibility_data' ) );

		// A title the author edits stops being hidden.
		add_action( 'post_updated', array( $this, 'show_edited_title' ), 10, 3 );
		
		// Register REST API routes
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );

		// Full-text search index for stories and their comments.
		$this->setup_search_index_hooks();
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
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => $this->get_endpoint_args_for_item_schema( WP_REST_Server::CREATABLE ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => array(
						'id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => array_merge(
						array(
							'id' => array(
								'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
								'type'        => 'integer',
								'required'    => true,
							),
						),
						$this->get_endpoint_args_for_item_schema( WP_REST_Server::EDITABLE )
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
					'args'                => array(
						'id' => array(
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
			'/' . $this->rest_base . '/meta',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_metadata' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'per_page' => array(
							'description'       => 'Maximum number of items per page.',
							'type'              => 'integer',
							'default'           => defined( 'COMPRO_STORIES_PER_PAGE' ) ? \COMPRO_STORIES_PER_PAGE : 20,
							'minimum'           => 1,
							'maximum'           => 100,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/poll-vote',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save_poll_vote' ),
					'permission_callback' => array( $this, 'save_poll_vote_permissions_check' ),
					'args'                => array(
						'id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'option_indices' => array(
							'description' => __( 'Array of option indices selected by the user.', 'truecommunity' ),
							'type'        => 'array',
							'required'    => true,
							'items'       => array(
								'type' => 'integer',
							),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/sticky',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_sticky_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
			)
		);
	}

	/**
	 * Check if a given request has access to get items.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has read access, WP_Error object otherwise.
	 */
	public function get_items_permissions_check( $request ) {
		return compro_rest_logged_in_check();
	}

	/**
	 * Check if a given request has access to get a single item.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has read access, WP_Error object otherwise.
	 */
	public function get_item_permissions_check( $request ) {
		return $this->check_story_access( isset( $request['id'] ) ? absint( $request['id'] ) : 0 );
	}

	/**
	 * Get a single item.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_item( $request ) {
		$id = (int) $request['id'];
		return $this->get_story_by_id( $id, $request );
	}

	/**
	 * Get a single story by post ID. Can be called directly without a REST request.
	 *
	 * @param int                   $id      Post ID.
	 * @param \WP_REST_Request|null $request Optional REST request object (pass null when calling directly).
	 * @return \WP_REST_Response|\WP_Post|\WP_Error Response/post on success, WP_Error on failure.
	 */
	public function get_story_by_id( int $id, $request = null ) {
		$post = $this->validate_story_post( $id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		// Covers story visibility and group membership for group stories.
		$visibility_error = Post_Access::get_instance()->current_user_can_view( (int) $post->ID );
		if ( is_wp_error( $visibility_error ) ) {
			return $visibility_error;
		}

		return $this->prepare_item_for_response( $post, $request );
	}

	/**
	 * Validate that a post exists, is of type compro-stories, and is published.
	 *
	 * @param int $id Post ID.
	 * @return \WP_Post|\WP_Error Post object on success, WP_Error on failure.
	 */
	private function validate_story_post( int $id ) {
		$post = get_post( $id );

		if ( ! $post ) {
			return new \WP_Error(
				'rest_post_invalid_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		if ( ! in_array( $post->post_type, $this->get_viewable_story_post_types(), true ) ) {
			return new \WP_Error(
				'rest_post_invalid_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		if ( 'publish' !== $post->post_status ) {
			return new \WP_Error(
				'rest_post_invalid_status',
				__( 'Post is not published.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		return $post;
	}

	/**
	 * Check whether the current user can view the story based on its visibility setting.
	 *
	 * @param \WP_Post $post Post object.
	 * @return true|\WP_Error True if access is allowed, WP_Error otherwise.
	 */
	public function check_story_visibility( \WP_Post $post ) {
		$visibility      = get_post_meta( $post->ID, '_compro_post_visibility', true );
		$current_user_id = get_current_user_id();

		if ( empty( $visibility ) ) {
			return true;
		}

		// Meta may hold either the slug ('public', 'only_me', 'friends') or the numeric value.
		$visibility = is_numeric( $visibility ) ? (string) (int) $visibility : (string) compro_get_visibility_value( $visibility );

		// Site admins moderate every story except another member's Only Me.
		if ( '2' !== $visibility && current_user_can( 'manage_options' ) ) {
			return true;
		}

		if ( '1' === $visibility ) {
			return true;
		}

		// visibility = 2 (Only me)
		if ( '2' === $visibility ) {
			if ( $current_user_id !== (int) $post->post_author ) {
				return new \WP_Error(
					'rest_cannot_view',
					__( 'Sorry, you are not allowed to view this post.', 'truecommunity' ),
					array( 'status' => rest_authorization_required_code() )
				);
			}
			return true;
		}

		// visibility = 3 (Friends)
		if ( '3' === $visibility ) {
			if ( $current_user_id === (int) $post->post_author ) {
				return true;
			}

			$friendship = $this->has_approved_friendship( (int) $post->post_author, $current_user_id );

			if ( ! $friendship ) {
				return new \WP_Error(
					'rest_cannot_view',
					__( 'Sorry, you are not allowed to view this post.', 'truecommunity' ),
					array( 'status' => rest_authorization_required_code() )
				);
			}
		}

		return true;
	}


	/**
	 * Process post save/update with validation.
	 *
	 * @param array $post_data Post data array containing:
	 *                         - post_id (int): Post ID (0 for new post).
	 *                         - title (string): Post title.
	 *                         - description (string): Post description.
	 *                         - visibility (string): Post visibility.
	 *                         - file_ids (array): Array of file attachment IDs.
	 *                         - video_urls (array): Array of video URLs.
	 * @return int|\WP_Error Post ID on success, WP_Error on failure.
	 */
	protected function process_post_save( array $post_data ) {
		// Keep the caller's array; an update must only touch the fields it carried.
		$input = $post_data;

		// Extract data from array
		$post_id    = isset( $post_data['post_id'] ) ? absint( $post_data['post_id'] ) : 0;
		$title      = isset( $post_data['title'] ) ? sanitize_text_field( $post_data['title'] ) : '';
		$description = isset( $post_data['description'] ) ? compro_sanitize_rich_text( $post_data['description'] ) : '';
		$is_update  = $post_id > 0;

		$post_type = compro_sanitize_story_post_type( isset( $post_data['post_type'] ) ? $post_data['post_type'] : '', 'stories', 'compro-stories' );
		if ( is_wp_error( $post_type ) ) {
			return $post_type;
		}

		// Validate required fields
		// Check if description is effectively empty (strip HTML tags and check)
		$description_text = wp_strip_all_tags( $description );
		$description_text = trim( $description_text );

		if ( empty( trim( $title ) ) || empty( $description_text ) ) {
			return new \WP_Error( 'validation_error', __( 'Title and description are required.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		$current_user_id = get_current_user_id();

		// Prepare post data
		$post_data = array(
			'post_title'   => $title,
			'post_content' => $description,
			'post_type'    => $post_type,
			'post_status'  => 'publish',
		);

		// Comment status only changes when the request asked for it.
		if ( array_key_exists( 'allow_comments', $input ) ) {
			$post_data['comment_status'] = $input['allow_comments'] ? 'open' : 'closed';
		} elseif ( ! $is_update ) {
			$post_data['comment_status'] = 'closed';
		}

		// If post_id exists, update the post
		if ( $is_update ) {
			// Verify the post exists and belongs to the current user
			$existing_post = get_post( $post_id );

			if ( ! $existing_post || $post_type !== $existing_post->post_type ) {
				return new \WP_Error( 'invalid_post', __( 'Invalid post ID.', 'truecommunity' ), array( 'status' => 404 ) );
			}

			// Check permissions - user must own the post or have edit capability
			if ( (int) $existing_post->post_author !== $current_user_id && ! current_user_can( 'edit_post', $post_id ) ) {
				return new \WP_Error( 'permission_error', __( 'You do not have permission to edit this post.', 'truecommunity' ), array( 'status' => rest_authorization_required_code() ) );
			}

			// Update the post; authorship stays with the original author.
			$post_data['ID'] = $post_id;
			$result_id = wp_update_post( $post_data, true );
		} else {
			// Create new post
			$post_data['post_author'] = $current_user_id;
			$result_id = wp_insert_post( $post_data, true );
		}

		// Check if post was saved successfully
		if ( is_wp_error( $result_id ) ) {
			return $result_id;
		}

		// Save post meta; only the fields the request carried are touched.
		$meta_data = array();

		if ( array_key_exists( 'visibility', $input ) || ! $is_update ) {
			$visibility = isset( $input['visibility'] ) ? sanitize_text_field( $input['visibility'] ) : 'public';

			// Validate visibility
			$allowed_visibility = array( 'public', 'only_me', 'friends' );
			if ( ! in_array( $visibility, $allowed_visibility, true ) ) {
				$visibility = 'public';
			}

			$meta_data['visibility'] = $visibility;
		}

		foreach ( array( 'file_ids', 'video_urls', 'poll_data' ) as $key ) {
			if ( array_key_exists( $key, $input ) || ! $is_update ) {
				$meta_data[ $key ] = isset( $input[ $key ] ) ? $input[ $key ] : null;
			}
		}

		$visibility = isset( $meta_data['visibility'] ) ? $meta_data['visibility'] : (string) get_post_meta( $result_id, '_compro_post_visibility', true );

		$this->save_post_meta( $result_id, $meta_data );

		// Log story create / update activity.
		$this->log_story_save( $result_id, $post_id > 0, $visibility, $post_type, $current_user_id );

		return $result_id;
	}

	/**
	 * Save post meta data.
	 *
	 * @param int   $post_id   Post ID.
	 * @param array $meta_data Meta data array containing:
	 *                         - visibility (string): Post visibility.
	 *                         - file_ids (array): Array of file attachment IDs.
	 *                         - video_urls (array): Array of video URLs.
	 *                         - poll_data (array|null): Poll data array with options, allow_multiple, and end_date.
	 * @return void
	 */
	protected function save_post_meta( int $post_id, array $meta_data ): void {
		// Save visibility in custom table
		if ( array_key_exists( 'visibility', $meta_data ) ) {
			$this->update_story_visibility( $post_id, sanitize_text_field( (string) $meta_data['visibility'] ) );
		}

		// Save file IDs as post meta
		if ( array_key_exists( 'file_ids', $meta_data ) ) {
			$file_ids = is_array( $meta_data['file_ids'] ) ? compro_sanitize_attachment_ids( $meta_data['file_ids'], $post_id ) : array();

			if ( ! empty( $file_ids ) ) {
				update_post_meta( $post_id, '_compro_post_images', $file_ids );
			} else {
				delete_post_meta( $post_id, '_compro_post_images' );
			}
		}

		// Save videos: create a compro_video_embed post per URL and store IDs.
		if ( array_key_exists( 'video_urls', $meta_data ) ) {
			$video_urls = is_array( $meta_data['video_urls'] ) ? compro_sanitize_video_urls( $meta_data['video_urls'] ) : array();

			if ( ! empty( $video_urls ) ) {
				$video_ids = array();
				foreach ( $video_urls as $url ) {
					$vid = $this->get_or_create_video_post( $url );
					if ( $vid ) {
						$video_ids[] = $vid;
					}
				}
				update_post_meta( $post_id, '_compro_post_video_ids', $video_ids );
				update_post_meta( $post_id, '_compro_post_videos', $video_urls );
			} else {
				delete_post_meta( $post_id, '_compro_post_video_ids' );
				delete_post_meta( $post_id, '_compro_post_videos' );
			}
		}

		// Save poll data as post meta
		if ( array_key_exists( 'poll_data', $meta_data ) ) {
			$sanitized_poll_data = compro_sanitize_poll_data( $meta_data['poll_data'] );

			if ( null !== $sanitized_poll_data ) {
				// Check if allow_multiple is switching from true to false
				$old_poll_data   = get_post_meta( $post_id, '_compro_post_poll', true );
				$old_options     = is_array( $old_poll_data ) && isset( $old_poll_data['options'] ) ? (array) $old_poll_data['options'] : array();
				$was_multiple    = is_array( $old_poll_data ) && ! empty( $old_poll_data['allow_multiple'] );
				$is_now_single   = ! $sanitized_poll_data['allow_multiple'];

				update_post_meta( $post_id, '_compro_post_poll', $sanitized_poll_data );

				// Votes are stored by index, so realign them when the options change.
				if ( ! empty( $old_options ) ) {
					compro_remap_poll_votes( $post_id, $old_options, $sanitized_poll_data['options'] );
				}

				// Normalize existing multi-votes down to single when mode changes
				if ( $was_multiple && $is_now_single ) {
					$this->normalize_poll_votes_to_single( $post_id, $sanitized_poll_data['options'] );
				}
			} else {
				delete_post_meta( $post_id, '_compro_post_poll' );
			}
		}
	}

	/**
	 * Update story visibility in custom table.
	 *
	 * @param int    $post_id    Post ID.
	 * @param string $visibility Visibility value ('public', 'only_me', 'friends').
	 * @return void
	 */
	protected function update_story_visibility( int $post_id, string $visibility ): void {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_stories_visibility';

		// Get post author as user_id
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}
		$user_id = (int) $post->post_author;

		// Map visibility string to integer
		$visibility_value = compro_get_visibility_value( $visibility );

		// Check if record exists for this post
		$cache_key = compro_cache_key( 'Stories::update_story_visibility', array( $post_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE post_id = %d",
					$table_name,
					$post_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing = $cached;

		if ( $existing ) {
			// Update existing record
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->update(
				$table_name,
				array(
					'visibility' => $visibility_value,
				),
				array(
					'post_id' => $post_id,
				),
				array( '%d' ),
				array( '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		} else {
			// Insert new record
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->insert(
				$table_name,
				array(
					'user_id'    => $user_id,
					'post_id'    => $post_id,
					'visibility' => $visibility_value,
				),
				array( '%d', '%d', '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		}

		// Also save to post meta for backward compatibility
		update_post_meta( $post_id, '_compro_post_visibility', $visibility );
	}

	/**
	 * Delete visibility data when a user is deleted.
	 *
	 * @param int $user_id User ID being deleted.
	 * @return void
	 */
	public function delete_user_visibility_data( int $user_id ): void {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_stories_visibility';

		// Delete all records for this user
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete(
			$table_name,
			array( 'user_id' => $user_id ),
			array( '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

	/**
	 * Delete visibility data when a post is deleted.
	 *
	 * @param int $post_id Post ID being deleted.
	 * @return void
	 */
	public function delete_post_visibility_data( int $post_id ): void {
		global $wpdb;

		// Only delete if it's a compro-stories post type
		$post = get_post( $post_id );
		if ( ! $post || 'compro-stories' !== $post->post_type ) {
			return;
		}

		$table_name = $wpdb->prefix . 'compro_stories_visibility';

		// Delete all records for this post
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete(
			$table_name,
			array( 'post_id' => $post_id ),
			array( '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

	/**
	 * Execute query with visibility filters.
	 *
	 * @param array $args Query arguments.
	 * @return WP_Query Query object.
	 */
	private function execute_query_with_visibility( $args ) {
		// Add filters for visibility-based query extension
		add_filter( 'posts_join', array( $this, 'filter_posts_join_visibility' ) );
		add_filter( 'posts_where', array( $this, 'filter_posts_where_visibility' ) );

		$query = new \WP_Query( $args );

		// Remove filters after query
		remove_filter( 'posts_join', array( $this, 'filter_posts_join_visibility' ) );
		remove_filter( 'posts_where', array( $this, 'filter_posts_where_visibility' ) );

		return $query;
	}

	/**
	 * Get total count of posts (respects visibility filters and search parameters).
	 *
	 * @param array $args Optional. Arguments array with keys: 'search', 'search_title', 'search_content', 'search_comment'.
	 * @return int Total count of posts.
	 */
	private function get_total( $args = array() ) {
		// Use build_query with minimal parameters to get count
		$query = $this->build_query( 1, $args );

		// Get total count (respects visibility filters and search parameters)
		return (int) $query->found_posts;
	}

	/**
	 * Get total count of sticky posts (respects visibility filters and search parameters).
	 *
	 * @param array $args Optional. Arguments array with keys: 'search', 'search_title', 'search_content', 'search_comment'.
	 * @return int Total count of sticky posts.
	 */
	private function get_sticky_total( $args = array() ) {
		// Add sticky parameter to args
		$args['sticky'] = true;
		
		// Use build_query with minimal parameters to get count
		$query = $this->build_query( 1, $args );

		// Get total count (respects visibility filters and search parameters)
		return (int) $query->found_posts;
	}

	/**
	 * Get metadata data for posts (can be used without API request).
	 *
	 * @param int $last_item_id Optional. Last post ID to calculate has_more.
	 * @param int $per_page Optional. Number of posts per page.
	 * @param array $args Optional. Arguments array with keys: 'search', 'search_title', 'search_content', 'search_comment'.
	 * @return array|WP_Error Array with 'totalposts', 'has_more', 'last_item_id' on success, or WP_Error on failure.
	 */
	public function get_sticky_metadata_data( int $last_item_id = 0, int $per_page = 20, array $args = array() ) {
		// Extract search parameters from array
		$search = isset( $args['search'] ) ? $args['search'] : '';
		$search_title = isset( $args['search_title'] ) ? $args['search_title'] : false;
		$search_content = isset( $args['search_content'] ) ? $args['search_content'] : false;
		$search_comment = isset( $args['search_comment'] ) ? $args['search_comment'] : false;

		// If all search options are false, default to searching in title
		if ( ! $search_title && ! $search_content && ! $search_comment ) {
			$search_title = true;
		}

		// Get total count of sticky posts (respects visibility filters and search parameters)
		$total = $this->get_sticky_total( array(
			'search'         => $search,
			'search_title'   => $search_title,
			'search_content' => $search_content,
			'search_comment' => $search_comment,
		) );

		// Initialize variables
		$has_more = false;
		$current_page_last_item_id = null;
		
		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			// Check if there are more posts before the last_item_id
			// We fetch per_page + 1 to see if there are more posts available
			$posts = $this->get_sticky_posts( $per_page + 1, array(
				'search'         => $search,
				'search_title'   => $search_title,
				'search_content' => $search_content,
				'search_comment' => $search_comment,
				'last_item_id' => $last_item_id,
			) );

			// If we got more than per_page posts, there are more available
			$has_more = ! empty( $posts ) && count( $posts ) > $per_page;
			
			// If has_more is true, get the last post id from the current page
			if ( $has_more ) {
				// The per_page-th item (index per_page - 1) is the last post id of the current page
				$current_page_last_item_id = isset( $posts[ $per_page - 1 ]->ID ) ? (int) $posts[ $per_page - 1 ]->ID : null;
			}
		} else {
			// If last_item_id is empty, check if there are more posts available
			// We fetch per_page + 1 to see if there are more posts available
			$posts = $this->get_sticky_posts( $per_page + 1, array(
				'search'         => $search,
				'search_title'   => $search_title,
				'search_content' => $search_content,
				'search_comment' => $search_comment,
			) );

			// If we got more than per_page posts, there are more available
			$has_more = ! empty( $posts ) && count( $posts ) > $per_page;
			
			// If has_more is true, get the last post id from the current page
			if ( $has_more ) {
				// Get the last post id from the current page (last item in the per_page array)
				$last_post = isset( $posts[ $per_page - 1 ] ) ? $posts[ $per_page - 1 ] : null;
				$current_page_last_item_id = isset( $last_post->ID ) ? (int) $last_post->ID : null;
			}
		}

		$return_array = array(
			'total_items' => $total,
			'has_more' => $has_more,
		);
		
		// Include last_item_id if has_more is true
		if ( $has_more && ! empty( $current_page_last_item_id ) ) {
			$return_array['last_item_id'] = $current_page_last_item_id;
		}

		return $return_array;
	}

	/**
	 * Get metadata data for posts (can be used without API request).
	 *
	 * @param int $last_item_id Optional. Last post ID to calculate has_more.
	 * @param int $per_page Optional. Number of posts per page.
	 * @param array $args Optional. Arguments array with keys: 'search', 'search_title', 'search_content', 'search_comment'.
	 * @return array|WP_Error Array with 'totalposts', 'has_more', 'last_item_id' on success, or WP_Error on failure.
	 */
	public function get_metadata_data( int $last_item_id = 0, int $per_page = 20, array $args = array() ) {
		// Extract search parameters from array
		$search = isset( $args['search'] ) ? $args['search'] : '';
		$search_title = isset( $args['search_title'] ) ? $args['search_title'] : false;
		$search_content = isset( $args['search_content'] ) ? $args['search_content'] : false;
		$search_comment = isset( $args['search_comment'] ) ? $args['search_comment'] : false;
		$author = isset( $args['author'] ) ? $args['author'] : false;
		$post_type = compro_clamp_story_post_type( isset( $args['post_type'] ) ? $args['post_type'] : '', 'stories', 'compro-stories' );

		// If all search options are false, default to searching in title
		if ( ! $search_title && ! $search_content && ! $search_comment ) {
			$search_title = true;
		}

		// Get total count (respects visibility filters and search parameters)
		$total = $this->get_total( array(
			'search'         => $search,
			'search_title'   => $search_title,
			'search_content' => $search_content,
			'search_comment' => $search_comment,
			'author'         => $author,
			'post_type'      => $post_type,
		) );


		// Calculate has_more based on last_item_id
		$has_more = false;
		$current_page_last_item_id = null;

		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			$query_args = array(
				'search'         => $search,
				'search_title'   => $search_title,
				'search_content' => $search_content,
				'search_comment' => $search_comment,
				'last_item_id'   => $last_item_id,
				'author'         => $author,
				'post_type'      => $post_type,
			);

			if ( empty( $search ) ) {
				$query_args['sticky'] = false;
			}

			// Check if there are more posts before the last_item_id
			// We fetch per_page + 1 to see if there are more posts available
			$check_query = $this->build_query( $per_page + 1, $query_args );

			// If we got more than per_page posts, there are more available
			$has_more = count( $check_query->posts ) > $per_page;

			// If has_more is true, get the last post id from the current page
			if ( $has_more && ! empty( $check_query->posts ) && count( $check_query->posts ) > $per_page ) {
				// The per_page-th item (index per_page - 1) is the last post id of the current page
				$current_page_last_item_id = isset( $check_query->posts[ $per_page - 1 ]->ID ) ? (int) $check_query->posts[ $per_page - 1 ]->ID : null;
			}
		} else {
			// If last_item_id is empty, check if total posts are more than per_page
			$has_more = $total > $per_page;

			// If has_more is true, fetch the current page to get the last post id
			if ( $has_more ) {
				$query_args = array(
					'search'         => $search,
					'search_title'   => $search_title,
					'search_content' => $search_content,
					'search_comment' => $search_comment,
					'author'         => $author,
					'post_type'      => $post_type,
				);

				if ( empty( $search ) ) {
					$query_args['sticky'] = false;
				}

				$check_query = $this->build_query( $per_page, $query_args );

				if ( ! empty( $check_query->posts ) ) {
					// Get the last post id from the current page (last item in array)
					$last_post = end( $check_query->posts );
					$current_page_last_item_id = isset( $last_post->ID ) ? (int) $last_post->ID : null;
				}
			}
		}

		$return_array = array(
			'totalposts' => $total,
			'has_more'   => $has_more,
		);
		
		// Include last_item_id if has_more is true
		if ( $has_more && ! empty( $current_page_last_item_id ) ) {
			$return_array['last_item_id'] = $current_page_last_item_id;
		}

		return $return_array;
	}

	/**
	 * Get metadata (total posts and total pages).
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_metadata( $request ) {
		$per_page = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : ( defined( 'COMPRO_STORIES_PER_PAGE' ) ? \COMPRO_STORIES_PER_PAGE : 20 );
		$last_item_id = isset( $request['last_item_id'] ) && ! empty( $request['last_item_id'] ) ? absint( $request['last_item_id'] ) : 0;

		// Extract search parameters
		$search = isset( $request['search'] ) ? sanitize_text_field( $request['search'] ) : '';
		$search_title = isset( $request['search_title'] ) ? rest_sanitize_boolean( $request['search_title'] ) : false;
		$search_content = isset( $request['search_content'] ) ? rest_sanitize_boolean( $request['search_content'] ) : false;
		$search_comment = isset( $request['search_comment'] ) ? rest_sanitize_boolean( $request['search_comment'] ) : false;

		$too_short = $this->search_index_validate_query( $search );
		if ( $too_short ) {
			return $too_short;
		}

		// If all search options are false, default to searching in title
		if ( ! $search_title && ! $search_content && ! $search_comment ) {
			$search_title = true;
		}

		// Use the core method to get metadata data
		$result = $this->get_metadata_data( $last_item_id, $per_page, array(
			'search'         => $search,
			'search_title'   => $search_title,
			'search_content' => $search_content,
			'search_comment' => $search_comment,
		) );

		// If error, return it
		if ( is_wp_error( $result ) ) {
			// Update error codes for REST API
			if ( $result->get_error_code() === 'invalid_post_id' ) {
				$result = new \WP_Error(
					'rest_invalid_post_id',
					$result->get_error_message(),
					array( 'status' => 400 )
				);
			} elseif ( $result->get_error_code() === 'post_not_found' ) {
				$result = new \WP_Error(
					'rest_post_not_found',
					$result->get_error_message(),
					array( 'status' => 404 )
				);
			}
			return $result;
		}

		// Return REST response
		$response = rest_ensure_response( $result );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Build query for posts with optional search parameters.
	 *
	 * @param int   $per_page   Posts per page.
	 * @param array $args Optional. Arguments array with keys: 'search', 'search_title', 'search_content', 'search_comment', 'last_item_id', 'sticky'.
	 * @return WP_Query Query object.
	 */
	private function build_query( $per_page, $args = array() ) {
		// Extract search parameters from array
		$search = isset( $args['search'] ) ? $args['search'] : '';
		$search_title = isset( $args['search_title'] ) ? $args['search_title'] : false;
		$search_content = isset( $args['search_content'] ) ? $args['search_content'] : false;
		$search_comment = isset( $args['search_comment'] ) ? $args['search_comment'] : false;
		$last_item_id = isset( $args['last_item_id'] ) && ! empty( $args['last_item_id'] ) ? absint( $args['last_item_id'] ) : 0;
		$sticky = isset( $args['sticky'] ) ? $args['sticky'] : null;
		$author = isset( $args['author'] ) ? $args['author'] : false;
		$author_id = false;
		$post_type = compro_clamp_story_post_type( isset( $args['post_type'] ) ? $args['post_type'] : '', 'stories', 'compro-stories' );

		if ( $author ) {
			// Usernames may be numeric, so resolve the name first and fall back to an ID.
			$author_id = compro_get_author_to_user_id( (string) $author );
			if ( ! $author_id && is_numeric( $author ) && get_userdata( absint( $author ) ) ) {
				$author_id = absint( $author );
			}
		}

		$has_search = ! empty( $search ) && ( $search_title || $search_content || $search_comment );

		// Store search parameters for filter methods
		$this->current_search_query = $search;
		$this->current_search_title = $search_title;
		$this->current_search_content = $search_content;
		$this->current_search_comment = $search_comment;

		// Get posts
		$query_args = array(
			'post_type'      => $post_type,
			'post_status'    => 'publish',
			'posts_per_page' => $per_page,
			'orderby'        => 'ID',
			'order'          => 'DESC',
			'no_found_rows'  => ! empty( $args['no_found_rows'] ),
		);

		if ( $author_id ) {
			$query_args['author'] = $author_id;
		} elseif ( $author ) {
			// An unknown author must match nothing, not every story.
			$query_args['post__in'] = array( 0 );
		}

		// If last_item_id is provided, use WordPress filter to add custom WHERE clause
		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			// Store last_item_id in query args for the filter to access
			$query_args['last_item_id'] = $last_item_id;
			
			// Add filter to modify the WHERE clause
			add_filter( 'posts_where', array( $this, 'filter_posts_by_last_id' ), 10, 2 );
		}

		if ( $sticky === true ) {
			// Add sticky table JOIN filter
			add_filter( 'posts_join', array( $this, 'filter_posts_join_sticky' ) );
			// Add sticky WHERE filter to only return sticky posts
			add_filter( 'posts_where', array( $this, 'filter_posts_where_sticky' ) );
			// Add sticky ordering filter
			add_filter( 'posts_orderby', array( $this, 'filter_posts_orderby_sticky' ) );
		} elseif ( $sticky === false ) {
			// Add sticky table JOIN filter (needed to filter out sticky posts)
			add_filter( 'posts_join', array( $this, 'filter_posts_join_sticky' ) );
			// Add filter to exclude sticky posts
			add_filter( 'posts_where', array( $this, 'filter_posts_where_not_sticky' ) );
		}

		// Add search filters if search query exists and at least one search option is selected
		if ( $has_search ) {
			// Search keeps the ID DESC order, so the last_item_id cursor stays valid.
			add_filter( 'posts_where', array( $this, 'filter_posts_where_search' ) );
		}

		// Execute query with visibility filters
		$query = $this->execute_query_with_visibility( $query_args );

		// Remove last_item_id filter if it was added
		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			remove_filter( 'posts_where', array( $this, 'filter_posts_by_last_id' ), 10 );
		}

		if ( $sticky === true ) {
			// Remove sticky table JOIN filter
			remove_filter( 'posts_join', array( $this, 'filter_posts_join_sticky' ) );
			// Remove sticky WHERE filter
			remove_filter( 'posts_where', array( $this, 'filter_posts_where_sticky' ) );
			// Remove sticky ordering filter
			remove_filter( 'posts_orderby', array( $this, 'filter_posts_orderby_sticky' ) );
		} elseif ( $sticky === false ) {
			// Remove sticky table JOIN filter
			remove_filter( 'posts_join', array( $this, 'filter_posts_join_sticky' ) );
			// Remove filter that excludes sticky posts
			remove_filter( 'posts_where', array( $this, 'filter_posts_where_not_sticky' ) );
		}

		// Remove search filters if they were added
		if ( $has_search ) {
			remove_filter( 'posts_where', array( $this, 'filter_posts_where_search' ) );
		}

		return $query;
	}

	/**
	 * Get sticky posts with optional search parameters.
	 *
	 * @param int   $per_page   Posts per page.
	 * @param array $args Optional. Arguments array with keys: 'search', 'search_title', 'search_content', 'search_comment', 'last_item_id'.
	 * @return array Array of sticky post IDs.
	 */
	private function get_sticky_posts( $per_page, $args = array() ) {
		$current_user_id = get_current_user_id();
		
		if ( ! $current_user_id ) {
			return array();
		}

		// Extract search parameters from array
		$search = isset( $args['search'] ) ? $args['search'] : '';
		$search_title = isset( $args['search_title'] ) ? $args['search_title'] : false;
		$search_content = isset( $args['search_content'] ) ? $args['search_content'] : false;
		$search_comment = isset( $args['search_comment'] ) ? $args['search_comment'] : false;
		$last_item_id = isset( $args['last_item_id'] ) && ! empty( $args['last_item_id'] ) ? absint( $args['last_item_id'] ) : 0;

		// Build query for posts
		$query = $this->build_query( $per_page, array(
			'search'         => $search,
			'search_title'   => $search_title,
			'search_content' => $search_content,
			'search_comment' => $search_comment,
			'last_item_id'   => $last_item_id,
			'sticky'         => true
		) );

		return $query->posts;
	}

	/**
	 * Get non-sticky posts with optional search parameters.
	 *
	 * @param int   $per_page   Posts per page.
	 * @param array $args Optional. Arguments array with keys: 'search', 'search_title', 'search_content', 'search_comment', 'last_item_id'.
	 * @return array Array of non-sticky post objects.
	 */
	private function get_without_sticky_posts( $per_page, $args = array() ) {
		// If no user, return all posts (no sticky filtering needed)
		// Extract search parameters from array
		$search = isset( $args['search'] ) ? $args['search'] : '';
		$search_title = isset( $args['search_title'] ) ? $args['search_title'] : false;
		$search_content = isset( $args['search_content'] ) ? $args['search_content'] : false;
		$search_comment = isset( $args['search_comment'] ) ? $args['search_comment'] : false;
		$last_item_id = isset( $args['last_item_id'] ) && ! empty( $args['last_item_id'] ) ? absint( $args['last_item_id'] ) : 0;
		$author = isset( $args['author'] ) ? $args['author'] : false;

		$query_args = array(
			'search'         => $search,
			'search_title'   => $search_title,
			'search_content' => $search_content,
			'search_comment' => $search_comment,
			'last_item_id'   => $last_item_id,
			'author' => $author,
		);

		if ( isset( $args['sticky'] )  ) {
			$query_args['sticky'] = $args['sticky'];
		}

		if ( ! empty( $args['no_found_rows'] ) ) {
			$query_args['no_found_rows'] = true;
		}

		// Build query for posts without sticky filter
		$query = $this->build_query( $per_page, $query_args );

		return $query->posts;
	}

	/**
	 * Get a collection of items.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_items( $request ) {
		$per_page = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : ( defined( 'COMPRO_STORIES_PER_PAGE' ) ? \COMPRO_STORIES_PER_PAGE : 20 );
		$last_item_id = isset( $request['last_item_id'] ) && ! empty( $request['last_item_id'] ) ? absint( $request['last_item_id'] ) : 0;

		// Extract search parameters
		$search = isset( $request['search'] ) ? sanitize_text_field( $request['search'] ) : '';
		$search_title = isset( $request['search_title'] ) ? rest_sanitize_boolean( $request['search_title'] ) : false;
		$search_content = isset( $request['search_content'] ) ? rest_sanitize_boolean( $request['search_content'] ) : false;
		$search_comment = isset( $request['search_comment'] ) ? rest_sanitize_boolean( $request['search_comment'] ) : false;
		$author = isset( $request['author'] ) ? sanitize_text_field( $request['author'] ) : false;
		$post_type = compro_clamp_story_post_type( isset( $request['post_type'] ) ? $request['post_type'] : '', 'stories', 'compro-stories' );

		// A query with no word long enough would scan every story, so it is rejected.
		$too_short = $this->search_index_validate_query( $search );
		if ( $too_short ) {
			return $too_short;
		}

		// If all search options are false, default to searching in title
		if ( ! $search_title && ! $search_content && ! $search_comment ) {
			$search_title = true;
		}

		$query_args = array(
			'search'         => $search,
			'search_title'   => $search_title,
			'search_content' => $search_content,
			'search_comment' => $search_comment,
			'last_item_id'   => $last_item_id,
			'author'         => $author,
			'post_type'      => $post_type,
		);

		if ( empty( $search ) ) {
			$query_args['sticky'] = false;
		}

		// One extra row tells has_more without a second query; the page query skips the row count.
		$query_args['no_found_rows'] = true;
		$posts    = $this->get_without_sticky_posts( $per_page + 1, $query_args );
		$has_more = count( $posts ) > $per_page;
		$posts    = array_slice( $posts, 0, $per_page );
		$data = array();

		$this->prime_items_for_response( $posts );
		foreach ( $posts as $post ) {
			$item = $this->prepare_item_for_response( $post, $request );
			$data[] = $this->prepare_response_for_collection( $item );
		}

		// Total is counted once per request; clients read it on every page.
		$total = $this->get_total( array(
			'search'         => $search,
			'search_title'   => $search_title,
			'search_content' => $search_content,
			'search_comment' => $search_comment,
			'author'         => $author,
			'post_type'      => $post_type,
		) );

		// Prepare meta data
		$meta = array(
			'total'    => $total,
			'has_more' => $has_more,
		);

		// Include last_item_id if has_more is true
		if ( $has_more ) {
			$meta['last_item_id'] = (int) end( $posts )->ID;
		}

		// Prepare response with both items and meta
		$response_data = array(
			'items' => $data,
			'meta'  => $meta,
		);

		$response = rest_ensure_response( $response_data );

		// Add pagination headers
		$response->header( 'X-WP-Total', $total );
		$response->header( 'X-WP-TotalPages', (int) ceil( $total / $per_page ) );

		return $response;
	}

	/**
	 * Get a collection of sticky items.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_sticky_items( $request ) {
		$per_page = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : ( defined( 'COMPRO_STORIES_PER_PAGE' ) ? \COMPRO_STORIES_PER_PAGE : 20 );
		$last_item_id = isset( $request['last_item_id'] ) && ! empty( $request['last_item_id'] ) ? absint( $request['last_item_id'] ) : 0;

		// Extract search parameters
		$search = isset( $request['search'] ) ? sanitize_text_field( $request['search'] ) : '';
		$search_title = isset( $request['search_title'] ) ? rest_sanitize_boolean( $request['search_title'] ) : false;
		$search_content = isset( $request['search_content'] ) ? rest_sanitize_boolean( $request['search_content'] ) : false;
		$search_comment = isset( $request['search_comment'] ) ? rest_sanitize_boolean( $request['search_comment'] ) : false;

		// If all search options are false, default to searching in title
		if ( ! $search_title && ! $search_content && ! $search_comment ) {
			$search_title = true;
		}

		// Get sticky posts
		$posts = $this->get_sticky_posts( $per_page, array(
			'search'         => $search,
			'search_title'   => $search_title,
			'search_content' => $search_content,
			'search_comment' => $search_comment,
			'last_item_id' => $last_item_id,
		) );

		$data = array();
		$this->prime_items_for_response( $posts );
		foreach ( $posts as $post ) {
			$item = $this->prepare_item_for_response( $post, $request );
			$data[] = $this->prepare_response_for_collection( $item );
		}

		// Get sticky metadata
		$meta = $this->get_sticky_metadata_data( $last_item_id, $per_page, array(
			'search'         => $search,
			'search_title'   => $search_title,
			'search_content' => $search_content,
			'search_comment' => $search_comment,
		) );

		// Prepare response with both items and meta
		$response_data = array(
			'items' => $data,
			'meta'  => $meta,
		);

		$response = rest_ensure_response( $response_data );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Filter posts JOIN clause to add visibility and friends tables.
	 *
	 * @param string $join The JOIN clause of the query.
	 * @return string Modified JOIN clause.
	 */
	public function filter_posts_join_visibility( $join ) {
		global $wpdb;

		$visibility_table = $wpdb->prefix . 'compro_stories_visibility';
		$friends_table = $wpdb->prefix . 'compro_friends';

		// Join visibility table
		$join .= " LEFT JOIN {$visibility_table} AS sv ON {$wpdb->posts}.ID = sv.post_id";

		// Join friends table (for visibility = 3), friendship is stored in a single row in either direction
		$current_user_id = get_current_user_id();
		if ( $current_user_id > 0 ) {
			// Approved status supports legacy numeric '2' and both 'approve'/'approved' spellings.
			$join .= $wpdb->prepare(
				" LEFT JOIN %i AS f ON ( ( f.user_id = sv.user_id AND f.friend_user_id = %d ) OR ( f.friend_user_id = sv.user_id AND f.user_id = %d ) ) AND f.status IN ( 'approved', 'approve', '2' )",
				$friends_table,
				$current_user_id,
				$current_user_id
			);
		}

		return $join;
	}

	/**
	 * Filter posts JOIN clause to add sticky table.
	 *
	 * @param string $join The JOIN clause of the query.
	 * @return string Modified JOIN clause.
	 */
	public function filter_posts_join_sticky( $join ) {
		global $wpdb;

		$sticky_table = $wpdb->prefix . 'compro_post_sticky';
		$current_user_id = get_current_user_id();

		if ( $current_user_id > 0 ) {
			// Join sticky table (for sorting sticky posts first)
			$join .= $wpdb->prepare(
				" LEFT JOIN %i AS st ON {$wpdb->posts}.ID = st.post_id AND st.user_id = %d",
				$sticky_table,
				$current_user_id
			);
		}

		return $join;
	}

	/**
	 * Filter posts WHERE clause to add visibility conditions.
	 *
	 * @param string $where The WHERE clause of the query.
	 * @return string Modified WHERE clause.
	 */
	public function filter_posts_where_visibility( $where ) {
		global $wpdb;

		$current_user_id = get_current_user_id();

		// Build visibility conditions
		// visibility = 1 (Publish): Show to everyone - no additional check needed
		// visibility = 2 (Only me): Show only if current_user_id == post_author_id
		// visibility = 3 (Friends): Show if friendship exists OR if current_user_id == post_author_id

		$conditions = array();

		// Always show posts with visibility = 1 (Publish)
		$conditions[] = "sv.visibility = 1";

		// If user is logged in
		if ( $current_user_id > 0 ) {
			// Show posts with visibility = 2 (Only me) if current user is the author
			$conditions[] = $wpdb->prepare(
				"(sv.visibility = 2 AND {$wpdb->posts}.post_author = %d)",
				$current_user_id
			);

			// Show posts with visibility = 3 (Friends) if an approved friendship exists OR if user is the author
			// The JOIN already matches the friendship in both directions and filters by approved status
			$conditions[] = $wpdb->prepare(
				"(sv.visibility = 3 AND (f.id IS NOT NULL OR {$wpdb->posts}.post_author = %d))",
				$current_user_id
			);
		}

		// If no visibility record exists, show the post (backward compatibility - treat as public)
		$conditions[] = "sv.id IS NULL";

		// Combine all conditions with OR
		$where .= " AND (" . implode( ' OR ', $conditions ) . ")";

		return $where;
	}

	/**
	 * Filter posts WHERE clause to only return sticky posts.
	 *
	 * @param string $where The WHERE clause of the query.
	 * @return string Modified WHERE clause.
	 */
	public function filter_posts_where_sticky( $where ) {
		global $wpdb;

		$current_user_id = get_current_user_id();

		if ( $current_user_id > 0 ) {
			// Only return posts where st.id IS NOT NULL (i.e., sticky posts)
			$where .= " AND st.id IS NOT NULL";
		} else {
			// If user is not logged in, return no posts (can't have sticky posts without user)
			$where .= " AND 1=0";
		}

		return $where;
	}

	/**
	 * Filter posts WHERE clause to exclude sticky posts.
	 *
	 * @param string $where The WHERE clause of the query.
	 * @return string Modified WHERE clause.
	 */
	public function filter_posts_where_not_sticky( $where ) {
		global $wpdb;

		$current_user_id = get_current_user_id();

		if ( $current_user_id > 0 ) {
			// Exclude posts where st.id IS NOT NULL (i.e., exclude sticky posts)
			$where .= " AND (st.id IS NULL OR st.id = 0)";
		}

		return $where;
	}

	/**
	 * Filter posts ORDER BY clause to prioritize bookmarked posts first, sorted by updated_at.
	 *
	 * @param string $orderby The ORDER BY clause of the query.
	 * @return string Modified ORDER BY clause.
	 */
	public function filter_posts_orderby_sticky( $orderby ) {
		global $wpdb;

		$current_user_id = get_current_user_id();

		if ( $current_user_id > 0 ) {
			// Sort by: sticky updated_at DESC
			$orderby = "st.updated_at DESC";
		} else {
			// If user is not logged in, use default date ordering
			$orderby = "{$wpdb->posts}.post_date DESC";
		}

		return $orderby;
	}

	/**
	 * SQL that is true when an approved comment on the post matches the pattern.
	 *
	 * A subquery instead of a JOIN, so a post with many comments is returned once.
	 *
	 * @param string $operator SQL comparison operator ('=' or 'LIKE').
	 * @param string $pattern  Value to compare against.
	 * @return string Prepared SQL condition.
	 */
	private function comment_match_sql( string $operator, string $pattern ): string {
		global $wpdb;

		$operator = 'LIKE' === $operator ? 'LIKE' : '=';

		return $wpdb->prepare(
			"EXISTS ( SELECT 1 FROM {$wpdb->comments} AS sc WHERE sc.comment_post_ID = {$wpdb->posts}.ID AND sc.comment_approved = '1' AND sc.comment_content {$operator} %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Operator is whitelisted above.
			$pattern
		);
	}

	/**
	 * Filter posts WHERE clause to add search conditions.
	 *
	 * @param string $where The WHERE clause of the query.
	 * @return string Modified WHERE clause.
	 */
	public function filter_posts_where_search( $where ) {
		global $wpdb;

		// Get search parameters from class property (set in get_items)
		$search_query = $this->current_search_query;
		$search_title = $this->current_search_title;
		$search_content = $this->current_search_content;
		$search_comment = $this->current_search_comment;

		if ( empty( $search_query ) ) {
			return $where;
		}

		// Answer from the full-text index once it is built; until then the LIKE search below runs.
		$fields    = array_keys( array_filter( array( 'title' => $search_title, 'content' => $search_content, 'comment' => $search_comment ) ) );
		$index_sql = $this->search_index_where_sql( (string) $search_query, $fields, "{$wpdb->posts}.ID" );
		if ( null !== $index_sql ) {
			return $where . " AND ( {$index_sql} )";
		}

		// Split search query into words; words below the minimum length are ignored
		$words = $this->search_index_terms( (string) $search_query );
		if ( empty( $words ) ) {
			return $where;
		}

		$conditions = array();

		// Build conditions for each word (AND logic - all words must match)
		foreach ( $words as $word ) {
			$escaped_word = $wpdb->esc_like( $word );
			$word_pattern = '%' . $escaped_word . '%';

			$word_conditions = array();

			// Search in post title
			if ( $search_title ) {
				$word_conditions[] = $wpdb->prepare( "{$wpdb->posts}.post_title LIKE %s", $word_pattern ); 
			}

			// Search in post content
			if ( $search_content ) {
				$word_conditions[] = $wpdb->prepare( "{$wpdb->posts}.post_content LIKE %s", $word_pattern );
			}

			// Search in comments
			if ( $search_comment ) {
				$word_conditions[] = $this->comment_match_sql( 'LIKE', $word_pattern );
			}

			// At least one field must match this word (OR within word)
			if ( ! empty( $word_conditions ) ) {
				$conditions[] = '(' . implode( ' OR ', $word_conditions ) . ')';
			}
		}

		// All words must be found (AND between words)
		if ( ! empty( $conditions ) ) {
			$where .= " AND (" . implode( ' AND ', $conditions ) . ")";
		}

		return $where;
	}

	/**
	 * Filter posts ORDER BY clause for search.
	 *
	 * @deprecated Search results keep the ID DESC order; kept so external callbacks do not break.
	 *
	 * @param string $orderby The ORDER BY clause of the query.
	 * @return string Unchanged ORDER BY clause.
	 */
	public function filter_posts_orderby_search( $orderby ) {
		return $orderby;
	}

	/**
	 * Filter posts JOIN clause for comment search.
	 *
	 * @deprecated Comment search uses an EXISTS subquery; kept so external callbacks do not break.
	 *
	 * @param string $join The JOIN clause of the query.
	 * @return string Unchanged JOIN clause.
	 */
	public function filter_posts_join_search( $join ) {
		return $join;
	}

	/**
	 * WordPress filter callback to add custom WHERE clause for cursor-based pagination.
	 * This modifies the SQL query generated by WP_Query.
	 *
	 * @param string $where The WHERE clause of the query.
	 * @param WP_Query $query The query object.
	 * @return string Modified WHERE clause.
	 */
	public function filter_posts_by_last_id( $where, $query ) {
		// Check if last_item_id is set in query vars
		if ( isset( $query->query_vars['last_item_id'] ) && ! empty( $query->query_vars['last_item_id'] ) ) {
			$last_item_id = absint( $query->query_vars['last_item_id'] );
			
			// Add WHERE condition: ID < last_item_id
			global $wpdb;
			$where .= $wpdb->prepare( " AND {$wpdb->posts}.ID < %d", $last_item_id );
		}
		
		// Remove filter after use to avoid affecting other queries
		remove_filter( 'posts_where', array( $this, 'filter_posts_by_last_id' ), 10 );
		
		return $where;
	}

	/**
	 * Prepare the item for the REST response.
	 *
	 * @param WP_Post         $post    Post object.
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response Response object.
	 */
	public function prepare_item_for_response( $post, $request ) {
		$data = array(
			'id'          => $post->ID,
			'title'       => compro_plain_title( $post->ID ),
			'content'     => compro_strip_mention_emails( $post->post_content ),
			'excerpt'     => get_the_excerpt( $post->ID ),
			'date'        => $post->post_date,
			'date_gmt'    => $post->post_date_gmt,
			'modified'    => $post->post_modified,
			'modified_gmt' => $post->post_modified_gmt,
			'author'            => $post->post_author,
			'author_name'       => get_the_author_meta( 'display_name', $post->post_author ),
			'author_avatar_url' => get_avatar_url( $post->post_author, array( 'size' => 40 ) ),
			'link'        => get_permalink( $post->ID ),
			'status'      => $post->post_status,
			'type'        => $post->post_type,
			'hide_title'  => compro_story_hides_title( $post->ID ),
		);

		// Get post meta
		$file_ids   = get_post_meta( $post->ID, '_compro_post_images', true );
		$video_ids  = get_post_meta( $post->ID, '_compro_post_video_ids', true );
		$video_urls = get_post_meta( $post->ID, '_compro_post_videos', true );
		$visibility = get_post_meta( $post->ID, '_compro_post_visibility', true );
		$poll_data  = get_post_meta( $post->ID, '_compro_post_poll', true );

		// Get comment_status from post object (WordPress default field)
		$comment_status = isset( $post->comment_status ) ? $post->comment_status : 'open';

		if ( ! empty( $file_ids ) ) {
			$data['fileIds'] = $file_ids;
			$data['images']  = $this->prepare_images( $file_ids );
			$data['files']   = $this->prepare_files( $file_ids );
		}

		if ( ! empty( $video_ids ) && is_array( $video_ids ) ) {
			// New format: each video has its own WP post ID.
			$data['videos'] = $this->prepare_videos( $video_ids );
		} elseif ( ! empty( $video_urls ) && is_array( $video_urls ) ) {
			// Legacy URL-only data: backfill per-video post IDs so each
			// video gets its own likes / reactions / comments instead of
			// sharing the parent story's data.
			$migrated_ids = array();
			foreach ( $video_urls as $url ) {
				$vid = $this->get_or_create_video_post( $url );
				if ( $vid ) {
					$migrated_ids[] = $vid;
				}
			}
			if ( ! empty( $migrated_ids ) ) {
				update_post_meta( $post->ID, '_compro_post_video_ids', $migrated_ids );
				$data['videos'] = $this->prepare_videos( $migrated_ids );
			} else {
				$data['videos'] = $video_urls;
			}
		}

		if ( ! empty( $visibility ) ) {
			$data['visibility'] = $visibility;
		}

		if ( ! empty( $poll_data ) && is_array( $poll_data ) ) {
			$data['poll_data'] = $poll_data;

			$allow_multiple  = ! empty( $poll_data['allow_multiple'] );
			$current_user_id = get_current_user_id();
			$poll_votes      = get_post_meta( $post->ID, '_compro_poll_votes', true );
			if ( ! is_array( $poll_votes ) ) {
				$poll_votes = array();
			}

			// Get current user's votes for this poll.
			// For single-choice polls cap to 1 in case old multi-select data exists.
			if ( $current_user_id > 0 ) {
				$user_votes = get_user_meta( $current_user_id, '_compro_poll_votes', true );
				if ( is_array( $user_votes ) && isset( $user_votes[ $post->ID ] ) ) {
					$stored = $user_votes[ $post->ID ];
					$data['poll_data']['user_votes'] = $allow_multiple ? $stored : array_slice( (array) $stored, 0, 1 );
				}
			}

			// Build vote counts per option.
			// For single-choice polls recalculate from per-user entries so that users
			// who cast multiple votes before the poll was converted each count as 1.
			$vote_counts = array_fill( 0, count( $poll_data['options'] ), 0 );
			if ( $allow_multiple ) {
				foreach ( $poll_data['options'] as $index => $option ) {
					$vote_counts[ $index ] = isset( $poll_votes[ $index ] ) ? (int) $poll_votes[ $index ] : 0;
				}
			} else {
				foreach ( $poll_votes as $key => $value ) {
					if ( 0 !== strpos( (string) $key, '_user_' ) ) {
						continue;
					}
					if ( is_array( $value ) && ! empty( $value ) ) {
						$first = (int) $value[0];
						if ( isset( $vote_counts[ $first ] ) ) {
							$vote_counts[ $first ]++;
						}
					}
				}
			}
			$data['poll_data']['vote_counts'] = $vote_counts;
		}

		// Set allow_comments based on comment_status
		// 'open' means comments are allowed, 'closed' means comments are not allowed
		$data['allow_comments'] = ( $comment_status === 'open' );

		// Get like status for current user
		$like_meta = Post_Likes::get_instance()->get_likers_meta( $post->ID, 'post' );
		$data['like_meta'] = $like_meta;

		// Get total reaction count for this post
		$reactions_meta = Post_Reactions::get_instance()->get_meta( $post->ID, 'post' );
		$data['reactions_meta'] = $reactions_meta;

		// Get bookmark status
		$is_bookmarked = Post_Bookmark::get_instance()->is_post_bookmarked( $post->ID );
		$data['is_bookmarked'] = $is_bookmarked;

		// Get bookmark updated_at
		$bookmark_updated_at = Post_Bookmark::get_instance()->get_bookmark_updated_at( $post->ID );
		if ( $bookmark_updated_at ) {
			$data['bookmark_update'] = $bookmark_updated_at;
		} else {
			$data['bookmark_update'] = '';
		}

		// Get sticky status
		$is_sticky = Post_Sticky::get_instance()->is_post_sticky( $post->ID );
		$data['is_sticky'] = $is_sticky;

		// Get sticky updated_at
		$sticky_updated_at = Post_Sticky::get_instance()->get_sticky_updated_at( $post->ID );
		if ( $sticky_updated_at ) {
			$data['sticky_update'] = $sticky_updated_at;
		} else {
			$data['sticky_update'] = '';
		}

		// Approved count kept by core in the posts row; same value as wp_count_comments()->approved without its 5 queries.
		$data['comment_count'] = (int) get_post_field( 'comment_count', $post->ID );

		// Comment preview is opt-in (?include_comments=1); the UI loads comments from the post-comment endpoint.
		$data['comments'] = array();
		if ( ! empty( $request['include_comments'] ) && rest_sanitize_boolean( $request['include_comments'] ) ) {
			// 3 top-level comments with a capped number of replies, so a huge thread cannot exhaust memory.
			$preview_max_replies = (int) apply_filters( 'compro_story_preview_max_replies', 20, $post );
			$comments_result     = Post_Comment::get_instance()->get_formatted_comments( $post->ID, 0, 3, max( 1, $preview_max_replies ) );
			if ( ! is_wp_error( $comments_result ) ) {
				$data['comments'] = $comments_result;
			}
		}

		// Get sort preference data for current user
		$sort_preference = Post_Comment::get_instance()->get_user_sort_preference_data( $post->ID );
		$data['comment_sort'] = $sort_preference['sort'];
		$data['comment_sort_by'] = $sort_preference['sort_by'];

		// Entity (group/course) this post belongs to, so clients can build its single-post URL.
		$entity_id = (int) get_post_meta( $post->ID, '_compro_entity_id', true );
		if ( $entity_id > 0 ) {
			$data['entity_id']   = $entity_id;
			$data['entity_type'] = get_post_meta( $post->ID, '_compro_entity_type', true ) ?: 'group';
			$data['entity_slug'] = get_post_field( 'post_name', $entity_id );
		}

		// Get edit and delete permissions
		$current_user_id = get_current_user_id();
		$data['can_edit'] = ( (int) $post->post_author === $current_user_id || current_user_can( 'edit_post', $post->ID ) );
		$data['can_delete'] = ( (int) $post->post_author === $current_user_id || current_user_can( 'delete_post', $post->ID ) );

		$context = ! empty( $request['context'] ) ? $request['context'] : 'view';
		$data    = $this->add_additional_fields_to_object( $data, $request );
		$data    = $this->filter_response_by_context( $data, $context );

		return rest_ensure_response( $data );
	}

	/**
	 * Prepare images data for response.
	 *
	 * @param array $file_ids Array of file attachment IDs.
	 * @return array Array of image data.
	 */
	protected function prepare_images( array $file_ids ): array {
		$images = array();

		foreach ( $file_ids as $image_id ) {
			// Only include image type attachments
			if ( ! wp_attachment_is_image( $image_id ) ) {
				continue;
			}

			$image_url = wp_get_attachment_url( $image_id );
			if ( $image_url ) {
				$images[] = array(
					'id'   => $image_id,
					'url'  => $image_url,
					'alt'  => get_post_meta( $image_id, '_wp_attachment_image_alt', true ),
					'name' => compro_plain_title( $image_id ),
					'date' => get_post_field( 'post_date', $image_id ),
				);
			}
		}

		return $images;
	}

	/**
	 * Prepare files data for response (non-image attachments only).
	 *
	 * @param array $file_ids Array of file attachment IDs.
	 * @return array Array of file data.
	 */
	protected function prepare_files( array $file_ids ): array {
		$files = array();

		foreach ( $file_ids as $file_id ) {
			// Only include non-image type attachments
			if ( wp_attachment_is_image( $file_id ) ) {
				continue;
			}

			$file_url = wp_get_attachment_url( $file_id );
			if ( $file_url ) {
				$file_path = get_attached_file( $file_id );
				$file_info = array(
					'id'       => $file_id,
					'url'      => $file_url,
					'name'     => compro_plain_title( $file_id ),
					'mime'     => get_post_mime_type( $file_id ),
					// The app reads mimeType/size; keep 'mime' for older clients.
					'mimeType' => get_post_mime_type( $file_id ),
					'size'     => ( $file_path && file_exists( $file_path ) ) ? (int) filesize( $file_path ) : 0,
				);
				$files[] = $file_info;
			}
		}

		return $files;
	}

	/**
	 * Check if a given request has access to create items.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access to create items, WP_Error object otherwise.
	 */
	public function create_item_permissions_check( $request ) {
		// User must be logged in to create posts
		// WordPress REST API automatically verifies the X-WP-Nonce header
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_cannot_create',
				__( 'Sorry, you are not allowed to create posts.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		// A post_id turns the create into an update, so apply the update rules.
		$post_id = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;
		if ( $post_id > 0 ) {
			$post = get_post( $post_id );

			if ( ! $post || 'compro-stories' !== $post->post_type ) {
				return new \WP_Error(
					'rest_post_not_found',
					__( 'Post not found.', 'truecommunity' ),
					array( 'status' => 404 )
				);
			}

			if ( (int) $post->post_author !== get_current_user_id() && ! current_user_can( 'edit_post', $post_id ) ) {
				return new \WP_Error(
					'rest_cannot_update',
					__( 'Sorry, you are not allowed to update this post.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
		}

		return true;
	}

	/**
	 * Create a single item.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function create_item( $request ) {
		// Get and validate post data
		$post_id = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;
		$title = isset( $request['title'] ) ? sanitize_text_field( $request['title'] ) : '';
		$description = isset( $request['description'] ) ? compro_sanitize_rich_text( $request['description'] ) : '';

		$post_type = compro_sanitize_story_post_type( isset( $request['post_type'] ) ? $request['post_type'] : '', 'stories', 'compro-stories' );
		if ( is_wp_error( $post_type ) ) {
			return $post_type;
		}

		// Prepare post data array
		$post_data = array(
			'post_id'     => $post_id,
			'title'       => $title,
			'description' => $description,
			'post_type'   => $post_type,
		);

		// Carry only the optional fields the request actually sent, so a partial update keeps existing data.
		if ( compro_request_has_input( $request, 'visibility' ) ) {
			$post_data['visibility'] = sanitize_text_field( $request['visibility'] );
		}

		if ( compro_request_has_input( $request, 'allow_comments' ) ) {
			$post_data['allow_comments'] = (bool) $request['allow_comments'];
		}

		if ( compro_request_has_input( $request, 'file_ids' ) ) {
			$post_data['file_ids'] = compro_parse_id_list( $request['file_ids'] );
		}

		if ( compro_request_has_input( $request, 'video_urls' ) ) {
			$post_data['video_urls'] = compro_parse_url_list( $request['video_urls'] );
		}

		if ( compro_request_has_input( $request, 'poll_data' ) ) {
			$post_data['poll_data'] = compro_parse_poll_input( $request['poll_data'] );
		}

		// Process post save (validation and save/update)
		$result = $this->process_post_save( $post_data );

		// Check if there was an error
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$result_id = $result;

		// Get the created/updated post
		$post = get_post( $result_id );
		if ( ! $post ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Post not found after creation.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}


		$email_handler = Email::get_instance();
		$mentioned_user_ids = $email_handler->extract_mentioned_user_ids( $description );
		
		if ( ! empty( $mentioned_user_ids ) ) {
			// The mention notification (below) drives the mention email through the
			// centralized Notification_Email dispatcher, so no separate email send here.
			$actor_user_id = get_current_user_id();
			$this->maybe_notify_mention( $result_id, $actor_user_id, $mentioned_user_ids );
		}

		// Prepare response
		$response = $this->prepare_item_for_response( $post, $request );
		$response = rest_ensure_response( $response );

		// Set status code
		$response->set_status( $post_data['post_id'] > 0 ? 200 : 201 );

		// Add success message
		$response->data['message'] = $post_data['post_id'] > 0 
			? __( 'Post updated successfully.', 'truecommunity' ) 
			: __( 'Post created successfully.', 'truecommunity' );

		return $response;
	}

	/**
	 * Check if a given request has access to update items.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access to update items, WP_Error object otherwise.
	 */
	public function update_item_permissions_check( $request ) {
		// User must be logged in to update posts
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_cannot_update',
				__( 'Sorry, you are not allowed to update posts.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$post_id = isset( $request['id'] ) ? absint( $request['id'] ) : 0;
		
		if ( ! $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$post = get_post( $post_id );
		
		if ( ! $post || 'compro-stories' !== $post->post_type ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Post not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$current_user_id = get_current_user_id();

		// Check permissions - user must own the post or have edit capability
		if ( (int) $post->post_author !== $current_user_id && ! current_user_can( 'edit_post', $post_id ) ) {
			return new \WP_Error(
				'rest_cannot_update',
				__( 'Sorry, you are not allowed to update this post.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}

	/**
	 * Update a single item.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function update_item( $request ) {
		// Get post ID from URL parameter
		$post_id = isset( $request['id'] ) ? absint( $request['id'] ) : 0;

		if ( ! $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Verify the post exists
		$existing_post = get_post( $post_id );
		if ( ! $existing_post || 'compro-stories' !== $existing_post->post_type ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Post not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// Set post_id in request to reuse create_item logic
		$request['post_id'] = $post_id;

		// Reuse create_item method
		return $this->create_item( $request );
	}

	/**
	 * Check if a given request has access to delete items.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access to delete items, WP_Error object otherwise.
	 */
	public function delete_item_permissions_check( $request ) {
		// User must be logged in to delete posts
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_cannot_delete',
				__( 'Sorry, you are not allowed to delete posts.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$post_id = isset( $request['id'] ) ? absint( $request['id'] ) : 0;
		
		if ( ! $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$post = get_post( $post_id );
		
		if ( ! $post || 'compro-stories' !== $post->post_type ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Post not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$current_user_id = get_current_user_id();

		// Check permissions - user must own the post or have delete capability
		if ( (int) $post->post_author !== $current_user_id && ! current_user_can( 'delete_post', $post_id ) ) {
			return new \WP_Error(
				'rest_cannot_delete',
				__( 'Sorry, you are not allowed to delete this post.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}

	/**
	 * Delete a single item.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function delete_item( $request ) {
		// User must be logged in to delete posts
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_cannot_delete',
				__( 'Sorry, you are not allowed to delete posts.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$post_id = isset( $request['id'] ) ? absint( $request['id'] ) : 0;

		if ( ! $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$post = get_post( $post_id );

		if ( ! $post || 'compro-stories' !== $post->post_type ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Post not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$current_user_id = get_current_user_id();

		// Check permissions - user must own the post or have delete capability
		if ( (int) $post->post_author !== $current_user_id && ! current_user_can( 'delete_post', $post_id ) ) {
			return new \WP_Error(
				'rest_cannot_delete',
				__( 'Sorry, you are not allowed to delete this post.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Get post data before deletion for response
		$previous = $this->prepare_item_for_response( $post, $request );

		// Delete the post (this will trigger the before_delete_post hook which calls delete_post_visibility_data)
		$result = wp_delete_post( $post_id, true );

		if ( ! $result ) {
			return new \WP_Error(
				'rest_cannot_delete',
				__( 'The post cannot be deleted.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		// Log story deletion.
		$this->log_story_deleted( $post, $post_id, $current_user_id );

		// Calculate total pages after deletion
		$per_page = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : ( defined( 'COMPRO_STORIES_PER_PAGE' ) ? \COMPRO_STORIES_PER_PAGE : 20 );
		
		// Extract search parameters
		$search = isset( $request['search'] ) ? sanitize_text_field( $request['search'] ) : '';
		$search_title = isset( $request['search_title'] ) ? rest_sanitize_boolean( $request['search_title'] ) : false;
		$search_content = isset( $request['search_content'] ) ? rest_sanitize_boolean( $request['search_content'] ) : false;
		$search_comment = isset( $request['search_comment'] ) ? rest_sanitize_boolean( $request['search_comment'] ) : false;

		// If all search options are false, default to searching in title
		if ( ! $search_title && ! $search_content && ! $search_comment ) {
			$search_title = true;
		}

		$total = $this->get_total( array(
			'search'         => $search,
			'search_title'   => $search_title,
			'search_content' => $search_content,
			'search_comment' => $search_comment,
		) );
		$total_pages = (int) ceil( $total / $per_page );

		// Prepare response
		$response = new WP_REST_Response();
		$response->set_data(
			array(
				'deleted'  => true,
				'previous' => $previous->get_data(),
				'message'  => __( 'Post deleted successfully.', 'truecommunity' ),
				'total_pages' => $total_pages,
				'post_id' => $post_id,
				'total_items' => $total,
			)
		);
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Check if a given request has access to save poll vote.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access to save poll vote, WP_Error object otherwise.
	 */
	public function save_poll_vote_permissions_check( $request ) {
		// User must be logged in to vote
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_cannot_vote',
				__( 'Sorry, you must be logged in to vote.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$post_id = isset( $request['id'] ) ? absint( $request['id'] ) : 0;
		
		if ( ! $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		return $this->check_story_access( $post_id );
	}

	/**
	 * Save poll vote for a post.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function save_poll_vote( $request ) {
		$post_id = isset( $request['id'] ) ? absint( $request['id'] ) : 0;
		$option_indices = isset( $request['option_indices'] ) ? $request['option_indices'] : array();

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

		// Get poll data
		$poll_data = get_post_meta( $post_id, '_compro_post_poll', true );
		if ( empty( $poll_data ) || ! is_array( $poll_data ) || ! isset( $poll_data['options'] ) ) {
			return new \WP_Error(
				'rest_no_poll',
				__( 'This post does not have a poll.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Check if poll has ended
		if ( ! empty( $poll_data['end_date'] ) ) {
			$end_date = strtotime( $poll_data['end_date'] );
			if ( $end_date && $end_date < time() ) {
				return new \WP_Error(
					'rest_poll_ended',
					__( 'This poll has ended.', 'truecommunity' ),
					array( 'status' => 400 )
				);
			}
		}

		// Validate option indices
		if ( ! is_array( $option_indices ) ) {
			return new \WP_Error(
				'rest_invalid_options',
				__( 'Invalid option format.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// For single choice polls, at least one option must be selected
		// For multiple choice polls, empty array is allowed (to clear votes)
		// if ( empty( $option_indices ) && ! $allow_multiple ) {
		// 	return new \WP_Error(
		// 		'rest_invalid_options',
		// 		__( 'Please select at least one option.', 'truecommunity' ),
		// 		array( 'status' => 400 )
		// 	);
		// }

		$poll_options = $poll_data['options'];
		$max_index = count( $poll_options ) - 1;

		// Validate each option index
		$sanitized_indices = array();
		foreach ( $option_indices as $index ) {
			$index = absint( $index );
			if ( $index < 0 || $index > $max_index ) {
				return new \WP_Error(
					'rest_invalid_option_index',
					__( 'Invalid option selected.', 'truecommunity' ),
					array( 'status' => 400 )
				);
			}
			$sanitized_indices[] = $index;
		}

		// Check if multiple choice is allowed
		$allow_multiple = isset( $poll_data['allow_multiple'] ) && $poll_data['allow_multiple'];
		if ( ! $allow_multiple && count( $sanitized_indices ) > 1 ) {
			return new \WP_Error(
				'rest_multiple_not_allowed',
				__( 'Multiple selections are not allowed for this poll.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Remove duplicates
		$sanitized_indices = array_unique( $sanitized_indices );

		// Get current user ID
		$current_user_id = get_current_user_id();

		// Get existing votes for this user
		$user_votes = get_user_meta( $current_user_id, '_compro_poll_votes', true );
		if ( ! is_array( $user_votes ) ) {
			$user_votes = array();
		}

		// Save vote for this post
		$user_votes[ $post_id ] = $sanitized_indices;
		update_user_meta( $current_user_id, '_compro_poll_votes', $user_votes );

		// Update poll vote counts in post meta
		$poll_votes = get_post_meta( $post_id, '_compro_poll_votes', true );
		if ( ! is_array( $poll_votes ) ) {
			$poll_votes = array();
		}

		// Initialize vote counts for each option if not exists
		foreach ( $poll_options as $index => $option ) {
			if ( ! isset( $poll_votes[ $index ] ) ) {
				$poll_votes[ $index ] = 0;
			}
		}

		// Remove old votes from this user if they exist
		if ( isset( $poll_votes['_user_' . $current_user_id ] ) ) {
			$old_indices = $poll_votes['_user_' . $current_user_id ];
			if ( is_array( $old_indices ) ) {
				foreach ( $old_indices as $old_index ) {
					if ( isset( $poll_votes[ $old_index ] ) && $poll_votes[ $old_index ] > 0 ) {
						$poll_votes[ $old_index ]--;
					}
				}
			}
		}

		// Add new votes
		foreach ( $sanitized_indices as $index ) {
			if ( isset( $poll_votes[ $index ] ) ) {
				$poll_votes[ $index ]++;
			}
		}

		// Store user's current vote indices
		$poll_votes['_user_' . $current_user_id ] = $sanitized_indices;

		// Save updated vote counts
		update_post_meta( $post_id, '_compro_poll_votes', $poll_votes );

		// Log poll vote activity.
		$this->log_poll_voted( $post_id, $post, $current_user_id, $sanitized_indices, $allow_multiple );

		// Notify post author when someone else votes on their poll
		$this->maybe_notify_poll_vote( $post_id, (int) $post->post_author, $current_user_id );

		// Prepare response
		$response_data = array(
			'success' => true,
			'message' => __( 'Vote saved successfully.', 'truecommunity' ),
			'vote_counts' => array(),
		);

		// Include vote counts for each option
		foreach ( $poll_options as $index => $option ) {
			$response_data['vote_counts'][ $index ] = isset( $poll_votes[ $index ] ) ? (int) $poll_votes[ $index ] : 0;
		}

		$response = rest_ensure_response( $response_data );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Normalize existing poll votes when switching from multiple-choice to single-choice.
	 *
	 * For each user who voted for multiple options, keeps only their first recorded vote
	 * and updates the aggregate vote counts accordingly.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $options Current poll options array (used to initialize counts).
	 * @return void
	 */
	protected function normalize_poll_votes_to_single( int $post_id, array $options ): void {
		$poll_votes = get_post_meta( $post_id, '_compro_poll_votes', true );
		if ( ! is_array( $poll_votes ) ) {
			return;
		}

		// Reset aggregate counts to zero for all options.
		$new_poll_votes = array();
		foreach ( $options as $index => $option ) {
			$new_poll_votes[ $index ] = 0;
		}

		// Re-tally with max one vote per user.
		foreach ( $poll_votes as $key => $value ) {
			if ( 0 !== strpos( $key, '_user_' ) ) {
				continue;
			}

			$user_id      = (int) substr( $key, strlen( '_user_' ) );
			$user_indices = is_array( $value ) ? array_values( $value ) : array();

			if ( empty( $user_indices ) ) {
				$new_poll_votes[ '_user_' . $user_id ] = array();
				continue;
			}

			// Keep only the first selected option.
			$kept_index = $user_indices[0];

			if ( isset( $new_poll_votes[ $kept_index ] ) ) {
				$new_poll_votes[ $kept_index ]++;
			}

			$new_poll_votes[ '_user_' . $user_id ] = array( $kept_index );

			// Sync the user's own vote record in user meta.
			$user_votes = get_user_meta( $user_id, '_compro_poll_votes', true );
			if ( is_array( $user_votes ) && isset( $user_votes[ $post_id ] ) ) {
				$user_votes[ $post_id ] = array( $kept_index );
				update_user_meta( $user_id, '_compro_poll_votes', $user_votes );
			}
		}

		update_post_meta( $post_id, '_compro_poll_votes', $new_poll_votes );
	}

	/**
	 * Log a story create or update action.
	 *
	 * @param int    $result_id   Saved post ID.
	 * @param bool   $is_update   True when updating an existing post.
	 * @param string $visibility  Post visibility: public, only_me, friends.
	 * @param string $post_type   Post type.
	 * @param int    $actor_id    Current user ID who performed the action.
	 */
	private function log_story_save( int $result_id, bool $is_update, string $visibility, string $post_type, int $actor_id ): void {
		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $actor_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $actor_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$post_title         = compro_plain_title( $result_id );
		$post_url           = $community_base_url . '/posts/' . $result_id;
		// Activity visibility mirrors the story visibility so restricted stories stay out of other feeds.
		$visibility_map = array(
			'public'  => 'public',
			'friends' => 'friends',
			'only_me' => 'private',
		);
		$visibility_log = isset( $visibility_map[ $visibility ] ) ? $visibility_map[ $visibility ] : 'public';
		/* translators: {{actor}} and {{item}} are link tokens replaced at render time */
		$message = $is_update
			? __( '{{actor}} updated story: {{item}}', 'truecommunity' )
			: __( '{{actor}} created a new story: {{item}}', 'truecommunity' );

		Activity_Logs::log( array(
			'user_id'         => $actor_id,
			'actor_id'        => $actor_id,
			'module_type'     => 'story',
			'activity_type'   => $is_update ? 'story_updated' : 'story_created',
			'activity_action' => $is_update ? 'updated' : 'created',
			'target_type'     => 'post',
			'target_id'       => $result_id,
			'message'         => $message,
			'visibility'      => $visibility_log,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Activity log column name, not a meta query.
			'meta_value'      => array(
				'actor'      => array( 'label' => $actor_name, 'url' => $actor_url ),
				'target'     => array( 'label' => $post_title, 'url' => $post_url ),
				'post_type'  => $post_type,
				'visibility' => $visibility,
			),
		) );
	}

	/**
	 * Log a story deletion.
	 *
	 * @param \WP_Post $post       The deleted post object (before deletion).
	 * @param int      $post_id    Post ID.
	 * @param int      $actor_id   Current user ID who performed the deletion.
	 */
	private function log_story_deleted( \WP_Post $post, int $post_id, int $actor_id ): void {
		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $actor_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $actor_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;

		Activity_Logs::log( array(
			'user_id'         => (int) $post->post_author,
			'actor_id'        => $actor_id,
			'module_type'     => 'story',
			'activity_type'   => 'story_deleted',
			'activity_action' => 'deleted',
			'target_type'     => 'post',
			'target_id'       => $post_id,
			/* translators: {{actor}} and {{item}} are link tokens replaced at render time */
			'message'         => __( '{{actor}} deleted story: {{item}}', 'truecommunity' ),
			'visibility'      => 'private',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Activity log column name, not a meta query.
			'meta_value'      => array(
				'actor'      => array( 'label' => $actor_name, 'url' => $actor_url ),
				'target'     => array( 'label' => $post->post_title, 'url' => '' ),
				'post_type'  => $post->post_type,
			),
		) );
	}

	/**
	 * Log a poll vote.
	 *
	 * @param int      $post_id         Post ID.
	 * @param \WP_Post $post            Post object.
	 * @param int      $voter_id        Current user ID who voted.
	 * @param array    $option_indices  Sanitized option indices that were voted.
	 * @param bool     $allow_multiple  Whether the poll allows multiple selections.
	 */
	private function log_poll_voted( int $post_id, \WP_Post $post, int $voter_id, array $option_indices, bool $allow_multiple ): void {
		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $voter_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $voter_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$post_title         = compro_plain_title( $post_id );
		$post_url           = $community_base_url . '/posts/' . $post_id;

		Activity_Logs::log( array(
			'user_id'         => (int) $post->post_author,
			'actor_id'        => $voter_id,
			'module_type'     => 'story',
			'activity_type'   => 'poll_voted',
			'activity_action' => 'voted',
			'target_type'     => 'post',
			'target_id'       => $post_id,
			/* translators: {{actor}} and {{item}} are link tokens replaced at render time */
			'message'         => __( '{{actor}} voted on poll in story: {{item}}', 'truecommunity' ),
			'visibility'      => 'public',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Activity log column name, not a meta query.
			'meta_value'      => array(
				'actor'          => array( 'label' => $actor_name, 'url' => $actor_url ),
				'target'         => array( 'label' => $post_title, 'url' => $post_url ),
				'option_indices' => $option_indices,
				'allow_multiple' => $allow_multiple,
			),
		) );
	}

	/**
	 * Send a mention notification to each mentioned user.
	 *
	 * @param int   $story_id      ID of the story where the mention occurred.
	 * @param int   $actor_user_id ID of the user who wrote the story.
	 * @param int[] $mentioned_ids List of mentioned user IDs.
	 */
	private function maybe_notify_mention( int $story_id, int $actor_user_id, array $mentioned_ids ): void {
		if ( $actor_user_id <= 0 || empty( $mentioned_ids ) ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $actor_user_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $actor_user_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$story_title        = compro_plain_title( $story_id );
		$story_url          = $community_base_url . '/posts/' . $story_id;

		$story            = get_post( $story_id );
		$already_notified = $this->get_mention_notified_user_ids( $story_id );

		foreach ( $mentioned_ids as $mentioned_user_id ) {
			$mentioned_user_id = (int) $mentioned_user_id;

			// Skip the author, anyone already told on an earlier save, and anyone who cannot see the story.
			if ( $mentioned_user_id === $actor_user_id || in_array( $mentioned_user_id, $already_notified, true ) ) {
				continue;
			}

			if ( ! $story || ! $this->user_can_view_story( $story, $mentioned_user_id ) ) {
				continue;
			}

			Notifications::add( array(
				'recipient_user_id' => (int) $mentioned_user_id,
				'actor_user_id'     => $actor_user_id,
				'type'              => 'mention',
				'entity_type'       => 'story',
				'entity_id'         => $story_id,
				/* translators: {{actor}} and {{item}} are link tokens replaced at render time */
				'title'             => __( '{{actor}} mentioned you in {{item}}', 'truecommunity' ),
				'meta_data'         => array(
					'actor' => array( 'label' => $actor_name, 'url' => $actor_url ),
					'item'  => array( 'label' => $story_title ?: __( 'a post', 'truecommunity' ), 'url' => $story_url ),
				),
			) );
		}
	}

	/**
	 * Send a poll-vote notification to the story author.
	 *
	 * @param int $story_id       ID of the poll story.
	 * @param int $author_id      ID of the story author (recipient).
	 * @param int $voter_user_id  ID of the user who voted.
	 */
	private function maybe_notify_poll_vote( int $story_id, int $author_id, int $voter_user_id ): void {
		if ( $author_id <= 0 || $voter_user_id <= 0 || $author_id === $voter_user_id ) {
			return;
		}

		// Votes are re-sent on every selection change; notify once per voter per poll.
		if ( $this->has_poll_vote_notification( $story_id, $author_id, $voter_user_id ) ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $voter_user_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $voter_user_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$story_title        = compro_plain_title( $story_id );
		$story_url          = $community_base_url . '/posts/' . $story_id;

		Notifications::add( array(
			'recipient_user_id' => $author_id,
			'actor_user_id'     => $voter_user_id,
			'type'              => 'poll_vote',
			'entity_type'       => 'story',
			'entity_id'         => $story_id,
			/* translators: {{actor}} and {{item}} are link tokens replaced at render time */
			'title'             => __( '{{actor}} voted on your {{item}}', 'truecommunity' ),
			'meta_data'         => array(
				'actor' => array( 'label' => $actor_name, 'url' => $actor_url ),
				'item'  => array( 'label' => $story_title ?: __( 'poll', 'truecommunity' ), 'url' => $story_url ),
			),
		) );
	}

	/**
	 * Check whether this voter already triggered a poll notification for this story.
	 *
	 * @param int $story_id       Story ID holding the poll.
	 * @param int $author_id      Story author (recipient).
	 * @param int $voter_user_id  Voting user (actor).
	 * @return bool True when a notification already exists.
	 */
	private function has_poll_vote_notification( int $story_id, int $author_id, int $voter_user_id ): bool {
		global $wpdb;

		$table = $wpdb->prefix . 'compro_notifications';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; no WP API available.
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE recipient_user_id = %d AND actor_user_id = %d AND type = %s AND entity_id = %d LIMIT 1",
				$table,
				$author_id,
				$voter_user_id,
				'poll_vote',
				$story_id
			)
		);

		return ! empty( $existing );
	}

	/**
	 * Get the query params for collections.
	 *
	 * @return array Collection parameters.
	 */
	public function get_collection_params() {
		return array(
			'page'     => array(
				'description'       => 'Current page of the collection.',
				'type'              => 'integer',
				'default'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'per_page' => array(
				'description'       => 'Maximum number of items to be returned in result set.',
				'type'              => 'integer',
				'default'           => defined( 'COMPRO_STORIES_PER_PAGE' ) ? \COMPRO_STORIES_PER_PAGE : 2,
				'minimum'           => 1,
				'maximum'           => 100,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'search' => array(
				'description'       => 'Search query string.',
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'search_title' => array(
				'description'       => 'Search in post title.',
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'search_content' => array(
				'description'       => 'Search in post content.',
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'search_comment' => array(
				'description'       => 'Search in comments.',
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'last_item_id' => array(
				'description'       => 'Last post ID for cursor-based pagination.',
				'type'              => 'integer',
				'default'           => 0,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'author' => array(
				'description'       => 'Author slug or user ID to filter posts by.',
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'post_type' => array(
				'description'       => 'Post type to filter or create posts.',
				'type'              => 'string',
				'default'           => 'compro-stories',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * Retrieves the item's schema, conforming to JSON Schema.
	 *
	 * @return array Item schema data.
	 */
	public function get_item_schema() {
		$schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'story',
			'type'       => 'object',
			'properties' => array(
				'post_id'    => array(
					'description' => __( 'Post ID for updates (0 for new posts).', 'truecommunity' ),
					'type'       => 'integer',
					'default'    => 0,
				),
				'title'      => array(
					'description' => __( 'Post title.', 'truecommunity' ),
					'type'       => 'string',
					'required'   => true,
				),
				'description' => array(
					'description' => __( 'Post description/content.', 'truecommunity' ),
					'type'       => 'string',
					'required'   => true,
				),
				'visibility' => array(
					'description' => __( 'Post visibility.', 'truecommunity' ),
					'type'       => 'string',
					'enum'       => array( 'public', 'only_me', 'friends' ),
					'default'    => 'public',
				),
				'file_ids'  => array(
					'description' => __( 'Array of file attachment IDs.', 'truecommunity' ),
					'type'       => 'array',
					'items'      => array(
						'type' => 'integer',
					),
				),
				'video_urls' => array(
					'description' => __( 'Array of video URLs.', 'truecommunity' ),
					'type'       => 'array',
					'items'      => array(
						'type' => 'string',
						'format' => 'uri',
					),
				),
			),
		);

		return $this->add_additional_fields_schema( $schema );
	}

	/**
	 * Find or create a compro_video_embed post for a given URL.
	 *
	 * @param string $url Raw video URL.
	 * @return int|null Post ID or null on failure.
	 */
	protected function get_or_create_video_post( string $url ): ?int {
		$url = esc_url_raw( $url );

		// An empty URL would match an unrelated video post, so bail out.
		if ( '' === $url ) {
			return null;
		}

		$existing = get_posts( array(
			'post_type'      => 'compro_video_embed',
			'post_status'    => 'publish',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Lookup by indexed meta key is required here.
			'meta_key'       => '_compro_video_url',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Lookup by indexed meta key is required here.
			'meta_value'     => $url,
			'posts_per_page' => 1,
			'fields'         => 'ids',
		) );

		if ( ! empty( $existing ) ) {
			return (int) $existing[0];
		}

		$video_id = wp_insert_post( array(
			'post_type'      => 'compro_video_embed',
			'post_status'    => 'publish',
			'post_title'     => $url,
			'comment_status' => 'open',
		) );

		if ( is_wp_error( $video_id ) ) {
			return null;
		}

		update_post_meta( $video_id, '_compro_video_url', $url );

		return (int) $video_id;
	}

	/**
	 * Convert a raw video URL to an embeddable iframe URL.
	 *
	 * @param string $url Raw video URL.
	 * @return string Embed URL (or original if not recognized).
	 */
	protected function get_video_embed_url( string $url ): string {
		if ( preg_match( '/(?:youtube\.com\/(?:watch\?v=|shorts\/)|youtu\.be\/)([a-zA-Z0-9_-]{11})/', $url, $match ) ) {
			return 'https://www.youtube.com/embed/' . $match[1];
		}

		if ( preg_match( '/vimeo\.com\/(?:video\/)?(\d+)/', $url, $match ) && strpos( $url, 'player.vimeo.com' ) === false ) {
			return 'https://player.vimeo.com/video/' . $match[1];
		}

		return $url;
	}

	/**
	 * Prepare video data array from video post IDs.
	 *
	 * @param array $video_ids Array of compro_video_embed post IDs.
	 * @return array Array of { id, url, embedUrl } objects.
	 */
	protected function prepare_videos( array $video_ids ): array {
		$videos = array();

		foreach ( $video_ids as $video_id ) {
			$url = get_post_meta( (int) $video_id, '_compro_video_url', true );
			if ( ! $url ) {
				continue;
			}
			$videos[] = array(
				'id'       => (int) $video_id,
				'url'      => $url,
				'embedUrl' => $this->get_video_embed_url( $url ),
			);
		}

		return $videos;
	}

	/**
	 * Check whether two users are friends with an approved status, in either direction.
	 *
	 * @param int $user_a First user ID.
	 * @param int $user_b Second user ID.
	 * @return bool True when an approved friendship exists.
	 */
	protected function has_approved_friendship( int $user_a, int $user_b ): bool {
		global $wpdb;

		if ( $user_a <= 0 || $user_b <= 0 ) {
			return false;
		}

		$friends_table = $wpdb->prefix . 'compro_friends';

		// Approved status supports legacy numeric '2' and both 'approve'/'approved' spellings.
		$cache_key = compro_cache_key( 'Stories::has_approved_friendship', array( $user_a, $user_b ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM %i
				 WHERE ( ( user_id = %d AND friend_user_id = %d ) OR ( user_id = %d AND friend_user_id = %d ) )
				 AND status IN ( 'approved', 'approve', '2' ) LIMIT 1",
				$friends_table,
				$user_a,
				$user_b,
				$user_b,
				$user_a
			) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$friendship = $cached;

		return ! empty( $friendship );
	}

	/**
	 * Post types the single story view may load; group stories are opened through it too.
	 *
	 * @return array Post type slugs.
	 */
	protected function get_viewable_story_post_types(): array {
		return array_merge( compro_get_allowed_story_post_types( 'stories' ), compro_get_allowed_story_post_types( 'entity-stories' ) );
	}

	/**
	 * Permission helper: login, a story post type and Post_Access read access.
	 *
	 * @param int $post_id Post ID.
	 * @return true|\WP_Error
	 */
	protected function check_story_access( int $post_id ) {
		$logged_in = compro_rest_logged_in_check();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post || ! in_array( $post->post_type, $this->get_viewable_story_post_types(), true ) ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Post not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		return Post_Access::get_instance()->check_request( (int) $post->ID );
	}

	/**
	 * Whether a given user may see a story under its visibility setting.
	 *
	 * @param \WP_Post $post    Story post.
	 * @param int      $user_id User ID.
	 * @return bool
	 */
	protected function user_can_view_story( \WP_Post $post, int $user_id ): bool {
		$author_id = (int) $post->post_author;

		if ( $user_id <= 0 ) {
			return false;
		}

		if ( $user_id === $author_id ) {
			return true;
		}

		$visibility = get_post_meta( $post->ID, '_compro_post_visibility', true );
		$visibility = is_numeric( $visibility ) ? (int) $visibility : compro_get_visibility_value( (string) $visibility );

		if ( 2 === $visibility ) {
			return false;
		}

		if ( 3 === $visibility ) {
			return $this->has_approved_friendship( $author_id, $user_id );
		}

		return true;
	}

	/**
	 * Users who already received a mention notification for a story.
	 *
	 * @param int $story_id Story ID.
	 * @return int[] User IDs.
	 */
	private function get_mention_notified_user_ids( int $story_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; must read fresh rows.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT recipient_user_id FROM %i WHERE type = %s AND entity_type = %s AND entity_id = %d",
				$wpdb->prefix . 'compro_notifications',
				'mention',
				'story',
				$story_id
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Slug for this class's search index cron hook and options.
	 *
	 * @return string
	 */
	protected function search_index_slug(): string {
		return 'stories';
	}

	/**
	 * Stories and their comments are indexed for search.
	 *
	 * @return array<string, array>
	 */
	protected function search_index_sources(): array {
		return array(
			'story'         => array(
				'kind'       => 'post',
				'post_types' => compro_get_allowed_story_post_types( 'stories' ),
			),
			'story_comment' => array(
				'kind'   => 'comment',
				'parent' => 'story',
			),
		);
	}

	/**
	 * Search fields of the stories feed (title, content, comment filters).
	 *
	 * @return array<string, array>
	 */
	protected function search_index_fields(): array {
		return array(
			'title'   => array( 'object_type' => 'story', 'column' => 'title', 'match' => 'object_id' ),
			'content' => array( 'object_type' => 'story', 'column' => 'content', 'match' => 'object_id' ),
			'comment' => array( 'object_type' => 'story_comment', 'column' => 'content', 'match' => 'parent_id' ),
		);
	}

	/**
	 * Batch-load what prepare_item_for_response() reads, before a list loop.
	 *
	 * @param WP_Post[] $posts Posts about to be prepared.
	 * @return void
	 */
	public function prime_items_for_response( array $posts ): void {
		if ( empty( $posts ) ) {
			return;
		}

		$post_ids   = wp_list_pluck( $posts, 'ID' );
		$author_ids = wp_list_pluck( $posts, 'post_author' );

		update_postmeta_cache( $post_ids );

		// Attachments, video posts and parent entities are read one by one later.
		$related_ids = array();
		foreach ( $post_ids as $post_id ) {
			foreach ( array( '_compro_post_images', '_compro_post_video_ids' ) as $meta_key ) {
				$ids = get_post_meta( $post_id, $meta_key, true );
				if ( is_array( $ids ) ) {
					$related_ids = array_merge( $related_ids, $ids );
				}
			}
			$related_ids[] = get_post_meta( $post_id, '_compro_entity_id', true );
		}
		$related_ids = array_filter( array_unique( array_map( 'intval', $related_ids ) ) );
		if ( $related_ids ) {
			_prime_post_caches( $related_ids, false, true );
		}

		cache_users( array_unique( array_map( 'intval', $author_ids ) ) );

		Post_Likes::get_instance()->prime_likers_meta( $post_ids, 'post' );
		Post_Reactions::get_instance()->prime_meta( $post_ids, 'post' );
		Post_Bookmark::get_instance()->prime_post_status( $post_ids );
		Post_Sticky::get_instance()->prime_post_status( $post_ids );
	}

	/**
	 * Stop hiding a story's title once its author changes it.
	 *
	 * @param int      $post_id     Post ID.
	 * @param \WP_Post $post_after  Post after the update.
	 * @param \WP_Post $post_before Post before the update.
	 * @return void
	 */
	public function show_edited_title( int $post_id, $post_after, $post_before ): void {
		if ( $post_after->post_title !== $post_before->post_title && compro_story_hides_title( $post_id ) ) {
			delete_post_meta( $post_id, '_compro_hide_title' );
		}
	}

	/**
	 * Change a story's visibility from outside the REST flow (e.g. Documents privacy).
	 *
	 * @param int    $post_id    Story ID.
	 * @param string $visibility public, friends or only_me.
	 * @return void
	 */
	public function set_story_visibility( int $post_id, string $visibility ): void {
		$this->update_story_visibility( $post_id, $visibility );
	}

	/**
	 * Create a story from a server-side flow (e.g. a Documents upload), with the usual validation and logging.
	 *
	 * @param array $post_data Same shape process_post_save() takes.
	 * @return int|\WP_Error New post ID.
	 */
	public function create_story( array $post_data ) {
		unset( $post_data['post_id'] );

		return $this->process_post_save( $post_data );
	}
}
