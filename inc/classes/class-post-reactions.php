<?php
/**
 * Post Reactions handler.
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
 * Class Post_Reactions.
 * Handles post reactions (emoji reactions) functionality and REST API endpoints.
 */
class Post_Reactions extends WP_REST_Controller {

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
	protected $rest_base = 'post-reactions';

	/**
	 * Number of reactions per page for pagination.
	 *
	 * @var int
	 */
	protected $per_page = 2;

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		// Set default reactions per page from constant if defined
		$this->per_page = defined( 'COMPRO_STORIES_REACTIONS_PER_PAGE' ) ? \COMPRO_STORIES_REACTIONS_PER_PAGE : 2;
		$this->setup_hooks();
	}

	/**
	 * Register WordPress hooks for post reactions.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Register REST API routes
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		
		// Clean up reactions data when post is deleted
		add_action( 'before_delete_post', array( $this, 'delete_post_reaction_data' ) );
		
		// Clean up reactions data when user is deleted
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
					'callback'            => array( $this, 'create_reaction' ),
					'permission_callback' => array( $this, 'create_reaction_permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'emoji_id' => array(
							'description' => __( 'Emoji ID.', 'truecommunity' ),
							'type'        => 'string',
							'required'    => true,
							'minLength'   => 1,
							'maxLength'   => 100,
						),
						'emoji' => array(
							'description' => __( 'Emoji data object.', 'truecommunity' ),
							'type'        => 'object',
							'required'    => true,
							'properties'  => array(
								'name'       => array(
									'description' => __( 'Emoji name.', 'truecommunity' ),
									'type'        => 'string',
									'maxLength'   => 100,
								),
								'native'     => array(
									'description' => __( 'Emoji native character.', 'truecommunity' ),
									'type'        => 'string',
									'minLength'   => 1,
									'maxLength'   => 32,
								),
								'unified'    => array(
									'description' => __( 'Emoji unified code.', 'truecommunity' ),
									'type'        => 'string',
									'maxLength'   => 100,
								),
								'keywords'   => array(
									'description' => __( 'Emoji keywords array.', 'truecommunity' ),
									'type'        => 'array',
									'items'       => array(
										'type' => 'string',
									),
								),
								'shortcodes' => array(
									'description' => __( 'Emoji shortcodes.', 'truecommunity' ),
									'type'        => 'string',
									'maxLength'   => 100,
								),
							),
						),
						'type' => array(
							'description' => __( 'Object type the reaction belongs to.', 'truecommunity' ),
							'type'        => 'string',
							'enum'        => array( 'post', 'comment' ),
							'default'     => 'post',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_reactions' ),
					'permission_callback' => array( $this, 'get_reactions_permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'type' => array(
							'description' => __( 'Object type the reactions belong to.', 'truecommunity' ),
							'type'        => 'string',
							'enum'        => array( 'post', 'comment' ),
							'default'     => 'post',
						),
						'page' => array(
							'description' => __( 'Page number for pagination.', 'truecommunity' ),
							'type'        => 'integer',
							'default'     => 1,
							'minimum'     => 1,
						),
						'per_page' => array(
							'description' => __( 'Number of reactions per page.', 'truecommunity' ),
							'type'        => 'integer',
							'default'     => 20,
							'minimum'     => 1,
							'maximum'     => 100,
						),
						'user_id' => array(
							'description' => __( 'Filter reactions by user ID.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => false,
						),
						'emoji_id' => array(
							'description' => __( 'Filter reactions by emoji ID.', 'truecommunity' ),
							'type'        => 'string',
							'required'    => false,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<post_id>[\d]+)/(?P<reaction_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_reaction' ),
					'permission_callback' => array( $this, 'update_reaction_permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'reaction_id' => array(
							'description' => __( 'Unique identifier for the reaction.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'emoji_id' => array(
							'description' => __( 'Emoji ID.', 'truecommunity' ),
							'type'        => 'string',
							'required'    => true,
							'minLength'   => 1,
							'maxLength'   => 100,
						),
						'emoji' => array(
							'description' => __( 'Emoji data object.', 'truecommunity' ),
							'type'        => 'object',
							'required'    => true,
							'properties'  => array(
								'name'       => array(
									'description' => __( 'Emoji name.', 'truecommunity' ),
									'type'        => 'string',
									'maxLength'   => 100,
								),
								'native'     => array(
									'description' => __( 'Emoji native character.', 'truecommunity' ),
									'type'        => 'string',
									'minLength'   => 1,
									'maxLength'   => 32,
								),
								'unified'    => array(
									'description' => __( 'Emoji unified code.', 'truecommunity' ),
									'type'        => 'string',
									'maxLength'   => 100,
								),
								'keywords'   => array(
									'description' => __( 'Emoji keywords array.', 'truecommunity' ),
									'type'        => 'array',
									'items'       => array(
										'type' => 'string',
									),
								),
								'shortcodes' => array(
									'description' => __( 'Emoji shortcodes.', 'truecommunity' ),
									'type'        => 'string',
									'maxLength'   => 100,
								),
							),
						),
						'type' => array(
							'description' => __( 'Object type the reaction belongs to.', 'truecommunity' ),
							'type'        => 'string',
							'enum'        => array( 'post', 'comment' ),
							'default'     => 'post',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_reaction' ),
					'permission_callback' => array( $this, 'delete_reaction_permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'description' => __( 'Unique identifier for the post.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'reaction_id' => array(
							'description' => __( 'Unique identifier for the reaction.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
					),
				),
			)
		);
	}

	/**
	 * Check if a given request has access to create reaction.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function create_reaction_permissions_check( $request ) {
		return Post_Access::get_instance()->check_request( isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0, isset( $request['type'] ) ? sanitize_key( $request['type'] ) : 'post' );
	}

	/**
	 * Check if a given request has access to get reactions.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function get_reactions_permissions_check( $request ) {
		return Post_Access::get_instance()->check_request( isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0, isset( $request['type'] ) ? sanitize_key( $request['type'] ) : 'post' );
	}

	/**
	 * Permission check for PUT /post-reactions/{post_id}/{reaction_id}: only the reaction's own author may change it.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error
	 */
	public function update_reaction_permissions_check( $request ) {
		$allowed = $this->delete_reaction_permissions_check( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; single ownership lookup.
		$owner_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT user_id FROM %i WHERE id = %d',
				$wpdb->prefix . 'compro_post_reactions',
				absint( $request['reaction_id'] )
			)
		);
		if ( $owner_id !== get_current_user_id() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You can only change your own reaction.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Check if a given request has access to delete reaction.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error object otherwise.
	 */
	public function delete_reaction_permissions_check( $request ) {
		$logged_in = compro_rest_logged_in_check();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		$reaction_id = isset( $request['reaction_id'] ) ? absint( $request['reaction_id'] ) : 0;
		$current_user_id = get_current_user_id();

		global $wpdb;
		$table_name = $wpdb->prefix . 'compro_post_reactions';

		// Get reaction author
		$cache_key = compro_cache_key( 'Post_Reactions::delete_reaction_permissions_check', array( $reaction_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE id = %d",
					$table_name,
					$reaction_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$reaction = $cached;

		// The reaction must exist and belong to the route post_id.
		if ( ! $reaction || (int) $reaction->post_id !== ( isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0 ) ) {
			return new \WP_Error(
				'rest_reaction_not_found',
				__( 'Reaction not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// Allow if user is reaction author or admin
		if ( (int) $reaction->user_id !== $current_user_id && ! current_user_can( 'moderate_comments' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to manage this reaction.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Create a new reaction for a post.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function create_reaction( $request ) {
		$emoji_data = isset( $request['emoji'] ) ? $request['emoji'] : array();
		$post_id = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;
		$emoji_id = isset( $request['emoji_id'] ) ? sanitize_text_field( $request['emoji_id'] ) : '';
		$emoji_name = isset( $emoji_data['name'] ) ? sanitize_text_field( $emoji_data['name'] ) : '';
		$emoji_native = isset( $emoji_data['native'] ) ? sanitize_text_field( $emoji_data['native'] ) : '';
		$emoji_unified = isset( $emoji_data['unified'] ) ? sanitize_text_field( $emoji_data['unified'] ) : '';
		$emoji_keywords = isset( $emoji_data['keywords'] ) && is_array( $emoji_data['keywords'] ) ? array_map( 'sanitize_text_field', $emoji_data['keywords'] ) : array();
		$emoji_shortcodes = isset( $emoji_data['shortcodes'] ) ? sanitize_text_field( $emoji_data['shortcodes'] ) : '';
		$type = isset( $request['type'] ) ? sanitize_key( $request['type'] ) : 'post';

		if ( ! $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Invalid post ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		if ( empty( $emoji_id ) ) {
			return new \WP_Error(
				'rest_invalid_emoji_id',
				__( 'Emoji ID is required.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		if ( empty( $emoji_native ) ) {
			return new \WP_Error(
				'rest_invalid_emoji_native',
				__( 'Emoji native is required.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Validate type is present
		if ( empty( $type ) ) {
			return new \WP_Error(
				'rest_invalid_type',
				__( 'Reaction type is required.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_post_reactions';

		// Get user ID (0 if not logged in)
		$user_id = get_current_user_id();

		// Validate user_id is set (for logged in users, it should be > 0)
		if ( is_user_logged_in() && ! $user_id ) {
			return new \WP_Error(
				'rest_invalid_user_id',
				__( 'User ID is required.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Get IP address for storage
		$ip_address = '';

		// Check if user already reacted to this post
		$cache_key = compro_cache_key( 'Post_Reactions::create_reaction', array( $post_id, $user_id, $type ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE post_id = %d AND user_id = %d AND type = %s",
					$table_name,
					$post_id,
					$user_id,
					$type
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing_reaction = $cached;

		// Prepare emoji keywords as JSON string
		$emoji_keywords_json = ! empty( $emoji_keywords ) ? wp_json_encode( $emoji_keywords ) : null;

		if ( $existing_reaction ) {
			// Update existing reaction with new emoji
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->update(
				$table_name,
				array(
					'emoji_id'         => $emoji_id,
					'emoji_name'       => $emoji_name,
					'emoji_native'     => $emoji_native,
					'emoji_unified'    => $emoji_unified,
					'emoji_keywords'   => $emoji_keywords_json,
					'emoji_shortcodes' => $emoji_shortcodes,
				),
				array( 'id' => $existing_reaction->id ),
				array( '%s', '%s', '%s', '%s', '%s', '%s' ),
				array( '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

			$cache_key = compro_cache_key( 'Post_Reactions::create_reaction:2', array( $existing_reaction->id ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT * FROM %i WHERE id = %d",
						$table_name,
						$existing_reaction->id
					)
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$reaction = $cached;

			$formatted_reaction = $this->format_reaction( $reaction );
			$meta_data = $this->get_meta( $post_id, $type );
			unset( $meta_data['has_more'], $meta_data['last_item_id'] );

			$response = rest_ensure_response( array( 'item' => $formatted_reaction, 'meta' => $meta_data ) );
			$response->set_status( 200 );

			return $response;
		}

		// Insert new reaction
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$insert_result = $wpdb->insert(
			$table_name,
			array(
				'post_id'          => $post_id,
				'user_id'          => $user_id,
				'emoji_id'         => $emoji_id,
				'emoji_name'       => $emoji_name,
				'emoji_native'     => $emoji_native,
				'emoji_unified'    => $emoji_unified,
				'emoji_keywords'   => $emoji_keywords_json,
				'emoji_shortcodes' => $emoji_shortcodes,
				'type'             => $type,
				'ip_address'       => $ip_address,
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( false === $insert_result ) {
			// Get the last database error for better debugging
			$error_message = __( 'Failed to create reaction.', 'truecommunity' );
			if ( ! empty( $wpdb->last_error ) ) {
				// Check if it's a duplicate entry error
				if ( strpos( $wpdb->last_error, 'Duplicate entry' ) !== false ) {
					$error_message = __( 'You have already reacted to this post with this emoji.', 'truecommunity' );
				}
			}

			return new \WP_Error(
				'rest_reaction_create_failed',
				$error_message,
				array( 'status' => 500 )
			);
		}

		$reaction_id = $wpdb->insert_id;

		// Get the created reaction
		$cache_key = compro_cache_key( 'Post_Reactions::create_reaction:3', array( $reaction_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE id = %d",
					$table_name,
					$reaction_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$reaction = $cached;

		$this->maybe_notify_reaction( $post_id, $type, $user_id, $emoji_id, $emoji_native );
		$this->log_reaction_created( $post_id, $user_id, $type, $emoji_native, $emoji_id );

		$formatted_reaction = $this->format_reaction( $reaction );
		$meta_data = $this->get_meta( $post_id, $type );

		if ( isset( $meta_data['has_more'] ) ) {
			unset( $meta_data['has_more'] );
		}

		if ( isset( $meta_data['last_item_id'] ) ) {
			unset( $meta_data['last_item_id'] );
		}

		$response_data = array(
			'item' => $formatted_reaction,
			'meta' => $meta_data,
		);

		$response = rest_ensure_response( $response_data );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * Get reactions for a post.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_reactions( $request ) {
		$post_id = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;
		$type = isset( $request['type'] ) ? sanitize_key( $request['type'] ) : 'post';
		$last_item_id = isset( $request['last_item_id'] ) ? absint( $request['last_item_id'] ) : 0;
		$per_page = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : $this->per_page;
		$user_id = isset( $request['user_id'] ) ? absint( $request['user_id'] ) : 0;
		$emoji_id = isset( $request['emoji_id'] ) ? sanitize_text_field( $request['emoji_id'] ) : '';

		// If user_id is provided, fetch reactions for that specific user
		if ( $user_id > 0 ) {
			$response_data = $this->fetch_reactions_by_user( $post_id, $type, $user_id, $per_page );
		} elseif ( '' !== $emoji_id ) {
			$response_data = $this->fetch_reactions_by_emoji( $post_id, $type, $emoji_id, $per_page );
		} else {
			$response_data = $this->fetch_reactions_data( $post_id, $type, $last_item_id, $per_page );
		}

		$response = rest_ensure_response( $response_data );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Fetch every reaction for one emoji, so an emoji tab is not limited to the loaded page.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $type     Reaction type filter.
	 * @param string $emoji_id Emoji identifier.
	 * @param int    $per_page Number of reactions to return.
	 * @return array Response data with items and meta.
	 */
	public function fetch_reactions_by_emoji( $post_id, $type, $emoji_id, $per_page = null ) {
		if ( null === $per_page ) {
			$per_page = $this->per_page;
		}

		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_post_reactions';

		$cache_key = compro_cache_key( 'Post_Reactions::fetch_reactions_by_emoji', array( $post_id, $type, $emoji_id, $per_page ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE post_id = %d AND type = %s AND emoji_id = %s ORDER BY id DESC LIMIT %d',
					$table_name,
					$post_id,
					$type,
					$emoji_id,
					$per_page
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}

		$reactions      = compro_cache_copy( $cached );
		$reactions_data = array();

		foreach ( $reactions as $reaction ) {
			$reactions_data[] = $this->format_reaction( $reaction );
		}

		$meta             = $this->get_meta( $post_id, $type );
		$meta['has_more'] = false;

		return array(
			'items' => $reactions_data,
			'meta'  => $meta,
		);
	}

	/**
	 * Fetch reactions data from database with ID-based filtering.
	 *
	 * @param int    $post_id        Post ID.
	 * @param string $type           Reaction type filter.
	 * @param int    $last_item_id Optional. Filter reactions with ID less than this.
	 * @param int    $per_page       Number of reactions per page.
	 * @return array Response data with reactions grouped by user_id, total, total_pages, page, and per_page.
	 */
	public function fetch_reactions_data( $post_id, $type, $last_item_id = 0, $per_page = null ) {
		if ( null === $per_page ) {
			$per_page = $this->per_page;
		}
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_post_reactions';

		// Get paginated user_ids (distinct users) with ID, filtered by last_item_id
		$user_results = $this->build_query( $post_id, $type, $last_item_id, $per_page );
		// Extract user_ids and store user reaction objects
		$user_ids = array();
		$user_reactions = array();
		foreach ( $user_results as $user_result ) {
			$user_ids[] = (int) $user_result->user_id;
			$user_reactions[ (int) $user_result->user_id ] = $user_result;
		}

		// If no users found, return empty structure
		if ( empty( $user_ids ) ) {
			// Get meta data
			$meta = $this->get_meta( $post_id, $type, $last_item_id );
			
			return array(
				'reactions'   => array(),
				'meta'        => $meta,
			);
		}

		// Get all reactions for these user_ids with ID filter
		$user_ids_int = array_map( 'intval', $user_ids );

		$cache_key = compro_cache_key( 'Post_Reactions::fetch_reactions_data', array( $post_id, $type, $user_ids_int ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE post_id = %d AND type = %s AND user_id IN (' . implode( ',', array_fill( 0, count( $user_ids_int ), '%d' ) ) . ') ORDER BY id DESC',
					array_merge( array( $table_name, $post_id, $type ), $user_ids_int )
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$reactions = compro_cache_copy( $cached );

		$reactions_data = array();

		foreach ( $reactions as $reaction ) {
			// Format and add reaction
			$formatted_reaction = $this->format_reaction( $reaction );
			$reactions_data[] = $formatted_reaction;
		}

		// Get meta data
		$meta = $this->get_meta( $post_id, $type, $last_item_id );

		$response_data = array(
			'items'	=> $reactions_data,
			'meta'	=> $meta,
		);

		return $response_data;
	}

	/**
	 * Fetch paginated reaction rows (id, user_id, created_at), filtered by last_item_id.
	 *
	 * @param int    $post_id      Post ID.
	 * @param string $type         Reaction type filter.
	 * @param int    $last_item_id Optional. Filter reactions with ID less than this.
	 * @param int    $per_page     Number of reactions per page.
	 * @param string $order        Optional. 'ASC' or 'DESC'.
	 * @return array Reaction rows.
	 */
	private function build_query( $post_id, $type, $last_item_id = 0, $per_page = null, $order = 'DESC' ) {
		if ( null === $per_page ) {
			$per_page = $this->per_page;
		}
		global $wpdb;
		$table_name   = $wpdb->prefix . 'compro_post_reactions';
		$last_item_id = max( 0, (int) $last_item_id );

		if ( 'ASC' === strtoupper( $order ) ) {
			$cache_key = compro_cache_key( 'Post_Reactions::build_query', array( $post_id, $type, $last_item_id, $per_page ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT id, user_id, created_at FROM %i WHERE post_id = %d AND type = %s AND ( %d = 0 OR id < %d ) ORDER BY id ASC LIMIT %d',
						$table_name,
						$post_id,
						$type,
						$last_item_id,
						$last_item_id,
						$per_page
					)
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			return (array) compro_cache_copy( $cached );
		}

		$cache_key = compro_cache_key( 'Post_Reactions::build_query:2', array( $post_id, $type, $last_item_id, $per_page ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, user_id, created_at FROM %i WHERE post_id = %d AND type = %s AND ( %d = 0 OR id < %d ) ORDER BY id DESC LIMIT %d',
					$table_name,
					$post_id,
					$type,
					$last_item_id,
					$last_item_id,
					$per_page
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return (array) compro_cache_copy( $cached );
	}

	/**
	 * Fetch reactions data for a specific user from database with pagination.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $type     Reaction type filter.
	 * @param int    $user_id  User ID to filter by.
	 * @param int    $page     Page number.
	 * @param int    $per_page Number of reactions per page.
	 * @return array Response data with reactions as flat array, total, total_pages, page, and per_page.
	 */
	public function fetch_reactions_by_user( $post_id, $type, $user_id, $per_page = null ) {
		if ( null === $per_page ) {
			$per_page = $this->per_page;
		}
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_post_reactions';

		$cache_key = compro_cache_key( 'Post_Reactions::fetch_reactions_by_user', array( $post_id, $type ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE post_id = %d AND type = %s",
					$table_name,
					$post_id,
					$type
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$total = $cached;

		$cache_key = compro_cache_key( 'Post_Reactions::fetch_reactions_by_user:2', array( $post_id, $type, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE post_id = %d AND type = %s AND user_id = %d ORDER BY created_at DESC",
					$table_name,
					$post_id,
					$type,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$reactions = compro_cache_copy( $cached );

		$formatted_reactions = array();
		if ( $reactions ) {
			foreach ( $reactions as $reaction ) {
				$formatted_reactions[] = $this->format_reaction( $reaction );
			}
		}

		$response_data = array(
			'items'	=> $formatted_reactions,
			'meta'	=> array(
				'totalItems' => (int) $total,
			),
		);

		return $response_data;
	}

	/**
	 * Update an existing reaction's emoji.
	 *
	 * Lets a user switch their reaction (e.g. 👍 → ❤️) in place without
	 * deleting and re-creating it, so the reaction id and notifications stay stable.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function update_reaction( $request ) {
		$reaction_id      = isset( $request['reaction_id'] ) ? absint( $request['reaction_id'] ) : 0;
		$post_id          = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;
		$emoji_id         = isset( $request['emoji_id'] ) ? sanitize_text_field( $request['emoji_id'] ) : '';
		$emoji_data       = isset( $request['emoji'] ) ? $request['emoji'] : array();
		$emoji_name       = isset( $emoji_data['name'] ) ? sanitize_text_field( $emoji_data['name'] ) : '';
		$emoji_native     = isset( $emoji_data['native'] ) ? sanitize_text_field( $emoji_data['native'] ) : '';
		$emoji_unified    = isset( $emoji_data['unified'] ) ? sanitize_text_field( $emoji_data['unified'] ) : '';
		$emoji_keywords   = isset( $emoji_data['keywords'] ) && is_array( $emoji_data['keywords'] ) ? array_map( 'sanitize_text_field', $emoji_data['keywords'] ) : array();
		$emoji_shortcodes = isset( $emoji_data['shortcodes'] ) ? sanitize_text_field( $emoji_data['shortcodes'] ) : '';

		if ( ! $reaction_id ) {
			return new \WP_Error(
				'rest_invalid_reaction_id',
				__( 'Invalid reaction ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		if ( empty( $emoji_id ) ) {
			return new \WP_Error(
				'rest_invalid_emoji_id',
				__( 'Emoji ID is required.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		if ( empty( $emoji_native ) ) {
			return new \WP_Error(
				'rest_invalid_emoji_native',
				__( 'Emoji native is required.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_post_reactions';

		// Verify the reaction exists.
		$cache_key = compro_cache_key( 'Post_Reactions::update_reaction', array( $reaction_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE id = %d",
					$table_name,
					$reaction_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$reaction = $cached;

		if ( ! $reaction ) {
			return new \WP_Error(
				'rest_reaction_not_found',
				__( 'Reaction not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// Verify post_id matches if provided.
		if ( $post_id > 0 && $reaction->post_id != $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Reaction does not belong to the specified post.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$emoji_keywords_json = ! empty( $emoji_keywords ) ? wp_json_encode( $emoji_keywords ) : null;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$updated = $wpdb->update(
			$table_name,
			array(
				'emoji_id'         => $emoji_id,
				'emoji_name'       => $emoji_name,
				'emoji_native'     => $emoji_native,
				'emoji_unified'    => $emoji_unified,
				'emoji_keywords'   => $emoji_keywords_json,
				'emoji_shortcodes' => $emoji_shortcodes,
			),
			array( 'id' => $reaction_id ),
			array( '%s', '%s', '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( false === $updated ) {
			return new \WP_Error(
				'rest_reaction_update_failed',
				__( 'Failed to update reaction.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		// Get the updated reaction.
		$cache_key = compro_cache_key( 'Post_Reactions::update_reaction:2', array( $reaction_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE id = %d",
					$table_name,
					$reaction_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$reaction = $cached;

		$type = isset( $reaction->type ) ? $reaction->type : 'post';

		$formatted_reaction = $this->format_reaction( $reaction );
		$meta_data          = $this->get_meta( (int) $reaction->post_id, $type );

		if ( isset( $meta_data['has_more'] ) ) {
			unset( $meta_data['has_more'] );
		}

		if ( isset( $meta_data['last_item_id'] ) ) {
			unset( $meta_data['last_item_id'] );
		}

		$response_data = array(
			'item' => $formatted_reaction,
			'meta' => $meta_data,
		);

		$response = rest_ensure_response( $response_data );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Delete a reaction.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function delete_reaction( $request ) {
		$reaction_id = isset( $request['reaction_id'] ) ? absint( $request['reaction_id'] ) : 0;
		$post_id = isset( $request['post_id'] ) ? absint( $request['post_id'] ) : 0;

		if ( ! $reaction_id ) {
			return new \WP_Error(
				'rest_invalid_reaction_id',
				__( 'Invalid reaction ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_post_reactions';

		// Verify the reaction exists
		$cache_key = compro_cache_key( 'Post_Reactions::delete_reaction', array( $reaction_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE id = %d",
					$table_name,
					$reaction_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$reaction = $cached;

		if ( ! $reaction ) {
			return new \WP_Error(
				'rest_reaction_not_found',
				__( 'Reaction not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// Verify post_id matches if provided
		if ( $post_id > 0 && $reaction->post_id != $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Reaction does not belong to the specified post.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Store user_id and post_id before deletion
		$reaction_user_id = (int) $reaction->user_id;
		$reaction_post_id = (int) $reaction->post_id;
		$reaction_type = isset( $reaction->type ) ? $reaction->type : 'post';

		// Delete reaction
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$deleted = $wpdb->delete(
			$table_name,
			array( 'id' => $reaction_id ),
			array( '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( false === $deleted ) {
			return new \WP_Error(
				'rest_delete_failed',
				__( 'Failed to delete reaction.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		$this->log_reaction_deleted( $reaction, get_current_user_id() );

		$final_post_id = $post_id > 0 ? $post_id : $reaction_post_id;

		$meta = $this->get_meta( $final_post_id, $reaction_type );
		unset( $meta['has_more'] );

		$response_data = array(
			'meta' => $meta,
		);

		$response = rest_ensure_response( $response_data );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Log a reaction creation.
	 *
	 * @param int    $post_id      Post or comment ID.
	 * @param int    $user_id      ID of the user who reacted.
	 * @param string $type         Entity type ('post' or 'comment').
	 * @param string $emoji_native Native emoji character.
	 * @param string $emoji_id     Emoji identifier.
	 */
	private function log_reaction_created( int $post_id, int $user_id, string $type, string $emoji_native, string $emoji_id ): void {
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

		Activity_Logs::log( array(
			'user_id'         => $target_user_id ?: $user_id,
			'actor_id'        => $user_id,
			'module_type'     => 'reaction',
			'activity_type'   => 'reaction_created',
			'activity_action' => 'created',
			'target_type'     => $type,
			'target_id'       => $post_id,
			/* translators: {{actor}}, {{emoji}}, {{item}} are link tokens replaced at render time */
			'message'         => __( '{{actor}} reacted {{emoji}} to {{item}}', 'truecommunity' ),
			'visibility'      => 'public',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Activity log column name, not a meta query.
			'meta_value'      => array(
				'actor'        => array( 'label' => $actor_name, 'url' => $actor_url ),
				'emoji'        => array( 'label' => $emoji_native ),
				'target'       => array( 'label' => $target_label, 'url' => $target_url ),
				'emoji_id'     => $emoji_id,
				'emoji_native' => $emoji_native,
			),
		) );
	}

	/**
	 * Log a reaction deletion.
	 *
	 * @param object $reaction DB row of the deleted reaction.
	 * @param int    $actor_id ID of the user who removed the reaction.
	 */
	private function log_reaction_deleted( object $reaction, int $actor_id ): void {
		if ( $actor_id <= 0 ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $actor_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $actor_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$post_id            = (int) $reaction->post_id;
		$type               = isset( $reaction->type ) ? $reaction->type : 'post';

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

		Activity_Logs::log( array(
			'user_id'         => $target_user_id ?: $actor_id,
			'actor_id'        => $actor_id,
			'module_type'     => 'reaction',
			'activity_type'   => 'reaction_deleted',
			'activity_action' => 'deleted',
			'target_type'     => $type,
			'target_id'       => $post_id,
			/* translators: {{actor}}, {{emoji}}, {{item}} are link tokens replaced at render time */
			'message'         => __( '{{actor}} removed reaction {{emoji}} from {{item}}', 'truecommunity' ),
			'visibility'      => 'private',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Activity log column name, not a meta query.
			'meta_value'      => array(
				'actor'        => array( 'label' => $actor_name, 'url' => $actor_url ),
				'emoji'        => array( 'label' => $reaction->emoji_native ),
				'target'       => array( 'label' => $target_label, 'url' => $target_url ),
				'emoji_id'     => $reaction->emoji_id,
				'emoji_native' => $reaction->emoji_native,
			),
		) );
	}

	/**
	 * Send a reaction notification to the post author, if applicable.
	 *
	 * @param int    $post_id      Post ID.
	 * @param string $type         Entity type ('post', etc.).
	 * @param int    $user_id      ID of the user who reacted.
	 * @param string $emoji_id     Emoji identifier.
	 * @param string $emoji_native Native emoji character.
	 */
	private function maybe_notify_reaction( int $post_id, string $type, int $user_id, string $emoji_id, string $emoji_native ): void {
		if ( $user_id <= 0 ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;

		if ( 'comment' === $type ) {
			$comment        = get_comment( $post_id );
			$post_author_id = $comment ? (int) $comment->user_id : 0;
			$entity_url     = $comment ? $community_base_url . '/posts/' . (int) $comment->comment_post_ID : '';
			$entity_label   = __( 'comment', 'truecommunity' );
		} else {
			$post_author_id = (int) get_post_field( 'post_author', $post_id );
			$entity_url     = $community_base_url . '/posts/' . compro_resolve_story_target( $post_id )['id'];
			$entity_label   = __( 'post', 'truecommunity' );
		}

		if ( ! $post_author_id || $post_author_id === $user_id ) {
			return;
		}

		$actor_name     = get_the_author_meta( 'display_name', $user_id );
		$actor_username = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $user_id );
		$actor_url      = $community_base_url . '/u/' . $actor_username;

		Notifications::add( array(
			'recipient_user_id' => $post_author_id,
			'actor_user_id'     => $user_id,
			'type'              => 'reaction',
			'entity_type'       => $type,
			'entity_id'         => $post_id,
			/* translators: {{actor}} and {{emoji}} and {{item}} are tokens replaced at render time */
			'title'             => __( '{{actor}} reacted {{emoji}} to your {{item}}', 'truecommunity' ),
			'meta_data'         => array(
				'actor'        => array( 'label' => $actor_name, 'url' => $actor_url ),
				'emoji'        => array( 'label' => $emoji_native ),
				'item'         => array( 'label' => $entity_label, 'url' => $entity_url ),
				'emoji_id'     => $emoji_id,
				'emoji_native' => $emoji_native,
			),
		) );
	}

	/**
	 * Format reaction data for API response.
	 *
	 * @param object $reaction Reaction object from database.
	 * @return array Formatted reaction data.
	 */
	private function format_reaction( $reaction ) {
		$user_id = $reaction->user_id;

		// Parse emoji keywords from JSON
		$emoji_keywords = ! empty( $reaction->emoji_keywords ) ? json_decode( $reaction->emoji_keywords, true ) : array();
		if ( ! is_array( $emoji_keywords ) ) {
			$emoji_keywords = array();
		}

		$data = array(
			'id'            => (int) $reaction->id,
			'post_id'       => (int) $reaction->post_id,
			'user_id'       => (int) $user_id,
			'user_info'     => $this->format_user_info( $user_id, $reaction ),
			'emoji'         => array(
				'id'         => $reaction->emoji_id,
				'name'       => $reaction->emoji_name,
				'native'     => $reaction->emoji_native,
				'unified'    => $reaction->emoji_unified,
				'keywords'   => $emoji_keywords,
				'shortcodes' => $reaction->emoji_shortcodes,
			),
			'type'          => $reaction->type,
			'created_at'   => $reaction->created_at,
			'updated_at'   => $reaction->updated_at,
		);

		return $data;
	}

	/**
	 * Create demo reaction data.
	 *
	 * @param int $post_id Post ID to create demo reaction for.
	 * @return int|false Reaction ID on success, false on failure.
	 */
	public function create_demo_reaction( int $post_id ) {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_post_reactions';

		// Demo emoji data
		$demo_emoji = array(
			'id'         => 'sweat_smile',
			'name'       => 'Grinning Face with Sweat',
			'native'     => '😅',
			'unified'    => '1f605',
			'keywords'   => array( 'smile', 'hot', 'happy', 'laugh', 'relief' ),
			'shortcodes' => ':sweat_smile:',
		);

		// Get user ID (0 if not logged in)
		$user_id = get_current_user_id();

		// Get IP address for storage
		$ip_address = '';

		// Prepare emoji keywords as JSON string
		$emoji_keywords_json = wp_json_encode( $demo_emoji['keywords'] );

		// Insert demo reaction
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$insert_result = $wpdb->insert(
			$table_name,
			array(
				'post_id'          => $post_id,
				'user_id'          => $user_id,
				'emoji_id'         => $demo_emoji['id'],
				'emoji_name'       => $demo_emoji['name'],
				'emoji_native'     => $demo_emoji['native'],
				'emoji_unified'    => $demo_emoji['unified'],
				'emoji_keywords'   => $emoji_keywords_json,
				'emoji_shortcodes' => $demo_emoji['shortcodes'],
				'type'             => 'emoji',
				'ip_address'       => $ip_address,
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( false === $insert_result ) {
			return false;
		}

		return $wpdb->insert_id;
	}

	/**
	 * Delete reaction data when a post is deleted.
	 *
	 * @param int $post_id Post ID being deleted.
	 * @return void
	 */
	public function delete_post_reaction_data( int $post_id ): void {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_post_reactions';

		// Delete all reactions for this post
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete(
			$table_name,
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

		$table_name = $wpdb->prefix . 'compro_post_reactions';

		// Delete all reactions for this user
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete(
			$table_name,
			array( 'user_id' => $user_id ),
			array( '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

	/**
	 * Get total reaction count for a post.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $type    Reaction type (default: 'post').
	 * @return int Total number of reactions.
	 */
	public function get_total_reaction_count( int $post_id, string $type ): int {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_post_reactions';

		$cache_key = compro_cache_key( 'Post_Reactions::get_total_reaction_count', array( $post_id, $type ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE post_id = %d AND type = %s",
					$table_name,
					$post_id,
					$type
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$total = $cached;

		return (int) $total;
	}

	/**
	 * Get reaction counts grouped by emoji_id for a post.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $type    Reaction type (default: 'post').
	 * @return array Associative array of emoji_id => count.
	 */
	public function get_reaction_counts( int $post_id, string $type = 'post' ): array {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_post_reactions';

		$cache_key = compro_cache_key( 'Post_Reactions::get_reaction_counts', array( $post_id, $type ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT emoji_id, emoji_native, emoji_name, emoji_unified, COUNT(*) AS count
					FROM %i
					WHERE post_id = %d AND type = %s
					GROUP BY emoji_id, emoji_native, emoji_name, emoji_unified
					HAVING count > 0
					ORDER BY count DESC",
					$table_name,
					$post_id,
					$type
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$results = compro_cache_copy( $cached );

		if ( empty( $results ) ) {
			return array();
		}

		$counts = array();
		foreach ( $results as $row ) {
			$counts[] = array(
				'count'         => (int) $row->count,
				'emoji_id'      => $row->emoji_id,
				'emoji_native'  => $row->emoji_native,
				'emoji_name'    => $row->emoji_name,
				'emoji_unified' => $row->emoji_unified,
			);
		}

		return $counts;
	}

	/**
	 * Get reaction count for a specific user on a post.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID.
	 * @param string $type Reaction type (default: 'post').
	 * @return int Number of reactions by this user on this post.
	 */
	public function get_user_reaction_count( int $post_id, int $user_id, string $type = 'post' ): int {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_post_reactions';

		// Get count of reactions for this user on this post
		$cache_key = compro_cache_key( 'Post_Reactions::get_user_reaction_count', array( $post_id, $user_id, $type ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE post_id = %d AND user_id = %d AND type = %s",
					$table_name,
					$post_id,
					$user_id,
					$type
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$count = $cached;

		return (int) $count;
	}

	/**
	 * Get total distinct users count for a post.
	 *
	 * @param int $post_id Post ID.
	 * @param string $type Reaction type (default: 'post').
	 * @return int Total number of distinct users who reacted.
	 */
	public function get_total_distinct_users( int $post_id, string $type = 'post' ): int {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_post_reactions';

		// Get total distinct user count
		$cache_key = compro_cache_key( 'Post_Reactions::get_total_distinct_users', array( $post_id, $type ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT user_id) FROM %i WHERE post_id = %d AND type = %s",
					$table_name,
					$post_id,
					$type
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$total_users = $cached;

		return (int) $total_users;
	}

	/**
	 * Format user information into a standardized array.
	 *
	 * @param int    $user_id       User ID.
	 * @param object $user_reaction Optional. User reaction object with created_at.
	 * @return array User information array.
	 */
	public function format_user_info( int $user_id, $user_reaction = null ): array {
		if ( $user_id > 0 ) {
			$user = get_userdata( $user_id );
			if ( $user ) {
				$display_name = $user->display_name;
				$user_info = array(
					'id'           => $user_id,
					'name'         => $display_name,
					'displayName'  => $display_name,
					'display_name' => $display_name,
					'avatar_url'   => get_avatar_url( $user_id, array( 'size' => 48 ) ),
					'avatar_urls'  => array(
						'24' => get_avatar_url( $user_id, array( 'size' => 24 ) ),
						'48' => get_avatar_url( $user_id, array( 'size' => 48 ) ),
						'96' => get_avatar_url( $user_id, array( 'size' => 96 ) ),
					),
					'user_email'   => compro_current_user_can_see_email( (int) $user->ID ) ? $user->user_email : '',
					'user_url'     => $user->user_url,
					'description'  => get_user_meta( $user_id, 'description', true ),
					'friend'       => Members::get_instance()->get_friendship_data( $user_id ),
				);

				// Add created_at if user_reaction object is provided
				if ( ! empty( $user_reaction ) && isset( $user_reaction->created_at ) ) {
					$user_info['created_at'] = $user_reaction->created_at;
				}
				
				return $user_info;
			}
		}
		
		return array();
	}

	/**
	 * Get current user's emojis for a post.
	 *
	 * @param int $post_id Post ID.
	 * @param string $type Reaction type (default: 'post').
	 * @return array Array of formatted reaction objects.
	 */
	public function get_current_user_emojis( int $post_id, string $type = 'post' ): array {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_post_reactions';
		$current_user_id = get_current_user_id();

		// If user is not logged in, return empty array
		if ( ! $current_user_id ) {
			return array();
		}

		// Get all reactions for current user on this post with specified type
		$cache_key = compro_cache_key( 'Post_Reactions::get_current_user_emojis', array( $post_id, $current_user_id, $type ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i
					WHERE post_id = %d AND user_id = %d AND type = %s
					ORDER BY created_at DESC",
					$table_name,
					$post_id,
					$current_user_id,
					$type
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$reactions = compro_cache_copy( $cached );

		// Format all reactions
		$formatted_reactions = array();
		$latest_reaction = null;
		
		if ( $reactions ) {
			foreach ( $reactions as $reaction ) {
				$formatted_reaction = $this->format_reaction( $reaction );
				$formatted_reactions[] = $formatted_reaction;
			}
		}

		return $formatted_reactions;
	}

	/**
	 * Get latest emoji data for a post from database with users.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $type    Reaction type (default: 'post').
	 * @param int    $count   Number of emojis to fetch (default: 3).
	 * @return array Array of latest emoji data objects with users.
	 */
	public function get_latest_emojis( int $post_id, string $type = 'post', int $count = 3 ): array {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_post_reactions';

		// Get distinct latest emojis ordered by created_at DESC
		$cache_key = compro_cache_key( 'Post_Reactions::get_latest_emojis', array( $post_id, $type, $count ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT *
					FROM %i
					WHERE post_id = %d AND type = %s
					ORDER BY created_at DESC
					LIMIT %d",
					$table_name,
					$post_id,
					$type,
					$count
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$emoji_data = compro_cache_copy( $cached );

		// Format reactions
		$formatted_reactions = array();

		if ( $emoji_data ) {
			foreach ( $emoji_data as $reaction ) {
				if ( ! empty( $reaction->emoji_native ) ) {
					$formatted_reaction = $this->format_reaction( $reaction );
					$formatted_reactions[] = $formatted_reaction;
				}
			}
		}

		// If no reactions found, return empty array
		if ( empty( $formatted_reactions ) ) {
			return array();
		}

		// Return reactions and users as separate arrays
		return  $formatted_reactions;
	}


	/**
	 * Get meta information including total_items and total_pages.
	 *
	 * @param int    $post_id        Post ID.
	 * @param string $type           Reaction type (default: 'post').
	 * @param int    $per_page       Number of reactions per page (default: null, uses class property).
	 * @param int    $last_item_id Optional. Filter reactions with ID less than this to calculate has_more.
	 * @return array Array containing total_items, total_pages, current_user_reaction_count, and has_more.
	 */
	public function get_meta( int $post_id, string $type = 'post', $last_item_id = null ): array {
		$per_page = $this->per_page;
		$total_items = $this->get_total_reaction_count( $post_id, $type );

		// Get total distinct users count for pagination
		$total_users = $this->get_total_distinct_users( $post_id, $type );

		// Calculate has_more based on last_item_id
		$has_more = false;

		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			// Check if there are more distinct users with ID less than last_item_id
			// We fetch per_page + 1 to see if there are more users available
			$check_users = $this->build_query( $post_id, $type, $last_item_id, $per_page + 1 );

			// If we got more than per_page users, there are more available
			$has_more = count( $check_users ) > $per_page;

			// If has_more is true, get the last reaction id from the current page
			if ( $has_more && ! empty( $check_users ) && count( $check_users ) > $per_page ) {
				// The per_page-th item (index per_page - 1) is the last reaction id of the current page
				$last_item_id = isset( $check_users[ $per_page - 1 ]->id ) ? (int) $check_users[ $per_page - 1 ]->id : null;
			}
		} else {
			// If last_item_id is empty, check if total distinct users are more than per_page
			$has_more = $total_users > $per_page;
			
			// If has_more is true, fetch the current page to get the last reaction id
			if ( $has_more ) {
				$check_users = $this->build_query( $post_id, $type, 0, $per_page );

				if ( ! empty( $check_users ) ) {
					// Get the last reaction id from the current page (last item in array)
					$last_user = end( $check_users );
					$last_item_id = isset( $last_user->id ) ? (int) $last_user->id : null;
				}
			}
		}

		// Get current user's reaction count
		$current_user_id = get_current_user_id();
		$current_user_reaction_count = 0;
		if ( $current_user_id > 0 ) {
			$current_user_reaction_count = $this->get_user_reaction_count( $post_id, $current_user_id, $type );
		}

		$return_array = array(
			'totalItems' => $total_items,
			'has_more' => $has_more,
			'currentUserReactions' => $this->get_current_user_emojis( $post_id, $type ),
			'latestReactions' => $this->get_latest_emojis( $post_id, $type ),
			'reaction_count' => $this->get_reaction_counts( $post_id, $type ),
		);
		
		// Include last_item_id if has_more is true
		if ( $has_more && ! empty( $last_item_id ) ) {
			$return_array['last_item_id'] = $last_item_id;
		}

		return $return_array;
	}

	/**
	 * Batch-load the data get_meta() reads for many posts or comments.
	 *
	 * Fills the same cache keys the single-item queries use, so a list response
	 * runs a few queries in total instead of several per item.
	 *
	 * @param int[]  $post_ids Post or comment IDs.
	 * @param string $type     'post' or 'comment'.
	 * @return void
	 */
	public function prime_meta( array $post_ids, string $type = 'post' ): void {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_post_reactions';
		$user_id    = get_current_user_id();
		$latest     = 3;

		$type_parts = function ( $id ) use ( $type ) {
			return array( $id, $type );
		};
		$user_parts = function ( $id ) use ( $user_id, $type ) {
			return array( $id, $user_id, $type );
		};

		$ids = compro_cache_missing_ids( 'Post_Reactions::get_total_reaction_count', $post_ids, $type_parts );
		if ( empty( $ids ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; results are stored in the object cache by compro_cache_prime().
		$totals = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT post_id, COUNT(*) AS total, COUNT(DISTINCT user_id) AS users FROM %i WHERE type = %s AND post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY post_id',
				array_merge( array( $table_name, $type ), $ids )
			)
		);
		$total_values = array();
		$user_values  = array();
		foreach ( (array) $totals as $row ) {
			$total_values[ (int) $row->post_id ] = $row->total;
			$user_values[ (int) $row->post_id ]  = $row->users;
		}
		compro_cache_prime( 'Post_Reactions::get_total_reaction_count', $ids, $total_values, $type_parts, '0' );
		compro_cache_prime( 'Post_Reactions::get_total_distinct_users', $ids, $user_values, $type_parts, '0' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; results are stored in the object cache by compro_cache_prime().
		$emoji_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT post_id, emoji_id, emoji_native, emoji_name, emoji_unified, COUNT(*) AS count
				FROM %i
				WHERE type = %s AND post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')
				GROUP BY post_id, emoji_id, emoji_native, emoji_name, emoji_unified
				HAVING count > 0
				ORDER BY count DESC',
				array_merge( array( $table_name, $type ), $ids )
			)
		);
		$values = array();
		foreach ( (array) $emoji_rows as $row ) {
			$post_id = (int) $row->post_id;
			unset( $row->post_id );
			$values[ $post_id ][] = $row;
		}
		compro_cache_prime( 'Post_Reactions::get_reaction_counts', $ids, $values, $type_parts, array() );

		$values = compro_cache_top_rows_per_post(
			function ( $id ) use ( $wpdb, $table_name, $type, $latest ) {
				return $wpdb->prepare(
					'SELECT * FROM %i WHERE post_id = %d AND type = %s ORDER BY created_at DESC LIMIT %d',
					$table_name,
					$id,
					$type,
					$latest
				);
			},
			$ids
		);
		compro_cache_prime(
			'Post_Reactions::get_latest_emojis',
			$ids,
			$values,
			function ( $id ) use ( $type, $latest ) {
				return array( $id, $type, $latest );
			},
			array()
		);

		$reactor_ids = array();
		foreach ( $values as $rows ) {
			$reactor_ids = array_merge( $reactor_ids, wp_list_pluck( $rows, 'user_id' ) );
		}
		if ( $reactor_ids ) {
			cache_users( array_unique( array_map( 'intval', $reactor_ids ) ) );
		}

		// Logged-out visitors never read the per-user keys.
		if ( ! $user_id ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; results are stored in the object cache by compro_cache_prime().
		$mine = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE user_id = %d AND type = %s AND post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY created_at DESC',
				array_merge( array( $table_name, $user_id, $type ), $ids )
			)
		);
		$values = array();
		foreach ( (array) $mine as $row ) {
			$values[ (int) $row->post_id ][] = $row;
		}
		$counts = array_map(
			function ( $rows ) {
				return (string) count( $rows );
			},
			$values
		);
		compro_cache_prime( 'Post_Reactions::get_current_user_emojis', $ids, $values, $user_parts, array() );
		compro_cache_prime( 'Post_Reactions::get_user_reaction_count', $ids, $counts, $user_parts, '0' );
	}
}
