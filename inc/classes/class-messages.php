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
 *   POST   /messages/groups                          — create a group thread
 *   PATCH  /messages/threads/{thread_id}             — rename a group thread
 *   POST   /messages/threads/{thread_id}/participants           — add group members
 *   DELETE /messages/threads/{thread_id}/participants/{user_id} — remove a member / leave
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

		// Keep a community group's member chat in step with its membership.
		add_action( 'compro_group_member_added', array( $this, 'sync_group_chat_member' ), 10, 3 );
		add_action( 'compro_group_member_removed', array( $this, 'sync_group_chat_member' ), 10, 2 );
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
						'type'         => array(
							'type'    => 'string',
							'default' => '',
							'enum'    => array( '', 'direct', 'group' ),
						),
						'search'       => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Match the group name or another member\'s name.', 'truecommunity' ),
						),
						'has_messages' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Skip conversations nobody has written in yet.', 'truecommunity' ),
						),
						'search'       => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Match the group name or a member name.', 'truecommunity' ),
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

		// GET /messages/threads/{thread_id}, PATCH to rename a group.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/threads/(?P<thread_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_thread' ),
					'permission_callback' => array( $this, 'thread_participant_permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_group' ),
					'permission_callback' => array( $this, 'group_admin_permissions_check' ),
					'args'                => array(
						'title' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
			)
		);

		$this->register_group_routes();
		$this->register_community_group_routes();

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

		$user_id   = get_current_user_id();
		$thread_id = (int) $request->get_param( 'thread_id' );
		$thread    = $this->get_thread_row( $thread_id );

		// A block only closes the direct chat; group chats stay usable for everyone else.
		if ( ! $thread || 'group' !== $thread->type ) {
			foreach ( $this->get_participants( $thread_id ) as $participant ) {
				if ( $participant['id'] !== $user_id && $this->is_blocked_between( $user_id, $participant['id'] ) ) {
					return new WP_Error( 'compro_user_blocked', __( 'You cannot message this user.', 'truecommunity' ), array( 'status' => 403 ) );
				}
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

		// Group activity notices ("X added Y") are not user content.
		if ( 'system' === $message->message_type ) {
			return new WP_Error( 'rest_forbidden', __( 'This message cannot be changed.', 'truecommunity' ), array( 'status' => 403 ) );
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
			'type'         => (string) $request->get_param( 'type' ),
			'search'       => (string) $request->get_param( 'search' ),
			'has_messages' => (bool) $request->get_param( 'has_messages' ),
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
		$attachments  = array_slice( (array) $request->get_param( 'attachments' ), 0, \Compro\Classes\Settings\General::get_max_files() );

		// Clients may only send user content; 'system' rows are written by the server.
		if ( ! in_array( $type, array( 'text', 'image', 'file', 'mixed' ), true ) ) {
			$type = 'text';
		}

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
				$name = wp_basename( wp_parse_url( $url, PHP_URL_PATH ) ?: $url );
			}
			$normalized[] = array(
				'url'  => $url,
				'id'   => $id ?: null,
				'name' => $name,
				'ext'  => $ext,
				'type' => $is_image ? 'image' : 'file',
				'blog' => get_current_blog_id(),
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

		$message_id = $this->store_message( $thread_id, $user_id, $type ?: 'text', $content, $meta_data );
		if ( ! $message_id ) {
			return new WP_Error( 'send_failed', __( 'Failed to send message.', 'truecommunity' ), array( 'status' => 500 ) );
		}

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

		// Enforce "Maximum Files Per Upload", but never drop files already on the message.
		$existing_meta = json_decode( (string) $existing->meta_data, true );
		$limit         = max( \Compro\Classes\Settings\General::get_max_files(), count( (array) ( $existing_meta['attachments'] ?? array() ) ) );
		$attachments   = array_slice( $attachments, 0, $limit );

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
				$name = wp_basename( wp_parse_url( $url, PHP_URL_PATH ) ?: $url );
			}
			$normalized[] = array(
				'url'  => $url,
				'id'   => $id ?: null,
				'name' => $name,
				'ext'  => $ext,
				'type' => $is_image ? 'image' : 'file',
				'blog' => get_current_blog_id(),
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
		} elseif ( $active_thread_id > 0 && ! $this->user_in_thread( $active_thread_id, $user_id ) ) {
			// The viewer left or was removed from the open group.
			$out['thread_gone'] = $active_thread_id;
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
					"SELECT t.id, t.type, t.title, t.last_message_id, t.last_message_at, p.last_read_message_id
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

		return array_map( function ( $r ) use ( $user_id ) {
			$last_message = null;
			if ( ! empty( $r->last_message_id ) ) {
				$row = $this->get_message_row( (int) $r->last_message_id );
				if ( $row ) {
					$last_message = $this->prepare_message( $row );
				}
			}

			$ping = array(
				'thread_id'            => (int) $r->id,
				'type'                 => $r->type,
				'last_message_id'      => (int) $r->last_message_id,
				'last_message_at'      => $r->last_message_at,
				'last_read_message_id' => (int) $r->last_read_message_id,
				'is_unread'            => (int) $r->last_message_id > (int) $r->last_read_message_id,
				'last_message'         => $last_message,
				'time_ago'             => $r->last_message_at
					? human_time_diff( strtotime( $r->last_message_at ), ( current_datetime()->getTimestamp() + current_datetime()->getOffset() ) ) . ' ' . __( 'ago', 'truecommunity' )
					: null,
			);

			// Group name and member count can change with any activity notice.
			if ( 'group' === $r->type ) {
				$participants               = $this->get_participants( (int) $r->id );
				$ping['title']              = $this->get_group_title( $r, $participants, $user_id );
				$ping['participants_count'] = count( $participants );
			}

			return $ping;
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

		$normalized = $this->normalize_threads_args( $args );
		$user_id    = $normalized['user_id'];
		$limit      = $per_page > 0 ? $per_page : PHP_INT_MAX;

		// Threads are ordered newest-activity first, so the cursor is the id of the previous page's last thread.
		$result_obj = new \stdClass();
		$cache_key = compro_cache_key( 'Messages::build_query', array( $user_id, $last_item_id, $limit, $normalized['type'], $normalized['search'], $normalized['has_messages'] ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// Keyset cursor on the sort columns, so a page never skips or repeats a thread.
			$head = $wpdb->prepare(
				'SELECT t.* FROM %i t
				INNER JOIN %i p ON p.thread_id = t.id
				LEFT JOIN %i c ON c.id = %d
				WHERE p.user_id = %d
					AND ( %d = 0 OR COALESCE(t.last_message_at, t.created_at) < COALESCE(c.last_message_at, c.created_at)
						OR ( COALESCE(t.last_message_at, t.created_at) = COALESCE(c.last_message_at, c.created_at) AND t.id < c.id ) )',
				$threads_table,
				$participants_table,
				$threads_table,
				$last_item_id,
				$user_id,
				$last_item_id
			);
			$tail = $wpdb->prepare( ' ORDER BY COALESCE(t.last_message_at, t.created_at) DESC, t.id DESC LIMIT %d', $limit );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- Every part is prepared above.
			$cached = $wpdb->get_results( $head . $this->threads_filter_sql( $normalized ) . $tail );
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
	 * @param array $args Keys: user_id, type, search, has_messages.
	 * @return array Normalized args.
	 */
	private function normalize_threads_args( array $args = array() ): array {
		$type = isset( $args['type'] ) ? (string) $args['type'] : '';
		return array(
			'user_id'      => isset( $args['user_id'] ) ? absint( $args['user_id'] ) : 0,
			'type'         => in_array( $type, array( 'direct', 'group' ), true ) ? $type : '',
			'search'       => isset( $args['search'] ) ? mb_substr( trim( sanitize_text_field( (string) $args['search'] ) ), 0, 100 ) : '',
			'has_messages' => ! empty( $args['has_messages'] ) ? 1 : 0,
		);
	}

	/**
	 * SQL filter shared by the thread list and its count (thread alias `t`).
	 *
	 * @param array $normalized Output of normalize_threads_args().
	 * @return string Prepared WHERE fragment starting with AND.
	 */
	private function threads_filter_sql( array $normalized ): string {
		global $wpdb;

		$search = $normalized['search'];

		// Search hits the saved group name or any other member's display name.
		return $wpdb->prepare(
			" AND ( %s = '' OR t.type = %s )
			AND ( %d = 0 OR t.last_message_id IS NOT NULL )
			AND ( %s = '' OR t.title LIKE %s OR EXISTS (
				SELECT 1 FROM %i sp INNER JOIN %i su ON su.ID = sp.user_id
				WHERE sp.thread_id = t.id AND sp.user_id <> %d AND su.display_name LIKE %s
			) )",
			$normalized['type'],
			$normalized['type'],
			$normalized['has_messages'],
			$search,
			'%' . $wpdb->esc_like( $search ) . '%',
			$wpdb->base_prefix . 'compro_message_participants',
			$wpdb->users,
			$normalized['user_id'],
			'%' . $wpdb->esc_like( $search ) . '%'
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

		$normalized = $this->normalize_threads_args( $args );
		$user_id    = $normalized['user_id'];

		$cache_key = compro_cache_key( 'Messages::get_threads_total', array( $user_id, $normalized['type'], $normalized['search'], $normalized['has_messages'] ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			$head = $wpdb->prepare(
				'SELECT COUNT(DISTINCT t.id) FROM %i t
				INNER JOIN %i p ON p.thread_id = t.id
				WHERE p.user_id = %d',
				$threads_table,
				$participants_table,
				$user_id
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- Every part is prepared above.
			$cached = $wpdb->get_var( $head . $this->threads_filter_sql( $normalized ) );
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
		$viewer_role      = '';
		foreach ( $participants as $p ) {
			if ( $p['id'] === $user_id ) {
				$viewer_last_read = (int) $p['last_read_message_id'];
				$viewer_role      = (string) $p['role'];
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

		$title = $row->title ?: ( $other['name'] ?? '' );
		if ( 'group' === $row->type ) {
			$title = $this->get_group_title( $row, $participants, $user_id );
		}

		return array(
			'id'              => (int) $row->id,
			'type'            => $row->type,
			'title'           => $title,
			'custom_title'    => (string) $row->title,
			'viewer_role'     => $viewer_role,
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
				foreach ( $meta['attachments'] as $i => $att ) {
					$url = isset( $att['url'] ) ? (string) $att['url'] : '';
					if ( $url === '' ) {
						continue;
					}
					$id   = isset( $att['id'] )   ? (int) $att['id'] : 0;
					$name = isset( $att['name'] ) ? (string) $att['name'] : wp_basename( wp_parse_url( $url, PHP_URL_PATH ) ?: $url );
					$ext  = isset( $att['ext'] )  ? (string) $att['ext']  : strtolower( pathinfo( $url, PATHINFO_EXTENSION ) );
					// Private message files are only handed out through the access-checked address.
					$url                              = Message_Files::get_instance()->display_url( (array) $att, (int) $row->id );
					$meta['attachments'][ $i ]['url'] = $url;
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
				$name = wp_basename( wp_parse_url( $url, PHP_URL_PATH ) ?: $url );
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

		$content = compro_strip_mention_emails( (string) $row->content );
		if ( 'system' === $row->message_type ) {
			$content = esc_html( $this->get_system_text( is_array( $meta ) ? $meta : array() ) );
		}

		return array(
			'id'             => (int) $row->id,
			'thread_id'      => (int) $row->thread_id,
			'sender_user_id' => $sender_id,
			'sender_name'    => $sender_name,
			'sender_avatar'  => $sender_avatar,
			'message_type'   => $row->message_type,
			'content'        => $content,
			'images'         => $images,
			'files'          => $files,
			'embeds'         => 'system' === $row->message_type ? array() : $this->get_message_embeds( $content ),
			'meta_data'      => $meta,
			'is_mine'        => $sender_id === get_current_user_id(),
			'time_ago'       => $time_ago,
			'created_at'     => $row->created_at,
			'updated_at'     => isset( $row->updated_at ) ? $row->updated_at : null,
			'date'           => $row->created_at,
		);
	}

	// -----------------------------------------------------------------------
	// Group chats
	// -----------------------------------------------------------------------

	/**
	 * Register the group chat routes.
	 *
	 * @return void
	 */
	private function register_group_routes(): void {
		$user_ids_arg = array(
			'type'     => 'array',
			'required' => true,
			'items'    => array( 'type' => 'integer' ),
		);

		// POST /messages/groups
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/groups',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_group' ),
					'permission_callback' => array( $this, 'is_logged_in' ),
					'args'                => array(
						'title'    => array(
							'type'    => 'string',
							'default' => '',
						),
						'user_ids' => $user_ids_arg,
					),
				),
			)
		);

		// POST /messages/threads/{thread_id}/participants
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/threads/(?P<thread_id>[\d]+)/participants',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_group_participants' ),
					'permission_callback' => array( $this, 'group_admin_permissions_check' ),
					'args'                => array(
						'user_ids' => $user_ids_arg,
					),
				),
			)
		);

		// DELETE /messages/threads/{thread_id}/participants/{user_id}
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/threads/(?P<thread_id>[\d]+)/participants/(?P<user_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove_group_participant' ),
					'permission_callback' => array( $this, 'remove_participant_permissions_check' ),
				),
			)
		);
	}

	/**
	 * Most members a group chat may have, creator included.
	 *
	 * @return int
	 */
	private function get_group_max_members(): int {
		/**
		 * Filters the maximum number of members in a group chat.
		 *
		 * @param int $max Maximum members, creator included.
		 */
		return max( 3, (int) apply_filters( 'compro_message_group_max_members', 50 ) );
	}

	/**
	 * Permission check: participant of a group thread (any role).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	private function group_member_permissions_check( WP_REST_Request $request ): bool|WP_Error {
		$allowed = $this->thread_participant_permissions_check( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$thread = $this->get_thread_row( (int) $request->get_param( 'thread_id' ) );
		if ( ! $thread || 'group' !== $thread->type ) {
			return new WP_Error( 'compro_not_group', __( 'This is not a group chat.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		return true;
	}

	/**
	 * Permission check: group admin (rename, add or remove members).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function group_admin_permissions_check( WP_REST_Request $request ): bool|WP_Error {
		$allowed = $this->group_member_permissions_check( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		if ( 'admin' !== $this->get_participant_role( (int) $request->get_param( 'thread_id' ), get_current_user_id() ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Only a group admin can do this.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Permission check for removing a member: anyone may leave, only an admin removes others.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function remove_participant_permissions_check( WP_REST_Request $request ): bool|WP_Error {
		if ( (int) $request->get_param( 'user_id' ) === get_current_user_id() ) {
			return $this->group_member_permissions_check( $request );
		}

		return $this->group_admin_permissions_check( $request );
	}

	/**
	 * POST /messages/groups — create a group chat with the current user as admin.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_group( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;

		$user_id = get_current_user_id();
		$title   = $this->sanitize_group_title( (string) $request->get_param( 'title' ) );

		$member_ids = $this->validate_new_members( (array) $request->get_param( 'user_ids' ), $user_id, array( $user_id ) );
		if ( is_wp_error( $member_ids ) ) {
			return $member_ids;
		}

		if ( count( $member_ids ) < 2 ) {
			return new WP_Error( 'compro_group_too_small', __( 'Choose at least two people for a group chat.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		$now = current_time( 'mysql' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$inserted = $wpdb->insert(
			$wpdb->base_prefix . 'compro_message_threads',
			array(
				'type'            => 'group',
				'title'           => '' !== $title ? $title : null,
				'creator_user_id' => $user_id,
				'created_at'      => $now,
			),
			array( '%s', '%s', '%d', '%s' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		$thread_id = $inserted ? (int) $wpdb->insert_id : 0;
		if ( ! $thread_id ) {
			return new WP_Error( 'thread_failed', __( 'Could not create the group chat.', 'truecommunity' ), array( 'status' => 500 ) );
		}

		$this->insert_participant( $thread_id, $user_id, 'admin', 0 );
		foreach ( $member_ids as $member_id ) {
			$this->insert_participant( $thread_id, $member_id, 'member', 0 );
		}

		$this->add_system_message( $thread_id, $user_id, array( 'event' => 'created' ) );

		return new WP_REST_Response(
			array( 'item' => $this->prepare_thread( $this->get_thread_row( $thread_id ), $user_id ) ),
			201
		);
	}

	/**
	 * PATCH /messages/threads/{thread_id} — rename a group (empty title clears the name).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_group( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;

		$user_id   = get_current_user_id();
		$thread_id = (int) $request->get_param( 'thread_id' );
		$title     = $this->sanitize_group_title( (string) $request->get_param( 'title' ) );
		$thread    = $this->get_thread_row( $thread_id );

		if ( (string) $thread->title !== $title ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$updated = $wpdb->update(
				$wpdb->base_prefix . 'compro_message_threads',
				array( 'title' => '' !== $title ? $title : null ),
				array( 'id' => $thread_id )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

			if ( false === $updated ) {
				return new WP_Error( 'update_failed', __( 'Could not rename the group chat.', 'truecommunity' ), array( 'status' => 500 ) );
			}

			$this->add_system_message( $thread_id, $user_id, array( 'event' => 'renamed', 'title' => $title ) );
		}

		return new WP_REST_Response(
			array( 'item' => $this->prepare_thread( $this->get_thread_row( $thread_id ), $user_id ) ),
			200
		);
	}

	/**
	 * POST /messages/threads/{thread_id}/participants — add people to a group.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function add_group_participants( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id   = get_current_user_id();
		$thread_id = (int) $request->get_param( 'thread_id' );
		$current   = wp_list_pluck( $this->get_participants( $thread_id ), 'id' );

		$member_ids = $this->validate_new_members( (array) $request->get_param( 'user_ids' ), $user_id, $current );
		if ( is_wp_error( $member_ids ) ) {
			return $member_ids;
		}

		if ( empty( $member_ids ) ) {
			return new WP_Error( 'compro_no_new_members', __( 'Everyone you chose is already in this group.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		// New members see the history but only the "added" notice counts as unread.
		$thread    = $this->get_thread_row( $thread_id );
		$last_read = (int) $thread->last_message_id;
		foreach ( $member_ids as $member_id ) {
			$this->insert_participant( $thread_id, $member_id, 'member', $last_read );
		}

		$this->add_system_message( $thread_id, $user_id, array( 'event' => 'added', 'users' => $member_ids ) );

		return new WP_REST_Response(
			array( 'item' => $this->prepare_thread( $this->get_thread_row( $thread_id ), $user_id ) ),
			200
		);
	}

	/**
	 * DELETE /messages/threads/{thread_id}/participants/{user_id} — remove a member, or leave.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function remove_group_participant( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;

		$user_id   = get_current_user_id();
		$thread_id = (int) $request->get_param( 'thread_id' );
		$target_id = (int) $request->get_param( 'user_id' );
		$leaving   = $target_id === $user_id;
		$table     = $wpdb->base_prefix . 'compro_message_participants';

		if ( ! $this->user_in_thread( $thread_id, $target_id ) ) {
			return new WP_Error( 'not_found', __( 'This person is not in the group.', 'truecommunity' ), array( 'status' => 404 ) );
		}

		$was_admin = 'admin' === $this->get_participant_role( $thread_id, $target_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$deleted = $wpdb->delete(
			$table,
			array(
				'thread_id' => $thread_id,
				'user_id'   => $target_id,
			),
			array( '%d', '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( ! $deleted ) {
			return new WP_Error( 'delete_failed', __( 'Could not update the group members.', 'truecommunity' ), array( 'status' => 500 ) );
		}

		$event = $leaving
			? array( 'event' => 'left' )
			: array( 'event' => 'removed', 'users' => array( $target_id ) );

		// A group is never left without an admin: the longest-standing member takes over.
		$remaining = $this->get_participants( $thread_id );
		if ( $was_admin && $remaining && ! in_array( 'admin', wp_list_pluck( $remaining, 'role' ), true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; no WP API available.
			$next_admin = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT user_id FROM %i WHERE thread_id = %d ORDER BY joined_at ASC, id ASC LIMIT 1', $table, $thread_id )
			);
			if ( $next_admin ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$wpdb->update(
					$table,
					array( 'role' => 'admin' ),
					array(
						'thread_id' => $thread_id,
						'user_id'   => $next_admin,
					)
				);
				wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
				$event['new_admin'] = $next_admin;
			}
		}

		if ( $remaining ) {
			$this->add_system_message( $thread_id, $user_id, $event );
		}

		if ( $leaving ) {
			return new WP_REST_Response(
				array(
					'success'      => true,
					'thread_id'    => $thread_id,
					'total_unread' => $this->compute_total_unread( $user_id ),
				),
				200
			);
		}

		return new WP_REST_Response(
			array( 'item' => $this->prepare_thread( $this->get_thread_row( $thread_id ), $user_id ) ),
			200
		);
	}

	/**
	 * Validate people being put in a group.
	 *
	 * @param array $user_ids Requested user IDs.
	 * @param int   $actor_id User doing the adding.
	 * @param int[] $existing IDs already in the group.
	 * @return int[]|WP_Error New member IDs (existing members dropped).
	 */
	private function validate_new_members( array $user_ids, int $actor_id, array $existing ): array|WP_Error {
		$existing = array_map( 'intval', $existing );
		$new_ids  = array();
		foreach ( $user_ids as $raw_id ) {
			$id = absint( $raw_id );
			if ( $id && ! in_array( $id, $existing, true ) && ! in_array( $id, $new_ids, true ) ) {
				$new_ids[] = $id;
			}
		}

		foreach ( $new_ids as $id ) {
			$user = get_userdata( $id );
			if ( ! $user ) {
				return new WP_Error( 'no_user', __( 'One of the people you chose no longer exists.', 'truecommunity' ), array( 'status' => 404 ) );
			}

			if ( $this->is_blocked_between( $actor_id, $id ) ) {
				return new WP_Error(
					'compro_user_blocked',
					/* translators: %s: member display name. */
					sprintf( __( 'You cannot add %s to a group chat.', 'truecommunity' ), $user->display_name ),
					array( 'status' => 403 )
				);
			}
		}

		$max = $this->get_group_max_members();
		if ( count( $existing ) + count( $new_ids ) > $max ) {
			return new WP_Error(
				'compro_group_too_big',
				/* translators: %d: maximum number of members. */
				sprintf( __( 'A group chat can have up to %d people.', 'truecommunity' ), $max ),
				array( 'status' => 400 )
			);
		}

		return $new_ids;
	}

	/**
	 * Trim a group name to plain text of at most 100 characters.
	 *
	 * @param string $title Raw title.
	 * @return string
	 */
	private function sanitize_group_title( string $title ): string {
		return trim( mb_substr( sanitize_text_field( $title ), 0, 100 ) );
	}

	/**
	 * Add a participant row.
	 *
	 * @param int    $thread_id Thread ID.
	 * @param int    $user_id   User ID.
	 * @param string $role      'admin' or 'member'.
	 * @param int    $last_read Read cursor to start from.
	 * @return void
	 */
	private function insert_participant( int $thread_id, int $user_id, string $role, int $last_read ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->insert(
			$wpdb->base_prefix . 'compro_message_participants',
			array(
				'thread_id'            => $thread_id,
				'user_id'              => $user_id,
				'last_read_message_id' => $last_read,
				'role'                 => $role,
				'joined_at'            => current_time( 'mysql' ),
			),
			array( '%d', '%d', '%d', '%s', '%s' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

	/**
	 * A participant's role in a thread ('' when not a participant).
	 *
	 * @param int $thread_id Thread ID.
	 * @param int $user_id   User ID.
	 * @return string
	 */
	private function get_participant_role( int $thread_id, int $user_id ): string {
		foreach ( $this->get_participants( $thread_id ) as $participant ) {
			if ( $participant['id'] === $user_id ) {
				return (string) $participant['role'];
			}
		}
		return '';
	}

	/**
	 * Post a group activity notice and move the thread's last-message pointers to it.
	 *
	 * @param int   $thread_id Thread ID.
	 * @param int   $actor_id  User who did the change.
	 * @param array $event     Keys: event, users?, title?, new_admin?.
	 * @return int Message ID, or 0 on failure.
	 */
	private function add_system_message( int $thread_id, int $actor_id, array $event ): int {
		global $wpdb;

		$now             = current_time( 'mysql' );
		$event['actor'] = $actor_id;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$inserted = $wpdb->insert(
			$wpdb->base_prefix . 'compro_messages',
			array(
				'thread_id'      => $thread_id,
				'sender_user_id' => $actor_id,
				'message_type'   => 'system',
				'content'        => '',
				'meta_data'      => wp_json_encode( array( 'system' => $event ) ),
				'created_at'     => $now,
			)
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		$message_id = $inserted ? (int) $wpdb->insert_id : 0;
		if ( ! $message_id ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->update(
			$wpdb->base_prefix . 'compro_message_threads',
			array(
				'last_message_id' => $message_id,
				'last_message_at' => $now,
			),
			array( 'id' => $thread_id )
		);

		// The actor has seen their own change.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->update(
			$wpdb->base_prefix . 'compro_message_participants',
			array( 'last_read_message_id' => $message_id ),
			array(
				'thread_id' => $thread_id,
				'user_id'   => $actor_id,
			)
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		return $message_id;
	}

	/**
	 * Readable text of a group activity notice.
	 *
	 * @param array $meta Decoded message meta_data.
	 * @return string
	 */
	private function get_system_text( array $meta ): string {
		$event = isset( $meta['system'] ) && is_array( $meta['system'] ) ? $meta['system'] : array();
		$name  = static function ( $id ) {
			$display = $id ? get_the_author_meta( 'display_name', (int) $id ) : '';
			return '' !== $display ? $display : __( 'A former member', 'truecommunity' );
		};

		$actor = $name( $event['actor'] ?? 0 );
		$users = wp_sprintf( '%l', array_map( $name, (array) ( $event['users'] ?? array() ) ) );

		switch ( $event['event'] ?? '' ) {
			case 'created':
				/* translators: %s: member name. */
				$text = sprintf( __( '%s created the group.', 'truecommunity' ), $actor );
				break;
			case 'added':
				/* translators: 1: member name, 2: list of member names. */
				$text = sprintf( __( '%1$s added %2$s.', 'truecommunity' ), $actor, $users );
				break;
			case 'removed':
				/* translators: 1: member name, 2: list of member names. */
				$text = sprintf( __( '%1$s removed %2$s.', 'truecommunity' ), $actor, $users );
				break;
			case 'left':
				/* translators: %s: member name. */
				$text = sprintf( __( '%s left the group.', 'truecommunity' ), $actor );
				break;
			case 'joined':
				/* translators: %s: list of member names. */
				$text = sprintf( __( '%s joined the group.', 'truecommunity' ), $users );
				break;
			case 'renamed':
				$text = '' !== (string) ( $event['title'] ?? '' )
					/* translators: 1: member name, 2: new group name. */
					? sprintf( __( '%1$s named the group "%2$s".', 'truecommunity' ), $actor, $event['title'] )
					/* translators: %s: member name. */
					: sprintf( __( '%s removed the group name.', 'truecommunity' ), $actor );
				break;
			default:
				$text = '';
		}

		if ( ! empty( $event['new_admin'] ) ) {
			/* translators: %s: member name. */
			$text .= ' ' . sprintf( __( '%s is now the group admin.', 'truecommunity' ), $name( $event['new_admin'] ) );
		}

		return trim( $text );
	}

	/**
	 * Group name for a viewer: the saved name, else the other members' names.
	 *
	 * @param object $row          Thread row.
	 * @param array  $participants Prepared participants.
	 * @param int    $user_id      Viewer ID.
	 * @return string
	 */
	private function get_group_title( object $row, array $participants, int $user_id ): string {
		if ( ! empty( $row->title ) ) {
			return (string) $row->title;
		}

		$names = array();
		foreach ( $participants as $participant ) {
			if ( $participant['id'] !== $user_id && '' !== (string) $participant['name'] ) {
				$names[] = $participant['name'];
			}
		}

		if ( ! $names ) {
			return __( 'Group chat', 'truecommunity' );
		}

		if ( count( $names ) > 3 ) {
			$more = count( $names ) - 3;
			/* translators: 1: three member names, 2: number of other members. */
			return sprintf( _n( '%1$s and %2$d other', '%1$s and %2$d others', $more, 'truecommunity' ), implode( ', ', array_slice( $names, 0, 3 ) ), $more );
		}

		return wp_sprintf( '%l', $names );
	}

	/**
	 * Video players for YouTube, Vimeo and Dailymotion links in a message, like BuddyBoss' message embeds.
	 *
	 * @param string $content Message HTML.
	 * @return array[] Up to three { url, embedUrl, provider } items, in link order.
	 */
	private function get_message_embeds( string $content ): array {
		if ( ! preg_match_all( '/<a\s[^>]*href=(["\'])(.*?)\1/i', $content, $matches ) ) {
			return array();
		}

		$embeds = array();
		foreach ( array_unique( $matches[2] ) as $href ) {
			$url   = html_entity_decode( (string) $href, ENT_QUOTES, 'UTF-8' );
			$embed = $this->get_message_embed_url( $url );
			if ( $embed ) {
				$embeds[] = array_merge( array( 'url' => esc_url_raw( $url ) ), $embed );
			}
			if ( count( $embeds ) >= 3 ) {
				break;
			}
		}

		return $embeds;
	}

	/**
	 * Player address for a supported video link.
	 *
	 * @param string $url Link address.
	 * @return array{embedUrl:string, provider:string}|null Null when the link is not a supported video.
	 */
	private function get_message_embed_url( string $url ): ?array {
		$parts = wp_parse_url( $url );
		$host  = strtolower( preg_replace( '/^(www|m)\./', '', (string) ( $parts['host'] ?? '' ) ) );
		$path  = (string) ( $parts['path'] ?? '' );
		wp_parse_str( (string) ( $parts['query'] ?? '' ), $query );

		if ( 'youtube.com' === $host || 'youtu.be' === $host || 'youtube-nocookie.com' === $host ) {
			$id = '';
			if ( 'youtu.be' === $host && preg_match( '#^/([\w-]{11})#', $path, $m ) ) {
				$id = $m[1];
			} elseif ( '/watch' === $path && isset( $query['v'] ) && preg_match( '/^[\w-]{11}$/', (string) $query['v'] ) ) {
				$id = (string) $query['v'];
			} elseif ( preg_match( '#^/(?:shorts|live|embed)/([\w-]{11})#', $path, $m ) ) {
				$id = $m[1];
			}
			if ( '' === $id ) {
				return null;
			}

			// Start time: t=90, t=90s or t=1m30s.
			$start = 0;
			if ( isset( $query['t'] ) && preg_match( '/^(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s?)?$/', (string) $query['t'], $t ) ) {
				$start = (int) ( $t[1] ?? 0 ) * 3600 + (int) ( $t[2] ?? 0 ) * 60 + (int) ( $t[3] ?? 0 );
			}

			return array(
				'embedUrl' => 'https://www.youtube.com/embed/' . $id . ( $start ? '?start=' . $start : '' ),
				'provider' => 'youtube',
			);
		}

		if ( 'vimeo.com' === $host || 'player.vimeo.com' === $host ) {
			if ( ! preg_match( '#^/(?:video/)?(\d+)(?:/([a-f0-9]+))?#', $path, $m ) ) {
				return null;
			}
			// Unlisted videos need their privacy hash.
			$hash = ! empty( $m[2] ) ? $m[2] : ( isset( $query['h'] ) && preg_match( '/^[a-f0-9]+$/', (string) $query['h'] ) ? (string) $query['h'] : '' );

			return array(
				'embedUrl' => 'https://player.vimeo.com/video/' . $m[1] . ( $hash ? '?h=' . $hash : '' ),
				'provider' => 'vimeo',
			);
		}

		if ( ( 'dailymotion.com' === $host && preg_match( '#^/(?:embed/)?video/([a-z0-9]+)#i', $path, $m ) ) || ( 'dai.ly' === $host && preg_match( '#^/([a-z0-9]+)#i', $path, $m ) ) ) {
			return array(
				'embedUrl' => 'https://www.dailymotion.com/embed/video/' . $m[1],
				'provider' => 'dailymotion',
			);
		}

		return null;
	}

	/**
	 * Insert a message, move the thread's last-message pointers and the sender's read cursor.
	 *
	 * @param int         $thread_id Thread ID.
	 * @param int         $user_id   Sender ID.
	 * @param string      $type      Message type (text, image, file, mixed).
	 * @param string      $content   Message text.
	 * @param string|null $meta_data JSON meta (attachments), or null.
	 * @return int Message ID, or 0 on failure.
	 */
	private function store_message( int $thread_id, int $user_id, string $type, string $content, ?string $meta_data = null ): int {
		global $wpdb;

		$now      = current_time( 'mysql' );
		$row_data = array(
			'thread_id'      => $thread_id,
			'sender_user_id' => $user_id,
			'message_type'   => $type,
			'content'        => wp_kses_post( $content ),
			'created_at'     => $now,
		);

		if ( null !== $meta_data ) {
			$row_data['meta_data'] = $meta_data;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$inserted = $wpdb->insert( $wpdb->base_prefix . 'compro_messages', $row_data );
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( ! $inserted ) {
			return 0;
		}

		$message_id = (int) $wpdb->insert_id;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->update(
			$wpdb->base_prefix . 'compro_message_threads',
			array(
				'last_message_id' => $message_id,
				'last_message_at' => $now,
			),
			array( 'id' => $thread_id )
		);

		// The sender has read their own message.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->update(
			$wpdb->base_prefix . 'compro_message_participants',
			array( 'last_read_message_id' => $message_id ),
			array(
				'thread_id' => $thread_id,
				'user_id'   => $user_id,
			)
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		return $message_id;
	}

	// -----------------------------------------------------------------------
	// Community group messages (BuddyBoss "Send Messages" parity)
	// -----------------------------------------------------------------------

	/**
	 * Register the route for messaging a community group's members.
	 *
	 * @return void
	 */
	private function register_community_group_routes(): void {
		// POST /messages/community-groups/{group_id}
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/community-groups/(?P<group_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'send_community_group_message' ),
					'permission_callback' => array( $this, 'community_group_message_permissions_check' ),
					'args'                => array(
						'content'    => array(
							'type'     => 'string',
							'required' => true,
						),
						'recipients' => array(
							'type'        => 'string',
							'default'     => 'all',
							'enum'        => array( 'all', 'selected' ),
							'description' => __( 'Message every member, or only the chosen ones.', 'truecommunity' ),
						),
						'user_ids'   => array(
							'type'    => 'array',
							'default' => array(),
							'items'   => array( 'type' => 'integer' ),
						),
						'delivery'   => array(
							'type'        => 'string',
							'default'     => 'thread',
							'enum'        => array( 'thread', 'individual' ),
							'description' => __( 'One conversation with everyone, or a private message to each person.', 'truecommunity' ),
						),
						'attachments' => array(
							'type'    => 'array',
							'default' => array(),
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_community_group_message_summary' ),
					'permission_callback' => array( $this, 'community_group_message_permissions_check' ),
				),
			)
		);
	}

	/**
	 * Permission check: the group's message setting decides who may message its members.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function community_group_message_permissions_check( WP_REST_Request $request ): bool|WP_Error {
		$logged_in = $this->is_logged_in();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		$group_id = (int) $request->get_param( 'group_id' );
		if ( 'compro_groups' !== get_post_type( $group_id ) ) {
			return new WP_Error( 'rest_group_not_found', __( 'Group not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}

		if ( ! Settings\Modules::is_enabled( 'messages' ) || ! compro_user_can_group_action( $group_id, get_current_user_id(), 'message' ) ) {
			return new WP_Error( 'rest_forbidden', __( 'You are not allowed to message this group\'s members.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		return $this->attachments_permissions_check( $request );
	}

	/**
	 * POST /messages/community-groups/{group_id} — message a group's members.
	 *
	 * "thread" puts everyone in one conversation (the group's own chat when all
	 * members are messaged); "individual" sends each person a private message.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send_community_group_message( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id  = get_current_user_id();
		$group_id = (int) $request->get_param( 'group_id' );
		$content  = trim( wp_kses_post( (string) $request->get_param( 'content' ) ) );
		$delivery = (string) $request->get_param( 'delivery' );
		$to_all   = 'selected' !== $request->get_param( 'recipients' );
		$media    = $this->build_community_message_media( (array) $request->get_param( 'attachments' ) );

		if ( '' === trim( wp_strip_all_tags( $content ) ) && null === $media['meta'] ) {
			return new WP_Error( 'empty', __( 'Write a message or attach a file first.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		// People who blocked each other are left out, as in direct messages.
		$recipients = $this->get_messageable_group_member_ids( $group_id, $user_id );
		if ( ! $to_all ) {
			$chosen     = array_map( 'absint', (array) $request->get_param( 'user_ids' ) );
			$recipients = array_values( array_intersect( $recipients, $chosen ) );
		}

		if ( empty( $recipients ) ) {
			return new WP_Error( 'compro_no_recipients', __( 'There is no one to message.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		if ( 'individual' === $delivery ) {
			$thread_id = 0;
			foreach ( $recipients as $recipient_id ) {
				$thread_id = $this->find_or_create_direct_thread( $user_id, $recipient_id );
				if ( $thread_id ) {
					$this->store_message( $thread_id, $user_id, $media['type'], $content, $media['meta'] );
				}
			}

			return new WP_REST_Response(
				array(
					'delivery'  => 'individual',
					'sent'      => count( $recipients ),
					'to_all'    => $to_all,
					'thread_id' => 1 === count( $recipients ) ? $thread_id : 0,
					'item'      => 1 === count( $recipients ) && $thread_id ? $this->prepare_thread( $this->get_thread_row( $thread_id ), $user_id ) : null,
				),
				200
			);
		}

		if ( $to_all ) {
			$thread_id = $this->get_community_group_thread( $group_id, $user_id, $recipients );
		} elseif ( 1 === count( $recipients ) ) {
			$thread_id = $this->find_or_create_direct_thread( $user_id, $recipients[0] );
		} else {
			$thread_id = $this->find_or_create_selected_members_thread( $group_id, $user_id, $recipients );
		}

		if ( ! $thread_id || ! $this->store_message( $thread_id, $user_id, $media['type'], $content, $media['meta'] ) ) {
			return new WP_Error( 'send_failed', __( 'Failed to send message.', 'truecommunity' ), array( 'status' => 500 ) );
		}

		return new WP_REST_Response(
			array(
				'delivery'  => 'thread',
				'sent'      => count( $recipients ),
				'to_all'    => $to_all,
				'thread_id' => $thread_id,
				'item'      => $this->prepare_thread( $this->get_thread_row( $thread_id ), $user_id ),
			),
			200
		);
	}

	/**
	 * The group's own member chat, created on first use and topped up with missing members.
	 *
	 * @param int   $group_id   Group (post) ID.
	 * @param int   $actor_id   Sender.
	 * @param int[] $member_ids Members to have in the chat (sender excluded).
	 * @return int Thread ID, or 0 on failure.
	 */
	private function get_community_group_thread( int $group_id, int $actor_id, array $member_ids ): int {
		$thread_id = (int) get_post_meta( $group_id, '_compro_group_message_thread_id', true );
		$thread    = $thread_id ? $this->get_thread_row( $thread_id ) : null;

		if ( ! $thread || 'group' !== $thread->type ) {
			$thread_id = $this->create_community_group_thread( $group_id, $actor_id, $member_ids );
			if ( $thread_id ) {
				update_post_meta( $group_id, '_compro_group_message_thread_id', $thread_id );
			}
			return $thread_id;
		}

		$current = array_map( 'intval', wp_list_pluck( $this->get_participants( $thread_id ), 'id' ) );
		$missing = array_values( array_diff( array_unique( array_merge( array( $actor_id ), $member_ids ) ), $current ) );

		if ( $missing ) {
			foreach ( $missing as $member_id ) {
				$this->insert_participant( $thread_id, $member_id, 'member', (int) $thread->last_message_id );
			}
			$this->add_system_message( $thread_id, $actor_id, array( 'event' => 'joined', 'users' => $missing ) );
		}

		return $thread_id;
	}

	/**
	 * Create a group conversation named after a community group.
	 *
	 * @param int   $group_id   Group (post) ID.
	 * @param int   $actor_id   Creator (becomes the chat admin).
	 * @param int[] $member_ids Other people in the chat.
	 * @param bool  $named      Name the chat after the group (false: members' names show instead).
	 * @return int Thread ID, or 0 on failure.
	 */
	private function create_community_group_thread( int $group_id, int $actor_id, array $member_ids, bool $named = true ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$inserted = $wpdb->insert(
			$wpdb->base_prefix . 'compro_message_threads',
			array(
				'type'            => 'group',
				'title'           => $named ? $this->sanitize_group_title( compro_plain_title( $group_id ) ) : null,
				'creator_user_id' => $actor_id,
				'created_at'      => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%d', '%s' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		$thread_id = $inserted ? (int) $wpdb->insert_id : 0;
		if ( ! $thread_id ) {
			return 0;
		}

		$this->insert_participant( $thread_id, $actor_id, 'admin', 0 );
		foreach ( $member_ids as $member_id ) {
			$this->insert_participant( $thread_id, (int) $member_id, 'member', 0 );
		}

		$this->add_system_message( $thread_id, $actor_id, array( 'event' => 'created' ) );

		return $thread_id;
	}

	/**
	 * Add a new active group member to the group's chat, or take out one who left or was blocked.
	 *
	 * Hooked to compro_group_member_added (with a status) and compro_group_member_removed (without).
	 *
	 * @param int    $group_id Group (post) ID.
	 * @param int    $user_id  Member user ID.
	 * @param string $status   New membership status ('' when removed).
	 * @return void
	 */
	public function sync_group_chat_member( $group_id, $user_id, $status = '' ): void {
		global $wpdb;

		$group_id  = (int) $group_id;
		$user_id   = (int) $user_id;
		$thread_id = (int) get_post_meta( $group_id, '_compro_group_message_thread_id', true );
		$thread    = $thread_id ? $this->get_thread_row( $thread_id ) : null;
		if ( ! $thread || 'group' !== $thread->type || ! $user_id ) {
			return;
		}

		$in_thread = $this->user_in_thread( $thread_id, $user_id );

		if ( 'active' === $status ) {
			if ( ! $in_thread ) {
				$this->insert_participant( $thread_id, $user_id, 'member', (int) $thread->last_message_id );
				$this->add_system_message( $thread_id, $user_id, array( 'event' => 'joined', 'users' => array( $user_id ) ) );
			}
			return;
		}

		if ( ! $in_thread ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete(
			$wpdb->base_prefix . 'compro_message_participants',
			array(
				'thread_id' => $thread_id,
				'user_id'   => $user_id,
			),
			array( '%d', '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( $this->get_participants( $thread_id ) ) {
			$this->add_system_message( $thread_id, $user_id, array( 'event' => 'left' ) );
		}
	}
	/**
	 * Active group members the sender may message: not the sender, nobody blocked either way.
	 *
	 * @param int $group_id Group (post) ID.
	 * @param int $user_id  Sender.
	 * @return int[]
	 */
	private function get_messageable_group_member_ids( int $group_id, int $user_id ): array {
		global $wpdb;

		$cache_key = compro_cache_key( 'Messages::get_messageable_group_member_ids', array( $group_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom tables; no WP API available.
			$cached = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT gm.member_id FROM %i gm
					WHERE gm.group_id = %d AND gm.status = 'active' AND gm.member_id <> %d
					AND NOT EXISTS (
						SELECT 1 FROM %i f WHERE f.status = 'blocked'
						AND ( ( f.user_id = %d AND f.friend_user_id = gm.member_id ) OR ( f.user_id = gm.member_id AND f.friend_user_id = %d ) )
					)
					ORDER BY gm.member_id ASC",
					$wpdb->prefix . 'compro_group_members',
					$group_id,
					$user_id,
					$wpdb->prefix . 'compro_friends',
					$user_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}

		return array_map( 'absint', (array) $cached );
	}

	/**
	 * Message type and attachment meta for a group message, from attachment IDs.
	 *
	 * @param array $attachments Items with an id (and optional name); checked by attachments_permissions_check().
	 * @return array{type:string, meta:?string}
	 */
	private function build_community_message_media( array $attachments ): array {
		$image_exts = array( 'jpg', 'jpeg', 'png', 'gif', 'webp' );
		$normalized = array();
		$images     = 0;

		foreach ( array_slice( $attachments, 0, \Compro\Classes\Settings\General::get_max_files() ) as $att ) {
			$id  = is_array( $att ) && isset( $att['id'] ) ? absint( $att['id'] ) : 0;
			$url = $id ? (string) wp_get_attachment_url( $id ) : '';
			if ( '' === $url ) {
				continue;
			}
			$path     = wp_parse_url( $url, PHP_URL_PATH ) ?: $url;
			$ext      = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
			$is_image = in_array( $ext, $image_exts, true );
			$name     = isset( $att['name'] ) ? sanitize_text_field( (string) $att['name'] ) : '';
			$images  += $is_image ? 1 : 0;

			$normalized[] = array(
				'url'  => $url,
				'id'   => $id,
				'name' => '' !== $name ? $name : wp_basename( $path ),
				'ext'  => $ext,
				'type' => $is_image ? 'image' : 'file',
				'blog' => get_current_blog_id(),
			);
		}

		if ( ! $normalized ) {
			return array( 'type' => 'text', 'meta' => null );
		}

		if ( count( $normalized ) === $images ) {
			$type = 'image';
		} elseif ( 0 === $images ) {
			$type = 'file';
		} else {
			$type = 'mixed';
		}

		return array( 'type' => $type, 'meta' => wp_json_encode( array( 'attachments' => $normalized ) ) );
	}

	/**
	 * Reuse the sender's earlier chat with exactly these members of the group, or start one.
	 *
	 * @param int   $group_id   Group (post) ID.
	 * @param int   $actor_id   Sender.
	 * @param int[] $member_ids Chosen members (sender excluded).
	 * @return int Thread ID, or 0 on failure.
	 */
	private function find_or_create_selected_members_thread( int $group_id, int $actor_id, array $member_ids ): int {
		$wanted = array_unique( array_map( 'intval', array_merge( array( $actor_id ), $member_ids ) ) );
		sort( $wanted );

		$known = array_map( 'intval', (array) get_post_meta( $group_id, '_compro_group_selected_threads', true ) );

		foreach ( array_reverse( $known ) as $thread_id ) {
			$thread = $this->get_thread_row( $thread_id );
			if ( ! $thread || 'group' !== $thread->type || ! $this->user_in_thread( $thread_id, $actor_id ) ) {
				continue;
			}
			$current = array_map( 'intval', wp_list_pluck( $this->get_participants( $thread_id ), 'id' ) );
			sort( $current );
			if ( $current === $wanted ) {
				return $thread_id;
			}
		}

		$thread_id = $this->create_community_group_thread( $group_id, $actor_id, $member_ids, false );
		if ( $thread_id ) {
			// Keep the newest few; older chats still live in Messages.
			$known[] = $thread_id;
			update_post_meta( $group_id, '_compro_group_selected_threads', array_slice( $known, -50 ) );
		}

		return $thread_id;
	}

	/**
	 * GET /messages/community-groups/{group_id} — who the sender can reach and the group's chat.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_community_group_message_summary( WP_REST_Request $request ): WP_REST_Response {
		$user_id   = get_current_user_id();
		$group_id  = (int) $request->get_param( 'group_id' );
		$thread_id = (int) get_post_meta( $group_id, '_compro_group_message_thread_id', true );
		$thread    = $thread_id ? $this->get_thread_row( $thread_id ) : null;
		$in_thread = $thread && 'group' === $thread->type && $this->user_in_thread( $thread_id, $user_id );

		return new WP_REST_Response(
			array(
				'recipients'  => count( $this->get_messageable_group_member_ids( $group_id, $user_id ) ),
				'thread_id'   => $in_thread ? $thread_id : 0,
				'max_files'   => \Compro\Classes\Settings\General::get_max_files(),
			),
			200
		);
	}
}
