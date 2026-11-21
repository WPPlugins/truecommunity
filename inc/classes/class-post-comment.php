<?php
/**
 * Post Comment handler.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use WP_REST_Controller;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use Compro\Classes\Post_Likes;
use Compro\Classes\Notifications;
use Compro\Classes\Activity_Logs;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Post_Comment.
 * Handles post comment functionality and REST API endpoints.
 */
class Post_Comment extends WP_REST_Controller {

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
	protected $rest_base = 'post-comment';

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register WordPress hooks for post comments.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Register REST API routes
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		
		// Clean up comment data when post is deleted
		add_action( 'before_delete_post', array( $this, 'delete_post_comment_data' ) );
		
		// Clean up comment data when user is deleted
		add_action( 'delete_user', array( $this, 'delete_user_comment_data' ) );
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
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_comments' ),
					'permission_callback' => array( $this, 'get_comments_permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'page' => array(
							'description' => __( 'Page number for pagination.', 'truecommunity' ),
							'type'        => 'integer',
							'default'     => 1,
							'minimum'     => 1,
						),
					'per_page' => array(
						'description' => __( 'Number of comments per page.', 'truecommunity' ),
						'type'        => 'integer',
						'default'     => \Compro\Classes\Settings\General::get_content_per_page(),
						'minimum'     => 1,
						'maximum'     => 100,
					),
					'last_item_id' => array(
						'description' => __( 'Last comment ID for cursor-based pagination.', 'truecommunity' ),
						'type'        => 'integer',
						'default'     => 0,
					),
				),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_comment' ),
					'permission_callback' => array( $this, 'create_comment_permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'content' => array(
							'description' => __( 'Comment content.', 'truecommunity' ),
							'type'        => 'string',
							'required'    => true,
						),
						'parent_id' => array(
							'description' => __( 'Parent comment ID for nested comments.', 'truecommunity' ),
							'type'        => 'integer',
							'default'     => 0,
						),
						'file_ids' => array(
							'description' => __( 'Array of file attachment IDs.', 'truecommunity' ),
							'type'        => 'array',
							'default'     => array(),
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
			'/' . $this->rest_base . '/(?P<post_id>[\d]+)/(?P<comment_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_comment' ),
					'permission_callback' => array( $this, 'get_comment_permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'comment_id' => array(
							'description' => __( 'Unique identifier for the comment.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'replies' => array(
							'description'       => __( 'Whether to include the comment replies.', 'truecommunity' ),
							'type'              => 'boolean',
							'default'           => false,
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_comment' ),
					'permission_callback' => array( $this, 'update_comment_permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'comment_id' => array(
							'description' => __( 'Unique identifier for the comment.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'content' => array(
							'description' => __( 'Updated comment content.', 'truecommunity' ),
							'type'        => 'string',
							'required'    => true,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_comment' ),
					'permission_callback' => array( $this, 'delete_comment_permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'comment_id' => array(
							'description' => __( 'Unique identifier for the comment.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '-meta/(?P<post_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_comment_meta' ),
					'permission_callback' => array( $this, 'get_comments_permissions_check' ),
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
			'/comment-meta/(?P<comment_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_comment_meta' ),
					'permission_callback' => array( $this, 'update_comment_meta_permissions_check' ),
					'args'                => array(
						'comment_id' => array(
							'description' => __( 'Unique identifier for the comment.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'meta' => array(
							'description'          => __( 'Comment meta data to update.', 'truecommunity' ),
							'type'                 => 'object',
							'required'             => true,
							'properties'           => array(
								'compro_show_replies' => array(
									'description' => __( 'Whether the comment replies are expanded.', 'truecommunity' ),
									'type'        => 'boolean',
								),
							),
							'additionalProperties' => false,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<post_id>[\d]+)/sort-preference',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_sort_preference' ),
					'permission_callback' => array( $this, 'get_comments_permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save_sort_preference' ),
					'permission_callback' => array( $this, 'create_comment_permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'toggle' => array(
							'description' => __( 'Toggle sort order instead of setting a specific value.', 'truecommunity' ),
							'type'        => 'boolean',
							'required'    => false,
							'default'     => false,
						),
						'sort' => array(
							'description' => __( 'Sort order (ASC or DESC). Required if toggle is false.', 'truecommunity' ),
							'type'        => 'string',
							'required'    => false,
							'enum'        => array( 'ASC', 'DESC' ),
						),
						'sort_by' => array(
							'description' => __( 'Sort by field (e.g., date).', 'truecommunity' ),
							'type'        => 'string',
							'required'    => false,
							'default'     => 'date',
						),
					),
				),
			)
		);
	}

	/**
	 * Check if a given request has access to get comments.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function get_comments_permissions_check( $request ) {
		return Post_Access::get_instance()->check_request( isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0, 'post' );
	}

	/**
	 * Check if a given request has access to create comment.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function create_comment_permissions_check( $request ) {
		// Only logged in users can comment
		if ( ! is_user_logged_in() ) {
			return false;
		}

		$post_id = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;

		$can_comment = $this->check_can_comment_on( $post_id );
		if ( is_wp_error( $can_comment ) ) {
			return $can_comment;
		}

		// A reply must target an approved comment on the same post.
		$parent_id = isset( $request['parent_id'] ) ? absint( $request['parent_id'] ) : 0;
		if ( $parent_id > 0 ) {
			$parent = get_comment( $parent_id );
			if ( ! $parent || (int) $parent->comment_post_ID !== $post_id || '1' !== (string) $parent->comment_approved ) {
				return new \WP_Error(
					'rest_invalid_parent',
					__( 'Invalid parent comment.', 'truecommunity' ),
					array( 'status' => 400 )
				);
			}
		}

		return true;
	}

	/**
	 * Whether the current user may write comments on a post: post viewable, comments open, course enrolment.
	 *
	 * @param int $post_id Post ID.
	 * @return true|WP_Error
	 */
	private function check_can_comment_on( int $post_id ) {
		$view_access = Post_Access::get_instance()->check_request( $post_id );
		if ( is_wp_error( $view_access ) ) {
			return $view_access;
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			return true;
		}

		$comment_status = isset( $post->comment_status ) ? $post->comment_status : 'open';
		if ( $comment_status !== 'open' ) {
			return new \WP_Error(
				'rest_comments_closed',
				__( 'Comments are closed for this post.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return $this->check_course_step_comment_access( $post );
	}

	/**
	 * A course step (lesson, or a child step an add-on registers) only accepts
	 * comments from users who may record progress in its course. A sample lesson
	 * is readable without enrolling, but not commentable.
	 *
	 * @param \WP_Post $post Post being commented on.
	 * @return true|WP_Error
	 */
	private function check_course_step_comment_access( $post ) {
		/**
		 * Post types whose comments are gated by course enrolment.
		 *
		 * @param array $post_types Course step post types.
		 */
		$step_post_types = (array) apply_filters( 'compro_course_step_post_types', array( 'compro-lesson' ) );

		if ( ! in_array( $post->post_type, $step_post_types, true ) ) {
			return true;
		}

		/**
		 * Resolve the course a step belongs to. Lessons hang off a section whose
		 * parent is the course; add-ons map their own step types.
		 *
		 * @param int      $course_id Course post ID, 0 when unresolved.
		 * @param \WP_Post $post      Step post.
		 */
		$course_id = 0;
		$section   = get_post( (int) $post->post_parent );

		if ( $section && 'compro-section' === $section->post_type ) {
			$course_id = (int) $section->post_parent;
		}

		$course_id = (int) apply_filters( 'compro_course_step_course_id', $course_id, $post );

		if ( ! $course_id || compro_user_can_record_course_progress( $course_id ) ) {
			return true;
		}

		return new \WP_Error(
			'not_enrolled',
			__( 'You must be enrolled in this course to comment.', 'truecommunity' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Check if a given request has access to delete comment.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function delete_comment_permissions_check( $request ) {
		return $this->check_comment_owner_access( $request, true );
	}

	/**
	 * Check if a given request has access to update comment.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function update_comment_permissions_check( $request ) {
		$owner_access = $this->check_comment_owner_access( $request, true );
		if ( is_wp_error( $owner_access ) || current_user_can( 'moderate_comments' ) ) {
			return $owner_access;
		}

		// Editing is writing: the author must still be able to comment on the post.
		return $this->check_can_comment_on( absint( $request['post_id'] ) );
	}

	/**
	 * Check if a given request has access to update comment meta.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function update_comment_meta_permissions_check( $request ) {
		return $this->check_comment_owner_access( $request, false );
	}

	/**
	 * Build query arguments for get_comments() function with optional cursor-based pagination.
	 *
	 * @param int $post_id Post ID.
	 * @param int $last_comment_id Optional. Last comment ID for cursor-based pagination.
	 * @param int $per_page Optional. Number of comments per page (default: 20). Only used for top-level comments.
	 * @param string|null $sort_by Optional. Sort by field (default: 'comment_date').
	 * @param string|null $sort Optional. Sort order 'ASC' or 'DESC' (default: 'DESC').
	 * @param array $additional_args Optional. Additional query arguments to merge.
	 * @return array Query arguments array for get_comments().
	 */
	private function build_comments_query_args( int $post_id, int $last_comment_id = 0, int $per_page = 0, ?string $sort_by = null, ?string $sort = null, array $additional_args = array() ): array {
		// Default values
		if ( $sort_by === null ) {
			$sort_by = 'comment_date';
		}
		if ( $sort === null ) {
			$sort = 'DESC';
		}

		// Build base query arguments
		$query_args = array(
			'post_id' => $post_id,
			'status'  => 'approve',
			'orderby' => $sort_by,
			'order'   => $sort,
		);

		// If per_page is provided and > 0, add it (for top-level comments with pagination)
		if ( $per_page > 0 ) {
			$query_args['number'] = $per_page;
			$query_args['parent'] = 0; // Only for top-level comments
		}

		// If last_comment_id is provided, use WordPress filter to add custom WHERE clause
		if ( ! empty( $last_comment_id ) && $last_comment_id > 0 ) {
			// Store last_comment_id in query args for the filter to access
			$query_args['last_comment_id'] = $last_comment_id;

			// Core builds the query cache key from default vars only, so the cursor must be part of cache_domain.
			$query_args['cache_domain'] = 'compro_before_' . $last_comment_id;

			// Add filter to modify the WHERE clause
			add_filter( 'comments_clauses', array( $this, 'filter_comments_by_last_id' ), 10, 2 );
		}

		// Merge any additional arguments
		if ( ! empty( $additional_args ) ) {
			$query_args = array_merge( $query_args, $additional_args );
		}

		return $query_args;
	}

	/**
	 * WordPress filter callback to add custom WHERE clause for cursor-based pagination.
	 * This modifies the SQL query generated by get_comments().
	 *
	 * @param array $clauses Query clauses.
	 * @param WP_Comment_Query $query The comment query object.
	 * @return array Modified query clauses.
	 */
	public function filter_comments_by_last_id( array $clauses, $query ): array {
		// Check if last_comment_id is set in query vars
		if ( isset( $query->query_vars['last_comment_id'] ) && ! empty( $query->query_vars['last_comment_id'] ) ) {
			$last_comment_id = absint( $query->query_vars['last_comment_id'] );
			
			// Add WHERE condition: comment_ID < last_comment_id
			global $wpdb;
			$clauses['where'] .= $wpdb->prepare( " AND {$wpdb->comments}.comment_ID < %d", $last_comment_id );
		}
		
		// Remove filter after use to avoid affecting other queries
		remove_filter( 'comments_clauses', array( $this, 'filter_comments_by_last_id' ), 10 );
		
		return $clauses;
	}

	/**
	 * Get formatted comments for a post (can be used without API request).
	 *
	 * @param int $post_id Post ID.
	 * @param int $last_comment_id Optional. Last comment ID for cursor-based pagination. If not provided, returns default comments in order.
	 * @param int $per_page Number of comments per page (default: 20).
	 * @param int $max_replies Optional. Most replies (all depths) to include; 0 means no limit.
	 * @return array|WP_Error Array with 'comments', 'total', 'page', 'per_page', 'max_depth' on success, or WP_Error on failure.
	 */
	public function get_formatted_comments( int $post_id, int $last_item_id = 0, int $per_page = 20, int $max_replies = 0 ) {
		$last_comment_id = $last_item_id;
		if ( ! $post_id ) {
			return new \WP_Error(
				'invalid_post_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Verify the post exists
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new \WP_Error(
				'post_not_found',
				__( 'Post not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// Get sort preference data for current user
		$sort_preference = $this->get_user_sort_preference_data( $post_id );

		// Extract sort and sort_by from preference data
		$sort = $sort_preference['sort'];
		$sort_by = $sort_preference['sort_by'];

		// Map 'date' to 'comment_date' for WordPress get_comments (WordPress uses comment_date internally)
		if ( $sort_by === 'date' ) {
			$sort_by = 'comment_date';
		}

		// Validate sort order (ASC or DESC)
		$sort = 'DESC';

		// Validate sort_by (orderby) field
		$valid_orderby = array( 'comment_date', 'comment_date_gmt', 'comment_ID', 'comment_author', 'comment_post_ID', 'comment_parent', 'comment_approved', 'comment_agent', 'comment_type', 'comment_karma' );
		if ( ! in_array( $sort_by, $valid_orderby, true ) ) {
			$sort_by = 'comment_date'; // WordPress internal field name
		}

		// Using get_comments() with WordPress filter hook for cursor-based pagination
		$query_args = $this->build_comments_query_args( $post_id, $last_comment_id, $per_page, $sort_by, $sort );
		$top_level_comments = get_comments( $query_args );

		// Get descendants one level per query, stopping once $max_replies is reached
		$parent_ids   = wp_list_pluck( $top_level_comments, 'comment_ID' );
		$all_children = array();
		$remaining    = $max_replies > 0 ? $max_replies : -1;

		while ( ! empty( $parent_ids ) && 0 !== $remaining ) {
			$extra_args = array( 'parent__in' => $parent_ids );
			if ( $remaining > 0 ) {
				$extra_args['number'] = $remaining;
			}
			$level = get_comments( $this->build_comments_query_args( $post_id, 0, 0, $sort_by, $sort, $extra_args ) );

			if ( empty( $level ) ) {
				break;
			}

			$all_children = array_merge( $all_children, $level );
			$parent_ids   = wp_list_pluck( $level, 'comment_ID' );
			if ( $remaining > 0 ) {
				$remaining = max( 0, $remaining - count( $level ) );
			}
		}

		// Combine top-level and children into a flat list; client will handle nesting
		$all_comments = array_merge( $top_level_comments, $all_children );

		// Batch-load like/reaction data and authors instead of querying per comment
		$comment_ids = array_map( 'intval', wp_list_pluck( $all_comments, 'comment_ID' ) );
		if ( $comment_ids ) {
			Post_Likes::get_instance()->prime_likers_meta( $comment_ids, 'comment' );
			Post_Reactions::get_instance()->prime_meta( $comment_ids, 'comment' );
			cache_users( array_unique( array_filter( array_map( 'intval', wp_list_pluck( $all_comments, 'user_id' ) ) ) ) );
		}

		$comments = array();
		foreach ( $all_comments as $comment ) {
			$comments[] = $this->format_comment( $comment );
		}

		return $comments;
	}

	/**
	 * Get comments for a post (REST API endpoint).
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_comments( $request ) {
		$post_id = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;
		$per_page = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : \Compro\Classes\Settings\General::get_content_per_page();
		$last_item_id = isset( $request['last_item_id'] ) && ! empty( $request['last_item_id'] ) ? absint( $request['last_item_id'] ) : 0;

		// Use the core method to get comments
		$comments = $this->get_formatted_comments( $post_id, $last_item_id, $per_page );

		// If error, return it
		if ( is_wp_error( $comments ) ) {
			// Update error codes for REST API
			if ( $comments->get_error_code() === 'invalid_post_id' ) {
				$comments = new \WP_Error(
					'rest_invalid_post_id',
					$comments->get_error_message(),
					array( 'status' => 400 )
				);
			} elseif ( $comments->get_error_code() === 'post_not_found' ) {
				$comments = new \WP_Error(
					'rest_post_not_found',
					$comments->get_error_message(),
					array( 'status' => 404 )
				);
			}
			return $comments;
		}

		// Get comment meta data with has_more calculation based on last_item_id
		$meta_data = $this->get_comment_meta_data( $post_id, $last_item_id, $per_page );

		// If meta is an error, set it to empty array
		if ( is_wp_error( $meta_data ) ) {
			$meta_data = array();
		}

		$meta = array(
			'total'    => isset( $meta_data['totalItems'] ) ? $meta_data['totalItems'] : 0,
			'has_more' => isset( $meta_data['has_more'] ) ? $meta_data['has_more'] : false,
		);

		if ( isset( $meta_data['last_item_id'] ) && ! empty( $meta_data['last_item_id'] ) && $meta['has_more'] ) {
			$meta['last_item_id'] = $meta_data['last_item_id'];
		}

		// Prepare response with both items and meta
		$response_data = array(
			'items' => $comments,
			'meta'  => $meta,
		);

		// Return REST response
		$response = rest_ensure_response( $response_data );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Get a single comment (REST API endpoint).
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_comment( $request ) {
		$post_id = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;
		$comment_id = isset( $request['comment_id'] ) ? absint( $request['comment_id'] ) : 0;

		if ( ! $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		if ( ! $comment_id ) {
			return new \WP_Error(
				'rest_invalid_comment_id',
				__( 'Invalid comment ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Verify the comment exists
		$comment = get_comment( $comment_id );
		if ( ! $comment ) {
			return new \WP_Error(
				'rest_comment_not_found',
				__( 'Comment not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// Verify the comment belongs to the specified post
		if ( $comment->comment_post_ID != $post_id ) {
			return new \WP_Error(
				'rest_comment_post_mismatch',
				__( 'Comment does not belong to the specified post.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Format and return the comment
		$formatted_comment = $this->format_comment( $comment );

		$include_replies = ! empty( $request['replies'] );

		if ( $include_replies ) {
			$formatted_comment['replies'] = $this->get_flat_replies( $comment_id );
		}

		$response = rest_ensure_response( $formatted_comment );
		$response->set_status( 200 );

		return $response;
	}

	private function get_flat_replies( $parent_id ) {
		$flat = array();
		$queue = array( $parent_id );

		while ( ! empty( $queue ) ) {
			$current_id = array_shift( $queue );
			$children = get_comments( array(
				'parent'  => $current_id,
				'status'  => 'approve',
				'orderby' => 'comment_date',
				'order'   => 'ASC',
			) );

			foreach ( $children as $child ) {
				$flat[] = $this->format_comment( $child );
				$queue[] = $child->comment_ID;
			}
		}

		return $flat;
	}

	/**
	 * Get comment meta data for a post (can be used without API request).
	 *
	 * @param int $post_id Post ID.
	 * @param int $last_comment_id Optional. Last comment ID to calculate has_more.
	 * @param int $per_page Optional. Number of comments per page.
	 * @return array|WP_Error Array with 'total', 'max_depth', 'sort', 'sort_by', 'totalpages', 'has_more' on success, or WP_Error on failure.
	 */
	public function get_comment_meta_data( int $post_id, int $last_item_id = 0, int $per_page = 20 ) {
		$last_comment_id = $last_item_id;
		if ( ! $post_id ) {
			return new \WP_Error(
				'invalid_post_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Verify the post exists
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new \WP_Error(
				'post_not_found',
				__( 'Post not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// Top-level count drives cursor pagination (replies ship with their parent).
		$total = (int) get_comments( array(
			'post_id' => $post_id,
			'status'  => 'approve',
			'parent'  => 0,
			'count'   => true,
		) );

		// Displayed count must include replies, like wp_count_comments() does after a write.
		$total_with_replies = (int) get_comments( array(
			'post_id' => $post_id,
			'status'  => 'approve',
			'count'   => true,
		) );

		// Get WordPress comment depth setting
		$max_depth = get_option( 'thread_comments_depth', 3 );

		// Get sort preference data for current user
		$sort_preference = $this->get_user_sort_preference_data( $post_id );

		// Calculate total pages based on default per_page (same as get_comments endpoint)
		$default_per_page = \Compro\Classes\Settings\General::get_content_per_page();

		// Get sort preference for ordering
		$sort = $sort_preference['sort'];
		$sort_by = $sort_preference['sort_by'];
		
		// Map 'date' to 'comment_date' for WordPress
		if ( $sort_by === 'date' ) {
			$sort_by = 'comment_date';
		}

		// Calculate has_more based on last_comment_id
		$has_more = false;
		$current_page_last_comment_id = null;

		if ( ! empty( $last_comment_id ) && $last_comment_id > 0 ) {
			// Check if there are more comments before the last_comment_id
			// We fetch per_page + 1 to see if there are more comments available
			$check_query_args = $this->build_comments_query_args( $post_id, $last_comment_id, $default_per_page + 1, $sort_by, $sort );
			$check_comments = get_comments( $check_query_args );

			// If we got more than per_page comments, there are more available
			$has_more = count( $check_comments ) > $default_per_page;

			// If has_more is true, get the last comment id from the current page
			if ( $has_more && ! empty( $check_comments ) && count( $check_comments ) > $default_per_page ) {
				// The per_page-th item (index per_page - 1) is the last comment id of the current page
				$current_page_last_comment_id = isset( $check_comments[ $default_per_page - 1 ]->comment_ID ) ? (int) $check_comments[ $default_per_page - 1 ]->comment_ID : null;
			}
		} else {
			// If last_comment_id is empty, check if total comments are more than per_page
			$has_more = $total > $default_per_page;

			// If has_more is true, fetch the current page to get the last comment id
			if ( $has_more ) {
				$check_query_args = $this->build_comments_query_args( $post_id, 0, $default_per_page, $sort_by, $sort );
				$check_comments = get_comments( $check_query_args );

				if ( ! empty( $check_comments ) ) {
					// Get the last comment id from the current page (last item in array)
					$last_comment = end( $check_comments );
					$current_page_last_comment_id = isset( $last_comment->comment_ID ) ? (int) $last_comment->comment_ID : null;
				}
			}
		}

		$return_array = array(
			'totalItems' => $total_with_replies,
			'topLevelItems' => $total,
			'max_depth'  => $max_depth,
			'sort'       => $sort_preference['sort'],
			'sort_by'    => $sort_preference['sort_by'],
			'has_more'   => $has_more,
		);

		// Include last_item_id if has_more is true (matches common store pagination key)
		if ( $has_more && ! empty( $current_page_last_comment_id ) ) {
			$return_array['last_item_id'] = $current_page_last_comment_id;
		}

		return $return_array;
	}

	/**
	 * Get comment meta (total count) for a post (REST API endpoint).
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_comment_meta( $request ) {
		$post_id = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;

		// Use the core method to get comment meta data
		$result = $this->get_comment_meta_data( $post_id );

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
	 * Get sort preference data for a user on a post (reusable method, no API request).
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID. If not provided, uses current user ID.
	 * @return array Array with 'sort' and 'sort_by' keys.
	 */
	public function get_user_sort_preference_data( int $post_id, int $user_id = 0 ): array {
		// Per-user sort preference is not stored yet; always use the defaults.
		return array(
			'sort'    => 'DESC',
			'sort_by' => 'date',
		);
	}

	/**
	 * Get sort preference for current user on a post (REST API endpoint).
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_sort_preference( $request ) {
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

		// Get sort preference data using the reusable method
		$response_data = $this->get_user_sort_preference_data( $post_id );

		$response = rest_ensure_response( $response_data );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Save sort preference for current user on a post.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function save_sort_preference( $request ) {
		$post_id = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;
		$toggle = isset( $request['toggle'] ) && $request['toggle'] === true;
		$sort = isset( $request['sort'] ) ? sanitize_text_field( $request['sort'] ) : null;
		$sort_by = isset( $request['sort_by'] ) ? sanitize_text_field( $request['sort_by'] ) : null;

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

		// Get current user ID
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to save sort preferences.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		// If toggle is requested, get current sort preference and toggle it
		if ( $toggle ) {
			$current_preference = $this->get_user_sort_preference_data( $post_id, $user_id );
			$current_sort = $current_preference['sort'];
			$sort = $current_sort === 'DESC' ? 'ASC' : 'DESC';
			$sort_by = $current_preference['sort_by'];
		}

		// Use provided values or defaults
		if ( ! $sort ) {
			$sort = 'DESC';
		}
		if ( ! $sort_by ) {
			$sort_by = 'date';
		}

		// Normalize 'comment_date' to 'date' for backward compatibility
		if ( $sort_by === 'comment_date' ) {
			$sort_by = 'date';
		}

		// Validate sort value
		if ( ! in_array( $sort, array( 'ASC', 'DESC' ), true ) ) {
			return new \WP_Error(
				'rest_invalid_sort',
				__( 'Invalid sort value. Must be ASC or DESC.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Save sort preferences in post meta
		$sort_meta_key = 'compro_sort_user_' . $user_id;
		$sort_by_meta_key = 'compro_sort_by_user_' . $user_id;

		update_post_meta( $post_id, $sort_meta_key, $sort );
		update_post_meta( $post_id, $sort_by_meta_key, $sort_by );

		$response_data = array(
			'sort'    => $sort,
			'sort_by' => $sort_by,
			'message' => __( 'Sort preference saved successfully.', 'truecommunity' ),
		);

		$response = rest_ensure_response( $response_data );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Format comment data for API response.
	 *
	 * @param object $comment Comment object.
	 * @param array  $all_comments Optional. Array of all comment objects for building nested replies.
	 * @param int    $max_depth Optional. Maximum nesting depth for replies.
	 * @param int    $current_depth Optional. Current depth level.
	 * @return array Formatted comment data.
	 */
	private function format_comment( $comment ) {
		$user_id = $comment->user_id;
		$user = $user_id > 0 ? get_userdata( $user_id ) : null;

		$data = array(
			'id'          => $comment->comment_ID,
			'post_id'     => $comment->comment_post_ID,
			'parent_id'   => $comment->comment_parent,
			'content'     => compro_strip_mention_emails( $comment->comment_content ),
			'date'         => $comment->comment_date,
			'date_gmt'    => $comment->comment_date_gmt,
			'author'      => array(
				'id'          => $user_id,
				'name'        => $user ? $user->display_name : $comment->comment_author,
				'displayName' => $user ? $user->display_name : $comment->comment_author,
				'avatar_url'  => get_avatar_url( $user_id > 0 ? $user_id : $comment->comment_author_email, array( 'size' => 48 ) ),
				'avatar_urls' => array(
					'24'  => get_avatar_url( $user_id > 0 ? $user_id : $comment->comment_author_email, array( 'size' => 24 ) ),
					'48'  => get_avatar_url( $user_id > 0 ? $user_id : $comment->comment_author_email, array( 'size' => 48 ) ),
					'96'  => get_avatar_url( $user_id > 0 ? $user_id : $comment->comment_author_email, array( 'size' => 96 ) ),
				),
			),
			'can_edit'    => $this->can_edit_comment( $comment ),
			'can_delete'  => $this->can_delete_comment( $comment ),
		);

		// Get comment meta for file attachments
		$file_ids = get_comment_meta( $comment->comment_ID, 'file_ids', true );

		if ( ! empty( $file_ids ) ) {
			$data['fileIds'] = $file_ids;
			$data['images'] = $this->prepare_images( $file_ids );
			$data['files'] = $this->prepare_files( $file_ids );
		}

		// Get like status for current user
		$like_meta = Post_Likes::get_instance()->get_likers_meta( $comment->comment_ID, 'comment' );
		$data['like_meta'] = $like_meta;

		// Get total reaction count for this post
		$reactions_meta = Post_Reactions::get_instance()->get_meta( $comment->comment_ID, 'comment' );
		$data['reactions_meta'] = $reactions_meta;

		// Get hide replies status from comment meta
		$show_replies = get_comment_meta( $comment->comment_ID, 'compro_show_replies', true );

		// Handle string values like "0", "1", "false", "true" as well as integers and booleans
		if ( '' === $show_replies || null === $show_replies ) {
			$data['compro_show_replies'] = true;
		} elseif ( '0' === $show_replies || 0 === $show_replies || false === $show_replies || 'false' === strtolower( $show_replies ) ) {
			$data['compro_show_replies'] = false;
		} else {
			$data['compro_show_replies'] = (bool) $show_replies;
		}

		return $data;
	}

	/**
	 * Check if current user can edit a comment.
	 *
	 * @param object $comment Comment object.
	 * @return bool True if user can edit, false otherwise.
	 */
	private function can_edit_comment( $comment ) {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		$current_user_id = get_current_user_id();
		return ( (int) $comment->user_id === $current_user_id || current_user_can( 'moderate_comments' ) );
	}

	/**
	 * Check if current user can delete a comment.
	 *
	 * @param object $comment Comment object.
	 * @return bool True if user can delete, false otherwise.
	 */
	private function can_delete_comment( $comment ) {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		$current_user_id = get_current_user_id();
		return ( (int) $comment->user_id === $current_user_id || current_user_can( 'moderate_comments' ) );
	}

	/**
	 * Create a new comment.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function create_comment( $request, $comment_id = 0 ) {
		$post_id = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;
		// Allow safe HTML content in comments
		$content = isset( $request['content'] ) ? compro_sanitize_rich_text( $request['content'] ) : '';
		$parent_id = isset( $request['parent_id'] ) ? absint( $request['parent_id'] ) : 0;
		$file_ids = isset( $request['file_ids'] ) && is_array( $request['file_ids'] ) ? array_map( 'absint', $request['file_ids'] ) : array();
		$is_update = false;

		// If comment_id is provided, update existing comment
		if ( $comment_id > 0 ) {
			$is_update = true;
			// Verify the comment exists
			$existing_comment = get_comment( $comment_id );
			if ( ! $existing_comment ) {
				return new \WP_Error(
					'rest_comment_not_found',
					__( 'Comment not found.', 'truecommunity' ),
					array( 'status' => 404 )
				);
			}

			// Verify post_id matches if provided
			if ( $post_id > 0 && $existing_comment->comment_post_ID != $post_id ) {
				return new \WP_Error(
					'rest_invalid_post_id',
					__( 'Comment does not belong to the specified post.', 'truecommunity' ),
					array( 'status' => 400 )
				);
			}

			$post_id = $existing_comment->comment_post_ID;
		}

		if ( ! $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		if ( empty( $content ) ) {
			return new \WP_Error(
				'rest_invalid_content',
				__( 'Comment content is required.', 'truecommunity' ),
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

		// Check if comments are allowed on this post (only for new comments, not updates)
		$comment_status = isset( $post->comment_status ) ? $post->comment_status : 'open';
		if ( $comment_status !== 'open' ) {
			return new \WP_Error(
				'rest_comments_closed',
				__( 'Comments are closed for this post.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		// Verify parent comment if provided (only for new comments)
		if ( $comment_id === 0 && $parent_id > 0 ) {
			$parent_comment = get_comment( $parent_id );
			if ( ! $parent_comment || $parent_comment->comment_post_ID != $post_id ) {
				return new \WP_Error(
					'rest_invalid_parent',
					__( 'Invalid parent comment.', 'truecommunity' ),
					array( 'status' => 400 )
				);
			}

			// Check depth limit
			// get_comment_depth() is zero-based, while thread_comments_depth
			// counts a top-level comment as level 1.
			$max_depth = get_option( 'thread_comments_depth', 3 );
			$parent_level = $this->get_comment_depth( $parent_id ) + 1;
			if ( $parent_level >= $max_depth ) {
				return new \WP_Error(
					'rest_max_depth_reached',
					__( 'Maximum comment depth reached.', 'truecommunity' ),
					array( 'status' => 400 )
				);
			}
		}

		$current_user = wp_get_current_user();

		// Prepare comment data
		$comment_data = array(
			'comment_content' => $content,
		);

		// For new comments, include all fields
		if ( $comment_id === 0 ) {
			$comment_data = array(
				'comment_post_ID'      => $post_id,
				'comment_author'       => $current_user->display_name,
				'comment_author_email' => $current_user->user_email,
				'comment_author_url'   => $current_user->user_url,
				'comment_content'      => $content,
				'comment_parent'       => $parent_id,
				'user_id'              => $current_user->ID,
				'comment_approved'     => 1, // Auto-approve for logged in users
			);

			// Insert comment
			$comment_id = wp_insert_comment( $comment_data );

			if ( is_wp_error( $comment_id ) ) {
				return $comment_id;
			}
		} else {
			// Update existing comment
			// Verify the comment exists and is valid
			$existing_comment = get_comment( $comment_id, ARRAY_A );
			if ( ! $existing_comment ) {
				return new \WP_Error(
					'rest_comment_not_found',
					__( 'Comment not found.', 'truecommunity' ),
					array( 'status' => 404 )
				);
			}
			
			// Prepare update data - include comment_post_ID for validation
			$comment_data['comment_ID'] = $comment_id;
			$comment_data['comment_post_ID'] = $existing_comment['comment_post_ID'];
			
			// Use wp_error = true to get detailed error messages
			$update_result = wp_update_comment( $comment_data, true );
			
			if ( is_wp_error( $update_result ) ) {
				return $update_result;
			}

			// wp_update_comment returns 1 on success, 0 if no changes, false on error
			if ( $update_result === false ) {
				return new \WP_Error(
					'rest_update_failed',
					__( 'Failed to update comment.', 'truecommunity' ),
					array( 'status' => 500 )
				);
			}

		}

		// Send notifications only for new comments, not updates
		if ( ! $is_update ) {
			$commenter_id   = (int) $current_user->ID;
			$post_author_id = (int) $post->post_author;

			// Notify post author when someone comments on their post
			$this->maybe_notify_comment( $post_id, $comment_id, $commenter_id, $post_author_id );

			// Notify parent comment author when someone replies to their comment
			if ( $parent_id > 0 ) {
				$parent_comment        = get_comment( $parent_id );
				$parent_comment_author = $parent_comment ? (int) $parent_comment->user_id : 0;

				if ( $parent_comment_author !== $post_author_id ) {
					$this->maybe_notify_comment_reply( $post_id, $comment_id, $parent_id, $commenter_id, $parent_comment_author );
				}
			}

			// Notify mentioned users
			$email_handler      = Email::get_instance();
			$mentioned_user_ids = $email_handler->extract_mentioned_user_ids( $content );
			if ( ! empty( $mentioned_user_ids ) ) {
				$already_notified = array_filter( array( $post_author_id, $parent_id > 0 ? ( $parent_comment_author ?? 0 ) : 0 ) );
				$this->maybe_notify_comment_mention( $post_id, $comment_id, $commenter_id, $mentioned_user_ids, $already_notified );
			}
		}

		// Save file IDs as comment meta if provided. On an edit, an explicit empty
		// list removes every attachment (as the stories endpoint does); leaving
		// file_ids out of the request keeps them untouched.
		if ( ! empty( $file_ids ) ) {
			$this->update_comment_file_meta( $comment_id, $file_ids );
		} elseif ( $is_update && compro_request_has_input( $request, 'file_ids' ) ) {
			delete_comment_meta( $comment_id, 'file_ids' );
		}

		// Log comment activity.
		$this->log_comment_save( $comment_id, $post_id, (int) $current_user->ID, $is_update, $parent_id > 0 );

		// Get the comment
		$comment = get_comment( $comment_id );
		$formatted_comment = $this->format_comment( $comment );

		$formatted_comment['is_update'] = $is_update;

		$response_data = array(
			'item'    => $formatted_comment,
			'meta'	=> array(
				'totalItems' => (int) wp_count_comments( $post_id )->approved,
			),
			'message' => $is_update
				? __( 'Comment updated successfully.', 'truecommunity' )
				: __( 'Comment created successfully.', 'truecommunity' ),
		);

		$response = rest_ensure_response( $response_data );
		$response->set_status( $is_update ? 200 : 201 );

		return $response;
	}

	/**
	 * Update comment file meta.
	 *
	 * @param int   $comment_id Comment ID.
	 * @param array $file_ids   Array of file attachment IDs.
	 * @return void
	 */
	private function update_comment_file_meta( int $comment_id, array $file_ids ): void {
		if ( empty( $file_ids ) ) {
			return;
		}

		// Same rule as post attachments: only your own uploads, plus whatever is
		// already on the comment so a moderator edit does not drop them.
		$existing = get_comment_meta( $comment_id, 'file_ids', true );
		$valid_file_ids = compro_sanitize_attachment_ids(
			$file_ids,
			0,
			is_array( $existing ) ? $existing : array()
		);

		if ( ! empty( $valid_file_ids ) ) {
			update_comment_meta( $comment_id, 'file_ids', $valid_file_ids );
		}
	}

	/**
	 * Update a comment.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function update_comment( $request ) {
		$comment_id = isset( $request['comment_id'] ) ? absint( $request['comment_id'] ) : 0;
		return $this->create_comment( $request, $comment_id );
	}

	/**
	 * Delete a comment.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function delete_comment( $request ) {
		$comment_id = isset( $request['comment_id'] ) ? absint( $request['comment_id'] ) : 0;
		$post_id = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;

		if ( ! $comment_id ) {
			return new \WP_Error(
				'rest_invalid_comment_id',
				__( 'Invalid comment ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Verify the comment exists
		$comment = get_comment( $comment_id );
		if ( ! $comment ) {
			return new \WP_Error(
				'rest_comment_not_found',
				__( 'Comment not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// Get post_id from comment if not provided in request
		if ( ! $post_id ) {
			$post_id = $comment->comment_post_ID;
		}

		// Capture a formatted snapshot before deletion for the response
		$previous = $this->format_comment( $comment );

		// wp_delete_comment() re-parents replies instead of removing them, which
		// would promote a thread to the top level, so the branch is cleared first.
		$this->delete_comment_replies( $comment_id );

		$deleted = wp_delete_comment( $comment_id, true );

		if ( ! $deleted ) {
			return new \WP_Error(
				'rest_delete_failed',
				__( 'Failed to delete comment.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		// Log comment deletion.
		$this->log_comment_deleted( $comment, $post_id, get_current_user_id() );

		// Recount top-level comments for this post
		$total = (int) wp_count_comments( $post_id )->approved;

		$response_data = array(
			'deleted'     => true,
			'previous'    => $previous,
			'message'     => __( 'Comment deleted successfully.', 'truecommunity' ),
			'post_id'     => $post_id,
			'id'          => $comment_id,
			'meta' => array(
				'totalItems' => $total,
			),
		);

		$response = rest_ensure_response( $response_data );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Prepare images data for response (image type attachments only).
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
	 * Get comment depth.
	 *
	 * @param int $comment_id Comment ID.
	 * @return int Comment depth.
	 */
	/**
	 * Delete every reply below a comment, deepest first.
	 *
	 * @param int $comment_id Parent comment ID.
	 * @return void
	 */
	private function delete_comment_replies( $comment_id ) {
		$children = get_comments( array(
			'parent'  => (int) $comment_id,
			'status'  => 'all',
			'fields'  => 'ids',
			'number'  => 0,
		) );

		foreach ( $children as $child_id ) {
			$this->delete_comment_replies( $child_id );
			wp_delete_comment( $child_id, true );
		}
	}

	private function get_comment_depth( $comment_id ) {
		$depth = 0;
		$comment = get_comment( $comment_id );

		while ( $comment && $comment->comment_parent > 0 ) {
			$depth++;
			$comment = get_comment( $comment->comment_parent );
		}

		return $depth;
	}

	/**
	 * Get top parent comment ID (root parent).
	 * Traverses up the comment hierarchy to find the top-level parent.
	 * WordPress doesn't have a built-in function for this, so we traverse manually.
	 *
	 * @param int $comment_id Comment ID.
	 * @return int Top parent comment ID. Returns the comment's own ID if it's a top-level comment.
	 */
	private function get_top_parent_comment_id( $comment_id ) {
		$comment = get_comment( $comment_id );
		
		if ( ! $comment ) {
			return 0;
		}

		// If this is already a top-level comment (no parent), return its own ID
		if ( $comment->comment_parent == 0 ) {
			return $comment->comment_ID;
		}

		// Traverse up the parent chain to find the top parent
		// Add max depth check to prevent infinite loops (WordPress default max depth is usually 3-5)
		$max_depth = 10; // Safety limit
		$depth = 0;
		$current_comment = $comment;
		
		while ( $current_comment && $current_comment->comment_parent > 0 && $depth < $max_depth ) {
			$parent_comment = get_comment( $current_comment->comment_parent );
			if ( ! $parent_comment ) {
				break;
			}
			$current_comment = $parent_comment;
			$depth++;
		}

		// Return the top parent's ID, or the comment's own ID if no parent chain found
		return $current_comment ? $current_comment->comment_ID : $comment->comment_ID;
	}

	/**
	 * Delete comment data when a post is deleted.
	 *
	 * @param int $post_id Post ID being deleted.
	 * @return void
	 */
	public function delete_post_comment_data( int $post_id ): void {
		// WordPress handles comment deletion automatically when post is deleted
		// This hook is here for consistency with other classes
	}

	/**
	 * Delete comment data when a user is deleted.
	 *
	 * @param int $user_id User ID being deleted.
	 * @return void
	 */
	public function delete_user_comment_data( int $user_id ): void {
		// WordPress handles comment updates automatically when user is deleted
		// This hook is here for consistency with other classes
	}

	/**
	 * Update comment meta.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function update_comment_meta( $request ) {
		$comment_id = isset( $request['comment_id'] ) ? absint( $request['comment_id'] ) : 0;
		$meta = isset( $request['meta'] ) ? $request['meta'] : array();

		if ( ! $comment_id ) {
			return new \WP_Error(
				'rest_invalid_comment_id',
				__( 'Invalid comment ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Verify the comment exists
		$comment = get_comment( $comment_id );
		if ( ! $comment ) {
			return new \WP_Error(
				'rest_comment_not_found',
				__( 'Comment not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		if ( empty( $meta ) || ! is_array( $meta ) ) {
			return new \WP_Error(
				'rest_invalid_meta',
				__( 'Invalid meta data.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Only the replies toggle is writable through this endpoint.
		if ( ! array_key_exists( 'compro_show_replies', $meta ) || count( $meta ) > 1 ) {
			return new \WP_Error(
				'rest_invalid_meta',
				__( 'Invalid meta data.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$show_replies = rest_sanitize_boolean( $meta['compro_show_replies'] );
		update_comment_meta( $comment_id, 'compro_show_replies', $show_replies ? '1' : '0' );

		$updated_meta = array( 'compro_show_replies' => $show_replies );

		$response_data = array(
			'comment_id' => $comment_id,
			'meta'       => $updated_meta,
			'message'    => __( 'Comment meta updated successfully.', 'truecommunity' ),
		);

		$response = rest_ensure_response( $response_data );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Log a comment create, reply, or update action.
	 *
	 * @param int  $comment_id  Comment ID.
	 * @param int  $post_id     Parent post ID.
	 * @param int  $actor_id    ID of the user who performed the action.
	 * @param bool $is_update   True when updating an existing comment.
	 * @param bool $is_reply    True when replying to another comment.
	 */
	private function log_comment_save( int $comment_id, int $post_id, int $actor_id, bool $is_update, bool $is_reply ): void {
		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $actor_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $actor_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$link_target        = compro_resolve_story_target( $post_id );
		$post_title         = $link_target['title'];
		$post_url           = $community_base_url . '/posts/' . $link_target['id'];
		$post_author_id     = (int) get_post_field( 'post_author', $post_id );

		if ( $is_update ) {
			$activity_type   = 'comment_updated';
			$activity_action = 'updated';
			/* translators: {{actor}} and {{item}} are link tokens replaced at render time */
			$message         = __( '{{actor}} updated their comment on {{item}}', 'truecommunity' );
			$visibility      = 'public';
		} elseif ( $is_reply ) {
			$activity_type   = 'comment_reply';
			$activity_action = 'replied';
			/* translators: {{actor}} and {{item}} are link tokens replaced at render time */
			$message         = __( '{{actor}} replied to a comment on {{item}}', 'truecommunity' );
			$visibility      = 'public';
		} else {
			$activity_type   = 'comment_created';
			$activity_action = 'created';
			/* translators: {{actor}} and {{item}} are link tokens replaced at render time */
			$message         = __( '{{actor}} commented on {{item}}', 'truecommunity' );
			$visibility      = 'public';
		}

		Activity_Logs::log( array(
			'user_id'         => $post_author_id ?: $actor_id,
			'actor_id'        => $actor_id,
			'module_type'     => 'comment',
			'activity_type'   => $activity_type,
			'activity_action' => $activity_action,
			'target_type'     => 'comment',
			'target_id'       => $comment_id,
			'message'         => $message,
			'visibility'      => $visibility,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Activity log column name, not a meta query.
			'meta_value'      => array(
				'actor'      => array( 'label' => $actor_name, 'url' => $actor_url ),
				'target'     => array( 'label' => $post_title ?: __( 'post', 'truecommunity' ), 'url' => $post_url ),
				'post_id'    => $post_id,
				'comment_id' => $comment_id,
			),
		) );
	}

	/**
	 * Log a comment deletion.
	 *
	 * @param \WP_Comment $comment  The deleted comment object (before deletion).
	 * @param int         $post_id  Parent post ID.
	 * @param int         $actor_id ID of the user who deleted the comment.
	 */
	private function log_comment_deleted( \WP_Comment $comment, int $post_id, int $actor_id ): void {
		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $actor_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $actor_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$link_target        = compro_resolve_story_target( $post_id );
		$post_title         = $link_target['title'];
		$post_url           = $community_base_url . '/posts/' . $link_target['id'];
		$post_author_id     = (int) get_post_field( 'post_author', $post_id );

		Activity_Logs::log( array(
			'user_id'         => $post_author_id ?: $actor_id,
			'actor_id'        => $actor_id,
			'module_type'     => 'comment',
			'activity_type'   => 'comment_deleted',
			'activity_action' => 'deleted',
			'target_type'     => 'comment',
			'target_id'       => (int) $comment->comment_ID,
			/* translators: {{actor}} and {{item}} are link tokens replaced at render time */
			'message'         => __( '{{actor}} deleted a comment on {{item}}', 'truecommunity' ),
			'visibility'      => 'private',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Activity log column name, not a meta query.
			'meta_value'      => array(
				'actor'      => array( 'label' => $actor_name, 'url' => $actor_url ),
				'target'     => array( 'label' => $post_title ?: __( 'post', 'truecommunity' ), 'url' => $post_url ),
				'post_id'    => $post_id,
				'comment_id' => (int) $comment->comment_ID,
			),
		) );
	}

	/**
	 * Send a comment notification to the post author.
	 *
	 * @param int $post_id      ID of the post being commented on.
	 * @param int $comment_id   ID of the new comment.
	 * @param int $commenter_id ID of the user who posted the comment.
	 * @param int $recipient_id ID of the post author (recipient).
	 */
	private function maybe_notify_comment( int $post_id, int $comment_id, int $commenter_id, int $recipient_id ): void {
		if ( ! $recipient_id || $recipient_id === $commenter_id ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $commenter_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $commenter_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$link_target        = compro_resolve_story_target( $post_id );
		$post_title         = $link_target['title'];
		$post_url           = $community_base_url . '/posts/' . $link_target['id'];

		Notifications::add( array(
			'recipient_user_id' => $recipient_id,
			'actor_user_id'     => $commenter_id,
			'type'              => 'comment',
			'entity_type'       => 'post',
			'entity_id'         => $post_id,
			/* translators: {{actor}} and {{item}} are link tokens replaced at render time */
			'title'             => __( '{{actor}} commented on your {{item}}', 'truecommunity' ),
			'meta_data'         => array(
				'comment_id' => $comment_id,
				'actor'      => array( 'label' => $actor_name, 'url' => $actor_url ),
				'item'       => array( 'label' => $post_title ?: __( 'post', 'truecommunity' ), 'url' => $post_url ),
			),
		) );
	}

	/**
	 * Send mention notifications to users tagged in a comment.
	 *
	 * @param int   $post_id           ID of the post the comment belongs to.
	 * @param int   $comment_id        ID of the comment containing the mentions.
	 * @param int   $commenter_id      ID of the user who wrote the comment.
	 * @param int[] $mentioned_ids     List of mentioned user IDs.
	 * @param int[] $already_notified  User IDs who already received a notification for this comment (skipped).
	 */
	private function maybe_notify_comment_mention( int $post_id, int $comment_id, int $commenter_id, array $mentioned_ids, array $already_notified = array() ): void {
		if ( $commenter_id <= 0 || empty( $mentioned_ids ) ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $commenter_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $commenter_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$link_target        = compro_resolve_story_target( $post_id );
		$post_title         = $link_target['title'];
		$post_url           = $community_base_url . '/posts/' . $link_target['id'];

		foreach ( $mentioned_ids as $mentioned_user_id ) {
			$mentioned_user_id = (int) $mentioned_user_id;
			if ( $mentioned_user_id === $commenter_id || in_array( $mentioned_user_id, $already_notified, true ) ) {
				continue;
			}

			Notifications::add( array(
				'recipient_user_id' => $mentioned_user_id,
				'actor_user_id'     => $commenter_id,
				'type'              => 'mention',
				'entity_type'       => 'comment',
				'entity_id'         => $comment_id,
				/* translators: {{actor}} and {{item}} are link tokens replaced at render time */
				'title'             => __( '{{actor}} mentioned you in a comment on {{item}}', 'truecommunity' ),
				'meta_data'         => array(
					'comment_id' => $comment_id,
					'actor'      => array( 'label' => $actor_name, 'url' => $actor_url ),
					'item'       => array( 'label' => $post_title ?: __( 'a post', 'truecommunity' ), 'url' => $post_url ),
				),
			) );
		}
	}

	/**
	 * Send a reply notification to the parent comment author.
	 *
	 * @param int $post_id           ID of the post containing the comment thread.
	 * @param int $comment_id        ID of the new reply comment.
	 * @param int $parent_id         ID of the parent comment being replied to.
	 * @param int $commenter_id      ID of the user who posted the reply.
	 * @param int $recipient_id      ID of the parent comment author (recipient).
	 */
	private function maybe_notify_comment_reply( int $post_id, int $comment_id, int $parent_id, int $commenter_id, int $recipient_id ): void {
		if ( ! $recipient_id || $recipient_id === $commenter_id ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $commenter_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $commenter_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$link_target        = compro_resolve_story_target( $post_id );
		$post_title         = $link_target['title'];
		$post_url           = $community_base_url . '/posts/' . $link_target['id'];

		Notifications::add( array(
			'recipient_user_id' => $recipient_id,
			'actor_user_id'     => $commenter_id,
			'type'              => 'comment_reply',
			'entity_type'       => 'post',
			'entity_id'         => $post_id,
			/* translators: {{actor}} and {{item}} are link tokens replaced at render time */
			'title'             => __( '{{actor}} replied to your comment on {{item}}', 'truecommunity' ),
			'meta_data'         => array(
				'comment_id'        => $comment_id,
				'parent_comment_id' => $parent_id,
				'actor'             => array( 'label' => $actor_name, 'url' => $actor_url ),
				'item'              => array( 'label' => $post_title ?: __( 'a post', 'truecommunity' ), 'url' => $post_url ),
			),
		) );
	}

	/**
	 * Check if a given request has access to get a single comment.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return true|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function get_comment_permissions_check( $request ) {
		$post_id     = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;
		$view_access = Post_Access::get_instance()->check_request( $post_id );
		if ( is_wp_error( $view_access ) ) {
			return $view_access;
		}

		$comment = get_comment( isset( $request['comment_id'] ) ? absint( $request['comment_id'] ) : 0 );
		if ( ! $comment || (int) $comment->comment_post_ID !== $post_id ) {
			return $this->comment_not_found();
		}

		// Unapproved comments are only visible to their author and moderators.
		if ( '1' !== (string) $comment->comment_approved && (int) $comment->user_id !== get_current_user_id() && ! current_user_can( 'moderate_comments' ) ) {
			return $this->comment_not_found();
		}

		return true;
	}

	/**
	 * Permission helper: comment author or moderator, optionally matching the route post_id.
	 *
	 * @param WP_REST_Request $request    Full details about the request.
	 * @param bool            $match_post Whether the comment must belong to the route post_id.
	 * @return true|WP_Error
	 */
	private function check_comment_owner_access( $request, bool $match_post ) {
		$logged_in = compro_rest_logged_in_check();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		$comment = get_comment( isset( $request['comment_id'] ) ? absint( $request['comment_id'] ) : 0 );
		if ( ! $comment ) {
			return $this->comment_not_found();
		}

		if ( $match_post && (int) $comment->comment_post_ID !== ( isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0 ) ) {
			return $this->comment_not_found();
		}

		if ( (int) $comment->user_id !== get_current_user_id() && ! current_user_can( 'moderate_comments' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to manage this comment.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Error for a missing comment or one that does not belong to the route post.
	 *
	 * @return WP_Error
	 */
	private function comment_not_found() {
		return new \WP_Error(
			'rest_comment_not_found',
			__( 'Comment not found.', 'truecommunity' ),
			array( 'status' => 404 )
		);
	}
}
