<?php
/**
 * Notifications handler.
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
 * Class Notification.
 * Handles CRUD operations for compro_notifications table and REST API endpoints.
 */
class Notifications extends WP_REST_Controller {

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
	protected $rest_base = 'notifications';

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
		// GET /notifications — list notifications for the current user
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_notifications' ),
					'permission_callback' => array( $this, 'is_logged_in' ),
					'args'                => array(
						'per_page' => array(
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
						'unread_only' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);

		// GET /notifications/unread-count — returns unread notification count
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/unread-count',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_unread_count' ),
					'permission_callback' => array( $this, 'is_logged_in' ),
				),
			)
		);

		// POST /notifications/mark-read — mark notification(s) as read
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/mark-read',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'mark_as_read' ),
					'permission_callback' => array( $this, 'mark_permissions_check' ),
					'args'                => array(
						'ids' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'integer' ),
						),
					),
				),
			)
		);

		// POST /notifications/mark-unread — mark notification(s) as unread
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/mark-unread',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'mark_as_unread' ),
					'permission_callback' => array( $this, 'mark_permissions_check' ),
					'args'                => array(
						'ids' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'integer' ),
						),
					),
				),
			)
		);
	}

	// -------------------------------------------------------------------------
	// Static CRUD Methods
	// -------------------------------------------------------------------------

	/**
	 * Add a new notification.
	 *
	 * @param array $data {
	 *     @type int    $recipient_user_id  Required. The user who will receive the notification.
	 *     @type int    $actor_user_id      Optional. The user who performed the action.
	 *     @type string $type               Required. like, comment, follow, message, etc.
	 *     @type string $title              Optional.
	 *     @type string $message            Optional.
	 *     @type string $entity_type        Optional. post, comment, photo, etc.
	 *     @type int    $entity_id          Optional.
	 *     @type array  $meta_data          Optional. Will be JSON-encoded.
	 * }
	 * @return int|false Inserted row ID, or false on failure.
	 */
	public static function add( array $data ): int|false {
		global $wpdb;

		if ( empty( $data['recipient_user_id'] ) || empty( $data['type'] ) ) {
			return false;
		}

		$insert = array(
			'recipient_user_id' => absint( $data['recipient_user_id'] ),
			'type'              => sanitize_text_field( $data['type'] ),
		);

		if ( ! empty( $data['actor_user_id'] ) ) {
			$insert['actor_user_id'] = absint( $data['actor_user_id'] );
		}
		if ( isset( $data['title'] ) ) {
			$insert['title'] = sanitize_text_field( $data['title'] );
		}
		if ( isset( $data['message'] ) ) {
			$insert['message'] = sanitize_textarea_field( $data['message'] );
		}
		if ( isset( $data['entity_type'] ) ) {
			$insert['entity_type'] = sanitize_text_field( $data['entity_type'] );
		}
		if ( ! empty( $data['entity_id'] ) ) {
			$insert['entity_id'] = absint( $data['entity_id'] );
		}
		if ( isset( $data['meta_data'] ) ) {
			$insert['meta_data'] = is_array( $data['meta_data'] )
				? wp_json_encode( $data['meta_data'] )
				: sanitize_textarea_field( $data['meta_data'] );
		}

		// Stamp the row on WordPress' clock. Left to the column default it takes
		// MySQL's own timezone, which reads as hours out when the age is shown.
		$insert['created_at'] = current_time( 'mysql' );

		$table  = $wpdb->prefix . 'compro_notifications';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$result = $wpdb->insert( $table, $insert );
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( ! $result ) {
			return false;
		}

		// Fire the branded notification email for email-worthy types (respects the
		// per-type Mail settings toggle). Never let an email failure break the insert.
		try {
			Notification_Email::maybe_send( $data );
		} catch ( \Throwable $e ) {
			// Silently ignore — the in-app notification was still stored.
			unset( $e );
		}

		return $wpdb->insert_id;
	}

	/**
	 * Update an existing notification.
	 *
	 * @param array $data {
	 *     @type int    $id                 Required. Notification ID.
	 *     @type int    $actor_user_id      Optional.
	 *     @type string $type               Optional.
	 *     @type string $title              Optional.
	 *     @type string $message            Optional.
	 *     @type string $entity_type        Optional.
	 *     @type int    $entity_id          Optional.
	 *     @type int    $is_read            Optional. 0 or 1.
	 *     @type array  $meta_data          Optional. Will be JSON-encoded.
	 * }
	 * @return bool True on success, false on failure.
	 */
	public static function update( array $data ): bool {
		global $wpdb;

		if ( empty( $data['id'] ) ) {
			return false;
		}

		$id     = absint( $data['id'] );
		$update = array();

		if ( isset( $data['actor_user_id'] ) ) {
			$update['actor_user_id'] = absint( $data['actor_user_id'] );
		}
		if ( isset( $data['type'] ) ) {
			$update['type'] = sanitize_text_field( $data['type'] );
		}
		if ( isset( $data['title'] ) ) {
			$update['title'] = sanitize_text_field( $data['title'] );
		}
		if ( isset( $data['message'] ) ) {
			$update['message'] = sanitize_textarea_field( $data['message'] );
		}
		if ( isset( $data['entity_type'] ) ) {
			$update['entity_type'] = sanitize_text_field( $data['entity_type'] );
		}
		if ( isset( $data['entity_id'] ) ) {
			$update['entity_id'] = absint( $data['entity_id'] );
		}
		if ( isset( $data['is_read'] ) ) {
			$update['is_read'] = (int) $data['is_read'];
			if ( $data['is_read'] ) {
				$update['read_at'] = current_time( 'mysql' );
			}
		}
		if ( isset( $data['meta_data'] ) ) {
			$update['meta_data'] = is_array( $data['meta_data'] )
				? wp_json_encode( $data['meta_data'] )
				: sanitize_textarea_field( $data['meta_data'] );
		}

		if ( empty( $update ) ) {
			return false;
		}

		$table  = $wpdb->prefix . 'compro_notifications';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$result = $wpdb->update( $table, $update, array( 'id' => $id ) );
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		return $result !== false;
	}

	/**
	 * Delete a notification by ID.
	 *
	 * @param int $id Notification ID.
	 * @return bool True on success, false on failure.
	 */
	public static function delete( int $id ): bool {
		global $wpdb;

		if ( $id <= 0 ) {
			return false;
		}

		$table  = $wpdb->prefix . 'compro_notifications';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$result = $wpdb->delete( $table, array( 'id' => $id ) );
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		return $result !== false;
	}

	// -------------------------------------------------------------------------
	// REST API Callbacks
	// -------------------------------------------------------------------------

	/**
	 * GET /notifications — returns the notification list for the current user.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_notifications( WP_REST_Request $request ): WP_REST_Response {
		$user_id      = get_current_user_id();
		$per_page     = (int) $request->get_param( 'per_page' );
		$last_item_id = (int) $request->get_param( 'last_item_id' );
		$unread_only  = (bool) $request->get_param( 'unread_only' );

		$query_args = array(
			'recipient_user_id' => $user_id,
			'unread_only'       => $unread_only,
			'last_item_id'      => $last_item_id,
		);

		$query = $this->build_query( $per_page, $query_args );
		$items = array_map( array( $this, 'prepare_item' ), $query->results );

		$meta_data = $this->get_notifications_metadata( $last_item_id, $per_page, $query_args );

		$total = isset( $meta_data['total_items'] ) ? $meta_data['total_items'] : 0;

		$meta = array(
			'total_items'  => $total,
			'total_unread' => isset( $meta_data['total_unread'] ) ? $meta_data['total_unread'] : 0,
			'total_read'   => isset( $meta_data['total_read'] ) ? $meta_data['total_read'] : 0,
			'has_more'     => isset( $meta_data['has_more'] ) ? $meta_data['has_more'] : false,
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
	 * GET /notifications/unread-count — returns the unread notification count.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_unread_count( WP_REST_Request $request ): WP_REST_Response {
		$user_id = get_current_user_id();
		$count   = $this->get_notifications_total( array(
			'recipient_user_id' => $user_id,
			'unread_only'       => true,
		) );

		return new WP_REST_Response( array( 'count' => $count ), 200 );
	}

	/**
	 * POST /notifications/mark-read — marks notification(s) as read.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function mark_as_read( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;

		$user_id = get_current_user_id();
		$ids     = $request->get_param( 'ids' );
		$table   = $wpdb->prefix . 'compro_notifications';

		if ( ! empty( $ids ) && is_array( $ids ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET is_read = 1, read_at = %s WHERE recipient_user_id = %d AND id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
					array_merge( array( $table, current_time( 'mysql' ), $user_id ), array_map( 'absint', $ids ) )
				)
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		} else {
			// if no ids provided, mark all unread notifications as read
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->update(
				$table,
				array(
					'is_read' => 1,
					'read_at' => current_time( 'mysql' ),
				),
				array(
					'recipient_user_id' => $user_id,
					'is_read'           => 0,
				)
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		}

		return new WP_REST_Response( array( 'success' => true ), 200 );
	}

	/**
	 * POST /notifications/mark-unread — marks notification(s) as unread.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function mark_as_unread( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;

		$user_id = get_current_user_id();
		$ids     = $request->get_param( 'ids' );
		$table   = $wpdb->prefix . 'compro_notifications';

		if ( ! empty( $ids ) && is_array( $ids ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET is_read = 0, read_at = NULL WHERE recipient_user_id = %d AND id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
					array_merge( array( $table, $user_id ), array_map( 'absint', $ids ) )
				)
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		} else {
			// if no ids provided, mark all read notifications as unread
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->update(
				$table,
				array(
					'is_read' => 0,
					'read_at' => null,
				),
				array(
					'recipient_user_id' => $user_id,
					'is_read'           => 1,
				)
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		}

		return new WP_REST_Response( array( 'success' => true ), 200 );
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
	 * Permission check for mark-read / mark-unread: every given id must be one of the current user's notifications.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function mark_permissions_check( WP_REST_Request $request ): bool|WP_Error {
		$logged_in = $this->is_logged_in();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		$ids = $request->get_param( 'ids' );
		$ids = is_array( $ids ) ? array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) ) : array();
		if ( empty( $ids ) ) {
			return true;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; ownership check must read live rows.
		$owned = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE recipient_user_id = %d AND id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( $wpdb->prefix . 'compro_notifications', get_current_user_id() ), $ids )
			)
		);
		if ( $owned !== count( $ids ) ) {
			return new WP_Error( 'rest_forbidden', esc_html__( 'You can only update your own notifications.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		return true;
	}

	// -------------------------------------------------------------------------
	// Query Builder & Meta
	// -------------------------------------------------------------------------

	/**
	 * Runs a query against the notification DB table and returns an stdClass (results, request).
	 *
	 * @param int   $per_page Number of rows to fetch.
	 * @param array $args {
	 *     @type int    $last_item_id      Cursor: fetches rows with IDs lower than this value.
	 *     @type int    $recipient_user_id Recipient user ID filter.
	 *     @type bool   $unread_only       Only unread notifications.
	 *     @type string $type              Notification type filter.
	 * }
	 * @return object stdClass { results: array, request: string }
	 */
	private function build_query( int $per_page, array $args = array() ): object {
		global $wpdb;

		$last_item_id = isset( $args['last_item_id'] ) ? absint( $args['last_item_id'] ) : 0;
		$table        = $wpdb->prefix . 'compro_notifications';

		$filter = $this->normalize_notifications_args( $args );
		$limit  = $per_page > 0 ? $per_page : PHP_INT_MAX;

		// Notifications are ordered by id DESC, so the cursor is the previous page's last notification id.
		$result_obj = new \stdClass();
		$cache_key = compro_cache_key( 'Notifications::build_query', array( $filter, $last_item_id, $limit ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i
					WHERE ( %d = 0 OR recipient_user_id = %d ) AND ( %d = 0 OR is_read = 0 ) AND ( %s = '' OR type = %s )
						AND ( %d = 0 OR id < %d )
					ORDER BY id DESC
					LIMIT %d",
					$table,
					$filter['recipient_user_id'],
					$filter['recipient_user_id'],
					$filter['unread_only'] ? 1 : 0,
					$filter['type'],
					$filter['type'],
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
	 * Normalize the shared notification filters, dropping the cursor so counting
	 * and paging always describe the same set of notifications.
	 *
	 * @param array $args Keys: recipient_user_id, unread_only, type.
	 * @return array Normalized args.
	 */
	private function normalize_notifications_args( array $args = array() ): array {
		return array(
			'recipient_user_id' => isset( $args['recipient_user_id'] ) ? absint( $args['recipient_user_id'] ) : 0,
			'unread_only'       => isset( $args['unread_only'] ) ? (bool) $args['unread_only'] : false,
			'type'              => isset( $args['type'] ) ? sanitize_text_field( $args['type'] ) : '',
		);
	}

	/**
	 * Returns the total notification count matching the given filter conditions.
	 *
	 * @param array $args {
	 *     @type int    $recipient_user_id Recipient user ID.
	 *     @type bool   $unread_only       Only unread.
	 *     @type string $type              Notification type.
	 * }
	 * @return int Total count.
	 */
	private function get_notifications_total( array $args = array() ): int {
		global $wpdb;

		$table  = $wpdb->prefix . 'compro_notifications';
		$filter = $this->normalize_notifications_args( $args );

		$cache_key = compro_cache_key( 'Notifications::get_notifications_total', array( $filter ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i
					WHERE ( %d = 0 OR recipient_user_id = %d ) AND ( %d = 0 OR is_read = 0 ) AND ( %s = '' OR type = %s )",
					$table,
					$filter['recipient_user_id'],
					$filter['recipient_user_id'],
					$filter['unread_only'] ? 1 : 0,
					$filter['type'],
					$filter['type']
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return (int) $cached;
	}

	/**
	 * Returns cursor-based pagination meta data.
	 *
	 * @param int   $last_item_id ID of the last seen notification (cursor); 0 means first page.
	 * @param int   $per_page     Number of notifications per page.
	 * @param array $args {
	 *     @type int    $recipient_user_id Recipient user ID.
	 *     @type bool   $unread_only       Only unread.
	 *     @type string $type              Notification type.
	 * }
	 * @return array { has_more: bool, total_items: int, last_item_id?: int }
	 */
	protected function get_notifications_metadata( int $last_item_id = 0, int $per_page = 20, array $args = array() ): array {
		$meta_args = $this->normalize_notifications_args( $args );

		$total = $this->get_notifications_total( $meta_args );

		$total_unread = $this->get_notifications_total( array_merge( $meta_args, array( 'unread_only' => true ) ) );

		// When unread_only is active $total only counts unread, so the read count
		// needs the unfiltered total as its base.
		$total_all  = $meta_args['unread_only']
			? $this->get_notifications_total( array_merge( $meta_args, array( 'unread_only' => false ) ) )
			: $total;
		$total_read = $total_all - $total_unread;

		$has_more             = false;
		$current_page_last_id = null;

		$return_array = array(
			'total_items'  => $total,
			'total_unread' => $total_unread,
			'total_read'   => $total_read,
		);

		// per_page = -1 returns every notification, so there is never a next page.
		if ( $per_page < 1 ) {
			$return_array['has_more'] = false;
			return $return_array;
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

		$return_array['has_more'] = $has_more;

		if ( $has_more && ! empty( $current_page_last_id ) ) {
			$return_array['last_item_id'] = $current_page_last_id;
		}

		return $return_array;
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Renders a notification title template by replacing {{token}} placeholders
	 * with HTML anchor tags.
	 *
	 * Reusable for any notification type. Token data comes from meta_data.tokens.
	 *
	 * Example:
	 *   template : '{{actor}} liked your {{post}}'
	 *   tokens   : [ 'actor' => [ 'label' => 'John', 'url' => '/u/john' ], ... ]
	 *   output   : '<a href="/u/john">John</a> liked your <a href="/post/1">your post</a>'
	 *
	 * @param string $template Title template with {{token}} placeholders.
	 * @param array  $tokens   Token map: [ 'key' => [ 'label' => '...', 'url' => '...' ], ... ]
	 * @return string Rendered HTML string (safe for output).
	 */
	public static function render_title( string $template, array $tokens ): string {
		return preg_replace_callback(
			'/\{\{(\w+)\}\}/',
			static function ( $matches ) use ( $tokens ) {
				$key = $matches[1];
				if ( isset( $tokens[ $key ] ) ) {
					$label = esc_html( $tokens[ $key ]['label'] ?? $key );
					$url   = esc_url( $tokens[ $key ]['url'] ?? '' );
					// Tokens with no destination (the reaction emoji) stay plain text.
					return '' !== $url ? '<a href="' . $url . '">' . $label . '</a>' : $label;
				}
				return esc_html( $matches[0] );
			},
			$template
		);
	}

	/**
	 * Builds a clean response array from a DB row.
	 *
	 * @param object $row DB row.
	 * @return array
	 */
	private function prepare_item( object $row ): array {
		$actor_avatar = null;
		$actor_name   = null;

		if ( ! empty( $row->actor_user_id ) ) {
			$actor_id     = (int) $row->actor_user_id;
			$actor_name   = get_the_author_meta( 'display_name', $actor_id );
			$actor_avatar = get_avatar_url( $actor_id, array( 'size' => 48 ) );
		}

		$time_ago = $row->created_at
			? human_time_diff( strtotime( $row->created_at ), ( current_datetime()->getTimestamp() + current_datetime()->getOffset() ) ) . ' ' . __( 'ago', 'truecommunity' )
			: null;

		$meta           = $row->meta_data ? json_decode( $row->meta_data, true ) : null;
		$tokens         = is_array( $meta ) ? $meta : array();
		$rendered_title = ! empty( $row->title ) && ! empty( $tokens )
			? self::render_title( $row->title, $tokens )
			: ( $row->title ?? $row->message ?? '' );

		return array(
			'id'                => (int) $row->id,
			'recipient_user_id' => (int) $row->recipient_user_id,
			'actor_user_id'     => $row->actor_user_id ? (int) $row->actor_user_id : null,
			'actor_name'        => $actor_name,
			'actor_avatar'      => $actor_avatar,
			'type'              => $row->type,
			'title'             => $row->title,
			'rendered_title'    => $rendered_title,
			'message'           => $row->message,
			'entity_type'       => $row->entity_type,
			'entity_id'         => $row->entity_id ? (int) $row->entity_id : null,
			'is_read'           => (bool) $row->is_read,
			'read_at'           => $row->read_at,
			'time_ago'          => $time_ago,
			'meta_data'         => $meta,
			'created_at'        => $row->created_at,
			'link'              => $this->get_notification_link( $row ),
		);
	}

	/**
	 * Resolve the destination URL for a notification when its whole row is clicked.
	 *
	 * @param object $row Notification row.
	 * @return string|null Absolute URL, or null when the type has no destination.
	 */
	private function get_notification_link( object $row ): ?string {
		$members_base = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG . '/members';

		switch ( $row->type ) {
			case 'friend_request':
				return $members_base . '/pending-requests';
			case 'friend_request_accepted':
				return $members_base . '/friends';
		}

		return null;
	}
}
