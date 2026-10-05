<?php
/**
 * Messages handler.
 *
 * Facebook-like 1-on-1 + group messaging system.
 *
 * Tables:
 *   wp_compro_message_threads       — one row per conversation.
 *   wp_compro_message_participants  — user ↔ thread membership + read cursor.
 *   wp_compro_messages              — actual messages.
 *
 * REST API (all under COMPRO_REST_NAMESPACE):
 *   GET    /messages/threads                         — list current user threads
 *   GET    /messages/threads/{thread_id}             — single thread info
 *   GET    /messages/threads/{thread_id}/messages    — messages in thread (cursor)
 *   POST   /messages/threads                         — create / get direct thread
 *   POST   /messages/threads/{thread_id}/messages    — send message
 *   POST   /messages/threads/{thread_id}/read        — mark read
 *   GET    /messages/unread-count                    — global unread counter
 *
 * Realtime: uses WordPress Heartbeat API
 *   - filter `heartbeat_received`: pushes new messages / thread updates to client.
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
 * Class Messages.
 */
class Messages extends WP_REST_Controller {

	use Singleton;

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	protected $namespace = COMPRO_REST_NAMESPACE;

	/**
	 * REST base.
	 *
	 * @var string
	 */
	protected $rest_base = 'messages';

	/**
	 * Constructor.
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );

		// Realtime: push new data via WordPress Heartbeat API.
		add_filter( 'heartbeat_received', array( $this, 'heartbeat_received' ), 10, 2 );
		add_filter( 'heartbeat_nopriv_received', array( $this, 'heartbeat_received' ), 10, 2 );
	}

	// -----------------------------------------------------------------------
	// Route registration
	// -----------------------------------------------------------------------

	/**
	 * Register REST routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// GET / POST /messages/threads
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/threads',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_threads' ),
					'permission_callback' => array( $this, 'is_logged_in' ),
					'args'                => array(
						'per_page'     => array(
							'type'    => 'integer',
							'default' => 20,
							'minimum' => 1,
							'maximum' => 50,
						),
						'last_item_id' => array(
							'type'    => 'integer',
							'default' => 0,
							'minimum' => 0,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_thread' ),
					'permission_callback' => array( $this, 'create_thread_permissions_check' ),
					'args'                => array(
						'recipient_id' => array(
							'type'        => 'integer',
							'required'    => true,
							'description' => __( 'User ID to start a direct chat with.', 'truecommunity' ),
						),
					),
				),
			)
		);

		// GET /messages/threads/{thread_id}
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/threads/(?P<thread_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_thread' ),
					'permission_callback' => array( $this, 'thread_participant_permissions_check' ),
				),
			)
		);

		// GET / POST /messages/threads/{thread_id}/messages
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/threads/(?P<thread_id>[\d]+)/messages',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_thread_messages' ),
					'permission_callback' => array( $this, 'thread_participant_permissions_check' ),
					'args'                => array(
						'per_page'     => array(
							'type'    => 'integer',
							'default' => 30,
							'minimum' => 1,
							'maximum' => 100,
						),
						'last_item_id' => array(
							'type'    => 'integer',
							'default' => 0,
							'minimum' => 0,
						),
						'after_id'     => array(
							'type'    => 'integer',
							'default' => 0,
							'minimum' => 0,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'send_message' ),
					'permission_callback' => array( $this, 'send_message_permissions_check' ),
					'args'                => array(
						'content'        => array(
							'type'    => 'string',
							'default' => '',
						),
						'message_type'   => array(
							'type'    => 'string',
							'default' => 'text',
						),
						'attachments'    => array(
							'type'    => 'array',
							'default' => array(),
							'items'   => array(
								'type'       => 'object',
								'properties' => array(
									'url' => array( 'type' => 'string' ),
									'id'  => array( 'type' => 'integer' ),
								),
							),
						),
					),
				),
			)
		);

		// PUT/PATCH /messages/threads/{thread_id}/messages/{message_id} — edit a message
		// DELETE /messages/threads/{thread_id}/messages/{message_id} — delete a message
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/threads/(?P<thread_id>[\d]+)/messages/(?P<message_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_message' ),
					'permission_callback' => array( $this, 'own_message_permissions_check' ),
					'args'                => array(
						'content'     => array(
							'type'    => 'string',
							'default' => '',
						),
						'attachments' => array(
							'type'    => 'array',
							'default' => array(),
							'items'   => array(
								'type'       => 'object',
								'properties' => array(
									'url' => array( 'type' => 'string' ),
									'id'  => array( 'type' => 'integer' ),
								),
							),
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_message' ),
					'permission_callback' => array( $this, 'own_message_permissions_check' ),
				),
			)
		);

		// POST /messages/threads/{thread_id}/read
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/threads/(?P<thread_id>[\d]+)/read',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'mark_thread_read' ),
					'permission_callback' => array( $this, 'thread_participant_permissions_check' ),
				),
			)
		);

		// GET /messages/unread-count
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
	}

	// -----------------------------------------------------------------------
	// Permission helpers
	// -----------------------------------------------------------------------

	/**
	 * Logged-in check.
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
	 * Permission check: current user must be a participant of the thread.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function thread_participant_permissions_check( WP_REST_Request $request ): bool|WP_Error {
		$logged_in = $this->is_logged_in();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		if ( ! $this->user_in_thread( (int) $request->get_param( 'thread_id' ), get_current_user_id() ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Not a participant.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Permission check for POST /messages/threads — no new thread with a user on either side of a block.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function create_thread_permissions_check( WP_REST_Request $request ): bool|WP_Error {
		$logged_in = $this->is_logged_in();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		if ( $this->is_blocked_between( get_current_user_id(), (int) $request->get_param( 'recipient_id' ) ) ) {
			return new WP_Error( 'compro_user_blocked', __( 'You cannot message this user.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Permission check for sending: participant, and no block with any other participant.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function send_message_permissions_check( WP_REST_Request $request ): bool|WP_Error {
		$allowed = $this->thread_participant_permissions_check( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$user_id = get_current_user_id();
		foreach ( $this->get_participants( (int) $request->get_param( 'thread_id' ) ) as $participant ) {
			if ( $participant['id'] !== $user_id && $this->is_blocked_between( $user_id, $participant['id'] ) ) {
				return new WP_Error( 'compro_user_blocked', __( 'You cannot message this user.', 'truecommunity' ), array( 'status' => 403 ) );
			}
		}

		return $this->attachments_permissions_check( $request );
	}

	/**
	 * Every message attachment must be a media item the current user uploaded (or may edit).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	private function attachments_permissions_check( WP_REST_Request $request ): bool|WP_Error {
		foreach ( (array) $request->get_param( 'attachments' ) as $att ) {
			$id = is_array( $att ) && isset( $att['id'] ) ? absint( $att['id'] ) : 0;
			if ( ! $id || 'attachment' !== get_post_type( $id )
				|| ( (int) get_post_field( 'post_author', $id ) !== get_current_user_id() && ! current_user_can( 'edit_post', $id ) ) ) {
				return new WP_Error( 'rest_forbidden', __( 'You cannot attach this file.', 'truecommunity' ), array( 'status' => 403 ) );
			}
		}

		return true;
	}

	/**
	 * Permission check for editing/deleting a message: participant and the message's sender.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function own_message_permissions_check( WP_REST_Request $request ): bool|WP_Error {
		$allowed = $this->thread_participant_permissions_check( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$message = $this->get_message_row( (int) $request->get_param( 'message_id' ) );
		if ( ! $message || (int) $message->thread_id !== (int) $request->get_param( 'thread_id' ) ) {
			return new WP_Error( 'not_found', __( 'Message not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}

		if ( (int) $message->sender_user_id !== get_current_user_id() ) {
			return new WP_Error( 'rest_forbidden', __( 'You can only change your own messages.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		return $this->attachments_permissions_check( $request );
	}

	/**
	 * Whether either user has blocked the other.
	 *
	 * @param int $user_a User A.
	 * @param int $user_b User B.
	 * @return bool
	 */
	private function is_blocked_between( int $user_a, int $user_b ): bool {
		if ( ! $user_a || ! $user_b ) {
			return false;
		}

		global $wpdb;
		$table     = $wpdb->prefix . 'compro_friends';
		$cache_key = compro_cache_key( 'Messages::is_blocked_between', array( min( $user_a, $user_b ), max( $user_a, $user_b ) ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT 1 FROM %i WHERE status = 'blocked' AND ( ( user_id = %d AND friend_user_id = %d ) OR ( user_id = %d AND friend_user_id = %d ) ) LIMIT 1",
					$table,
					$user_a,
					$user_b,
					$user_b,
					$user_a
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}

		return ! empty( $cached );
	}

	// -----------------------------------------------------------------------
	// REST callbacks
	// -----------------------------------------------------------------------

	/**
	 * GET /messages/threads — list current user threads.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_threads( WP_REST_Request $request ): WP_REST_Response {
		$user_id      = get_current_user_id();
		$per_page     = (int) $request->get_param( 'per_page' );
		$last_item_id = (int) $request->get_param( 'last_item_id' );

		$query_args = array(
			'user_id'      => $user_id,
			'last_item_id' => $last_item_id,
		);

		$query = $this->build_query( $per_page, $query_args );
		$items = array_map( function ( $row ) use ( $user_id ) {
			return $this->prepare_thread( $row, $user_id );
		}, $query->results );

		$meta_data = $this->get_threads_metadata( $last_item_id, $per_page, $query_args );

		$total = isset( $meta_data['total_items'] ) ? $meta_data['total_items'] : 0;

		$meta = array(
			'total_items'  => $total,
			'total_unread' => isset( $meta_data['total_unread'] ) ? $meta_data['total_unread'] : 0,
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
	 * GET /messages/threads/{thread_id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_thread( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id   = get_current_user_id();
		$thread_id = (int) $request->get_param( 'thread_id' );

		if ( ! $this->user_in_thread( $thread_id, $user_id ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Not a participant.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		$thread = $this->get_thread_row( $thread_id );
		if ( ! $thread ) {
			return new WP_Error( 'not_found', __( 'Thread not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}

		return new WP_REST_Response( $this->prepare_thread( $thread, $user_id ), 200 );
	}

	/**
	 * POST /messages/threads — create or fetch a direct thread.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_thread( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id      = get_current_user_id();
		$recipient_id = (int) $request->get_param( 'recipient_id' );

		if ( $recipient_id <= 0 || $recipient_id === $user_id ) {
			return new WP_Error( 'invalid_recipient', __( 'Invalid recipient.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		if ( ! get_userdata( $recipient_id ) ) {
			return new WP_Error( 'no_user', __( 'Recipient not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}

		$thread_id = $this->find_or_create_direct_thread( $user_id, $recipient_id );
		if ( ! $thread_id ) {
			return new WP_Error( 'thread_failed', __( 'Could not create thread.', 'truecommunity' ), array( 'status' => 500 ) );
		}

		$thread = $this->get_thread_row( $thread_id );

		return new WP_REST_Response(
			array( 'item' => $this->prepare_thread( $thread, $user_id ) ),
			200
		);
	}

	/**
	 * GET /messages/threads/{thread_id}/messages.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_thread_messages( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;

		$user_id      = get_current_user_id();
		$thread_id    = (int) $request->get_param( 'thread_id' );
		$per_page     = (int) $request->get_param( 'per_page' );
		$last_item_id = (int) $request->get_param( 'last_item_id' );
		$after_id     = (int) $request->get_param( 'after_id' );

		if ( ! $this->user_in_thread( $thread_id, $user_id ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Not a participant.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		$query_args = array(
			'thread_id'    => $thread_id,
			'after_id'     => $after_id,
			'last_item_id' => $last_item_id,
		);

		$rows  = $this->build_messages_query( $per_page, $query_args );
		$items = array_map( array( $this, 'prepare_message' ), $rows );

		$meta_data = $this->get_messages_metadata( $last_item_id, $per_page, $query_args );

		$total = isset( $meta_data['total_items'] ) ? $meta_data['total_items'] : 0;

		$meta = array(
			'total_items'  => $total,
			'has_more'     => isset( $meta_data['has_more'] ) ? $meta_data['has_more'] : false,
			'last_item_id' => null,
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
	 * POST /messages/threads/{thread_id}/messages — send a message.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send_message( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;

		$user_id      = get_current_user_id();
		$thread_id    = (int) $request->get_param( 'thread_id' );
		$content      = trim( (string) $request->get_param( 'content' ) );
		$type         = sanitize_text_field( (string) $request->get_param( 'message_type' ) );
		$attachments  = (array) $request->get_param( 'attachments' );

		if ( ! $this->user_in_thread( $thread_id, $user_id ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Not a participant.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		// Normalize attachments — sanitize and split into images/files.
		$image_exts  = array( 'jpg', 'jpeg', 'png', 'gif', 'webp' );
		$normalized  = array();
		$has_image   = false;
		$has_non_img = false;
		foreach ( $attachments as $att ) {
			// The URL comes from the (permission-checked) attachment id, never from the client.
			$id   = isset( $att['id'] )   ? (int) $att['id'] : 0;
			$url  = $id ? (string) wp_get_attachment_url( $id ) : '';
			$name = isset( $att['name'] ) ? sanitize_text_field( (string) $att['name'] ) : '';
			if ( $url === '' ) {
				continue;
			}
			$ext       = strtolower( pathinfo( wp_parse_url( $url, PHP_URL_PATH ) ?: $url, PATHINFO_EXTENSION ) );
			$is_image  = in_array( $ext, $image_exts, true );
			$has_image = $has_image || $is_image;
			$has_non_img = $has_non_img || ! $is_image;
			if ( $name === '' ) {
				$name = basename( wp_parse_url( $url, PHP_URL_PATH ) ?: $url );
			}
			$normalized[] = array(
				'url'  => $url,
				'id'   => $id ?: null,
				'name' => $name,
				'ext'  => $ext,
				'type' => $is_image ? 'image' : 'file',
			);
		}

		if ( $content === '' && empty( $normalized ) ) {
			return new WP_Error( 'empty', __( 'Message content or attachment is required.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		// Determine message type from attachments.
		if ( ! empty( $normalized ) && $type === 'text' ) {
			if ( $has_image && ! $has_non_img ) {
				$type = 'image';
			} elseif ( $has_non_img && ! $has_image ) {
				$type = 'file';
			} else {
				$type = 'mixed';
			}
		}

		// Build meta_data with attachments array.
		$meta_data = null;
		if ( ! empty( $normalized ) ) {
			$meta_data = wp_json_encode( array( 'attachments' => $normalized ) );
		}

		$messages_table = $wpdb->base_prefix . 'compro_messages';
		$threads_table  = $wpdb->base_prefix . 'compro_message_threads';

		$now = current_time( 'mysql' );

		$row_data = array(
			'thread_id'      => $thread_id,
			'sender_user_id' => $user_id,
			'message_type'   => $type ?: 'text',
			'content'        => wp_kses_post( $content ),
			'created_at'     => $now,
		);

		if ( null !== $meta_data ) {
			$row_data['meta_data'] = $meta_data;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$inserted = $wpdb->insert( $messages_table, $row_data );
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( ! $inserted ) {
			return new WP_Error( 'send_failed', __( 'Failed to send message.', 'truecommunity' ), array( 'status' => 500 ) );
		}

		$message_id = (int) $wpdb->insert_id;

		// Update thread last_message pointers.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->update(
			$threads_table,
			array(
				'last_message_id' => $message_id,
				'last_message_at' => $now,
			),
			array( 'id' => $thread_id )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		// Mark sender's own read cursor.
		$participants_table = $wpdb->base_prefix . 'compro_message_participants';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->update(
			$participants_table,
			array( 'last_read_message_id' => $message_id ),
			array(
				'thread_id' => $thread_id,
				'user_id'   => $user_id,
			)
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		$cache_key = compro_cache_key( 'Messages::send_message', array( $message_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $messages_table, $message_id )
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$row = $cached;

		return new WP_REST_Response(
			array(
				'item' => $this->prepare_message( $row ),
			),
			200
		);
	}

	/**
	 * PUT/PATCH /messages/threads/{thread_id}/messages/{message_id} — edit a message.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_message( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;

		$user_id     = get_current_user_id();
		$thread_id   = (int) $request->get_param( 'thread_id' );
		$message_id  = (int) $request->get_param( 'message_id' );
		$content     = trim( (string) $request->get_param( 'content' ) );
		$attachments = (array) $request->get_param( 'attachments' );

		if ( ! $this->user_in_thread( $thread_id, $user_id ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Not a participant.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		if ( $content === '' && empty( $attachments ) ) {
			return new WP_Error( 'empty', __( 'Message content or attachment is required.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		$messages_table = $wpdb->base_prefix . 'compro_messages';

		$cache_key = compro_cache_key( 'Messages::update_message', array( $message_id, $thread_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND thread_id = %d", $messages_table, $message_id, $thread_id )
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing = $cached;

		if ( ! $existing ) {
			return new WP_Error( 'not_found', __( 'Message not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}

		if ( (int) $existing->sender_user_id !== $user_id ) {
			return new WP_Error( 'rest_forbidden', __( 'You can only edit your own messages.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		// Normalize attachments — sanitize and split into images/files.
		$image_exts  = array( 'jpg', 'jpeg', 'png', 'gif', 'webp' );
		$normalized  = array();
		$has_image   = false;
		$has_non_img = false;
		foreach ( $attachments as $att ) {
			// The URL comes from the (permission-checked) attachment id, never from the client.
			$id   = isset( $att['id'] )   ? (int) $att['id'] : 0;
			$url  = $id ? (string) wp_get_attachment_url( $id ) : '';
			$name = isset( $att['name'] ) ? sanitize_text_field( (string) $att['name'] ) : '';
			if ( $url === '' ) {
				continue;
			}
			$ext       = strtolower( pathinfo( wp_parse_url( $url, PHP_URL_PATH ) ?: $url, PATHINFO_EXTENSION ) );
			$is_image  = in_array( $ext, $image_exts, true );
			$has_image = $has_image || $is_image;
			$has_non_img = $has_non_img || ! $is_image;
			if ( $name === '' ) {
				$name = basename( wp_parse_url( $url, PHP_URL_PATH ) ?: $url );
			}
			$normalized[] = array(
				'url'  => $url,
				'id'   => $id ?: null,
				'name' => $name,
				'ext'  => $ext,
				'type' => $is_image ? 'image' : 'file',
			);
		}

		// Determine message type based on content and attachments.
		$type = 'text';
		if ( ! empty( $normalized ) ) {
			if ( $has_image && ! $has_non_img ) {
				$type = 'image';
			} elseif ( $has_non_img && ! $has_image ) {
				$type = 'file';
			} else {
				$type = 'mixed';
			}
		}

		$meta_data = ! empty( $normalized )
			? wp_json_encode( array( 'attachments' => $normalized ) )
			: null;

		$update_data = array(
			'content'      => wp_kses_post( $content ),
			'message_type' => $type,
			'meta_data'    => $meta_data,
			'updated_at'   => current_time( 'mysql' ),
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$updated = $wpdb->update(
			$messages_table,
			$update_data,
			array( 'id' => $message_id )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( false === $updated ) {
			return new WP_Error( 'update_failed', __( 'Failed to update message.', 'truecommunity' ), array( 'status' => 500 ) );
		}

		$cache_key = compro_cache_key( 'Messages::update_message:2', array( $message_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $messages_table, $message_id )
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$row = $cached;

		return new WP_REST_Response(
			array(
				'item' => $this->prepare_message( $row ),
			),
			200
		);
	}

	/**
	 * DELETE /messages/threads/{thread_id}/messages/{message_id} — soft delete a message.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_message( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;

		$user_id    = get_current_user_id();
		$thread_id  = (int) $request->get_param( 'thread_id' );
		$message_id = (int) $request->get_param( 'message_id' );

		if ( ! $this->user_in_thread( $thread_id, $user_id ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Not a participant.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		$messages_table = $wpdb->base_prefix . 'compro_messages';

		$cache_key = compro_cache_key( 'Messages::delete_message', array( $message_id, $thread_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND thread_id = %d", $messages_table, $message_id, $thread_id )
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing = $cached;

		if ( ! $existing ) {
			return new WP_Error( 'not_found', __( 'Message not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}

		if ( (int) $existing->sender_user_id !== $user_id ) {
			return new WP_Error( 'rest_forbidden', __( 'You can only delete your own messages.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$deleted = $wpdb->update(
			$messages_table,
			array( 'is_deleted' => 1 ),
			array( 'id' => $message_id )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( false === $deleted ) {
			return new WP_Error( 'delete_failed', __( 'Failed to delete message.', 'truecommunity' ), array( 'status' => 500 ) );
		}

		// The thread still points at this message when it was the newest one.
		$thread = $this->get_thread_row( $thread_id );
		if ( $thread && (int) $thread->last_message_id === $message_id ) {
			$this->resync_thread_last_message( $thread_id );
		}

		return new WP_REST_Response(
			array(
				'success'    => true,
				'message_id' => $message_id,
			),
			200
		);
	}

	/**
	 * POST /messages/threads/{thread_id}/read — set read cursor to latest message.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function mark_thread_read( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;

		$user_id   = get_current_user_id();
		$thread_id = (int) $request->get_param( 'thread_id' );

		if ( ! $this->user_in_thread( $thread_id, $user_id ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Not a participant.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		$threads_table      = $wpdb->base_prefix . 'compro_message_threads';
		$participants_table = $wpdb->base_prefix . 'compro_message_participants';

		$cache_key = compro_cache_key( 'Messages::mark_thread_read', array( $thread_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare( "SELECT last_message_id FROM %i WHERE id = %d", $threads_table, $thread_id )
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$last_message_id = (int) $cached;

		if ( $last_message_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->update(
				$participants_table,
				array( 'last_read_message_id' => $last_message_id ),
				array(
					'thread_id' => $thread_id,
					'user_id'   => $user_id,
				)
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		}

		return new WP_REST_Response(
			array(
				'success'      => true,
				'total_unread' => $this->compute_total_unread( $user_id ),
			),
			200
		);
	}

	/**
	 * GET /messages/unread-count.
	 *
	 * @return WP_REST_Response
	 */
	public function get_unread_count(): WP_REST_Response {
		return new WP_REST_Response(
			array( 'count' => $this->compute_total_unread( get_current_user_id() ) ),
			200
		);
	}

	// -----------------------------------------------------------------------
	// Heartbeat realtime push
	// -----------------------------------------------------------------------

	/**
	 * Push new messages + thread updates back over the heartbeat tick.
	 *
	 * Client sends:
	 *   data['compro_messages'] = {
	 *     active_thread_id:  int,  // currently open thread
	 *     last_seen_message: int,  // newest message id client has rendered
	 *     last_thread_check: int,  // timestamp of last thread-list refresh
	 *   }
	 *
	 * Server returns under response['compro_messages'].
	 *
	 * @param array  $response  Existing heartbeat response.
	 * @param array  $data      Client payload.
	 * @return array
	 */
	public function heartbeat_received( $response, $data ) {
		if ( ! is_user_logged_in() || empty( $data['compro_messages'] ) || ! is_array( $data['compro_messages'] ) ) {
			return $response;
		}

		$user_id           = get_current_user_id();
		$payload           = $data['compro_messages'];
		$active_thread_id  = isset( $payload['active_thread_id'] ) ? (int) $payload['active_thread_id'] : 0;
		$last_seen_message = isset( $payload['last_seen_message'] ) ? (int) $payload['last_seen_message'] : 0;

		$out = array(
			'unread_count' => $this->compute_total_unread( $user_id ),
			'thread_pings' => $this->get_recent_thread_pings( $user_id ),
		);

		// Push new messages for the actively-open thread.
		if ( $active_thread_id > 0 && $last_seen_message >= 0 && $this->user_in_thread( $active_thread_id, $user_id ) ) {
			$rows = $this->build_messages_query( 50, array(
				'thread_id' => $active_thread_id,
				'after_id'  => $last_seen_message,
			) );
			$out['new_messages'] = array(
				'thread_id' => $active_thread_id,
				'items'     => array_map( array( $this, 'prepare_message' ), $rows ),
			);
		}

		$response['compro_messages'] = $out;

		return $response;
	}

	/**
	 * Recent thread-list pings for a user (threads with new activity in the last 60 seconds).
	 *
	 * @param int $user_id User ID.
	 * @return array
	 */
	private function get_recent_thread_pings( int $user_id ): array {
		global $wpdb;

		$threads_table      = $wpdb->base_prefix . 'compro_message_threads';
		$participants_table = $wpdb->base_prefix . 'compro_message_participants';

		// last_message_at is written with current_time(), so the window must be built from the same clock — not MySQL NOW().
		$since = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) ) - 60 );

		// The 60-second window moves every second, so the window start is part of the key.
		$cache_key = compro_cache_key( 'Messages::get_recent_thread_pings', array( $user_id, $since ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT t.id, t.last_message_id, t.last_message_at, p.last_read_message_id
					FROM %i t
					INNER JOIN %i p ON p.thread_id = t.id AND p.user_id = %d
					WHERE t.last_message_at >= %s
					ORDER BY t.last_message_at DESC
					LIMIT 20",
					$threads_table,
					$participants_table,
					$user_id,
					$since
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$rows = compro_cache_copy( $cached );

		return array_map( function ( $r ) {
			$last_message = null;
			if ( ! empty( $r->last_message_id ) ) {
				$row = $this->get_message_row( (int) $r->last_message_id );
				if ( $row ) {
					$last_message = $this->prepare_message( $row );
				}
			}

			return array(
				'thread_id'            => (int) $r->id,
				'last_message_id'      => (int) $r->last_message_id,
				'last_message_at'      => $r->last_message_at,
				'last_read_message_id' => (int) $r->last_read_message_id,
				'is_unread'            => (int) $r->last_message_id > (int) $r->last_read_message_id,
				'last_message'         => $last_message,
				'time_ago'             => $r->last_message_at
					? human_time_diff( strtotime( $r->last_message_at ), ( current_datetime()->getTimestamp() + current_datetime()->getOffset() ) ) . ' ' . __( 'ago', 'truecommunity' )
					: null,
			);
		}, $rows );
	}

	// -----------------------------------------------------------------------
	// Query builder + meta
	// -----------------------------------------------------------------------

	/**
	 * Build a threads query and return results + raw SQL.
	 *
	 * @param int   $per_page Number of threads to fetch.
	 * @param array $args {
	 *     @type int $user_id      Participant user ID (required).
	 *     @type int $last_item_id Cursor: fetch threads with id < this value.
	 * }
	 * @return object { results: array, request: string }
	 */
	private function build_query( int $per_page, array $args = array() ): object {
		global $wpdb;

		$last_item_id = isset( $args['last_item_id'] ) ? absint( $args['last_item_id'] ) : 0;

		$threads_table      = $wpdb->base_prefix . 'compro_message_threads';
		$participants_table = $wpdb->base_prefix . 'compro_message_participants';

		$user_id = $this->normalize_threads_args( $args )['user_id'];
		$limit   = $per_page > 0 ? $per_page : PHP_INT_MAX;

		// Threads are ordered newest-activity first, so the cursor is the id of the previous page's last thread.
		$result_obj = new \stdClass();
		$cache_key = compro_cache_key( 'Messages::build_query', array( $user_id, $last_item_id, $limit ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT t.* FROM %i t
					INNER JOIN %i p ON p.thread_id = t.id
					WHERE p.user_id = %d AND ( %d = 0 OR t.id < %d )
					ORDER BY COALESCE(t.last_message_at, t.created_at) DESC, t.id DESC
					LIMIT %d',
					$threads_table,
					$participants_table,
					$user_id,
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
	 * Normalize the shared thread-list args, dropping the cursor so counting and
	 * paging always describe the same set of threads.
	 *
	 * @param array $args Keys: user_id.
	 * @return array Normalized args.
	 */
	private function normalize_threads_args( array $args = array() ): array {
		return array(
			'user_id' => isset( $args['user_id'] ) ? absint( $args['user_id'] ) : 0,
		);
	}

	/**
	 * Get total count of threads the user participates in.
	 *
	 * @param array $args Keys: user_id.
	 * @return int Total count of threads.
	 */
	private function get_threads_total( array $args = array() ): int {
		global $wpdb;

		$threads_table      = $wpdb->base_prefix . 'compro_message_threads';
		$participants_table = $wpdb->base_prefix . 'compro_message_participants';

		$user_id = $this->normalize_threads_args( $args )['user_id'];

		$cache_key = compro_cache_key( 'Messages::get_threads_total', array( $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(DISTINCT t.id) FROM %i t
					INNER JOIN %i p ON p.thread_id = t.id
					WHERE p.user_id = %d',
					$threads_table,
					$participants_table,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return (int) $cached;
	}

	/**
	 * Returns cursor-based pagination meta data for threads.
	 *
	 * @param int   $last_item_id ID of the last seen thread (cursor); 0 means first page.
	 * @param int   $per_page     Threads per page.
	 * @param array $args         Keys: user_id.
	 * @return array { total_items: int, has_more: bool, total_unread: int, last_item_id?: int }
	 */
	private function get_threads_metadata( int $last_item_id = 0, int $per_page = 20, array $args = array() ): array {
		$meta_args = $this->normalize_threads_args( $args );

		$total = $this->get_threads_total( $meta_args );

		$has_more             = false;
		$current_page_last_id = null;

		$return_array = array(
			'total_items'  => $total,
			'total_unread' => $this->compute_total_unread( $meta_args['user_id'] ),
		);

		// per_page = -1 returns every thread, so there is never a next page.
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

	// -----------------------------------------------------------------------
	// Internal helpers
	// -----------------------------------------------------------------------

	/**
	 * Fetch a thread row.
	 *
	 * @param int $thread_id Thread ID.
	 * @return object|null
	 */
	private function get_thread_row( int $thread_id ) {
		global $wpdb;

		$table = $wpdb->base_prefix . 'compro_message_threads';

		$cache_key = compro_cache_key( 'Messages::get_thread_row', array( $thread_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $table, $thread_id )
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return $cached;
	}

	/**
	 * Fetch a message row.
	 *
	 * @param int $message_id Message ID.
	 * @return object|null
	 */
	private function get_message_row( int $message_id ) {
		global $wpdb;

		$table = $wpdb->base_prefix . 'compro_messages';

		$cache_key = compro_cache_key( 'Messages::get_message_row', array( $message_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $table, $message_id )
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return $cached;
	}

	/**
	 * Point a thread's last_message_* at its newest visible message.
	 *
	 * Called after a soft delete so the thread list never previews a deleted message.
	 *
	 * @param int $thread_id Thread ID.
	 * @return void
	 */
	private function resync_thread_last_message( int $thread_id ): void {
		global $wpdb;

		$messages_table = $wpdb->base_prefix . 'compro_messages';
		$threads_table  = $wpdb->base_prefix . 'compro_message_threads';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; no WP API available.
		$latest = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, created_at FROM %i WHERE thread_id = %d AND is_deleted = 0 ORDER BY id DESC LIMIT 1",
				$messages_table,
				$thread_id
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->update(
			$threads_table,
			array(
				'last_message_id' => $latest ? (int) $latest->id : null,
				'last_message_at' => $latest ? $latest->created_at : null,
			),
			array( 'id' => $thread_id )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

	/**
	 * Check whether a user is a participant in a thread.
	 *
	 * @param int $thread_id Thread ID.
	 * @param int $user_id   User ID.
	 * @return bool
	 */
	private function user_in_thread( int $thread_id, int $user_id ): bool {
		global $wpdb;

		$table = $wpdb->base_prefix . 'compro_message_participants';

		$cache_key = compro_cache_key( 'Messages::user_in_thread', array( $thread_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT 1 FROM %i WHERE thread_id = %d AND user_id = %d LIMIT 1", $table,
					$thread_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$exists = $cached;

		return (bool) $exists;
	}

	/**
	 * Find existing direct thread between two users, or create one.
	 *
	 * @param int $user_a User A.
	 * @param int $user_b User B.
	 * @return int Thread ID, or 0 on failure.
	 */
	private function find_or_create_direct_thread( int $user_a, int $user_b ): int {
		global $wpdb;

		$threads_table      = $wpdb->base_prefix . 'compro_message_threads';
		$participants_table = $wpdb->base_prefix . 'compro_message_participants';

		// Simple JOIN: find a 'direct' thread where both users are participants.
		$cache_key = compro_cache_key( 'Messages::find_or_create_direct_thread', array( $user_a, $user_b ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT t.id
					FROM %i t
					INNER JOIN %i p1 ON p1.thread_id = t.id AND p1.user_id = %d
					INNER JOIN %i p2 ON p2.thread_id = t.id AND p2.user_id = %d
					WHERE t.type = 'direct'
					LIMIT 1",
					$threads_table,
					$participants_table,
					$user_a,
					$participants_table,
					$user_b
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing = (int) $cached;

		if ( $existing > 0 ) {
			return $existing;
		}

		// Create a new direct thread.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$inserted = $wpdb->insert(
			$threads_table,
			array(
				'type'            => 'direct',
				'creator_user_id' => $user_a,
				'created_at'      => current_time( 'mysql' ),
			),
			array( '%s', '%d', '%s' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( false === $inserted ) {
			return 0;
		}

		$thread_id = (int) $wpdb->insert_id;

		if ( ! $thread_id ) {
			return 0;
		}

		// Add both users as participants.
		foreach ( array( $user_a, $user_b ) as $uid ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->insert(
				$participants_table,
				array(
					'thread_id' => $thread_id,
					'user_id'   => (int) $uid,
					'joined_at' => current_time( 'mysql' ),
				),
				array( '%d', '%d', '%s' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		}

		return $thread_id;
	}

	/**
	 * Fetch messages from a thread.
	 *
	 * When $after_id > 0: returns messages with id > after_id (ascending) — for realtime polling.
	 * Else: returns the latest `$per_page+1` messages older than `$last_item_id` (ascending) — for normal load.
	 *
	 * @param int $thread_id    Thread ID.
	 * @param int $per_page     Page size.
	 * @param int $last_item_id Cursor (older-than).
	 * @param int $after_id     Polling cursor (newer-than).
	 * @return array
	 */
	private function build_messages_query( int $per_page, array $args = array() ): array {
		global $wpdb;

		$last_item_id = isset( $args['last_item_id'] ) ? absint( $args['last_item_id'] ) : 0;
		$args         = $this->normalize_messages_args( $args );
		$thread_id    = $args['thread_id'];
		$after_id     = $args['after_id'];

		$table = $wpdb->base_prefix . 'compro_messages';

		if ( $after_id > 0 ) {
			$cache_key = compro_cache_key( 'Messages::build_messages_query', array( $thread_id, $after_id, $per_page ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE thread_id = %d AND id > %d AND is_deleted = 0 ORDER BY id ASC LIMIT %d", $table, $thread_id, $after_id, $per_page ) );
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			return (array) compro_cache_copy( $cached );
		}

		if ( $last_item_id > 0 ) {
			$cache_key = compro_cache_key( 'Messages::build_messages_query:2', array( $thread_id, $last_item_id, $per_page ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT * FROM (
							SELECT * FROM %i
							WHERE thread_id = %d AND id < %d AND is_deleted = 0
							ORDER BY id DESC
							LIMIT %d
						) sub ORDER BY id ASC",
						$table,
						$thread_id,
						$last_item_id,
						$per_page
					)
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			return (array) compro_cache_copy( $cached );
		}

		$cache_key = compro_cache_key( 'Messages::build_messages_query:3', array( $thread_id, $per_page ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM (
						SELECT * FROM %i
						WHERE thread_id = %d AND is_deleted = 0
						ORDER BY id DESC
						LIMIT %d
					) sub ORDER BY id ASC",
					$table,
					$thread_id,
					$per_page
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return (array) compro_cache_copy( $cached );
	}

	/**
	 * Normalize the shared message-list args, dropping the cursor so counting and
	 * paging always describe the same set of messages.
	 *
	 * @param array $args Keys: thread_id, after_id.
	 * @return array Normalized args.
	 */
	private function normalize_messages_args( array $args = array() ): array {
		return array(
			'thread_id' => isset( $args['thread_id'] ) ? absint( $args['thread_id'] ) : 0,
			'after_id'  => isset( $args['after_id'] ) ? absint( $args['after_id'] ) : 0,
		);
	}

	/**
	 * Get total count of the visible messages in a thread.
	 *
	 * @param array $args Keys: thread_id.
	 * @return int Total count of messages.
	 */
	private function get_messages_total( array $args = array() ): int {
		global $wpdb;

		$args  = $this->normalize_messages_args( $args );
		$table = $wpdb->base_prefix . 'compro_messages';

		$cache_key = compro_cache_key( 'Messages::get_messages_total', array( $args['thread_id'] ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var( $wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE thread_id = %d AND is_deleted = 0',
				$table,
				$args['thread_id']
			) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return (int) $cached;
	}

	/**
	 * Get metadata for a thread's messages (can be used without an API request).
	 *
	 * The list is rendered oldest-first, so `has_more` means older messages
	 * exist and the cursor is the oldest id on the current page.
	 *
	 * @param int   $last_item_id Optional. Oldest message ID already loaded.
	 * @param int   $per_page     Optional. Number of messages per page.
	 * @param array $args         Optional. Keys: thread_id, after_id.
	 * @return array Array with 'total_items', 'has_more', 'last_item_id' on success.
	 */
	private function get_messages_metadata( int $last_item_id = 0, int $per_page = 20, array $args = array() ): array {
		$meta_args = $this->normalize_messages_args( $args );

		$total = $this->get_messages_total( $meta_args );

		// Polling for newer messages never pages backwards.
		if ( $meta_args['after_id'] > 0 || $per_page < 1 ) {
			return array(
				'total_items' => $total,
				'has_more'    => false,
			);
		}

		$query_args = $meta_args;
		unset( $query_args['after_id'] );
		if ( $last_item_id > 0 ) {
			$query_args['last_item_id'] = $last_item_id;
		}

		$check_rows = $this->build_messages_query( $per_page + 1, $query_args );
		$has_more   = count( $check_rows ) > $per_page;

		if ( $has_more ) {
			// Rows are ASC sorted, so the page is the LAST N (latest) rows.
			$check_rows = array_slice( $check_rows, -$per_page );
		}

		$return_array = array(
			'total_items' => $total,
			'has_more'    => $has_more,
		);

		// Cursor for the next "load older" page is the oldest id in this page.
		if ( $has_more && ! empty( $check_rows ) ) {
			$return_array['last_item_id'] = (int) reset( $check_rows )->id;
		}

		return $return_array;
	}

	/**
	 * Compute the total number of threads that have unread messages for a user.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	private function compute_total_unread( int $user_id ): int {
		global $wpdb;

		$threads_table      = $wpdb->base_prefix . 'compro_message_threads';
		$participants_table = $wpdb->base_prefix . 'compro_message_participants';

		$cache_key = compro_cache_key( 'Messages::compute_total_unread', array( $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i t
					INNER JOIN %i p ON p.thread_id = t.id AND p.user_id = %d
					WHERE t.last_message_id IS NOT NULL AND t.last_message_id > p.last_read_message_id",
					$threads_table,
					$participants_table,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return (int) $cached;
	}

	/**
	 * Get participants of a thread (objects with id, name, avatar).
	 *
	 * @param int $thread_id Thread ID.
	 * @return array
	 */
	private function get_participants( int $thread_id ): array {
		global $wpdb;

		$table = $wpdb->base_prefix . 'compro_message_participants';

		$cache_key = compro_cache_key( 'Messages::get_participants', array( $thread_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results(
				$wpdb->prepare( "SELECT user_id, last_read_message_id, role FROM %i WHERE thread_id = %d", $table, $thread_id )
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$rows = compro_cache_copy( $cached );

		$out = array();
		foreach ( $rows as $r ) {
			$uid    = (int) $r->user_id;
			$out[] = array(
				'id'                   => $uid,
				'name'                 => get_the_author_meta( 'display_name', $uid ),
				'avatar'               => get_avatar_url( $uid, array( 'size' => 96 ) ),
				'role'                 => $r->role,
				'last_read_message_id' => (int) $r->last_read_message_id,
			);
		}
		return $out;
	}

	/**
	 * Prepare a thread row for output.
	 *
	 * @param object $row     DB row.
	 * @param int    $user_id Viewer ID.
	 * @return array
	 */
	private function prepare_thread( object $row, int $user_id ): array {
		global $wpdb;

		$participants = $this->get_participants( (int) $row->id );

		// For direct threads, "title" / "avatar" is the other participant.
		$other = null;
		if ( $row->type === 'direct' ) {
			foreach ( $participants as $p ) {
				if ( $p['id'] !== $user_id ) {
					$other = $p;
					break;
				}
			}
		}

		// Last message preview.
		$last_message = null;
		if ( ! empty( $row->last_message_id ) ) {
			$last = $this->get_message_row( (int) $row->last_message_id );
			if ( $last ) {
				$last_message = $this->prepare_message( $last );
			}
		}

		// Viewer's read cursor.
		$viewer_last_read = 0;
		foreach ( $participants as $p ) {
			if ( $p['id'] === $user_id ) {
				$viewer_last_read = (int) $p['last_read_message_id'];
				break;
			}
		}

		$is_unread = ! empty( $row->last_message_id ) && (int) $row->last_message_id > $viewer_last_read;

		$time_ago = $row->last_message_at
			? human_time_diff( strtotime( $row->last_message_at ), ( current_datetime()->getTimestamp() + current_datetime()->getOffset() ) ) . ' ' . __( 'ago', 'truecommunity' )
			: null;

		$other_username = '';
		if ( $other ) {
			$compro_users_table = $wpdb->base_prefix . 'compro_users';
			
			$cache_key = compro_cache_key( 'Messages::prepare_thread:2', array( $other['id'] ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_var(
					$wpdb->prepare( "SELECT user_name FROM %i WHERE user_id = %d", $compro_users_table, $other['id'] )
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$other_username = (string) $cached;
		}

		return array(
			'id'              => (int) $row->id,
			'type'            => $row->type,
			'title'           => $row->title ?: ( $other['name'] ?? '' ),
			'avatar'          => $other['avatar'] ?? null,
			'other_user_id'   => $other['id'] ?? null,
			'other_username'  => $other_username ?: '',
			'creator_user_id' => (int) $row->creator_user_id,
			'participants'    => $participants,
			'last_message'    => $last_message,
			'last_message_at' => $row->last_message_at,
			'time_ago'        => $time_ago,
			'is_unread'       => $is_unread,
			'viewer_last_read_message_id' => $viewer_last_read,
			'created_at'      => $row->created_at,
			// Keys required by createEntityCommonStore normalizer:
			'date'            => $row->last_message_at ?: $row->created_at,
		);
	}

	/**
	 * Prepare a message row for output.
	 *
	 * @param object $row DB row.
	 * @return array
	 */
	private function prepare_message( object $row ): array {
		$sender_id     = (int) $row->sender_user_id;
		$sender_name   = get_the_author_meta( 'display_name', $sender_id );
		$sender_avatar = get_avatar_url( $sender_id, array( 'size' => 48 ) );

		$time_ago = $row->created_at
			? human_time_diff( strtotime( $row->created_at ), ( current_datetime()->getTimestamp() + current_datetime()->getOffset() ) ) . ' ' . __( 'ago', 'truecommunity' )
			: null;

		$meta   = $row->meta_data ? json_decode( $row->meta_data, true ) : null;
		$images = array();
		$files  = array();

		if ( is_array( $meta ) ) {
			// New format: meta_data.attachments = [{ url, id, name, ext, type }, ...]
			if ( isset( $meta['attachments'] ) && is_array( $meta['attachments'] ) ) {
				foreach ( $meta['attachments'] as $att ) {
					$url = isset( $att['url'] ) ? (string) $att['url'] : '';
					if ( $url === '' ) {
						continue;
					}
					$id   = isset( $att['id'] )   ? (int) $att['id'] : 0;
					$name = isset( $att['name'] ) ? (string) $att['name'] : basename( wp_parse_url( $url, PHP_URL_PATH ) ?: $url );
					$ext  = isset( $att['ext'] )  ? (string) $att['ext']  : strtolower( pathinfo( $url, PATHINFO_EXTENSION ) );
					if ( ( $att['type'] ?? '' ) === 'image' ) {
						$images[] = array(
							'id'  => $id ?: $url,
							'url' => $url,
							'alt' => $name,
						);
					} else {
						$mime = $id ? get_post_mime_type( $id ) : '';
						if ( ! $mime ) {
							$mime = $ext ? ( $ext . ' file' ) : 'file';
						}
						$files[] = array(
							'id'       => $id ?: $url,
							'url'      => $url,
							'name'     => $name,
							'mimeType' => $mime,
						);
					}
				}
			} elseif ( isset( $meta['attachment_url'] ) ) {
				// Legacy single-attachment format — convert on the fly.
				$url  = (string) $meta['attachment_url'];
				$id   = isset( $meta['attachment_id'] ) ? (int) $meta['attachment_id'] : 0;
				$name = basename( wp_parse_url( $url, PHP_URL_PATH ) ?: $url );
				$ext  = strtolower( pathinfo( $url, PATHINFO_EXTENSION ) );
				if ( in_array( $ext, array( 'jpg', 'jpeg', 'png', 'gif', 'webp' ), true ) ) {
					$images[] = array( 'id' => $id ?: $url, 'url' => $url, 'alt' => $name );
				} else {
					$mime = $id ? get_post_mime_type( $id ) : '';
					if ( ! $mime ) {
						$mime = $ext ? ( $ext . ' file' ) : 'file';
					}
					$files[] = array(
						'id'       => $id ?: $url,
						'url'      => $url,
						'name'     => $name,
						'mimeType' => $mime,
					);
				}
			}
		}

		return array(
			'id'             => (int) $row->id,
			'thread_id'      => (int) $row->thread_id,
			'sender_user_id' => $sender_id,
			'sender_name'    => $sender_name,
			'sender_avatar'  => $sender_avatar,
			'message_type'   => $row->message_type,
			'content'        => compro_strip_mention_emails( (string) $row->content ),
			'images'         => $images,
			'files'          => $files,
			'meta_data'      => $meta,
			'is_mine'        => $sender_id === get_current_user_id(),
			'time_ago'       => $time_ago,
			'created_at'     => $row->created_at,
			'updated_at'     => isset( $row->updated_at ) ? $row->updated_at : null,
			'date'           => $row->created_at,
		);
	}
}
