<?php
/**
 * Entity Stories handler.
 * Reusable for group, course, etc.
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
use Compro\Classes\Post_Likes;
use Compro\Classes\Post_Bookmark;
use Compro\Classes\Post_Sticky;
use Compro\Classes\Post_Reactions;
use Compro\Classes\Post_Comment;
use Compro\Classes\Email;
use Compro\Classes\Activity_Logs;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Entity_Stories.
 * Handles entity stories functionality including image uploads and REST API endpoints.
 * Reusable for group, course, etc.
 */
class Entity_Stories extends WP_REST_Controller {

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
	protected $rest_base = 'entity-stories';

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
	 * Default story post type.
	 *
	 * @var string
	 */
	protected $default_story_post_type = 'compro-group-stories';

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
		// Register REST API routes
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		// Delete entity_relations rows when an entity story post or entity is deleted.
		add_action( 'before_delete_post', array( $this, 'delete_entity_relation_on_post_delete' ), 10, 2 );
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
						'post_type' => array(
							'description'       => __( 'Post type to validate against.', 'truecommunity' ),
							'type'              => 'string',
							'default'           => $this->default_story_post_type,
							'sanitize_callback' => 'sanitize_key',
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
							'post_type' => array(
								'description'       => __( 'Post type to validate against.', 'truecommunity' ),
								'type'              => 'string',
								'default'           => $this->default_story_post_type,
								'sanitize_callback' => 'sanitize_key',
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
						'post_type' => array(
							'description'       => __( 'Post type to validate against.', 'truecommunity' ),
							'type'              => 'string',
							'default'           => $this->default_story_post_type,
							'sanitize_callback' => 'sanitize_key',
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
						'post_type' => array(
							'description'       => __( 'Post type to validate against.', 'truecommunity' ),
							'type'              => 'string',
							'default'           => $this->default_story_post_type,
							'sanitize_callback' => 'sanitize_key',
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

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/photos',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_photos' ),
					'permission_callback' => array( $this, 'get_photos_permissions_check' ),
					'args'                => array(
						'entity_id' => array(
							'description' => __( 'Entity (group) ID whose post photos to list.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
							'minimum'     => 1,
						),
						'type'      => array(
							'description'       => __( 'Entity type.', 'truecommunity' ),
							'type'              => 'string',
							'default'           => 'group',
							'sanitize_callback' => 'sanitize_key',
						),
						'last_item_id' => array(
							'description'       => __( 'Last photo ID of the previous page for cursor-based pagination.', 'truecommunity' ),
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'per_page'  => array(
							'description' => __( 'Maximum number of photos to return.', 'truecommunity' ),
							'type'        => 'integer',
							'default'     => 24,
							'minimum'     => 1,
							'maximum'     => 100,
						),
						'folder_id' => array(
							'description' => __( 'Folder to list (0 for the top level); leave out for every photo.', 'truecommunity' ),
							'type'        => 'integer',
							'minimum'     => 0,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/files',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_files' ),
					'permission_callback' => array( $this, 'get_photos_permissions_check' ),
					'args'                => array(
						'entity_id' => array(
							'description' => __( 'Entity (group) ID whose post files to list.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
							'minimum'     => 1,
						),
						'type'      => array(
							'description'       => __( 'Entity type.', 'truecommunity' ),
							'type'              => 'string',
							'default'           => 'group',
							'sanitize_callback' => 'sanitize_key',
						),
						'search'    => array(
							'description'       => __( 'Match the file name.', 'truecommunity' ),
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'last_item_id' => array(
							'description'       => __( 'Last file ID of the previous page for cursor-based pagination.', 'truecommunity' ),
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'per_page'  => array(
							'description' => __( 'Maximum number of files to return.', 'truecommunity' ),
							'type'        => 'integer',
							'default'     => 20,
							'minimum'     => 1,
							'maximum'     => 100,
						),
						'folder_id' => array(
							'description' => __( 'Folder to list (0 for the top level); leave out for every file. Ignored while searching.', 'truecommunity' ),
							'type'        => 'integer',
							'minimum'     => 0,
						),
					),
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
		$logged_in = compro_rest_logged_in_check();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		// Without an entity_id the query itself is limited to the viewer's groups.
		$entity_id = isset( $request['entity_id'] ) ? absint( $request['entity_id'] ) : 0;
		if ( $entity_id > 0 ) {
			return $this->check_entity_access( $entity_id, true );
		}

		return true;
	}

	/**
	 * Check if a given request has access to get a single item.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has read access, WP_Error object otherwise.
	 */
	public function get_item_permissions_check( $request ) {
		$post      = get_post( isset( $request['id'] ) ? absint( $request['id'] ) : 0 );
		$post_type = compro_clamp_story_post_type( isset( $request['post_type'] ) ? $request['post_type'] : '', 'entity-stories', $this->default_story_post_type );
		if ( is_user_logged_in() && ( ! $post || $post_type !== $post->post_type || 'publish' !== $post->post_status ) ) {
			return new \WP_Error(
				'rest_post_invalid_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		return Post_Access::get_instance()->check_request( $post ? (int) $post->ID : 0 );
	}

	/**
	 * Get a single item.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_item( $request ) {
		$id = (int) $request['id'];
		$post_type = compro_clamp_story_post_type( isset( $request['post_type'] ) ? $request['post_type'] : '', 'entity-stories', $this->default_story_post_type );
		$post = get_post( $id );

		if ( ! $post ) {
			return new \WP_Error(
				'rest_post_invalid_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		if ( $post_type !== $post->post_type ) {
			return new \WP_Error(
				'rest_post_invalid_type',
				__( 'Invalid post type.', 'truecommunity' ),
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

		// Blocked users cannot view a story that belongs to an entity they are blocked from.
		$entity_id = get_post_meta( $post->ID, '_compro_entity_id', true );
		if ( ! empty( $entity_id ) && (int) $entity_id > 0 ) {
			$user_id = get_current_user_id();
			if ( ! compro_has_user_group_access_permission( (int) $entity_id, $user_id ) ) {
				return new \WP_Error(
					'rest_entity_blocked',
					__( 'You do not have access permission to this entity.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
		}

		// Prepare and return the response
		$response = $this->prepare_item_for_response( $post, $request );
		return $response;
	}


	/**
	 * Process post save/update with validation.
	 *
	 * @param array $post_data Post data array containing:
	 *                         - post_id (int): Post ID (0 for new post).
	 *                         - title (string): Post title.
	 *                         - description (string): Post description.
	 *                         - file_ids (array): Array of file attachment IDs.
	 *                         - video_urls (array): Array of video URLs.
	 * @return int|\WP_Error Post ID on success, WP_Error on failure.
	 */
	protected function process_post_save( array $post_data ) {
		// Keep the caller's array; an update must only touch the fields it carried.
		$input = $post_data;

		// Extract data from array
		$post_id     = isset( $post_data['post_id'] ) ? absint( $post_data['post_id'] ) : 0;
		$entity_id   = isset( $post_data['entity_id'] ) ? absint( $post_data['entity_id'] ) : 0;
		$entity_type = isset( $post_data['type'] ) ? sanitize_text_field( $post_data['type'] ) : 'group';
		$title       = isset( $post_data['title'] ) ? sanitize_text_field( $post_data['title'] ) : '';
		$description = isset( $post_data['description'] ) ? compro_sanitize_rich_text( $post_data['description'] ) : '';
		$is_update   = $post_id > 0;

		$story_post_type = compro_sanitize_story_post_type( isset( $post_data['post_type'] ) ? $post_data['post_type'] : '', 'entity-stories', $this->default_story_post_type );
		if ( is_wp_error( $story_post_type ) ) {
			return $story_post_type;
		}

		// Validate required fields
		// Check if description is effectively empty (strip HTML tags and check)
		$description_text = wp_strip_all_tags( $description );
		$description_text = trim( $description_text );

		// Photo and file posts (Photos / Files tab uploads) may skip the description.
		$has_images = ! empty( $post_data['file_ids'] ) && compro_sanitize_attachment_ids( (array) $post_data['file_ids'], $post_id );

		if ( empty( trim( $title ) ) || ( empty( $description_text ) && ! $has_images ) ) {
			return new \WP_Error( 'validation_error', __( 'Title and description are required.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		$current_user_id = get_current_user_id();

		// An update without entity_id keeps the story in its current entity.
		if ( $is_update && 0 === $entity_id ) {
			$entity_id = (int) get_post_meta( $post_id, '_compro_entity_id', true );
			if ( $entity_id > 0 ) {
				$entity_type = (string) get_post_meta( $post_id, '_compro_entity_type', true ) ?: 'group';
			}
		}

		if ( $entity_id > 0 ) {
			// A missing entity is a bad reference, not an access problem.
			if ( ! get_post( $entity_id ) ) {
				return new \WP_Error(
					'rest_entity_not_found',
					__( 'Entity not found.', 'truecommunity' ),
					array( 'status' => 404 )
				);
			}

			// Blocked users cannot create or update posts in an entity.
			if ( ! compro_has_user_group_access_permission( $entity_id, $current_user_id ) ) {
				return new \WP_Error(
					'rest_entity_blocked',
					__( 'You do not have access permission to this entity.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
		}

		// Prepare post data
		$post_data = array(
			'post_title'   => $title,
			'post_content' => $description,
			'post_type'    => $story_post_type,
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

			if ( ! $existing_post || $story_post_type !== $existing_post->post_type ) {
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
		$meta_data = array(
			'entity_id'   => $entity_id,
			'entity_type' => $entity_type,
		);

		foreach ( array( 'file_ids', 'video_urls', 'poll_data' ) as $key ) {
			if ( array_key_exists( $key, $input ) || ! $is_update ) {
				$meta_data[ $key ] = isset( $input[ $key ] ) ? $input[ $key ] : null;
			}
		}

		$this->save_post_meta( $result_id, $meta_data );

		// Update entity_relations table.
		$this->update_entity_relation( $result_id, $entity_id, $entity_type );

		return $result_id;
	}

	/**
	 * Insert or update entity_relations table for a post.
	 *
	 * @param int    $post_id   Post ID.
	 * @param int    $entity_id Entity ID (group or course).
	 * @param string $type      Entity type: 'group', 'course'.
	 * @return void
	 */
	protected function update_entity_relation( int $post_id, int $entity_id, string $type = 'group' ): void {
		global $wpdb;
		$table_name = $wpdb->prefix . 'compro_entity_relations';

		if ( $entity_id > 0 ) {
			$cache_key = compro_cache_key( 'Entity_Stories::update_entity_relation', array( $post_id, $type ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM %i WHERE post_id = %d AND type = %s LIMIT 1",
						$table_name,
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
					$table_name,
					array(
						'entity_id' => $entity_id,
						'status'    => 'active',
					),
					array(
						'post_id' => $post_id,
						'type'    => $type,
					),
					array( '%d', '%s' ),
					array( '%d', '%s' )
				);
				wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$wpdb->insert(
					$table_name,
					array(
						'entity_id' => $entity_id,
						'post_id'   => $post_id,
						'type'      => $type,
						'status'    => 'active',
					),
					array( '%d', '%d', '%s', '%s' )
				);
				wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
			}
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->delete(
				$table_name,
				array(
					'post_id' => $post_id,
					'type'    => $type,
				),
				array( '%d', '%s' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		}
	}

	/**
	 * Delete entity_relations rows when an entity story post or entity is deleted.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 * @return void
	 */
	public function delete_entity_relation_on_post_delete( $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			$post = get_post( $post_id );
		}
		if ( ! $post ) {
			return;
		}
		global $wpdb;
		$table_name = $wpdb->prefix . 'compro_entity_relations';

		$entity_post_types = array( 'compro-groups', 'compro-courses' );
		if ( in_array( $post->post_type, $entity_post_types, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->delete( $table_name, array( 'entity_id' => $post_id ), array( '%d' ) );
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
			return;
		}

		$story_post_types = array( $this->default_story_post_type );
		if ( in_array( $post->post_type, $story_post_types, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->delete( $table_name, array( 'post_id' => $post_id ), array( '%d' ) );
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		}
	}

	/**
	 * Save post meta data.
	 *
	 * @param int   $post_id   Post ID.
	 * @param array $meta_data Meta data array containing:
	 *                         - file_ids (array): Array of file attachment IDs.
	 *                         - video_urls (array): Array of video URLs.
	 *                         - poll_data (array|null): Poll data array with options, allow_multiple, and end_date.
	 * @return void
	 */
	protected function save_post_meta( int $post_id, array $meta_data ): void {
		// Extract meta data from array
		$entity_id   = isset( $meta_data['entity_id'] ) ? absint( $meta_data['entity_id'] ) : 0;
		$entity_type = isset( $meta_data['entity_type'] ) ? sanitize_text_field( $meta_data['entity_type'] ) : 'group';

		// Save entity ID and type as post meta
		if ( $entity_id > 0 ) {
			update_post_meta( $post_id, '_compro_entity_id', $entity_id );
			update_post_meta( $post_id, '_compro_entity_type', $entity_type );
		} else {
			delete_post_meta( $post_id, '_compro_entity_id' );
			delete_post_meta( $post_id, '_compro_entity_type' );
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
				$old_poll_data = get_post_meta( $post_id, '_compro_post_poll', true );
				$old_options   = is_array( $old_poll_data ) && isset( $old_poll_data['options'] ) ? (array) $old_poll_data['options'] : array();

				update_post_meta( $post_id, '_compro_post_poll', $sanitized_poll_data );

				// Votes are stored by index, so realign them when the options change.
				if ( ! empty( $old_options ) ) {
					compro_remap_poll_votes( $post_id, $old_options, $sanitized_poll_data['options'] );
				}
			} else {
				delete_post_meta( $post_id, '_compro_post_poll' );
			}
		}
	}

	/**
	 * Get total count of posts (respects search parameters).
	 *
	 * @param array $args Optional. Arguments array with keys: 'search', 'search_title', 'search_content', 'search_comment'.
	 * @return int Total count of posts.
	 */
	private function get_total( $args = array() ) {
		// Use build_query with minimal parameters to get count
		$query = $this->build_query( 1, $args );

		// Get total count (respects search parameters)
		return (int) $query->found_posts;
	}

	/**
	 * Get total count of sticky posts (respects search parameters).
	 *
	 * @param array $args Optional. Arguments array with keys: 'search', 'search_title', 'search_content', 'search_comment'.
	 * @return int Total count of sticky posts.
	 */
	private function get_sticky_total( $args = array() ) {
		// Add sticky parameter to args
		$args['sticky'] = true;
		
		// Use build_query with minimal parameters to get count
		$query = $this->build_query( 1, $args );

		// Get total count (respects search parameters)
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

		// Get total count of sticky posts (respects search parameters)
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
	public function get_metadata( int $last_item_id = 0, int $per_page = 20, array $args = array() ) {
		// Extract search parameters from array
		$search = isset( $args['search'] ) ? $args['search'] : '';
		$search_title = isset( $args['search_title'] ) ? $args['search_title'] : false;
		$search_content = isset( $args['search_content'] ) ? $args['search_content'] : false;
		$search_comment = isset( $args['search_comment'] ) ? $args['search_comment'] : false;
		$author = isset( $args['author'] ) ? $args['author'] : false;
		$entity_id = isset( $args['entity_id'] ) ? absint( $args['entity_id'] ) : 0;
		$entity_type = isset( $args['type'] ) ? sanitize_text_field( $args['type'] ) : 'group';
		$story_post_type = compro_clamp_story_post_type( isset( $args['post_type'] ) ? $args['post_type'] : '', 'entity-stories', $this->default_story_post_type );

		// If all search options are false, default to searching in title
		if ( ! $search_title && ! $search_content && ! $search_comment ) {
			$search_title = true;
		}

		// Get total count (respects search parameters)
		$total = $this->get_total( array(
			'search'         => $search,
			'search_title'   => $search_title,
			'search_content' => $search_content,
			'search_comment' => $search_comment,
			'author'         => $author,
			'entity_id'      => $entity_id,
			'entity_type'    => $entity_type,
			'post_type'      => $story_post_type,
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
				'entity_id'      => $entity_id,
				'entity_type'    => $entity_type,
				'post_type'      => $story_post_type,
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
					'entity_id'      => $entity_id,
					'entity_type'    => $entity_type,
					'post_type'      => $story_post_type,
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
		$entity_id = isset( $args['entity_id'] ) ? absint( $args['entity_id'] ) : 0;
		$entity_type = isset( $args['entity_type'] ) ? sanitize_text_field( $args['entity_type'] ) : 'group';
		$sticky = isset( $args['sticky'] ) ? $args['sticky'] : null;
		$author = isset( $args['author'] ) ? $args['author'] : false;
		$story_post_type = compro_clamp_story_post_type( isset( $args['post_type'] ) ? $args['post_type'] : '', 'entity-stories', $this->default_story_post_type );
		$author_id = false;

		if ( $author ) {
			$author_id = compro_get_author_to_user_id( $author );
		}

		// Store search parameters for filter methods
		$this->current_search_query = $search;
		$this->current_search_title = $search_title;
		$this->current_search_content = $search_content;
		$this->current_search_comment = $search_comment;

		$query_args = array(
			'post_type'      => $story_post_type,
			'post_status'    => 'publish',
			'posts_per_page' => $per_page,
			'orderby'        => 'date',
			'order'          => 'DESC',
		);

		if ( $author_id ) {
			$query_args['author'] = $author_id;
		}

		// If entity_id is provided, join entity_relations table and filter by entity
		if ( ! empty( $entity_id ) && $entity_id > 0 ) {
			$query_args['entity_id'] = $entity_id;
			$query_args['entity_type'] = $entity_type;
			add_filter( 'posts_join', array( $this, 'filter_posts_join_entity_relations' ), 10, 2 );
			add_filter( 'posts_where', array( $this, 'filter_posts_where_entity_relations' ), 10, 2 );
		} elseif ( ! current_user_can( 'manage_options' ) ) {
			// Without an entity, only list stories from groups the viewer is an active member of.
			$group_ids = $this->get_viewer_group_ids();
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Entity link is stored in post meta.
			$query_args['meta_query'] = array(
				array(
					'key'     => '_compro_entity_id',
					'value'   => ! empty( $group_ids ) ? $group_ids : array( 0 ),
					'compare' => 'IN',
				),
			);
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
		if ( ! empty( $search ) && ( $search_title || $search_content || $search_comment ) ) {
			// Add comments JOIN if searching in comments
			if ( $search_comment ) {
				add_filter( 'posts_join', array( $this, 'filter_posts_join_search' ) );
			}
			// Add search WHERE conditions with relevance-based matching
			add_filter( 'posts_where', array( $this, 'filter_posts_where_search' ) );
			// Add relevance-based ordering
			add_filter( 'posts_orderby', array( $this, 'filter_posts_orderby_search' ), 20 );
		}

		// Posts in a restricted group folder show only to those the folder is open to.
		add_filter( 'posts_where', array( $this, 'filter_posts_where_group_visibility' ) );

		// Execute query
		$query = new \WP_Query( $query_args );

		remove_filter( 'posts_where', array( $this, 'filter_posts_where_group_visibility' ) );

		// Remove last_item_id filter if it was added
		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			remove_filter( 'posts_where', array( $this, 'filter_posts_by_last_id' ), 10 );
		}

		// Remove entity_relations filters if they were added
		if ( ! empty( $entity_id ) && $entity_id > 0 ) {
			remove_filter( 'posts_join', array( $this, 'filter_posts_join_entity_relations' ), 10 );
			remove_filter( 'posts_where', array( $this, 'filter_posts_where_entity_relations' ), 10 );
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
		if ( ! empty( $search ) && ( $search_title || $search_content || $search_comment ) ) {
			if ( $search_comment ) {
				remove_filter( 'posts_join', array( $this, 'filter_posts_join_search' ) );
			}
			remove_filter( 'posts_where', array( $this, 'filter_posts_where_search' ) );
			remove_filter( 'posts_orderby', array( $this, 'filter_posts_orderby_search' ), 20 );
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
		$story_post_type = compro_clamp_story_post_type( isset( $args['post_type'] ) ? $args['post_type'] : '', 'entity-stories', $this->default_story_post_type );

		// Build query for posts
		$query = $this->build_query( $per_page, array(
			'search'         => $search,
			'search_title'   => $search_title,
			'search_content' => $search_content,
			'search_comment' => $search_comment,
			'last_item_id'   => $last_item_id,
			'post_type'      => $story_post_type,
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
		$entity_id = isset( $args['entity_id'] ) ? absint( $args['entity_id'] ) : 0;
		$entity_type = isset( $args['entity_type'] ) ? sanitize_text_field( $args['entity_type'] ) : 'group';
		$story_post_type = compro_clamp_story_post_type( isset( $args['post_type'] ) ? $args['post_type'] : '', 'entity-stories', $this->default_story_post_type );

		$query_args = array(
			'search'         => $search,
			'search_title'   => $search_title,
			'search_content' => $search_content,
			'search_comment' => $search_comment,
			'last_item_id'   => $last_item_id,
			'author'         => $author,
			'entity_id'      => $entity_id,
			'entity_type'    => $entity_type,
			'post_type'      => $story_post_type,
		);

		if ( isset( $args['sticky'] ) ) {
			$query_args['sticky'] = $args['sticky'];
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
		$entity_id = isset( $request['entity_id'] ) ? absint( $request['entity_id'] ) : 0;
		$entity_type = isset( $request['type'] ) ? sanitize_text_field( $request['type'] ) : 'group';
		$story_post_type = compro_clamp_story_post_type( isset( $request['post_type'] ) ? $request['post_type'] : '', 'entity-stories', $this->default_story_post_type );

		// Blocked users cannot view entity stories.
		if ( $entity_id > 0 ) {
			$user_id = get_current_user_id();
			if ( ! compro_has_user_group_access_permission( $entity_id, $user_id ) ) {
				return new \WP_Error(
					'rest_entity_blocked',
					__( 'You do not have access permission to this entity.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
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
			'entity_id'      => $entity_id,
			'entity_type'    => $entity_type,
			'post_type'      => $story_post_type,
		);

		if ( empty( $search ) ) {
			$query_args['sticky'] = false;
		}

		// Get posts
		$posts = $this->get_without_sticky_posts( $per_page, $query_args );
		$data = array();

		Stories::get_instance()->prime_items_for_response( $posts );
		foreach ( $posts as $post ) {
			$item = $this->prepare_item_for_response( $post, $request );
			$data[] = $this->prepare_response_for_collection( $item );
		}

		// Get metadata using get_metadata method
		$meta_data = $this->get_metadata( $last_item_id, $per_page, array(
			'search'         => $search,
			'search_title'   => $search_title,
			'search_content' => $search_content,
			'search_comment' => $search_comment,
			'author'         => $author,
			'entity_id'      => $entity_id,
			'entity_type'    => $entity_type,
			'post_type'      => $story_post_type,
		) );

		// Prepare meta data
		$meta = array(
			'total' => isset( $meta_data['totalposts'] ) ? $meta_data['totalposts'] : 0,
			'has_more' => isset( $meta_data['has_more'] ) ? $meta_data['has_more'] : false,
		);
		
		// Include last_item_id if has_more is true
		if ( isset( $meta_data['last_item_id'] ) && ! empty( $meta_data['last_item_id'] ) && $meta['has_more'] ) {
			$meta['last_item_id'] = $meta_data['last_item_id'];
		}

		// Get total for pagination headers
		$total = $meta['total'];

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
		$story_post_type = compro_clamp_story_post_type( isset( $request['post_type'] ) ? $request['post_type'] : '', 'entity-stories', $this->default_story_post_type );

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
			'last_item_id'   => $last_item_id,
			'post_type'      => $story_post_type,
		) );

		Stories::get_instance()->prime_items_for_response( $posts );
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
			'post_type'      => $story_post_type,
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
	 * Filter posts JOIN clause to add comments table for search.
	 *
	 * @param string $join The JOIN clause of the query.
	 * @return string Modified JOIN clause.
	 */
	public function filter_posts_join_search( $join ) {
		global $wpdb;

		// Join comments table for comment search
		$join .= " LEFT JOIN {$wpdb->comments} AS sc ON {$wpdb->posts}.ID = sc.comment_post_ID AND sc.comment_approved = '1'";

		return $join;
	}

	/**
	 * Filter posts WHERE clause to add search conditions with relevance-based matching.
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

		// Split search query into words for better matching
		$words = array_filter( array_map( 'trim', explode( ' ', $search_query ) ) );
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
				$word_conditions[] = $wpdb->prepare( "sc.comment_content LIKE %s", $word_pattern );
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
	 * Filter posts ORDER BY clause to order by relevance when searching.
	 *
	 * @param string $orderby The ORDER BY clause of the query.
	 * @return string Modified ORDER BY clause.
	 */
	public function filter_posts_orderby_search( $orderby ) {
		global $wpdb;

		$search_query = $this->current_search_query;
		$search_title = $this->current_search_title;
		$search_content = $this->current_search_content;
		$search_comment = $this->current_search_comment;

		if ( empty( $search_query ) || ( ! $search_title && ! $search_content && ! $search_comment ) ) {
			return $orderby;
		}

		// Split search query into words
		$words = array_filter( array_map( 'trim', explode( ' ', $search_query ) ) );
		if ( empty( $words ) ) {
			return $orderby;
		}

		// Build relevance score calculation
		$relevance_parts = array();

		foreach ( $words as $word ) {
			$escaped_word = $wpdb->esc_like( $word );
			$exact_pattern = $escaped_word;
			$starts_with_pattern = $escaped_word . '%';
			$contains_pattern = '%' . $escaped_word . '%';

			// Title matches - tiered scoring for better relevance
			if ( $search_title ) {
				$relevance_parts[] = $wpdb->prepare(
					"CASE 
						WHEN {$wpdb->posts}.post_title = %s THEN 30
						WHEN {$wpdb->posts}.post_title LIKE %s THEN 20
						WHEN {$wpdb->posts}.post_title LIKE %s THEN 10
						ELSE 0 
					END",
					$exact_pattern,
					$starts_with_pattern,
					$contains_pattern
				);
			}

			// Content matches - tiered scoring for better relevance
			if ( $search_content ) {
				$relevance_parts[] = $wpdb->prepare(
					"CASE 
						WHEN {$wpdb->posts}.post_content = %s THEN 15
						WHEN {$wpdb->posts}.post_content LIKE %s THEN 10
						WHEN {$wpdb->posts}.post_content LIKE %s THEN 5
						ELSE 0 
					END",
					$exact_pattern,
					$starts_with_pattern,
					$contains_pattern
				);
			}

			// Comment matches - tiered scoring for better relevance
			if ( $search_comment ) {
				$relevance_parts[] = $wpdb->prepare(
					"CASE 
						WHEN sc.comment_content = %s THEN 6
						WHEN sc.comment_content LIKE %s THEN 4
						WHEN sc.comment_content LIKE %s THEN 2
						ELSE 0 
					END",
					$exact_pattern,
					$starts_with_pattern,
					$contains_pattern
				);
			}
		}

		if ( ! empty( $relevance_parts ) ) {
			$relevance_score = '(' . implode( ' + ', $relevance_parts ) . ')';
			
			// Order by relevance score DESC, then by existing orderby
			$orderby = "{$relevance_score} DESC, " . $orderby;
		}

		return $orderby;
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
	 * Filter posts JOIN clause to add entity_relations table.
	 * Used when filtering stories by entity_id.
	 *
	 * @param string   $join  The JOIN clause of the query.
	 * @param WP_Query $query The query object.
	 * @return string Modified JOIN clause.
	 */
	public function filter_posts_join_entity_relations( $join, $query ) {
		global $wpdb;

		if ( isset( $query->query_vars['entity_id'] ) && ! empty( $query->query_vars['entity_id'] ) ) {
			$table_name = $wpdb->prefix . 'compro_entity_relations';
			$join .= " INNER JOIN {$table_name} AS er ON {$wpdb->posts}.ID = er.post_id";
		}

		return $join;
	}

	/**
	 * Filter posts WHERE clause to restrict to posts for the given entity (active status).
	 *
	 * @param string   $where The WHERE clause of the query.
	 * @param WP_Query $query The query object.
	 * @return string Modified WHERE clause.
	 */
	public function filter_posts_where_entity_relations( $where, $query ) {
		global $wpdb;

		if ( isset( $query->query_vars['entity_id'] ) && ! empty( $query->query_vars['entity_id'] ) ) {
			$entity_id = absint( $query->query_vars['entity_id'] );
			$type      = sanitize_text_field( $query->query_vars['entity_type'] ?? 'group' );
			$where    .= $wpdb->prepare( " AND er.entity_id = %d AND er.type = %s AND er.status = %s", $entity_id, $type, 'active' );
		}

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
		return Stories::get_instance()->prepare_item_for_response( $post, $request );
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
					'id'  => $image_id,
					'url' => $image_url,
					'alt' => get_post_meta( $image_id, '_wp_attachment_image_alt', true ),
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

			if ( ! $post || ! in_array( $post->post_type, compro_get_allowed_story_post_types( 'entity-stories' ), true ) ) {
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

			$post_entity_id = (int) get_post_meta( $post_id, '_compro_entity_id', true );
			if ( $post_entity_id > 0 ) {
				$entity_access = $this->check_entity_access( $post_entity_id );
				if ( is_wp_error( $entity_access ) ) {
					return $entity_access;
				}
			}
		}

		$entity_access = $this->check_requested_entity_access( $request );
		if ( is_wp_error( $entity_access ) ) {
			return $entity_access;
		}

		return $this->check_group_post_settings( $request, $post_id );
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
		$entity_id = isset( $request['entity_id'] ) ? absint( $request['entity_id'] ) : 0;
		$entity_type = isset( $request['type'] ) ? sanitize_text_field( $request['type'] ) : 'group';
		$title = isset( $request['title'] ) ? sanitize_text_field( $request['title'] ) : '';
		$description = isset( $request['description'] ) ? compro_sanitize_rich_text( $request['description'] ) : '';

		$story_post_type = compro_sanitize_story_post_type( isset( $request['post_type'] ) ? $request['post_type'] : '', 'entity-stories', $this->default_story_post_type );
		if ( is_wp_error( $story_post_type ) ) {
			return $story_post_type;
		}

		// Prepare post data array
		$post_data = array(
			'post_id'     => $post_id,
			'entity_id'   => $entity_id,
			'type'        => $entity_type,
			'post_type'   => $story_post_type,
			'title'       => $title,
			'description' => $description,
		);

		// Carry only the optional fields the request actually sent, so a partial update keeps existing data.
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

		// Files added from inside a Photos/Files folder land in that folder.
		$media_folder = 0 === $post_id && ! empty( $request['media_folder_id'] ) ? Media_Folders::get_folder( absint( $request['media_folder_id'] ) ) : null;
		if ( $media_folder && (int) $media_folder->entity_id === $entity_id && $media_folder->entity_type === $entity_type && Media_Folders::can_add( $entity_id, $media_folder->kind, get_current_user_id() ) ) {
			Media_Folders::assign_post_items( $result_id, (int) $media_folder->id );
		}

		// Get the created/updated post
		$post = get_post( $result_id );
		if ( ! $post ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Post not found after creation.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}


		$story_action = ( 0 === $post_id ) ? 'story_created' : 'story_updated';
		$this->log_story_action( $story_action, get_current_user_id(), $result_id, $entity_id, $entity_type );

		$email_handler = Email::get_instance();
		$mentioned_user_ids = $email_handler->extract_mentioned_user_ids( $description );

		// Mention emails are sent by the centralized Notification_Email dispatcher via
		// the mention notification created below (new stories only).

		// Notifications for new stories only (not updates)
		if ( 0 === $post_id ) {
			$actor_user_id = get_current_user_id();

			// Only people who may open the post hear about it (it may sit in a restricted folder).
			$can_open           = static function ( $user_id ) use ( $result_id ) {
				return Media_Folders::can_view_group_post( (int) $result_id, (int) $user_id );
			};
			$mentioned_user_ids = array_values( array_filter( (array) $mentioned_user_ids, $can_open ) );

			// Notify mentioned users
			$this->maybe_notify_entity_mention( $result_id, $actor_user_id, $mentioned_user_ids, $entity_id, $entity_type );

			// Notify active entity members about the new story
			if ( $entity_id > 0 ) {
				global $wpdb;

				if ( 'group' === $entity_type ) {
					$cache_key = compro_cache_key( 'Entity_Stories::create_item', array( $entity_id ) );
					$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
					if ( ! $found ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
						$cached = $wpdb->get_col( $wpdb->prepare(
							"SELECT member_id FROM {$wpdb->prefix}compro_group_members WHERE group_id = %d AND status = %s",
							$entity_id,
							'active'
						) );
						wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
					}
					$member_ids = $cached;
				} else {
					$member_ids = array();
				}

				// Mentioned users already got their own notification for this story.
				$member_ids = array_diff( array_map( 'absint', (array) $member_ids ), array_map( 'absint', $mentioned_user_ids ) );
				$member_ids = array_filter( $member_ids, $can_open );

				$this->maybe_notify_new_entity_story( $result_id, $entity_id, $entity_type, $actor_user_id, $member_ids );
			}
		}

		// Prepare created/updated item (use raw data so item is a plain object, not response with data/headers/status)
		$item_response = $this->prepare_item_for_response( $post, $request );
		$item = $item_response instanceof \WP_REST_Response ? $item_response->get_data() : $item_response;

		// Get metadata for the entity (or global list if no entity)
		$per_page = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : 20;
		$meta = $this->get_metadata( 0, $per_page, array( 'entity_id' => $post_data['entity_id'], 'type' => $post_data['type'] ) );
		unset( $meta['has_more'] );

		$response = rest_ensure_response( array( 'item' => $item, 'meta' => $meta ) );
		$response->set_status( 201 );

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
		$post_type = compro_clamp_story_post_type( isset( $request['post_type'] ) ? $request['post_type'] : '', 'entity-stories', $this->default_story_post_type );

		if ( ! $post || $post_type !== $post->post_type ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Post not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$current_user_id = get_current_user_id();

		// Blocked users cannot update posts in an entity they are blocked from.
		$post_entity_id = get_post_meta( $post_id, '_compro_entity_id', true );
		if ( ! empty( $post_entity_id ) && (int) $post_entity_id > 0 ) {
			if ( ! compro_has_user_group_access_permission( (int) $post_entity_id, $current_user_id ) ) {
				return new \WP_Error(
					'rest_entity_blocked',
					__( 'You do not have access permission to this entity.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
		}

		// Check permissions - user must own the post or have edit capability
		if ( (int) $post->post_author !== $current_user_id && ! current_user_can( 'edit_post', $post_id ) ) {
			return new \WP_Error(
				'rest_cannot_update',
				__( 'Sorry, you are not allowed to update this post.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$entity_access = $this->check_requested_entity_access( $request );
		if ( is_wp_error( $entity_access ) ) {
			return $entity_access;
		}

		return $this->check_group_post_settings( $request, $post_id );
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
		$post_type = compro_clamp_story_post_type( isset( $request['post_type'] ) ? $request['post_type'] : '', 'entity-stories', $this->default_story_post_type );
		if ( ! $existing_post || $post_type !== $existing_post->post_type ) {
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
		$post_type = compro_clamp_story_post_type( isset( $request['post_type'] ) ? $request['post_type'] : '', 'entity-stories', $this->default_story_post_type );

		if ( ! $post || $post_type !== $post->post_type ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Post not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$current_user_id = get_current_user_id();

		// Blocked users cannot delete posts in an entity they are blocked from (except their own).
		$post_entity_id = get_post_meta( $post_id, '_compro_entity_id', true );
		if ( ! empty( $post_entity_id ) && (int) $post_entity_id > 0 ) {
			if ( ! compro_has_user_group_access_permission( (int) $post_entity_id, $current_user_id ) ) {
				return new \WP_Error(
					'rest_entity_blocked',
					__( 'You do not have access permission to this entity.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
		}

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
		$post_type = compro_clamp_story_post_type( isset( $request['post_type'] ) ? $request['post_type'] : '', 'entity-stories', $this->default_story_post_type );

		if ( ! $post || $post_type !== $post->post_type ) {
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

		$story_title_before_delete = $post->post_title;
		$story_entity_id   = (int) get_post_meta( $post_id, '_compro_entity_id', true );
		$story_entity_type = (string) get_post_meta( $post_id, '_compro_entity_type', true ) ?: 'group';

		// Delete the post
		$result = wp_delete_post( $post_id, true );

		if ( ! $result ) {
			return new \WP_Error(
				'rest_cannot_delete',
				__( 'The post cannot be deleted.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		$this->log_story_action( 'story_deleted', $current_user_id, $post_id, $story_entity_id, $story_entity_type, $story_title_before_delete );

		// Extract search and filter parameters (same as get_items so total matches current view)
		$search = isset( $request['search'] ) ? sanitize_text_field( $request['search'] ) : '';
		$search_title = isset( $request['search_title'] ) ? rest_sanitize_boolean( $request['search_title'] ) : false;
		$search_content = isset( $request['search_content'] ) ? rest_sanitize_boolean( $request['search_content'] ) : false;
		$search_comment = isset( $request['search_comment'] ) ? rest_sanitize_boolean( $request['search_comment'] ) : false;
		$author = isset( $request['author'] ) ? sanitize_text_field( $request['author'] ) : false;
		$entity_id = isset( $request['entity_id'] ) ? absint( $request['entity_id'] ) : 0;
		$entity_type = isset( $request['type'] ) ? sanitize_text_field( $request['type'] ) : 'group';

		// If all search options are false, default to searching in title
		if ( ! $search_title && ! $search_content && ! $search_comment ) {
			$search_title = true;
		}

		$total = $this->get_total( array(
			'search'         => $search,
			'search_title'   => $search_title,
			'search_content' => $search_content,
			'search_comment' => $search_comment,
			'author'         => $author,
			'entity_id'      => $entity_id,
			'entity_type'    => $entity_type,
		) );

		// Prepare response
		$response = new WP_REST_Response();
		$response->set_data(
			array(
				'deleted'  => true,
				'previous' => $previous->get_data(),
				'message'  => __( 'Post deleted successfully.', 'truecommunity' ),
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

		$post = get_post( $post_id );
		$post_type = compro_clamp_story_post_type( isset( $request['post_type'] ) ? $request['post_type'] : '', 'entity-stories', $this->default_story_post_type );

		if ( ! $post || $post_type !== $post->post_type ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Post not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		if ( 'publish' !== $post->post_status ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Post not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$view_access = Post_Access::get_instance()->check_request( $post_id );
		if ( is_wp_error( $view_access ) ) {
			return $view_access;
		}

		// Blocked users cannot vote on polls in entity stories.
		$entity_id = get_post_meta( $post_id, '_compro_entity_id', true );
		if ( ! empty( $entity_id ) && (int) $entity_id > 0 ) {
			$user_id = get_current_user_id();
			if ( ! compro_has_user_group_access_permission( (int) $entity_id, $user_id ) ) {
				return new \WP_Error(
					'rest_entity_blocked',
					__( 'You do not have access permission to this entity.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
		}

		return true;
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
		$post_type = compro_clamp_story_post_type( isset( $request['post_type'] ) ? $request['post_type'] : '', 'entity-stories', $this->default_story_post_type );
		if ( ! $post || $post_type !== $post->post_type ) {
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
		if ( empty( $option_indices ) && ! $allow_multiple ) {
			return new \WP_Error(
				'rest_invalid_options',
				__( 'Please select at least one option.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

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

		// Notify post author about the poll vote
		$poll_entity_id   = (int) get_post_meta( $post_id, '_compro_entity_id', true );
		$poll_entity_type = (string) get_post_meta( $post_id, '_compro_entity_type', true );
		$this->maybe_notify_entity_poll_vote( $post_id, (int) $post->post_author, $current_user_id, $poll_entity_id, $poll_entity_type );

		$this->log_story_action( 'story_poll_voted', $current_user_id, $post_id, $poll_entity_id, $poll_entity_type );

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
			'entity_id' => array(
				'description'       => 'Entity ID (group or course).',
				'type'              => 'integer',
				'sanitize_callback' => 'absint',
			),
			'type' => array(
				'description'       => 'Entity type: group or course.',
				'type'              => 'string',
				'default'           => 'group',
				'enum'              => array( 'group', 'course' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'post_type' => array(
				'description'       => 'Story post type to query.',
				'type'              => 'string',
				'default'           => $this->default_story_post_type,
				'sanitize_callback' => 'sanitize_key',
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
				'post_type'  => array(
					'description' => __( 'Story post type.', 'truecommunity' ),
					'type'       => 'string',
					'default'    => $this->default_story_post_type,
				),
				'entity_id'  => array(
					'description' => __( 'Entity ID (group or course) to associate the post with.', 'truecommunity' ),
					'type'       => 'integer',
					'default'    => 0,
				),
				'type'       => array(
					'description' => __( 'Entity type: group or course.', 'truecommunity' ),
					'type'       => 'string',
					'default'    => 'group',
					'enum'       => array( 'group', 'course' ),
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
	 * Send mention notifications to users tagged in an entity story.
	 *
	 * @param int    $story_id      ID of the story containing the mentions.
	 * @param int    $actor_user_id ID of the user who wrote the story.
	 * @param int[]  $mentioned_ids List of mentioned user IDs.
	 */
	/**
	 * Send mention notifications to users tagged in an entity story.
	 *
	 * @param int    $story_id      ID of the story containing the mentions.
	 * @param int    $actor_user_id ID of the user who wrote the story.
	 * @param int[]  $mentioned_ids List of mentioned user IDs.
	 * @param int    $entity_id     ID of the group (0 for personal story).
	 * @param string $entity_type   'group', or empty for personal story.
	 */
	private function maybe_notify_entity_mention( int $story_id, int $actor_user_id, array $mentioned_ids, int $entity_id = 0, string $entity_type = '' ): void {
		if ( $actor_user_id <= 0 || empty( $mentioned_ids ) ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $actor_user_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $actor_user_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$story_title        = compro_plain_title( $story_id );
		$story_url          = $community_base_url . '/posts/' . $story_id;

		$meta_data = array(
			'actor' => array( 'label' => $actor_name, 'url' => $actor_url ),
			'item'  => array( 'label' => $story_title ?: __( 'a post', 'truecommunity' ), 'url' => $story_url ),
		);

		if ( $entity_id > 0 && 'group' === $entity_type ) {
			$entity_name        = compro_plain_title( $entity_id );
			$entity_slug        = get_post_field( 'post_name', $entity_id );
			$entity_section     = 'groups';
			$entity_url         = $community_base_url . '/' . $entity_section . '/' . $entity_slug;
			$meta_data['entity'] = array( 'label' => $entity_name ?: __( 'a group', 'truecommunity' ), 'url' => $entity_url );

			/* translators: {{actor}}, {{item}}, and {{entity}} are link tokens replaced at render time */
			$title = __( '{{actor}} mentioned you in {{item}} in the group {{entity}}', 'truecommunity' );
		} else {
			/* translators: {{actor}} and {{item}} are link tokens replaced at render time */
			$title = __( '{{actor}} mentioned you in {{item}}', 'truecommunity' );
		}

		foreach ( $mentioned_ids as $mentioned_user_id ) {
			if ( (int) $mentioned_user_id === $actor_user_id ) {
				continue;
			}

			Notifications::add( array(
				'recipient_user_id' => (int) $mentioned_user_id,
				'actor_user_id'     => $actor_user_id,
				'type'              => 'mention',
				'entity_type'       => 'entity_story',
				'entity_id'         => $story_id,
				'title'             => $title,
				'meta_data'         => $meta_data,
			) );
		}
	}

	/**
	 * Notify entity members about a new story posted in their group.
	 *
	 * @param int    $story_id      ID of the newly created story.
	 * @param int    $entity_id     ID of the group.
	 * @param string $entity_type   'group'.
	 * @param int    $actor_user_id ID of the user who posted the story.
	 * @param int[]  $member_ids    List of entity member IDs to notify.
	 */
	private function maybe_notify_new_entity_story( int $story_id, int $entity_id, string $entity_type, int $actor_user_id, array $member_ids ): void {
		if ( $entity_id <= 0 || $actor_user_id <= 0 || empty( $member_ids ) ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $actor_user_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $actor_user_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$entity_name        = compro_plain_title( $entity_id );
		$entity_slug        = get_post_field( 'post_name', $entity_id );
		$entity_section     = 'groups';
		$entity_url         = $community_base_url . '/' . $entity_section . '/' . $entity_slug;

		/* translators: {{actor}} and {{entity}} are link tokens replaced at render time */
		$title = __( '{{actor}} posted in the group {{entity}}', 'truecommunity' );

		foreach ( $member_ids as $member_id ) {
			if ( (int) $member_id === $actor_user_id ) {
				continue;
			}

			Notifications::add( array(
				'recipient_user_id' => (int) $member_id,
				'actor_user_id'     => $actor_user_id,
				'type'              => 'new_entity_story',
				'entity_type'       => $entity_type,
				'entity_id'         => $entity_id,
				'title'             => $title,
				'meta_data'         => array(
					'story_id' => $story_id,
					'actor'    => array( 'label' => $actor_name, 'url' => $actor_url ),
					'entity'   => array( 'label' => $entity_name ?: __( 'a group', 'truecommunity' ), 'url' => $entity_url ),
				),
			) );
		}
	}

	/**
	 * Send a poll-vote notification to the entity story author.
	 *
	 * @param int    $story_id      ID of the poll story.
	 * @param int    $author_id     ID of the story author (recipient).
	 * @param int    $voter_user_id ID of the user who voted.
	 * @param int    $entity_id     ID of the group (0 for personal story).
	 * @param string $entity_type   'group', or empty for personal story.
	 */
	private function maybe_notify_entity_poll_vote( int $story_id, int $author_id, int $voter_user_id, int $entity_id = 0, string $entity_type = '' ): void {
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

		$meta_data = array(
			'actor' => array( 'label' => $actor_name, 'url' => $actor_url ),
			'item'  => array( 'label' => $story_title ?: __( 'poll', 'truecommunity' ), 'url' => $story_url ),
		);

		if ( $entity_id > 0 && 'group' === $entity_type ) {
			$entity_name         = compro_plain_title( $entity_id );
			$entity_slug         = get_post_field( 'post_name', $entity_id );
			$entity_section      = 'groups';
			$entity_url          = $community_base_url . '/' . $entity_section . '/' . $entity_slug;
			$meta_data['entity'] = array( 'label' => $entity_name ?: __( 'a group', 'truecommunity' ), 'url' => $entity_url );

			/* translators: {{actor}}, {{item}}, and {{entity}} are link tokens replaced at render time */
			$title = __( '{{actor}} voted on your {{item}} in the group {{entity}}', 'truecommunity' );
		} else {
			/* translators: {{actor}} and {{item}} are link tokens replaced at render time */
			$title = __( '{{actor}} voted on your {{item}}', 'truecommunity' );
		}

		Notifications::add( array(
			'recipient_user_id' => $author_id,
			'actor_user_id'     => $voter_user_id,
			'type'              => 'poll_vote',
			'entity_type'       => 'entity_story',
			'entity_id'         => $story_id,
			'title'             => $title,
			'meta_data'         => $meta_data,
		) );
	}

	private function log_story_action( string $action, int $actor_id, int $story_id, int $entity_id = 0, string $entity_type = '', string $story_title_override = '' ): void {
		$community_base = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$user_profile   = \Compro\Classes\User_Profile::get_instance();
		$actor_data     = get_userdata( $actor_id );
		$actor_name     = $actor_data ? $actor_data->display_name : '';
		$actor_username = $user_profile->user_id_to_username( $actor_id );
		$actor_url      = $community_base . '/u/' . $actor_username;

		$story_title = $story_title_override ?: compro_plain_title( $story_id );
		$story_url   = $community_base . '/posts/' . $story_id;

		$map = array(
			'story_created'    => array( 'story_created',    'public',  __( '{{actor}} published a new story: {{item}}', 'truecommunity' ) ),
			'story_updated'    => array( 'story_updated',    'public',  __( '{{actor}} updated their story: {{item}}',   'truecommunity' ) ),
			'story_deleted'    => array( 'story_deleted',    'private', __( '{{actor}} deleted a story: {{item}}',       'truecommunity' ) ),
			'story_poll_voted' => array( 'story_poll_voted', 'public',  __( '{{actor}} voted on a poll: {{item}}',       'truecommunity' ) ),
		);

		if ( ! isset( $map[ $action ] ) ) {
			return;
		}

		list( $activity_type, $visibility, $message ) = $map[ $action ];

		$meta_value = array(
			'actor'  => array( 'label' => $actor_name, 'url' => $actor_url ),
			'target' => array( 'label' => $story_title, 'url' => $story_url ),
		);

		if ( $entity_id > 0 && 'group' === $entity_type ) {
			$entity_name    = compro_plain_title( $entity_id );
			$entity_slug    = get_post_field( 'post_name', $entity_id );
			$entity_section = 'groups';
			$entity_url     = $community_base . '/' . $entity_section . '/' . $entity_slug;
			$meta_value['entity'] = array( 'label' => $entity_name, 'url' => $entity_url );
		}

		Activity_Logs::log( array(
			'user_id'         => $actor_id,
			'actor_id'        => $actor_id,
			'module_type'     => 'stories',
			'activity_type'   => $activity_type,
			'activity_action' => $action,
			'target_type'     => 'story',
			'target_id'       => $story_id,
			'message'         => $message,
			'visibility'      => $visibility,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Activity log column name, not a meta query.
			'meta_value'      => $meta_value,
		) );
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
		// YouTube watch/short → embed
		if ( preg_match( '/(?:youtube\.com\/(?:watch\?v=|shorts\/)|youtu\.be\/)([a-zA-Z0-9_-]{11})/', $url, $match ) ) {
			return 'https://www.youtube.com/embed/' . $match[1];
		}

		// Vimeo → embed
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
	 * Permission helper: the current user must be an active member of the entity.
	 *
	 * @param int  $entity_id       Entity (group) ID.
	 * @param bool $allow_moderator Whether site admins pass without membership (read paths).
	 * @return true|\WP_Error
	 */
	protected function check_entity_access( int $entity_id, bool $allow_moderator = false ) {
		if ( ! get_post( $entity_id ) ) {
			return new \WP_Error(
				'rest_entity_not_found',
				__( 'Entity not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		if ( $allow_moderator && current_user_can( 'manage_options' ) ) {
			return true;
		}

		if ( ! compro_has_user_group_access_permission( $entity_id, get_current_user_id() ) ) {
			return new \WP_Error(
				'rest_entity_blocked',
				__( 'You do not have access permission to this entity.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Permission helper: membership of the entity_id a write request targets, if any.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return true|\WP_Error
	 */
	protected function check_requested_entity_access( $request ) {
		$entity_id = isset( $request['entity_id'] ) ? absint( $request['entity_id'] ) : 0;

		return $entity_id > 0 ? $this->check_entity_access( $entity_id ) : true;
	}

	/**
	 * Group IDs the current user is an active member of.
	 *
	 * @return int[]
	 */
	protected function get_viewer_group_ids(): array {
		global $wpdb;

		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return array();
		}

		$cache_key = compro_cache_key( 'Entity_Stories::get_viewer_group_ids', array( $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT group_id FROM %i WHERE member_id = %d AND status = 'active'",
					$wpdb->prefix . 'compro_group_members',
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}

		return array_map( 'absint', (array) $cached );
	}

	/**
	 * Check if a given request can list an entity's photos.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return true|\WP_Error
	 */
	public function get_photos_permissions_check( $request ) {
		$logged_in = compro_rest_logged_in_check();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		return $this->check_entity_access( absint( $request['entity_id'] ), true );
	}

	/**
	 * List the images attached to an entity's published posts, newest post first.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response
	 */
	public function get_photos( $request ) {
		$args         = $this->get_media_args( $request, 'photo' );
		$per_page     = $args['per_page'];
		$last_item_id = $args['last_item_id'];

		$photos   = $this->build_photos_query( $args );
		$has_more = count( $photos ) > $per_page;

		if ( $has_more ) {
			$photos = array_slice( $photos, 0, $per_page );
		}

		_prime_post_caches( array_merge( array_column( $photos, 'id' ), array_column( $photos, 'post_id' ) ), false, true );
		cache_users( array_unique( array_column( $photos, 'author' ) ) );

		$items = array();
		foreach ( $photos as $photo ) {
			$items[] = $this->prepare_photo_for_response( $photo );
		}

		// Get metadata using get_photos_metadata method (same pattern as Groups and Courses).
		$meta_data = $this->get_photos_metadata( $last_item_id, $per_page, $args );

		$meta = array(
			'total'    => isset( $meta_data['total_items'] ) ? $meta_data['total_items'] : 0,
			'has_more' => isset( $meta_data['has_more'] ) ? $meta_data['has_more'] : false,
		);
		if ( isset( $meta_data['last_item_id'] ) && ! empty( $meta_data['last_item_id'] ) && $meta['has_more'] ) {
			$meta['last_item_id'] = $meta_data['last_item_id'];
		}

		$total = $meta['total'];

		$response_data = array(
			'items' => $items,
			'meta'  => $meta,
		);

		$response = rest_ensure_response( $response_data );
		$response->header( 'X-WP-Total', $total );
		$response->header( 'X-WP-TotalPages', (int) ceil( $total / $per_page ) );

		return $response;
	}

	/**
	 * Listing arguments shared by the photos and files collections.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @param string          $kind    photo or file.
	 * @return array
	 */
	private function get_media_args( $request, string $kind ): array {
		return array(
			'entity_id' => absint( $request['entity_id'] ),
			'type'      => sanitize_key( $request['type'] ?: 'group' ),
			'kind'      => $kind,
			// Left out = every folder, as older clients expect.
			'folder_id' => compro_request_has_input( $request, 'folder_id' ) ? absint( $request['folder_id'] ) : null,
			'search'    => 'file' === $kind ? trim( (string) $request['search'] ) : '',
			'last_item_id' => absint( $request['last_item_id'] ),
			'per_page'  => min( 100, max( 1, absint( $request['per_page'] ) ) ),
		);
	}

	/**
	 * One page of the image attachments of an entity's published posts, newest post first.
	 *
	 * @param array $args Result of get_media_args().
	 * @return array[] Rows of id, post_id, author, date and folder_id.
	 */
	private function build_photos_query( array $args ): array {
		return Media_Folders::query_items( $args );
	}

	/**
	 * Total number of photos matching the listing.
	 *
	 * @param array $args Result of get_media_args().
	 * @return int
	 */
	private function get_photos_total( array $args ): int {
		return Media_Folders::count_items( $args );
	}

	/**
	 * Get metadata for the photos collection (can be used without API request).
	 *
	 * @param int   $last_item_id Optional. Last photo ID to calculate has_more.
	 * @param int   $per_page     Optional. Number of photos per page.
	 * @param array $args         Optional. Result of get_media_args().
	 * @return array Array with 'total_items', 'has_more', 'last_item_id' on success.
	 */
	public function get_photos_metadata( int $last_item_id = 0, int $per_page = 20, array $args = array() ): array {
		$meta_args = $args;
		unset( $meta_args['last_item_id'], $meta_args['per_page'] );

		$total = $this->get_photos_total( $meta_args );

		$has_more             = false;
		$current_page_last_id = null;

		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			$query_args = array_merge(
				$meta_args,
				array(
					'last_item_id' => $last_item_id,
					'per_page'     => $per_page + 1,
				)
			);

			// Fetch per_page + 1 to see if there are more photos available.
			$check_rows = $this->build_photos_query( $query_args );
			$has_more   = count( $check_rows ) > $per_page;

			if ( $has_more && ! empty( $check_rows ) && count( $check_rows ) > $per_page ) {
				$current_page_last_id = isset( $check_rows[ $per_page - 1 ]['id'] )
					? (int) $check_rows[ $per_page - 1 ]['id']
					: null;
			}
		} else {
			$has_more = $total > $per_page;

			if ( $has_more ) {
				$check_rows = $this->build_photos_query( array_merge( $meta_args, array( 'per_page' => $per_page ) ) );
				if ( ! empty( $check_rows ) ) {
					$last_item            = end( $check_rows );
					$current_page_last_id = $last_item ? (int) $last_item['id'] : null;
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
	 * Prepare one photo for the REST response.
	 *
	 * @param array $photo Row from build_photos_query().
	 * @return array
	 */
	private function prepare_photo_for_response( array $photo ): array {
		$thumb = wp_get_attachment_image_url( $photo['id'], 'medium_large' );

		return array(
			'id'      => $photo['id'],
			'url'     => wp_get_attachment_url( $photo['id'] ),
			'thumb'   => $thumb ? $thumb : wp_get_attachment_url( $photo['id'] ),
			'alt'     => get_post_meta( $photo['id'], '_wp_attachment_image_alt', true ),
			'post_id' => $photo['post_id'],
			'folder_id' => $photo['folder_id'],
			'author_id' => $photo['author'],
			'name'    => get_the_author_meta( 'display_name', $photo['author'] ),
			'avatar'  => get_avatar_url( $photo['author'], array( 'size' => 72 ) ),
			'date'    => $photo['date'],
			// Parent post description, shown as the photo caption in the viewer.
			'caption' => compro_strip_mention_emails( (string) get_post_field( 'post_content', $photo['post_id'] ) ),
		);
	}

	/**
	 * Apply a group's permission settings to a post create or edit.
	 *
	 * A new post needs the post setting; photos and videos added to the post
	 * need the media setting and other files the document setting. Attachments
	 * the post already had are not checked again.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @param int             $post_id Post being edited (0 for a new post).
	 * @return true|\WP_Error
	 */
	protected function check_group_post_settings( $request, int $post_id ) {
		$entity_id   = isset( $request['entity_id'] ) ? absint( $request['entity_id'] ) : 0;
		$entity_type = isset( $request['type'] ) ? sanitize_key( $request['type'] ) : 'group';
		if ( ! $entity_id && $post_id ) {
			$entity_id   = (int) get_post_meta( $post_id, '_compro_entity_id', true );
			$entity_type = (string) get_post_meta( $post_id, '_compro_entity_type', true ) ?: 'group';
		}

		if ( ! $entity_id || 'group' !== $entity_type || 'compro_groups' !== get_post_type( $entity_id ) ) {
			return true;
		}

		$user_id = get_current_user_id();

		if ( ! $post_id && ! compro_user_can_group_action( $entity_id, $user_id, 'post' ) ) {
			return new \WP_Error(
				'rest_group_post_forbidden',
				__( 'You are not allowed to post in this group.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		$old_files = $post_id ? array_map( 'absint', (array) get_post_meta( $post_id, '_compro_post_images', true ) ) : array();
		$new_files = compro_request_has_input( $request, 'file_ids' ) ? array_diff( compro_parse_id_list( $request['file_ids'] ), $old_files ) : array();

		$adds_media = false;
		$adds_files = false;
		foreach ( $new_files as $file_id ) {
			if ( wp_attachment_is_image( $file_id ) ) {
				$adds_media = true;
			} else {
				$adds_files = true;
			}
		}

		if ( compro_request_has_input( $request, 'video_urls' ) ) {
			$old_videos = $post_id ? (array) get_post_meta( $post_id, '_compro_post_videos', true ) : array();
			$adds_media = $adds_media || array_diff( compro_sanitize_video_urls( compro_parse_url_list( $request['video_urls'] ) ), $old_videos );
		}

		if ( $adds_media && ! compro_user_can_group_action( $entity_id, $user_id, 'media' ) ) {
			return new \WP_Error(
				'rest_group_media_forbidden',
				__( 'You are not allowed to add photos or videos in this group.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		if ( $adds_files && ! compro_user_can_group_action( $entity_id, $user_id, 'document' ) ) {
			return new \WP_Error(
				'rest_group_document_forbidden',
				__( 'You are not allowed to add files in this group.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * List the files (non-image attachments) of an entity's published posts, newest post first.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response
	 */
	public function get_files( $request ) {
		$args         = $this->get_media_args( $request, 'file' );
		$per_page     = $args['per_page'];
		$last_item_id = $args['last_item_id'];

		$files    = $this->build_files_query( $args );
		$has_more = count( $files ) > $per_page;

		if ( $has_more ) {
			$files = array_slice( $files, 0, $per_page );
		}

		_prime_post_caches( array_merge( array_column( $files, 'id' ), array_column( $files, 'post_id' ) ), false, true );
		cache_users( array_unique( array_column( $files, 'author' ) ) );

		$items = array();
		foreach ( $files as $file ) {
			$items[] = $this->prepare_file_for_response( $file );
		}

		// Get metadata using get_files_metadata method (same pattern as Groups and Courses).
		$meta_data = $this->get_files_metadata( $last_item_id, $per_page, $args );

		$meta = array(
			'total'    => isset( $meta_data['total_items'] ) ? $meta_data['total_items'] : 0,
			'has_more' => isset( $meta_data['has_more'] ) ? $meta_data['has_more'] : false,
		);
		if ( isset( $meta_data['last_item_id'] ) && ! empty( $meta_data['last_item_id'] ) && $meta['has_more'] ) {
			$meta['last_item_id'] = $meta_data['last_item_id'];
		}

		$total = $meta['total'];

		$response_data = array(
			'items' => $items,
			'meta'  => $meta,
		);

		$response = rest_ensure_response( $response_data );
		$response->header( 'X-WP-Total', $total );
		$response->header( 'X-WP-TotalPages', (int) ceil( $total / $per_page ) );

		return $response;
	}

	/**
	 * One page of the non-image attachments of an entity's published posts, newest post first.
	 *
	 * @param array $args Result of get_media_args().
	 * @return array[] Rows of id, post_id, author, date and folder_id.
	 */
	private function build_files_query( array $args ): array {
		return Media_Folders::query_items( $args );
	}

	/**
	 * Total number of files matching the listing.
	 *
	 * @param array $args Result of get_media_args().
	 * @return int
	 */
	private function get_files_total( array $args ): int {
		return Media_Folders::count_items( $args );
	}

	/**
	 * Get metadata for the files collection (can be used without API request).
	 *
	 * @param int   $last_item_id Optional. Last file ID to calculate has_more.
	 * @param int   $per_page     Optional. Number of files per page.
	 * @param array $args         Optional. Result of get_media_args().
	 * @return array Array with 'total_items', 'has_more', 'last_item_id' on success.
	 */
	public function get_files_metadata( int $last_item_id = 0, int $per_page = 20, array $args = array() ): array {
		$meta_args = $args;
		unset( $meta_args['last_item_id'], $meta_args['per_page'] );

		$total = $this->get_files_total( $meta_args );

		$has_more             = false;
		$current_page_last_id = null;

		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			$query_args = array_merge(
				$meta_args,
				array(
					'last_item_id' => $last_item_id,
					'per_page'     => $per_page + 1,
				)
			);

			// Fetch per_page + 1 to see if there are more files available.
			$check_rows = $this->build_files_query( $query_args );
			$has_more   = count( $check_rows ) > $per_page;

			if ( $has_more && ! empty( $check_rows ) && count( $check_rows ) > $per_page ) {
				$current_page_last_id = isset( $check_rows[ $per_page - 1 ]['id'] )
					? (int) $check_rows[ $per_page - 1 ]['id']
					: null;
			}
		} else {
			$has_more = $total > $per_page;

			if ( $has_more ) {
				$check_rows = $this->build_files_query( array_merge( $meta_args, array( 'per_page' => $per_page ) ) );
				if ( ! empty( $check_rows ) ) {
					$last_item            = end( $check_rows );
					$current_page_last_id = $last_item ? (int) $last_item['id'] : null;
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
	 * Prepare one file for the REST response.
	 *
	 * @param array $file Row from build_files_query().
	 * @return array
	 */
	private function prepare_file_for_response( array $file ): array {
		$path   = get_attached_file( $file['id'] );
		$url    = (string) wp_get_attachment_url( $file['id'] );
		$folder = $file['folder_id'] ? Media_Folders::get_folder( $file['folder_id'] ) : null;

		return array(
			'folder_id'   => $file['folder_id'],
			// Search results span folders, so each says where it lives.
			'folder_name' => $folder ? $folder->name : '',
			'id'          => $file['id'],
			'url'         => $url,
			'name'        => compro_plain_title( $file['id'] ),
			'filename'    => wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ),
			'ext'         => strtolower( pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) ),
			'mime'        => get_post_mime_type( $file['id'] ),
			'size'        => ( $path && file_exists( $path ) ) ? (int) filesize( $path ) : 0,
			'post_id'     => $file['post_id'],
			'author_id'   => $file['author'],
			'author_name' => get_the_author_meta( 'display_name', $file['author'] ),
			'avatar'      => get_avatar_url( $file['author'], array( 'size' => 72 ) ),
			'date'        => $file['date'],
		);
	}

	/**
	 * Keep group posts limited to admins and moderators (or to their author) out of other members' feeds.
	 *
	 * @param string $where The WHERE clause of the query.
	 * @return string
	 */
	public function filter_posts_where_group_visibility( $where ) {
		global $wpdb;

		return $where . ' AND ' . Media_Folders::group_post_visible_sql(
			"{$wpdb->posts}.ID",
			"{$wpdb->posts}.post_author",
			"( SELECT CAST( gm_e.meta_value AS UNSIGNED ) FROM {$wpdb->postmeta} gm_e WHERE gm_e.post_id = {$wpdb->posts}.ID AND gm_e.meta_key = '_compro_entity_id' LIMIT 1 )",
			get_current_user_id()
		);
	}
}
