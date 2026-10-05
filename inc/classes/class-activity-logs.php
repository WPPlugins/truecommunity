<?php
/**
 * Activity Logs handler.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use WP_REST_Controller;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Activity_Logs.
 * Handles write and read operations for compro_activity_logs table and REST API endpoints.
 */
class Activity_Logs extends WP_REST_Controller {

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
	protected $rest_base = 'activity-logs';

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST API routes.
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
					'callback'            => array( $this, 'get_logs' ),
					'permission_callback' => array( $this, 'get_logs_permissions_check' ),
					'args'                => array(
						'per_page'      => array(
							'type'    => 'integer',
							'default' => 20,
							'minimum' => 1,
							'maximum' => 100,
						),
						'last_item_id'  => array(
							'type'    => 'integer',
							'default' => 0,
							'minimum' => 0,
						),
						'user_id'       => array(
							'type'    => 'integer',
							'default' => 0,
						),
						'actor_id'      => array(
							'type'    => 'integer',
							'default' => 0,
						),
						'module_type'   => array(
							'type' => 'string',
						),
						'activity_type' => array(
							'type' => 'string',
						),
						'target_type'   => array(
							'type' => 'string',
						),
						'target_id'     => array(
							'type'    => 'integer',
							'default' => 0,
						),
						'visibility'    => array(
							'type' => 'string',
							'enum' => array( 'public', 'friends', 'private' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/feed',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_feed' ),
					'permission_callback' => array( $this, 'get_feed_permissions_check' ),
					'args'                => array(
						'per_page'     => array(
							'type'    => 'integer',
							'default' => 20,
							'minimum' => 1,
							'maximum' => 100,
						),
						'last_item_id' => array(
							'type'    => 'integer',
							'default' => 0,
							'minimum' => 0,
						),
					),
				),
			)
		);
	}

	// -------------------------------------------------------------------------
	// Log (insert only — no edit, no delete)
	// -------------------------------------------------------------------------

	/**
	 * Insert a new activity log entry.
	 *
	 * @param array $data {
	 *     @type int    $user_id         Required. The user whose activity is logged.
	 *     @type int    $actor_id        Optional. The user who performed the action.
	 *     @type string $module_type     Optional. post, group, message.
	 *     @type string $activity_type   Required. post_like, group_join, message_send, etc.
	 *     @type string $activity_action Optional. created, updated, deleted.
	 *     @type string $target_type     Optional. post, comment, group.
	 *     @type int    $target_id       Optional.
	 *     @type string $message         Optional.
	 *     @type string $ip_address      Optional.
	 *     @type string $user_agent      Optional.
	 *     @type string $visibility      Optional. public, friends, private. Default: public.
	 *     @type int    $status          Optional. 1 = active, 0 = hidden. Default: 1.
	 *     @type array  $meta_value      Optional. Will be JSON-encoded.
	 * }
	 * @return int|false Inserted row ID, or false on failure.
	 */
	public static function log( array $data ): int|false {
		global $wpdb;

		if ( empty( $data['user_id'] ) || empty( $data['activity_type'] ) ) {
			return false;
		}

		$insert = array(
			'user_id'       => absint( $data['user_id'] ),
			'activity_type' => sanitize_text_field( $data['activity_type'] ),
		);

		if ( ! empty( $data['actor_id'] ) ) {
			$insert['actor_id'] = absint( $data['actor_id'] );
		}
		if ( isset( $data['module_type'] ) ) {
			$insert['module_type'] = sanitize_text_field( $data['module_type'] );
		}
		if ( isset( $data['activity_action'] ) ) {
			$insert['activity_action'] = sanitize_text_field( $data['activity_action'] );
		}
		if ( isset( $data['target_type'] ) ) {
			$insert['target_type'] = sanitize_text_field( $data['target_type'] );
		}
		if ( ! empty( $data['target_id'] ) ) {
			$insert['target_id'] = absint( $data['target_id'] );
		}
		if ( isset( $data['message'] ) ) {
			$insert['message'] = sanitize_textarea_field( $data['message'] );
		}
		if ( isset( $data['ip_address'] ) ) {
			$insert['ip_address'] = sanitize_text_field( $data['ip_address'] );
		}
		if ( isset( $data['user_agent'] ) ) {
			$insert['user_agent'] = sanitize_textarea_field( $data['user_agent'] );
		}
		if ( isset( $data['visibility'] ) && in_array( $data['visibility'], array( 'public', 'friends', 'private' ), true ) ) {
			$insert['visibility'] = $data['visibility'];
		}
		if ( isset( $data['status'] ) ) {
			$insert['status'] = (int) $data['status'];
		}
		if ( isset( $data['meta_value'] ) ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Activity log column name, not a meta query.
			$insert['meta_value'] = is_array( $data['meta_value'] )
				? wp_json_encode( $data['meta_value'] )
				: sanitize_textarea_field( $data['meta_value'] );
		}

		// Same clock as the rest of WordPress, so the age shown next to a row is
		// not skewed by MySQL's own timezone.
		$insert['created_at'] = current_time( 'mysql' );

		$table  = $wpdb->prefix . 'compro_activity_logs';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$result = $wpdb->insert( $table, $insert );
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( ! $result ) {
			return false;
		}

		/**
		 * Fires after any community activity is logged. The single stream every
		 * module writes to, so add-ons (gamification, analytics) can react to
		 * posts, comments, likes, reactions and group joins
		 * without hooking each module separately.
		 *
		 * @param int   $log_id Inserted row ID.
		 * @param array $insert Sanitized row that was stored.
		 * @param array $data   Raw data passed to the logger.
		 */
		do_action( 'compro_activity_logged', (int) $wpdb->insert_id, $insert, $data );

		return $wpdb->insert_id;
	}

	// -------------------------------------------------------------------------
	// REST API Callbacks
	// -------------------------------------------------------------------------

	/**
	 * GET /activity-logs/feed — returns story and comment activity feed.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_feed( WP_REST_Request $request ): WP_REST_Response {
		$per_page     = (int) $request->get_param( 'per_page' );
		$last_item_id = (int) $request->get_param( 'last_item_id' );

		$query_args = array(
			'module_types'   => array( 'story', 'comment' ),
			'activity_types' => array( 'story_created', 'comment_created', 'comment_reply' ),
			'last_item_id'   => $last_item_id,
		);

		// Rows about posts the viewer cannot open are dropped, so read in batches until the page is full.
		$items       = array();
		$cursor      = $last_item_id;
		$has_more    = false;
		$page_last   = 0;
		$batch_size  = max( $per_page * 2, 20 );
		$max_batches = 25;
		$can_view    = array();

		do {
			$rows = $this->build_query( $batch_size, array_merge( $query_args, array( 'last_item_id' => $cursor ) ) )->results;

			foreach ( $rows as $row ) {
				if ( ! $this->feed_row_is_viewable( $row, $can_view ) ) {
					$cursor = (int) $row->id;
					continue;
				}

				if ( count( $items ) >= $per_page ) {
					$has_more = true;
					break 2;
				}

				$items[]   = $this->prepare_feed_item( $row );
				$page_last = (int) $row->id;
				$cursor    = (int) $row->id;
			}

			--$max_batches;
		} while ( count( $rows ) === $batch_size && $max_batches > 0 );

		// Scan limit reached: let the client continue from the last scanned row.
		if ( ! $has_more && 0 === $max_batches && count( $rows ) === $batch_size ) {
			$has_more  = true;
			$page_last = $cursor;
		}

		// No total: a raw count would include rows about posts the viewer cannot open.
		$meta = array(
			'has_more' => $has_more,
		);
		if ( $has_more && $page_last > 0 ) {
			$meta['last_item_id'] = $page_last;
		}

		return new WP_REST_Response(
			array(
				'items' => $items,
				'meta'  => $meta,
			),
			200
		);
	}

	/**
	 * Whether the current user may open the post a feed row points at.
	 *
	 * @param object $row      Activity log row.
	 * @param array  $can_view Per-request cache of post ID => bool.
	 * @return bool
	 */
	private function feed_row_is_viewable( object $row, array &$can_view ): bool {
		if ( in_array( $row->target_type, array( 'post', 'story' ), true ) && ! empty( $row->target_id ) ) {
			$post_id = (int) $row->target_id;
		} else {
			$meta    = $row->meta_value ? json_decode( $row->meta_value, true ) : array();
			$post_id = is_array( $meta ) && ! empty( $meta['post_id'] ) ? absint( $meta['post_id'] ) : 0;
		}

		// Rows that are not about a post are covered by the SQL visibility clause.
		if ( ! $post_id ) {
			return true;
		}

		if ( ! isset( $can_view[ $post_id ] ) ) {
			$can_view[ $post_id ] = true === Post_Access::get_instance()->current_user_can_view( $post_id );
		}

		return $can_view[ $post_id ];
	}

	/**
	 * GET /activity-logs — returns the activity log list.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_logs( WP_REST_Request $request ): WP_REST_Response {
		$per_page     = (int) $request->get_param( 'per_page' );
		$last_item_id = (int) $request->get_param( 'last_item_id' );

		// Non-admins only ever read their own log; get_logs_permissions_check() rejects any other user_id.
		$user_id = current_user_can( 'list_users' ) ? (int) $request->get_param( 'user_id' ) : get_current_user_id();

		$query_args = array(
			'user_id'       => $user_id,
			'actor_id'      => (int) $request->get_param( 'actor_id' ),
			'module_type'   => sanitize_text_field( (string) $request->get_param( 'module_type' ) ),
			'activity_type' => sanitize_text_field( (string) $request->get_param( 'activity_type' ) ),
			'target_type'   => sanitize_text_field( (string) $request->get_param( 'target_type' ) ),
			'target_id'     => (int) $request->get_param( 'target_id' ),
			'visibility'    => sanitize_text_field( (string) $request->get_param( 'visibility' ) ),
			'last_item_id'  => $last_item_id,
		);

		$query = $this->build_query( $per_page, $query_args );
		$items = array_map( array( $this, 'prepare_item' ), $query->results );

		return $this->prepare_logs_response( $items, $last_item_id, $per_page, $query_args );
	}

	/**
	 * Wrap a page of logs with its pagination metadata.
	 *
	 * @param array $items        Prepared log rows.
	 * @param int   $last_item_id Cursor the page was fetched with.
	 * @param int   $per_page     Number of logs per page.
	 * @param array $args         Same filter keys as build_query().
	 * @return WP_REST_Response
	 */
	private function prepare_logs_response( array $items, int $last_item_id, int $per_page, array $args ): WP_REST_Response {
		if ( empty( $items ) ) {
			return new WP_REST_Response(
				array(
					'items' => array(),
					'meta'  => array(
						'total_items' => $this->get_logs_total( $args ),
						'has_more'    => false,
					),
				),
				200
			);
		}

		$meta_data = $this->get_logs_metadata( $last_item_id, $per_page, $args );

		$total = isset( $meta_data['total_items'] ) ? $meta_data['total_items'] : 0;

		$meta = array(
			'total_items' => $total,
			'has_more'    => isset( $meta_data['has_more'] ) ? $meta_data['has_more'] : false,
		);
		if ( isset( $meta_data['last_item_id'] ) && ! empty( $meta_data['last_item_id'] ) && $meta['has_more'] ) {
			$meta['last_item_id'] = $meta_data['last_item_id'];
		}

		$response = new WP_REST_Response(
			array(
				'items' => $items,
				'meta'  => $meta,
			),
			200
		);
		$response->header( 'X-WP-Total', $total );
		$response->header( 'X-WP-TotalPages', $per_page > 0 ? (int) ceil( $total / $per_page ) : 1 );

		return $response;
	}

	/**
	 * Permission check — user must be logged in.
	 *
	 * @return bool|WP_Error
	 */
	public function is_logged_in(): bool|WP_Error {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_forbidden', esc_html__( 'You must be logged in.', 'truecommunity' ), array( 'status' => 401 ) );
		}
		return true;
	}

	/**
	 * Permission check for GET /activity-logs/feed.
	 *
	 * The route takes no user, actor, target or visibility filter: rows are limited by the
	 * SQL visibility clause and each row's post is re-checked with Post_Access before it is returned.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function get_feed_permissions_check( WP_REST_Request $request ): bool|WP_Error {
		return $this->is_logged_in();
	}

	/**
	 * Permission check for GET /activity-logs — users may read only their own log; `list_users` may read anyone's.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function get_logs_permissions_check( WP_REST_Request $request ): bool|WP_Error {
		$logged_in = $this->is_logged_in();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		if ( current_user_can( 'list_users' ) ) {
			return true;
		}

		$user_id = (int) $request->get_param( 'user_id' );
		if ( 0 !== $user_id && get_current_user_id() !== $user_id ) {
			return new WP_Error( 'rest_forbidden', esc_html__( 'You can only view your own activity log.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		return true;
	}

	// -------------------------------------------------------------------------
	// Query Builder & Meta
	// -------------------------------------------------------------------------

	/**
	 * Runs a query against the activity_logs DB table and returns an stdClass (results, request).
	 *
	 * @param int   $per_page Number of rows to fetch.
	 * @param array $args {
	 *     @type int    $last_item_id   Cursor: fetches rows with IDs lower than this value.
	 *     @type int    $user_id        Filter by user.
	 *     @type int    $actor_id       Filter by actor.
	 *     @type string $module_type    post, group, message.
	 *     @type string $activity_type  post_like, group_join, etc.
	 *     @type string $target_type    post, comment, group.
	 *     @type int    $target_id      Filter by target entity ID.
	 *     @type string $visibility     public, friends, private.
	 *     @type int    $status         1 = active, 0 = hidden. Default: 1.
	 * }
	 * @return object stdClass { results: array, request: string }
	 */
	private function build_query( int $per_page, array $args = array() ): object {
		global $wpdb;

		$last_item_id = isset( $args['last_item_id'] ) ? absint( $args['last_item_id'] ) : 0;
		$table        = $wpdb->prefix . 'compro_activity_logs';

		$f     = $this->build_logs_where( $args );
		$limit = $per_page > 0 ? $per_page : PHP_INT_MAX;

		// Logs are ordered by id DESC, so the cursor is the previous page's last id.
		// The access clause never exposes logs about stories the current user is not allowed to see.
		$result_obj = new \stdClass();
		$cache_key = compro_cache_key( 'Activity_Logs::build_query', array( $f, $last_item_id, $limit ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT l.* FROM %i AS l
					WHERE
						l.status = %d AND ( %d = 0 OR l.user_id = %d ) AND ( %d = 0 OR l.actor_id = %d )
						AND ( %s = '' OR FIND_IN_SET( l.module_type, %s ) ) AND ( %s = '' OR FIND_IN_SET( l.activity_type, %s ) )
						AND ( %s = '' OR l.target_type = %s ) AND ( %d = 0 OR l.target_id = %d ) AND ( %s = '' OR l.visibility = %s )
						AND ( l.visibility = 'public' OR ( l.user_id = %d AND ( l.visibility <> 'private' OR l.actor_id = l.user_id OR COALESCE( l.actor_id, 0 ) = 0 ) ) OR ( l.visibility = 'friends' AND l.user_id IN (
							SELECT IF( f.user_id = %d, f.friend_user_id, f.user_id ) FROM %i AS f
							WHERE ( f.user_id = %d OR f.friend_user_id = %d ) AND f.status IN ( 'approved', 'approve', '2' )
						) ) )
						AND ( COALESCE( CASE WHEN l.target_type = 'post' THEN l.target_id END, CAST( JSON_UNQUOTE( JSON_EXTRACT( l.meta_value, '$.post_id' ) ) AS UNSIGNED ) ) IS NULL
							OR NOT EXISTS ( SELECT 1 FROM %i AS sv WHERE sv.post_id = COALESCE( CASE WHEN l.target_type = 'post' THEN l.target_id END, CAST( JSON_UNQUOTE( JSON_EXTRACT( l.meta_value, '$.post_id' ) ) AS UNSIGNED ) ) AND sv.visibility <> 1 )
							OR EXISTS ( SELECT 1 FROM %i AS sv WHERE sv.post_id = COALESCE( CASE WHEN l.target_type = 'post' THEN l.target_id END, CAST( JSON_UNQUOTE( JSON_EXTRACT( l.meta_value, '$.post_id' ) ) AS UNSIGNED ) )
								AND ( sv.user_id = %d OR ( sv.visibility = 3 AND sv.user_id IN (
									SELECT IF( f.user_id = %d, f.friend_user_id, f.user_id ) FROM %i AS f
									WHERE ( f.user_id = %d OR f.friend_user_id = %d ) AND f.status IN ( 'approved', 'approve', '2' )
								) ) ) ) )
						AND ( %d = 0 OR l.id < %d )
					ORDER BY l.id DESC
					LIMIT %d",
					$table,
					$f['status'],
					$f['user_id'],
					$f['user_id'],
					$f['actor_id'],
					$f['actor_id'],
					$f['module_list'],
					$f['module_list'],
					$f['activity_list'],
					$f['activity_list'],
					$f['target_type'],
					$f['target_type'],
					$f['target_id'],
					$f['target_id'],
					$f['visibility'],
					$f['visibility'],
					$f['viewer_id'],
					$f['viewer_id'],
					$f['friends_table'],
					$f['viewer_id'],
					$f['viewer_id'],
					$f['sv_table'],
					$f['sv_table'],
					$f['viewer_id'],
					$f['viewer_id'],
					$f['friends_table'],
					$f['viewer_id'],
					$f['viewer_id'],
					$last_item_id,
					$last_item_id,
					$limit
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$result_obj->results = compro_cache_copy( $cached );
		$result_obj->request = $wpdb->last_query;

		return $result_obj;
	}

	/**
	 * Normalize the shared log filters, dropping the cursor so counting and
	 * paging always describe the same set of logs.
	 *
	 * @param array $args Same keys as build_query() minus last_item_id.
	 * @return array Normalized args.
	 */
	private function normalize_logs_args( array $args = array() ): array {
		$normalized = $args;
		unset( $normalized['last_item_id'] );

		return $normalized;
	}

	/**
	 * Build the filter values shared by the log page and its count.
	 *
	 * Used by the static filter + access SQL in build_query() and get_logs_total();
	 * an empty string or 0 disables that filter.
	 *
	 * @param array $args Same keys as build_query() minus last_item_id.
	 * @return array Normalized filter values, viewer ID and access table names.
	 */
	private function build_logs_where( array $args = array() ): array {
		global $wpdb;

		$user_id        = isset( $args['user_id'] ) ? absint( $args['user_id'] ) : 0;
		$actor_id       = isset( $args['actor_id'] ) ? absint( $args['actor_id'] ) : 0;
		$module_type    = isset( $args['module_type'] ) ? sanitize_text_field( $args['module_type'] ) : '';
		$activity_type  = isset( $args['activity_type'] ) ? sanitize_text_field( $args['activity_type'] ) : '';
		$module_types   = isset( $args['module_types'] ) && is_array( $args['module_types'] ) ? array_map( 'sanitize_text_field', $args['module_types'] ) : array();
		$activity_types = isset( $args['activity_types'] ) && is_array( $args['activity_types'] ) ? array_map( 'sanitize_text_field', $args['activity_types'] ) : array();
		$target_type    = isset( $args['target_type'] ) ? sanitize_text_field( $args['target_type'] ) : '';
		$target_id      = isset( $args['target_id'] ) ? absint( $args['target_id'] ) : 0;
		$visibility     = isset( $args['visibility'] ) && in_array( $args['visibility'], array( 'public', 'friends', 'private' ), true )
			? $args['visibility'] : '';
		$status         = isset( $args['status'] ) ? (int) $args['status'] : 1;

		// A list filter wins over its single-value counterpart; both match through FIND_IN_SET.
		$module_list   = ! empty( $module_types ) ? implode( ',', $module_types ) : $module_type;
		$activity_list = ! empty( $activity_types ) ? implode( ',', $activity_types ) : $activity_type;

		return array(
			'status'        => $status,
			'user_id'       => $user_id,
			'actor_id'      => $actor_id,
			'module_list'   => $module_list,
			'activity_list' => $activity_list,
			'target_type'   => $target_type,
			'target_id'     => $target_id,
			'visibility'    => $visibility,
			'viewer_id'     => get_current_user_id(),
			'friends_table' => $wpdb->prefix . 'compro_friends',
			'sv_table'      => $wpdb->prefix . 'compro_stories_visibility',
		);
	}

	/**
	 * Returns the total log count matching the given filter conditions.
	 *
	 * @param array $args Same keys as build_query() minus last_item_id.
	 * @return int Total count.
	 */
	private function get_logs_total( array $args = array() ): int {
		global $wpdb;

		$table  = $wpdb->prefix . 'compro_activity_logs';
		$f      = $this->build_logs_where( $this->normalize_logs_args( $args ) );

		$cache_key = compro_cache_key( 'Activity_Logs::get_logs_total', array( $f ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i AS l
					WHERE
						l.status = %d AND ( %d = 0 OR l.user_id = %d ) AND ( %d = 0 OR l.actor_id = %d )
						AND ( %s = '' OR FIND_IN_SET( l.module_type, %s ) ) AND ( %s = '' OR FIND_IN_SET( l.activity_type, %s ) )
						AND ( %s = '' OR l.target_type = %s ) AND ( %d = 0 OR l.target_id = %d ) AND ( %s = '' OR l.visibility = %s )
						AND ( l.visibility = 'public' OR ( l.user_id = %d AND ( l.visibility <> 'private' OR l.actor_id = l.user_id OR COALESCE( l.actor_id, 0 ) = 0 ) ) OR ( l.visibility = 'friends' AND l.user_id IN (
							SELECT IF( f.user_id = %d, f.friend_user_id, f.user_id ) FROM %i AS f
							WHERE ( f.user_id = %d OR f.friend_user_id = %d ) AND f.status IN ( 'approved', 'approve', '2' )
						) ) )
						AND ( COALESCE( CASE WHEN l.target_type = 'post' THEN l.target_id END, CAST( JSON_UNQUOTE( JSON_EXTRACT( l.meta_value, '$.post_id' ) ) AS UNSIGNED ) ) IS NULL
							OR NOT EXISTS ( SELECT 1 FROM %i AS sv WHERE sv.post_id = COALESCE( CASE WHEN l.target_type = 'post' THEN l.target_id END, CAST( JSON_UNQUOTE( JSON_EXTRACT( l.meta_value, '$.post_id' ) ) AS UNSIGNED ) ) AND sv.visibility <> 1 )
							OR EXISTS ( SELECT 1 FROM %i AS sv WHERE sv.post_id = COALESCE( CASE WHEN l.target_type = 'post' THEN l.target_id END, CAST( JSON_UNQUOTE( JSON_EXTRACT( l.meta_value, '$.post_id' ) ) AS UNSIGNED ) )
								AND ( sv.user_id = %d OR ( sv.visibility = 3 AND sv.user_id IN (
									SELECT IF( f.user_id = %d, f.friend_user_id, f.user_id ) FROM %i AS f
									WHERE ( f.user_id = %d OR f.friend_user_id = %d ) AND f.status IN ( 'approved', 'approve', '2' )
								) ) ) ) )",
					$table,
					$f['status'],
					$f['user_id'],
					$f['user_id'],
					$f['actor_id'],
					$f['actor_id'],
					$f['module_list'],
					$f['module_list'],
					$f['activity_list'],
					$f['activity_list'],
					$f['target_type'],
					$f['target_type'],
					$f['target_id'],
					$f['target_id'],
					$f['visibility'],
					$f['visibility'],
					$f['viewer_id'],
					$f['viewer_id'],
					$f['friends_table'],
					$f['viewer_id'],
					$f['viewer_id'],
					$f['sv_table'],
					$f['sv_table'],
					$f['viewer_id'],
					$f['viewer_id'],
					$f['friends_table'],
					$f['viewer_id'],
					$f['viewer_id']
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return (int) $cached;
	}

	/**
	 * Returns cursor-based pagination meta data.
	 *
	 * @param int   $last_item_id ID of the last seen log (cursor); 0 means first page.
	 * @param int   $per_page     Number of logs per page.
	 * @param array $args         Same filter keys as build_query() minus last_item_id.
	 * @return array { has_more: bool, total_items: int, last_item_id?: int }
	 */
	protected function get_logs_metadata( int $last_item_id = 0, int $per_page = 20, array $args = array() ): array {
		$meta_args = $this->normalize_logs_args( $args );

		$total = $this->get_logs_total( $meta_args );

		$has_more             = false;
		$current_page_last_id = null;

		// per_page = -1 returns every log, so there is never a next page.
		if ( $per_page < 1 ) {
			return array(
				'total_items' => $total,
				'has_more'    => false,
			);
		}

		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			$query_args  = array_merge( $meta_args, array( 'last_item_id' => $last_item_id ) );
			$check_query = $this->build_query( $per_page + 1, $query_args );
			$has_more    = count( $check_query->results ) > $per_page;

			if ( $has_more && ! empty( $check_query->results ) && count( $check_query->results ) > $per_page ) {
				$current_page_last_id = isset( $check_query->results[ $per_page - 1 ]->id )
					? (int) $check_query->results[ $per_page - 1 ]->id
					: null;
			}
		} else {
			$has_more = $total > $per_page;

			if ( $has_more ) {
				$check_query = $this->build_query( $per_page, $meta_args );
				if ( ! empty( $check_query->results ) ) {
					$last_item            = end( $check_query->results );
					$current_page_last_id = isset( $last_item->id ) ? (int) $last_item->id : null;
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

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Builds a feed response array with actor/user info attached.
	 *
	 * @param object $row DB row.
	 * @return array
	 */
	private function prepare_feed_item( object $row ): array {
		$item = $this->prepare_item( $row );

		$actor_id = $item['actor_id'] ?? $item['user_id'];
		if ( $actor_id ) {
			$actor = get_userdata( $actor_id );
			if ( $actor ) {
				$item['actor_name']   = $actor->display_name;
				$item['actor_avatar'] = get_avatar_url( $actor_id, array( 'size' => 48 ) );
			}
		}

		return $item;
	}

	/**
	 * Builds a clean response array from a DB row.
	 *
	 * @param object $row DB row.
	 * @return array
	 */
	private function prepare_item( object $row ): array {
		$time_ago = $row->created_at
			? human_time_diff( strtotime( $row->created_at ), ( current_datetime()->getTimestamp() + current_datetime()->getOffset() ) ) . ' ' . __( 'ago', 'truecommunity' )
			: null;

		return array(
			'id'              => (int) $row->id,
			'user_id'         => (int) $row->user_id,
			'actor_id'        => $row->actor_id ? (int) $row->actor_id : null,
			'module_type'     => $row->module_type,
			'activity_type'   => $row->activity_type,
			'activity_action' => $row->activity_action,
			'target_type'     => $row->target_type,
			'target_id'       => $row->target_id ? (int) $row->target_id : null,
			'message'         => $row->message,
			'visibility'      => $row->visibility,
			'status'          => (int) $row->status,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Activity log column name, not a meta query.
			'meta_value'      => $row->meta_value ? json_decode( $row->meta_value, true ) : null,
			'time_ago'        => $time_ago,
			'created_at'      => $row->created_at,
		);
	}
}
