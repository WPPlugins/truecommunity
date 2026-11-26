<?php
/**
 * Groups handler.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use Compro\Classes\Notifications;
use Compro\Classes\Activity_Logs;
use WP_REST_Controller;
use WP_REST_Server;
use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Groups.
 * Handles groups functionality including REST API endpoints and compro_group_privacy table.
 */
class Groups extends WP_REST_Controller {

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
	protected $rest_base = 'groups';

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register WordPress hooks for groups.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'before_delete_post', array( $this, 'delete_group_privacy_data' ) );
		add_action( 'before_delete_post', array( $this, 'delete_group_relations_data' ) );
		add_action( 'before_delete_post', array( $this, 'delete_group_members_data' ) );
		add_action( 'delete_user', array( $this, 'delete_user_group_data' ), 10, 2 );
	}

	/**
	 * Register the routes for the controller.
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
							'description' => __( 'Unique identifier for the group.', 'truecommunity' ),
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
								'description' => __( 'Unique identifier for the group.', 'truecommunity' ),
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
							'description' => __( 'Unique identifier for the group.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/join',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'join_group' ),
					'permission_callback' => array( $this, 'join_group_permissions_check' ),
					'args'                => array(
						'id' => array(
							'description' => __( 'Unique identifier for the group.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/request-join',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'request_join_group' ),
					'permission_callback' => array( $this, 'request_join_group_permissions_check' ),
					'args'                => array(
						'id' => array(
							'description' => __( 'Unique identifier for the group.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			// Non-Latin names (Bangla, emoji) get percent-encoded slugs, so accept any segment.
			'/' . $this->rest_base . '/by-slug/(?P<slug>[^/]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item_by_slug' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => array(
						'slug' => array(
							'description' => __( 'Group slug (post name).', 'truecommunity' ),
							'type'        => 'string',
							'required'    => true,
						),
					),
				),
			)
		);

		// Single group member: PUT/PATCH /groups/{group_id}/members/{member_id} – status-based (remove, block, unblock, accept_request, reject_request, cancel_invitation).
		// DELETE /groups/{group_id}/members/{member_id} – remove member from group.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/members/(?P<member_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_group_member' ),
					'permission_callback' => array( $this, 'update_group_member_permissions_check' ),
					'args'                => array(
						'id'        => array(
							'description' => __( 'Group ID.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'member_id' => array(
							'description' => __( 'Member (user) ID.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'status'    => array(
							'description' => __( 'Status to set: blocked, accept_request.', 'truecommunity' ),
							'type'        => 'string',
							'required'    => false,
							'enum'        => array( 'remove', 'blocked', 'unblock', 'accept_request', 'reject_request', 'cancel_invitation' ),
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'role'      => array(
							'description' => __( 'New role for the member: admin, moderator, member.', 'truecommunity' ),
							'type'        => 'string',
							'required'    => false,
							'enum'        => array( 'admin', 'moderator', 'member' ),
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_group_member' ),
					'permission_callback' => array( $this, 'delete_group_member_permissions_check' ),
					'args'                => array(
						'id'        => array(
							'description' => __( 'Group ID.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'member_id' => array(
							'description' => __( 'Member (user) ID to remove from the group.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
					),
				),
			)
		);

		// Group members list – only group members can view; only admin can perform actions.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/members',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_group_members' ),
					'permission_callback' => array( $this, 'get_group_members_permissions_check' ),
					'args'                => array(
						'id'        => array(
							'description' => __( 'Group ID.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'per_page'  => array(
							'type'              => 'integer',
							'default'           => 20,
							'minimum'           => 1,
							'maximum'           => 100,
							'sanitize_callback' => 'absint',
						),
						'last_item_id'   => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'search'   => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'role'     => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'status'   => array(
							'type'    => 'string',
							'default' => 'active',
							'enum'    => array( 'active', 'blocked', 'pending', 'invited' ),
						),
					),
				),
			)
		);

		// Search users for invite (exclude current group members). Group admin or moderator.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/invite-users-search',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'invite_users_search' ),
					'permission_callback' => array( $this, 'group_invite_permissions_check' ),
					'args'                => array(
						'id'     => array(
							'description' => __( 'Group ID.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'search' => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'per_page' => array(
							'type'              => 'integer',
							'default'           => 20,
							'minimum'           => 1,
							'maximum'           => 50,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// Update group cover image. Group admin or moderator only.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/cover',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_cover' ),
					'permission_callback' => array( $this, 'update_cover_permissions_check' ),
					'args'                => array(
						'id'             => array(
							'description' => __( 'Group ID.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'cover_image_id' => array(
							'description'       => __( 'Attachment ID for the cover image. Send 0 to remove.', 'truecommunity' ),
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// Update group photo (avatar). Group admin or moderator only.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/avatar',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_avatar' ),
					'permission_callback' => array( $this, 'update_avatar_permissions_check' ),
					'args'                => array(
						'id'              => array(
							'description' => __( 'Group ID.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'avatar_image_id' => array(
							'description'       => __( 'Attachment ID for the group photo. Send 0 to remove.', 'truecommunity' ),
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// Send group invitation (add user with status 'invited', send email). Group admin or moderator.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/invite',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'send_group_invite' ),
					'permission_callback' => array( $this, 'send_group_invite_permissions_check' ),
					'args'                => array(
						'id'      => array(
							'description' => __( 'Group ID.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'user_id' => array(
							'description' => __( 'User ID to invite.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
						'role'    => array(
							'description' => __( 'Group role for the invited user (admin, moderator or member).', 'truecommunity' ),
							'type'        => 'string',
							'required'    => true,
							'enum'        => array( 'admin', 'moderator', 'member' ),
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);
	}

	/**
	 * Search users for invite dropdown: exclude users who are already in the group.
	 *
	 * @param WP_REST_Request $request Request with 'id' (group_id), 'search', 'per_page'.
	 * @return WP_REST_Response|WP_Error
	 */
	public function invite_users_search( $request ) {
		$group_id = (int) $request['id'];
		$search   = isset( $request['search'] ) ? sanitize_text_field( $request['search'] ) : '';
		$per_page = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : 20;

		$post = get_post( $group_id );
		if ( ! $post || 'compro_groups' !== $post->post_type ) {
			return new \WP_Error(
				'rest_group_not_found',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		global $wpdb;
		$members_table = $wpdb->prefix . 'compro_group_members';
		$cache_key = compro_cache_key( 'Groups::invite_users_search', array( $group_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT member_id FROM %i WHERE group_id = %d",
					$members_table,
					$group_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$exclude_ids = $cached;
		$member_ids = array_flip( array_map( 'absint', (array) $exclude_ids ) );
		$per_page   = max( 1, $per_page );
		$batch_size = min( $per_page + count( $member_ids ), 500 );

		// Members are skipped in PHP; a NOT IN over every member does not scale.
		$query_args = array(
			'number'      => $batch_size,
			'offset'      => 0,
			'orderby'     => array(
				'display_name' => 'ASC',
				'ID'           => 'ASC',
			),
			'count_total' => false,
		);

		if ( ! empty( $search ) ) {
			$query_args['search']         = '*' . $search . '*';
			$query_args['search_columns'] = compro_user_search_columns();
		}

		$items = array();
		do {
			$users = ( new \WP_User_Query( $query_args ) )->get_results();

			foreach ( $users as $user ) {
				if ( isset( $member_ids[ (int) $user->ID ] ) || compro_users_blocked_between( get_current_user_id(), (int) $user->ID ) ) {
					continue;
				}

				$items[] = array(
					'id'           => (int) $user->ID,
					'value'        => (int) $user->ID,
					'label'        => $user->display_name ? $user->display_name : $user->user_login,
					'display_name' => $user->display_name,
					'user_email'   => compro_current_user_can_see_email( (int) $user->ID ) ? $user->user_email : '',
				);

				if ( count( $items ) >= $per_page ) {
					break 2;
				}
			}

			$query_args['offset'] += $batch_size;
		} while ( count( $users ) === $batch_size );

		return rest_ensure_response( array( 'items' => $items ) );
	}

	/**
	 * Send group invitation: add user to group with status 'invited' and send email.
	 *
	 * @param WP_REST_Request $request Request with 'id' (group_id), 'user_id', 'role'.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send_group_invite( $request ) {
		$group_id = (int) $request['id'];
		$user_id  = (int) $request['user_id'];
		$role     = isset( $request['role'] ) ? sanitize_text_field( $request['role'] ) : 'member';
		// Always an invitation; the invitee must accept it to become active.
		$status   = 'invited';

		if ( ! in_array( $role, array( 'admin', 'moderator', 'member' ), true ) ) {
			$role = 'member';
		}

		$post = get_post( $group_id );
		if ( ! $post || 'compro_groups' !== $post->post_type ) {
			return new \WP_Error(
				'rest_group_not_found',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$invited_user = get_userdata( $user_id );
		if ( ! $invited_user ) {
			return new \WP_Error(
				'rest_user_not_found',
				__( 'User not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// Do not invite if already in group (any status: active, pending, invited, banned).
		global $wpdb;
		$members_table = $wpdb->prefix . 'compro_group_members';
		$cache_key = compro_cache_key( 'Groups::send_group_invite', array( $group_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE group_id = %d AND member_id = %d LIMIT 1",
					$members_table,
					$group_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$exists = $cached;
		if ( $exists ) {
			return new \WP_Error(
				'rest_user_already_in_group',
				__( 'This user is already in the group.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$added = $this->update_user_role( $group_id, $user_id, $role, $status, 'general' );
		if ( ! $added ) {
			return new \WP_Error(
				'rest_invite_failed',
				__( 'Could not send invitation.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		$this->send_group_invitation_email( $group_id, $user_id, $post, $role );

		// Notify the invited user
		$inviter_id = get_current_user_id();
		$this->maybe_notify_group_invite( $group_id, $user_id, $inviter_id );
		$this->log_group_action( 'group_invite_sent', $inviter_id, $group_id, $user_id );

		return rest_ensure_response( array(
			'success' => true,
			'message'  => __( 'Invitation sent successfully.', 'truecommunity' ),
		) );
	}

	/**
	 * Send email to user when they are invited to a group.
	 *
	 * @param int      $group_id Group (post) ID.
	 * @param int      $user_id  Invited user ID.
	 * @param \WP_Post $post     Group post object.
	 * @param string   $role     Role assigned (admin or member).
	 * @return void
	 */
	protected function send_group_invitation_email( int $group_id, int $user_id, $post, string $role ): void {
		// Respect the "group invite emails" toggle on the Mail settings page.
		if ( ! \Compro\Classes\Settings\Mail::is_enabled( 'group_invite_mail' ) ) {
			return;
		}

		$user   = get_userdata( $user_id );
		$group_title = compro_plain_title( $post );
		$group_link  = get_permalink( $post );
		$inviter_id  = get_current_user_id();
		$inviter     = $inviter_id ? get_userdata( $inviter_id ) : null;
		$inviter_name = $inviter ? $inviter->display_name : __( 'A group admin', 'truecommunity' );

		$subject = sprintf(
			/* translators: 1: site name, 2: group title */
			__( '[%1$s] You have been invited to join the group: %2$s', 'truecommunity' ),
			get_bloginfo( 'name' ),
			$group_title
		);

		// Branded HTML body, so the Mail settings (logo, accent colour, footer) apply here too.
		$composer = new Email_Composer();
		$message  = $composer
			->set_preheader( $subject )
			->add_heading(
				sprintf(
					/* translators: %s: recipient display name */
					esc_html__( 'Hi %s,', 'truecommunity' ),
					esc_html( $user ? $user->display_name : '' )
				)
			)
			->add_paragraph(
				sprintf(
					/* translators: 1: inviter name, 2: group title */
					esc_html__( 'You have been invited by %1$s to join the group "%2$s".', 'truecommunity' ),
					esc_html( $inviter_name ),
					esc_html( $group_title )
				)
			)
			->add_button( __( 'View Group', 'truecommunity' ), $group_link )
			->render();

		// Queue for delivery after the response is sent so a slow SMTP call never
		// delays the invite request.
		Deferred_Mailer::queue( $user->user_email, $subject, $message, Email::build_headers() );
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
		$logged_in = compro_rest_logged_in_check();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		$user_id = get_current_user_id();

		// GET /groups/{id}: active members only (private/locked UI is rendered from the by-slug route).
		$url_params = $request->get_url_params();
		if ( ! isset( $url_params['slug'] ) ) {
			$post = $this->get_published_group( (int) $request['id'] );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			if ( ! compro_has_user_group_access_permission( $post->ID, $user_id ) ) {
				return new \WP_Error(
					'rest_group_blocked',
					__( 'You do not have access permission to this group.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
			return true;
		}

		$post = $this->get_published_group_by_slug( (string) $url_params['slug'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( compro_is_user_blocked_from_group( $post->ID, $user_id ) ) {
			return new \WP_Error(
				'rest_group_blocked',
				__( 'You have been blocked from this group.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		// Locked groups stay hidden from anyone without a membership row, same as the groups list.
		if ( ! $this->current_user_can_see_locked_group( $post ) ) {
			return new \WP_Error(
				'rest_post_invalid_slug',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		return true;
	}

	/**
	 * Resolve a published group by ID.
	 *
	 * @param int $group_id Group (post) ID.
	 * @return \WP_Post|WP_Error
	 */
	protected function get_published_group( int $group_id ) {
		$post = get_post( $group_id );
		if ( ! $post || 'compro_groups' !== $post->post_type || 'publish' !== $post->post_status ) {
			return new \WP_Error(
				'rest_post_invalid_id',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}
		return $post;
	}

	/**
	 * Resolve a published group by slug.
	 *
	 * @param string $slug Group slug.
	 * @return \WP_Post|WP_Error
	 */
	protected function get_published_group_by_slug( string $slug ) {
		$slug  = sanitize_title( $slug );
		$posts = $slug ? get_posts(
			array(
				'post_type'      => 'compro_groups',
				'post_status'    => 'publish',
				'name'           => $slug,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		) : array();

		if ( empty( $posts ) ) {
			return new \WP_Error(
				'rest_post_invalid_slug',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}
		return get_post( (int) $posts[0] );
	}

	/**
	 * Whether the current user may see a group when it is locked (creator, site admin, or any membership row).
	 *
	 * @param \WP_Post $post Group post.
	 * @return bool
	 */
	protected function current_user_can_see_locked_group( $post ): bool {
		if ( 'locked' !== $this->get_group_privacy( $post->ID ) ) {
			return true;
		}
		$user_id = get_current_user_id();
		return (int) $post->post_author === $user_id
			|| current_user_can( 'manage_options' )
			|| in_array( $this->get_user_group_join_status( $post->ID, $user_id ), array( 'active', 'pending', 'invited' ), true );
	}

	/**
	 * Get a collection of groups.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_items( $request ) {
		$default_per_page = Settings\General::get_content_per_page();
		$per_page         = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : $default_per_page;
		$last_item_id     = isset( $request['last_item_id'] ) && ! empty( $request['last_item_id'] ) ? absint( $request['last_item_id'] ) : 0;
		$author           = isset( $request['author'] ) ? sanitize_text_field( $request['author'] ) : '';
		$context          = isset( $request['context'] ) ? sanitize_text_field( $request['context'] ) : 'all';
		$search           = isset( $request['search'] ) ? sanitize_text_field( $request['search'] ) : '';

		$query_args = array(
			'last_item_id' => $last_item_id,
			'author'       => $author,
		);

		if ( ! empty( $search ) ) {
			$query_args['s'] = $search;
		}

		if ( 'created-groups' === $context ) {
			$user = wp_get_current_user();
			if ( $user->ID ) {
				$query_args['author'] = $user->user_login;
			}
			$query_args['section'] = 'created-groups';
		} elseif ( in_array( $context, array( 'joined-groups', 'sent-requests', 'received-requests' ), true ) ) {
			$query_args['section'] = $context;
		} else {
			// 'all' or any other context: pass section so join/where filters apply correctly.
			$query_args['section'] = 'all';
		}

		$query = $this->build_query( $per_page, $query_args );

		$posts    = $query->posts;
		$has_more = count( $posts ) > $per_page;

		if ( $has_more ) {
			$posts = array_slice( $posts, 0, $per_page );
		}

		$data = array();
		foreach ( $posts as $post ) {
			$item   = $this->prepare_item_for_response( $post, $request );
			$data[] = $this->prepare_response_for_collection( $item );
		}

		// Get metadata using get_metadata_data method (same pattern as Stories).
		$meta_data = $this->get_metadata( $last_item_id, $per_page, $query_args );

		// Prepare meta (same structure as Stories get_items).
		$meta = array(
			'total'    => isset( $meta_data['total_items'] ) ? $meta_data['total_items'] : 0,
			'has_more' => isset( $meta_data['has_more'] ) ? $meta_data['has_more'] : false,
		);
		if ( isset( $meta_data['last_item_id'] ) && ! empty( $meta_data['last_item_id'] ) && $meta['has_more'] ) {
			$meta['last_item_id'] = $meta_data['last_item_id'];
		}

		$total = $meta['total'];

		$response_data = array(
			'items' => $data,
			'meta'  => $meta,
		);

		$response = rest_ensure_response( $response_data );
		$response->header( 'X-WP-Total', $total );
		$response->header( 'X-WP-TotalPages', (int) ceil( $total / $per_page ) );

		return $response;
	}

	/**
	 * Get total count of groups (respects author and post__in filter).
	 *
	 * @param array $args Optional. Arguments array with keys: 'author', 'post__in'.
	 * @return int Total count of groups.
	 */
	private function get_total( array $args = array() ): int {
		$query = $this->build_query( 1, $args );
		return (int) $query->found_posts;
	}

	/**
	 * Get metadata data for groups (can be used without API request).
	 *
	 * @param int   $last_item_id Optional. Last post ID to calculate has_more.
	 * @param int   $per_page     Optional. Number of posts per page.
	 * @param array $args        Optional. Arguments array with keys: 'author', 'post__in'.
	 * @return array Array with 'totalposts', 'has_more', 'last_item_id' on success.
	 */
	public function get_metadata( int $last_item_id = 0, int $per_page = 20, array $args = array() ): array {
		$author  = isset( $args['author'] ) ? $args['author'] : '';
		$post_in = isset( $args['post__in'] ) && is_array( $args['post__in'] ) ? $args['post__in'] : null;
		$meta_args = array( 'author' => $author );

		if ( null !== $post_in ) {
			$meta_args['post__in'] = $post_in;
		}

		if ( ! empty( $args['s'] ) ) {
			$meta_args['s'] = $args['s'];
		}

		if ( ! empty( $args['section'] ) ) {
			$meta_args['section'] = $args['section'];
		}

		// Get total count (respects author and post__in filter).
		$total = $this->get_total( $meta_args );

		$has_more               = false;
		$current_page_last_id   = null;

		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			$query_args = array_merge( $meta_args, array( 'last_item_id' => $last_item_id ) );

			// Fetch per_page + 1 to see if there are more posts available.
			$check_query = $this->build_query( $per_page + 1, $query_args );

			$has_more = count( $check_query->posts ) > $per_page;

			if ( $has_more && ! empty( $check_query->posts ) && count( $check_query->posts ) > $per_page ) {
				$current_page_last_id = isset( $check_query->posts[ $per_page - 1 ]->ID )
					? (int) $check_query->posts[ $per_page - 1 ]->ID
					: null;
			}
		} else {
			$has_more = $total > $per_page;

			if ( $has_more ) {
				$check_query = $this->build_query( $per_page, $meta_args );

				if ( ! empty( $check_query->posts ) ) {
					$last_item           = end( $check_query->posts );
					$current_page_last_id = $last_item ? (int) $last_item->ID : null;
				}
			}
		}

		$return_array = array(
			'total_items' => $total,
			'has_more'   => $has_more,
		);

		if ( $has_more && ! empty( $current_page_last_id ) ) {
			$return_array['last_item_id'] = $current_page_last_id;
		}

		return $return_array;
	}

	/**
	 * Filter posts WHERE clause for cursor-based pagination (ID < last_item_id).
	 *
	 * @param string   $where  The WHERE clause of the query.
	 * @param \WP_Query $query The query object.
	 * @return string Modified WHERE clause.
	 */
	public function filter_posts_by_last_id( $where, $query ) {
		if ( isset( $query->query_vars['last_item_id'] ) && $query->query_vars['last_item_id'] > 0 ) {
			global $wpdb;
			$where .= $wpdb->prepare( " AND {$wpdb->posts}.ID < %d", $query->query_vars['last_item_id'] );
		}
		remove_filter( 'posts_where', array( $this, 'filter_posts_by_last_id' ), 10 );
		return $where;
	}

	/**
	 * Get group IDs where the given user has the given member status.
	 *
	 * @param int    $user_id User (member) ID.
	 * @param string $status  Member status: active, pending, invited.
	 * @return array List of group (post) IDs.
	 */
	private function get_group_ids_by_member_status( int $user_id, string $status ): array {
		if ( ! $user_id || ! in_array( $status, array( 'active', 'pending', 'invited' ), true ) ) {
			return array();
		}
		global $wpdb;
		$table = $wpdb->prefix . 'compro_group_members';
		$cache_key = compro_cache_key( 'Groups::get_group_ids_by_member_status', array( $user_id, $status ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT group_id FROM %i WHERE member_id = %d AND status = %s ORDER BY id DESC",
					$table,
					$user_id,
					$status
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$ids = $cached;
		return array_map( 'absint', (array) $ids );
	}

	/**
	 * Get a single group.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function get_item( $request ) {
		$id   = (int) $request['id'];
		$post = get_post( $id );

		if ( ! $post ) {
			return new \WP_Error(
				'rest_post_invalid_id',
				__( 'Invalid group ID.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		if ( 'compro_groups' !== $post->post_type ) {
			return new \WP_Error(
				'rest_post_invalid_type',
				__( 'Invalid post type.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		if ( 'publish' !== $post->post_status ) {
			return new \WP_Error(
				'rest_post_invalid_status',
				__( 'Group is not published.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$user_id = get_current_user_id();
		if ( ! compro_has_user_group_access_permission( $post->ID, $user_id ) ) {
			return new \WP_Error(
				'rest_group_blocked',
				__( 'You do not have access permission to this group.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		$privacy = $this->get_group_privacy( $post->ID );
		if ( 'locked' === $privacy ) {
			if ( ! compro_has_user_group_access_permission( $post->ID, $user_id ) ) {
				return new \WP_Error(
					'rest_post_invalid_id',
					__( 'Group not found.', 'truecommunity' ),
					array( 'status' => 404 )
				);
			}
		}

		return $this->prepare_item_for_response( $post, $request );
	}

	/**
	 * Get a single group by slug (post_name).
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error on failure.
	 */
	public function get_item_by_slug( $request ) {
		$slug = sanitize_title( $request['slug'] );
		if ( empty( $slug ) ) {
			return new \WP_Error(
				'rest_invalid_slug',
				__( 'Invalid group slug.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$posts = get_posts(
			array(
				'post_type'      => 'compro_groups',
				'post_status'    => 'publish',
				'name'           => $slug,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);

		if ( empty( $posts ) ) {
			return new \WP_Error(
				'rest_post_invalid_slug',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$post = get_post( (int) $posts[0] );
		if ( ! $post ) {
			return new \WP_Error(
				'rest_post_invalid_slug',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$user_id = get_current_user_id();

		// Only deny access if the user is explicitly blocked from this group.
		// Non-members of private/locked groups can still fetch group data so the frontend can render the correct restricted UI.
		if ( $user_id && compro_is_user_blocked_from_group( $post->ID, $user_id ) ) {
			return new \WP_Error(
				'rest_group_blocked',
				__( 'You have been blocked from this group.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		// Locked groups stay hidden from anyone without a membership row, same as the groups list.
		if ( 'locked' === $this->get_group_privacy( $post->ID )
			&& (int) $post->post_author !== $user_id
			&& ! current_user_can( 'manage_options' )
			&& ! in_array( $this->get_user_group_join_status( $post->ID, $user_id ), array( 'active', 'pending', 'invited' ), true ) ) {
			return new \WP_Error(
				'rest_post_invalid_slug',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		return $this->prepare_item_for_response( $post, $request );
	}

	/**
	 * Check if a given request has access to join a group.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error otherwise.
	 */
	public function join_group_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_cannot_join',
				__( 'You must be logged in to join a group.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$post = $this->get_published_group( (int) $request['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$user_id = get_current_user_id();
		if ( compro_is_user_blocked_from_group( $post->ID, $user_id ) ) {
			return new \WP_Error(
				'rest_group_blocked',
				__( 'You have been blocked from this group.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		// Only public groups are open; private/locked need an invitation (active members just get the group back).
		$join_status = $this->get_user_group_join_status( $post->ID, $user_id );
		if ( ! in_array( $join_status, array( 'active', 'invited' ), true ) && 'public' !== $this->get_group_privacy( $post->ID ) ) {
			return new \WP_Error(
				'rest_cannot_join',
				__( 'This group requires an invitation or request to join.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Join a group (add current user as member). For public groups only; private/locked require request/invite.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response with updated group data on success.
	 */
	public function join_group( $request ) {
		$group_id = (int) $request['id'];
		$post     = get_post( $group_id );

		if ( ! $post || 'compro_groups' !== $post->post_type ) {
			return new \WP_Error(
				'rest_post_invalid_id',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		if ( 'publish' !== $post->post_status ) {
			return new \WP_Error(
				'rest_post_invalid_status',
				__( 'Group is not available to join.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$user_id = get_current_user_id();

		$privacy     = $this->get_group_privacy( $group_id );
		$join_status = $this->get_user_group_join_status( $group_id, $user_id );

		if ( 'active' === $join_status ) {
			// Already a member; return current group data.
			return $this->prepare_item_for_response( $post, $request );
		}

		// Invited users can accept the invitation and join regardless of privacy.
		if ( 'invited' !== $join_status && 'public' !== $privacy ) {
			return new \WP_Error(
				'rest_cannot_join',
				__( 'This group requires an invitation or request to join.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		$role  = $this->get_member_role( $group_id, $user_id );
		$added = $this->update_user_role( $group_id, $user_id, $role, 'active', 'general' );
		if ( ! $added ) {
			return new \WP_Error(
				'rest_join_failed',
				__( 'Could not join the group.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		// Notify group creator that someone joined
		$this->maybe_notify_group_join( $group_id, (int) $post->post_author, $user_id );
		$this->log_group_action( 'group_joined', $user_id, $group_id );

		return $this->prepare_item_for_response( $post, $request );
	}

	/**
	 * Check if a given request has access to request to join a group.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error otherwise.
	 */
	public function request_join_group_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_cannot_request_join',
				__( 'You must be logged in to request to join a group.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$post = $this->get_published_group( (int) $request['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( compro_is_user_blocked_from_group( $post->ID, get_current_user_id() ) ) {
			return new \WP_Error(
				'rest_group_blocked',
				__( 'You have been blocked from this group.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		// Existing members / requesters just get the current group state back.
		if ( in_array( $this->get_user_group_join_status( $post->ID, get_current_user_id() ), array( 'active', 'pending' ), true ) ) {
			return true;
		}

		$privacy = $this->get_group_privacy( $post->ID );
		if ( 'public' === $privacy ) {
			return new \WP_Error(
				'rest_use_join',
				__( 'This is a public group. Use Join instead.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Locked groups only accept members by admin invitation.
		if ( 'locked' === $privacy ) {
			return new \WP_Error(
				'rest_locked_group',
				__( 'This group only accepts new members by admin invitation.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Request to join a group (add current user with status 'pending'). For private/locked groups only.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response with updated group data on success.
	 */
	public function request_join_group( $request ) {
		$group_id = (int) $request['id'];
		$post     = get_post( $group_id );

		if ( ! $post || 'compro_groups' !== $post->post_type ) {
			return new \WP_Error(
				'rest_post_invalid_id',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		if ( 'publish' !== $post->post_status ) {
			return new \WP_Error(
				'rest_post_invalid_status',
				__( 'Group is not available.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$user_id = get_current_user_id();

		if ( compro_is_user_blocked_from_group( $group_id, $user_id ) ) {
			return new \WP_Error(
				'rest_group_blocked',
				__( 'You have been blocked from this group.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		$privacy     = $this->get_group_privacy( $group_id );
		$join_status = $this->get_user_group_join_status( $group_id, $user_id );

		// Already an active member or has a pending request — return current state.
		if ( 'active' === $join_status || 'pending' === $join_status ) {
			return $this->prepare_item_for_response( $post, $request );
		}

		// Public groups use the /join endpoint instead.
		if ( 'public' === $privacy ) {
			return new \WP_Error(
				'rest_use_join',
				__( 'This is a public group. Use Join instead.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Locked groups only accept members by admin invitation; unsolicited join requests are not allowed.
		if ( 'locked' === $privacy ) {
			return new \WP_Error(
				'rest_locked_group',
				__( 'This group only accepts new members by admin invitation.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		$added = $this->update_user_role( $group_id, $user_id, 'member', 'pending' );
		if ( ! $added ) {
			return new \WP_Error(
				'rest_request_join_failed',
				__( 'Could not submit join request.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		// Notify group creator that someone requested to join
		$this->maybe_notify_group_join_request( $group_id, (int) $post->post_author, $user_id );
		$this->log_group_action( 'group_join_requested', $user_id, $group_id );

		return $this->prepare_item_for_response( $post, $request );
	}

	/**
	 * Get current user's join status for a group (active, pending, or null if not in table).
	 *
	 * @param int $group_id Group (post) ID.
	 * @param int $user_id  User ID.
	 * @return string|null 'active', 'pending', or null.
	 */
	protected function get_user_group_join_status( int $group_id, int $user_id ) {
		if ( ! $user_id ) {
			return null;
		}
		global $wpdb;
		$table  = $wpdb->prefix . 'compro_group_members';
		$cache_key = compro_cache_key( 'Groups::get_user_group_join_status', array( $group_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT status FROM %i WHERE group_id = %d AND member_id = %d LIMIT 1",
					$table,
					$group_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$status = $cached;
		if ( in_array( $status, array( 'active', 'pending', 'invited', 'blocked' ), true ) ) {
			return $status;
		}
		return null;
	}

	/**
	 * Prepare the item for the REST response.
	 *
	 * @param \WP_Post        $post    Post object.
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response Response object.
	 */
	public function prepare_item_for_response( $post, $request ) {
		$privacy  = $this->get_group_privacy( $post->ID );
		$user_id  = get_current_user_id();
		$raw_status = $this->get_user_group_join_status( $post->ID, $user_id );
		$is_member  = 'active' === $raw_status;
		$is_blocked = 'blocked' === $raw_status;
		$join_status = in_array( $raw_status, array( 'pending', 'invited' ), true ) ? $raw_status : null;

		$current_user_can_manage     = $this->is_user_group_admin( $post->ID, $user_id );
		$current_user_is_moderator   = $this->is_user_group_moderator( $post->ID, $user_id );
		$cover_image_id              = (int) get_post_thumbnail_id( $post->ID );
		$cover_image_url             = $cover_image_id ? get_the_post_thumbnail_url( $post->ID, 'full' ) : '';
		$total_member_count          = $this->get_group_members_count( $post->ID );

		$data = array(
			'id'                           => $post->ID,
			'title'                        => compro_plain_title( $post->ID ),
			'slug'                         => $post->post_name,
			'content'                      => wp_strip_all_tags( $post->post_content ),
			'content_html'                 => wp_kses_post( $post->post_content ),
			'excerpt'                      => get_the_excerpt( $post->ID ),
			'date'                         => $post->post_date,
			'date_gmt'                     => $post->post_date_gmt,
			'modified'                     => $post->post_modified,
			'modified_gmt'                 => $post->post_modified_gmt,
			'author'                       => get_the_author_meta( 'display_name', $post->post_author ),
			'creator_id'                   => (int) $post->post_author,
			'link'                         => get_permalink( $post->ID ),
			'status'                       => $post->post_status,
			'type'                         => $post->post_type,
			'privacy'                      => $privacy,
			'cover_image'                  => $cover_image_url ?: '',
			'cover_image_id'               => $cover_image_id ?: null,
			'total_member_count'           => $total_member_count,
			'current_user_is_member'       => $is_member,
			'current_user_is_blocked'      => $is_blocked,
			'current_user_join_status'     => $join_status,
			'current_user_can_manage'      => $current_user_can_manage,
			'current_user_is_moderator'    => $current_user_is_moderator,
			'current_user_can_update_cover' => $current_user_can_manage || $current_user_is_moderator,
			'current_user_can_delete'      => $user_id && ( (int) $post->post_author === $user_id || current_user_can( 'delete_post', $post->ID ) || $this->is_user_group_admin( $post->ID, $user_id ) ),
			'avatar_image'                 => $this->get_group_avatar_url( $post->ID ),
			'avatar_image_id'              => (int) get_post_meta( $post->ID, '_compro_group_avatar_id', true ) ?: null,
			'settings'                     => compro_get_group_settings( $post->ID ),
			'permissions'                  => array(
				'can_post'             => compro_user_can_group_action( $post->ID, $user_id, 'post' ),
				'can_invite'           => compro_user_can_group_action( $post->ID, $user_id, 'invite' ),
				'can_upload_media'     => compro_user_can_group_action( $post->ID, $user_id, 'media' ),
				'can_upload_documents' => compro_user_can_group_action( $post->ID, $user_id, 'document' ),
				'can_message'          => Settings\Modules::is_enabled( 'messages' ) && compro_user_can_group_action( $post->ID, $user_id, 'message' ),
			),
			'course_count'                 => Settings\Modules::is_enabled( 'courses' ) ? count( $this->get_group_course_ids( $post->ID ) ) : 0,
		);

		$context = ! empty( $request['context'] ) ? $request['context'] : 'view';
		$data    = $this->add_additional_fields_to_object( $data, $request );
		$data    = $this->filter_response_by_context( $data, $context );

		return rest_ensure_response( $data );
	}

	/**
	 * Valid privacy values for groups.
	 *
	 * @var array
	 */
	private static $valid_privacy_values = array( 'public', 'private', 'locked' );

	/**
	 * Get a user's role in a group (any status). Returns 'admin', 'moderator' or 'member'.
	 */
	protected function get_member_role( int $group_id, int $user_id ): string {
		global $wpdb;
		$cache_key = compro_cache_key( 'Groups::get_member_role', array( $group_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT role FROM {$wpdb->prefix}compro_group_members WHERE group_id = %d AND member_id = %d LIMIT 1",
					$group_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$role = $cached;
		return in_array( $role, array( 'admin', 'moderator', 'member' ), true ) ? $role : 'member';
	}

	/**
	 * Check if a user is a group admin (role = admin in group_members).
	 *
	 * @param int $group_id Group (post) ID.
	 * @param int $user_id  User ID.
	 * @return bool True if user is group admin.
	 */
	protected function is_user_group_admin( int $group_id, int $user_id ): bool {
		if ( ! $user_id ) {
			return false;
		}
		// Site administrators manage every group.
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		global $wpdb;
		$table  = $wpdb->prefix . 'compro_group_members';
		$cache_key = compro_cache_key( 'Groups::is_user_group_admin', array( $group_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT role FROM %i WHERE group_id = %d AND member_id = %d AND status = 'active' LIMIT 1",
					$table,
					$group_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$role = $cached;
		return $role === 'admin';
	}

	protected function is_user_group_moderator( int $group_id, int $user_id ): bool {
		if ( ! $user_id ) {
			return false;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'compro_group_members';
		$cache_key = compro_cache_key( 'Groups::is_user_group_moderator', array( $group_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT role FROM %i WHERE group_id = %d AND member_id = %d AND status = 'active' LIMIT 1",
					$table,
					$group_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$role = $cached;
		return $role === 'moderator';
	}

	/**
	 * Permission check: current user must be a member of the group (to view members/blocked/requests).
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error True if member, WP_Error otherwise.
	 */
	public function group_member_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to view group members.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}
		$group_id = (int) $request['id'];
		$post     = get_post( $group_id );
		if ( ! $post || 'compro_groups' !== $post->post_type ) {
			return new \WP_Error(
				'rest_group_not_found',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}
		$user_id = get_current_user_id();
		if ( ! compro_has_user_group_access_permission( $group_id, $user_id ) ) {
			return new \WP_Error(
				'rest_group_blocked',
				__( 'You do not have access permission to this group.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Permission check for GET /groups/{id}/members — blocked, pending and invited lists are for admins/moderators only.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error True if allowed, WP_Error otherwise.
	 */
	public function get_group_members_permissions_check( $request ) {
		$allowed = $this->group_member_permissions_check( $request );
		if ( is_wp_error( $allowed ) || 'active' === $request['status'] ) {
			return $allowed;
		}

		return $this->group_admin_or_moderator_permissions_check( $request );
	}

	/**
	 * Permission check: current user must be a group admin (to perform remove/block/unblock/accept/reject).
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error True if admin, WP_Error otherwise.
	 */
	public function group_admin_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}
		$group_id = (int) $request['id'];
		$post     = get_post( $group_id );
		if ( ! $post || 'compro_groups' !== $post->post_type ) {
			return new \WP_Error(
				'rest_group_not_found',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}
		$user_id = get_current_user_id();
		if ( ! compro_has_user_group_access_permission( $group_id, $user_id ) ) {
			return new \WP_Error(
				'rest_group_blocked',
				__( 'You do not have access permission to this group.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}
		if ( ! $this->is_user_group_admin( $group_id, $user_id ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Only group admins can perform this action.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Permission check: current user must be group admin OR moderator.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error True if allowed, WP_Error otherwise.
	 */
	public function group_admin_or_moderator_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}
		$group_id = (int) $request['id'];
		$post     = get_post( $group_id );
		if ( ! $post || 'compro_groups' !== $post->post_type ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}
		$user_id = get_current_user_id();
		if ( $this->is_user_group_admin( $group_id, $user_id ) || $this->is_user_group_moderator( $group_id, $user_id ) ) {
			return true;
		}
		return new \WP_Error(
			'rest_forbidden',
			__( 'Only group admins and moderators can perform this action.', 'truecommunity' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Permission check for DELETE /groups/{id}/members/{member_id}.
	 * Group admins/moderators can remove non-admin members; any member can leave or cancel own request.
	 */
	public function delete_group_member_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}
		$group_id  = (int) $request['id'];
		$member_id = (int) $request['member_id'];
		$user_id   = get_current_user_id();

		// Allow any member to leave (or cancel their own pending request); a block can't be self-removed.
		if ( $member_id === $user_id ) {
			if ( compro_is_user_blocked_from_group( $group_id, $user_id ) ) {
				return new \WP_Error(
					'rest_group_blocked',
					__( 'You have been blocked from this group.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
			return true;
		}

		// Otherwise require group admin or moderator.
		$allowed = $this->group_admin_or_moderator_permissions_check( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		// Rejecting a join request is for group admins only, as in the Members tab.
		if ( 'pending' === $this->get_user_group_join_status( $group_id, $member_id ) && ! $this->is_user_group_admin( $group_id, $user_id ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Only group admins can answer join requests.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return $this->moderator_target_permissions_check( $group_id, $member_id );
	}

	/**
	 * Permission check for POST /groups/{id}/invite — only group admins may invite someone as admin.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error True if allowed, WP_Error otherwise.
	 */
	public function send_group_invite_permissions_check( $request ) {
		$allowed = $this->group_invite_permissions_check( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$current = get_current_user_id();
		if ( 'member' !== $request['role'] && ! $this->is_user_group_admin( (int) $request['id'], $current ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Only group admins can invite someone as an admin or moderator.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		if ( compro_users_blocked_between( $current, (int) $request['user_id'] ) ) {
			return new \WP_Error(
				'compro_user_blocked',
				__( 'You cannot invite this user.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Permission check for PUT /groups/{id}/members/{member_id} — moderators cannot grant admin or touch admins/the creator.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error True if allowed, WP_Error otherwise.
	 */
	public function update_group_member_permissions_check( $request ) {
		$allowed = $this->group_admin_or_moderator_permissions_check( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$group_id  = (int) $request['id'];
		$member_id = (int) $request['member_id'];
		$current   = get_current_user_id();

		if ( $member_id === $current ) {
			return new \WP_Error(
				'rest_cannot_change_own_role',
				__( 'You cannot change your own membership.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		// Role changes (no status action): group admins only, on active members.
		if ( ! empty( $request['role'] ) && empty( $request['status'] ) ) {
			if ( ! $this->is_user_group_admin( $group_id, $current ) ) {
				return new \WP_Error(
					'rest_forbidden',
					__( 'Only group admins can change member roles.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
			if ( 'active' !== $this->get_user_group_join_status( $group_id, $member_id ) ) {
				return new \WP_Error(
					'rest_member_not_found',
					__( 'Active member not found in this group.', 'truecommunity' ),
					array( 'status' => 404 )
				);
			}
		}

		// Join requests are answered by group admins only, as in the Members tab.
		if ( 'accept_request' === $request['status'] && ! $this->is_user_group_admin( $group_id, $current ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Only group admins can answer join requests.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		if ( 'accept_request' === $request['status'] && 'pending' !== $this->get_user_group_join_status( $group_id, $member_id ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Only pending join requests can be accepted.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return $this->moderator_target_permissions_check( $group_id, $member_id );
	}

	/**
	 * Protect the group creator, and stop a moderator (non-admin) from acting on a group admin.
	 *
	 * @param int $group_id  Group (post) ID.
	 * @param int $member_id Target member (user) ID.
	 * @return bool|WP_Error True if allowed, WP_Error otherwise.
	 */
	protected function moderator_target_permissions_check( int $group_id, int $member_id ) {
		// Nobody but site admins can block, remove or re-role the group creator.
		$post = get_post( $group_id );
		if ( $post && (int) $post->post_author === $member_id && ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'The group creator cannot be changed or removed.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		if ( $this->is_user_group_admin( $group_id, get_current_user_id() ) ) {
			return true;
		}

		// Moderators manage plain members only, never other moderators or admins.
		if ( in_array( $this->get_member_role( $group_id, $member_id ), array( 'admin', 'moderator' ), true ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Moderators can only manage regular members.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Permission check for PUT /groups/{id}/cover.
	 * Group admin or moderator only.
	 */
	public function update_cover_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$group_id = (int) $request['id'];
		$post     = get_post( $group_id );
		if ( ! $post || 'compro_groups' !== $post->post_type ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$user_id = get_current_user_id();
		if ( ! $this->is_user_group_admin( $group_id, $user_id ) && ! $this->is_user_group_moderator( $group_id, $user_id ) ) {
			return new \WP_Error(
				'rest_cannot_update',
				__( 'Only group admins and moderators can update the cover photo.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$cover_image_id = absint( $request['cover_image_id'] );
		if ( $cover_image_id && (int) get_post_thumbnail_id( $group_id ) !== $cover_image_id && ! compro_current_user_can_use_image( $cover_image_id ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You cannot use this image.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Handle PUT /groups/{id}/cover — set or remove the group cover image.
	 */
	public function update_cover( $request ) {
		$group_id       = (int) $request['id'];
		$cover_image_id = isset( $request['cover_image_id'] ) ? absint( $request['cover_image_id'] ) : 0;

		if ( $cover_image_id ) {
			set_post_thumbnail( $group_id, $cover_image_id );
		} else {
			delete_post_thumbnail( $group_id );
		}

		$this->log_group_action( 'group_cover_updated', get_current_user_id(), $group_id );

		$post     = get_post( $group_id );
		$response = $this->prepare_item_for_response( $post, $request );
		return rest_ensure_response( $response );
	}

	/**
	 * Build query for groups with optional cursor pagination and author filter.
	 *
	 * @param int   $per_page Number of posts per page.
	 * @param array $args     Optional query args: last_item_id, author, post__in.
	 * @return \WP_Query Query object.
	 */
	private function build_query( int $per_page, array $args = array() ): \WP_Query {
		$last_item_id = isset( $args['last_item_id'] ) ? absint( $args['last_item_id'] ) : 0;
		$author       = isset( $args['author'] ) ? sanitize_text_field( $args['author'] ) : '';
		$section      = isset( $args['section'] ) ? sanitize_text_field( $args['section'] ) : 'all';

		$query_args = array(
			'post_type'      => 'compro_groups',
			'post_status'    => 'publish',
			'posts_per_page' => $per_page,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'section'        => $section,
		);

		if ( ! empty( $args['s'] ) ) {
			$query_args['s'] = $args['s'];
		}

		if ( ! empty( $author ) ) {
			$author_id = function_exists( 'compro_get_author_to_user_id' ) ? compro_get_author_to_user_id( $author ) : 0;
			if ( $author_id ) {
				$query_args['author'] = $author_id;
			}
		}

		if ( ! empty( $args['post__in'] ) && is_array( $args['post__in'] ) ) {
			$query_args['post__in'] = array_map( 'absint', $args['post__in'] );
			if ( 0 === $last_item_id ) {
				$query_args['orderby'] = 'post__in';
				$query_args['order']   = 'ASC';
			}
		}

		if ( $last_item_id > 0 ) {
			$query_args['last_item_id'] = $last_item_id;
			add_filter( 'posts_where', array( $this, 'filter_posts_by_last_id' ), 10, 2 );
		}

		// Exclude locked groups for non-members (locked = only group members can see).
		add_filter( 'posts_join', array( $this, 'filter_posts_join_for_locked' ), 10, 2 );
		add_filter( 'posts_where', array( $this, 'filter_posts_where_for_locked' ), 10, 2 );

		$query = new \WP_Query( $query_args );

		remove_filter( 'posts_join', array( $this, 'filter_posts_join_for_locked' ), 10 );
		remove_filter( 'posts_where', array( $this, 'filter_posts_where_for_locked' ), 10 );
		if ( $last_item_id > 0 ) {
			remove_filter( 'posts_where', array( $this, 'filter_posts_by_last_id' ), 10 );
		}

		return $query;
	}

	/**
	 * Filter posts JOIN to support locked group visibility.
	 *
	 * @param string   $join  The JOIN clause.
	 * @param \WP_Query $query The query object.
	 * @return string Modified JOIN clause.
	 */
	public function filter_posts_join_for_locked( $join, $query ) {
		if ( isset( $query->query_vars['post_type'] ) && 'compro_groups' === $query->query_vars['post_type'] ) {
			global $wpdb;
			$privacy_table = $wpdb->prefix . 'compro_group_privacy';
			$members_table = $wpdb->prefix . 'compro_group_members';
			$user_id       = get_current_user_id();
			$section       = isset( $query->query_vars['section'] ) ? $query->query_vars['section'] : '';

			$status_map = array(
				'all'             => '',
				'created-groups'  => '',
				'joined-groups'   => 'active',
				'sent-requests'   => 'pending',
				'received-requests' => 'invited',
			);
			$status = $status_map[ $section ];

			// Section filter: for joined-groups / sent-requests / received-requests, join current user's row with that status (alias compro_members for WHERE).
			if ( in_array( $section, array( 'joined-groups', 'sent-requests', 'received-requests' ), true ) && $status ) {
				$join .= $wpdb->prepare(
					" LEFT JOIN %i AS compro_members ON compro_members.group_id = {$wpdb->posts}.ID AND compro_members.status = %s ",
					$members_table,
					$status
				);
			}

			// Current user's membership only (one row per group) to exclude blocked groups and handle locked privacy.
			if ( 'all' === $section ) {
				$join .= " LEFT JOIN {$privacy_table} AS compro_privacy ON compro_privacy.group_id = {$wpdb->posts}.ID ";
				$join .= $wpdb->prepare(
					" LEFT JOIN %i AS compro_members ON compro_members.group_id = {$wpdb->posts}.ID
					AND compro_members.member_id = %d ",
					$members_table,
					$user_id
				);
			}

			if ( 'created-groups' === $section ) {
				$join .= $wpdb->prepare(
					" LEFT JOIN %i AS compro_members ON compro_members.group_id = {$wpdb->posts}.ID AND compro_members.member_id = %d ",
					$members_table,
					$user_id
				);
			}
		}
		return $join;
	}

	/**
	 * Filter posts WHERE to exclude locked groups for non-members.
	 * Locked groups are only visible to group members.
	 *
	 * @param string    $where The WHERE clause.
	 * @param \WP_Query $query The query object.
	 * @return string Modified WHERE clause.
	 */
	public function filter_posts_where_for_locked( $where, $query ) {
		if ( isset( $query->query_vars['post_type'] ) && 'compro_groups' === $query->query_vars['post_type'] ) {
			global $wpdb;
			$section       = isset( $query->query_vars['section'] ) ? $query->query_vars['section'] : '';
			$user_id       = get_current_user_id();

			$status_map = array(
				'all'             => '',
				'created-groups'  => '',
				'joined-groups'   => 'active',
				'sent-requests'   => 'pending',
				'received-requests' => 'invited',
			);
			$status = $status_map[ $section ];


			// WHERE based on JOINs: for joined-groups/sent-requests/received-requests only show groups where current user has that membership status.
			if ( in_array( $section, array( 'joined-groups', 'sent-requests', 'received-requests' ), true ) ) {
				$where .= $wpdb->prepare(
					" AND compro_members.member_id = %d ",
					$user_id
				);
			}

			// For "all": handle locked privacy + exclude blocked users.
			// 1) Exclude blocked users from all groups.
			// 2) Locked groups: only visible to creator, active member, or pending member.
			if ( 'all' === $section ) {
				$where .= $wpdb->prepare(
					" AND ( compro_members.member_id IS NULL OR compro_members.status != %s )",
					'blocked'
				);
				// Site admins see every group, like the single group page.
				if ( ! current_user_can( 'manage_options' ) ) {
					$where .= $wpdb->prepare(
						" AND ( compro_privacy.privacy IS NULL OR compro_privacy.privacy != %s OR {$wpdb->posts}.post_author = %d OR compro_members.status = %s OR compro_members.status = %s )",
						'locked',
						$user_id,
						'active',
						'invited'
					);
				}
			}

			// For "created-groups": only groups where current user is the creator (post_author).
			if ( 'created-groups' === $section ) {
				$where .= $wpdb->prepare(
					" AND {$wpdb->posts}.post_author = %d ",
					$user_id
				);
			}
		}

		return $where;
	}

	/**
	 * Get group privacy from compro_group_privacy table.
	 *
	 * @param int $group_id Group (post) ID.
	 * @return string Privacy value (public|private|locked).
	 */
	protected function get_group_privacy( int $group_id ): string {
		global $wpdb;
		$table   = $wpdb->prefix . 'compro_group_privacy';
		$cache_key = compro_cache_key( 'Groups::get_group_privacy', array( $group_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT privacy FROM %i WHERE group_id = %d ORDER BY id DESC LIMIT 1",
					$table,
					$group_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$privacy = $cached;
		return in_array( $privacy, self::$valid_privacy_values, true ) ? $privacy : 'public';
	}

	/**
	 * Get group id and title for an array of group IDs.
	 *
	 * @param int[] $group_ids Array of group (post) IDs.
	 * @return array<int, array{id: int, title: string}> Array of array( 'id' => group_id, 'title' => group_title ).
	 */
	public function get_groups_by_ids( array $group_ids ): array {
		$group_ids = array_filter( array_map( 'absint', $group_ids ) );
		if ( empty( $group_ids ) ) {
			return array();
		}

		$query_args = array(
			'post__in' => $group_ids,
			'section'  => 'all',
		);
		$query      = $this->build_query( count( $group_ids ), $query_args );
		$out        = array();

		foreach ( $query->posts as $post ) {
			if ( $post && 'compro_groups' === $post->post_type ) {
				$out[] = array(
					'id'    => (int) $post->ID,
					'title' => compro_plain_title( $post ),
				);
			}
		}

		return $out;
	}

	/**
	 * Update group privacy in compro_group_privacy table.
	 *
	 * @param int    $group_id Group (post) ID.
	 * @param string $privacy  Privacy value (public|private|locked).
	 * @return void
	 */
	protected function update_group_privacy( int $group_id, string $privacy ): void {
		global $wpdb;

		$privacy = in_array( $privacy, self::$valid_privacy_values, true ) ? $privacy : 'public';
		$table   = $wpdb->prefix . 'compro_group_privacy';

		$cache_key = compro_cache_key( 'Groups::update_group_privacy', array( $group_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE group_id = %d",
					$table,
					$group_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing = $cached;

		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->update(
				$table,
				array( 'privacy' => $privacy ),
				array( 'group_id' => $group_id ),
				array( '%s' ),
				array( '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->insert(
				$table,
				array(
					'group_id' => $group_id,
					'privacy'  => $privacy,
				),
				array( '%d', '%s' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		}
	}

	/**
	 * Create or update a group (compro_groups post and compro_group_privacy row).
	 * When $data['id'] is set, updates the existing group; otherwise creates a new one.
	 *
	 * @param array $data Group data: title, content, privacy. Optional 'id' for update.
	 * @return int|\WP_Error Post ID on success, WP_Error on failure.
	 */
	public function create_group( array $data ) {
		$group_id = isset( $data['id'] ) ? absint( $data['id'] ) : null;
		$title    = isset( $data['title'] ) ? sanitize_text_field( $data['title'] ) : '';
		$content  = isset( $data['content'] ) ? wp_kses_post( $data['content'] ) : '';
		$privacy  = isset( $data['privacy'] ) ? sanitize_text_field( $data['privacy'] ) : 'public';

		if ( empty( $title ) ) {
			return new \WP_Error( 'validation_error', __( 'Group name is required.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		$privacy = in_array( $privacy, self::$valid_privacy_values, true ) ? $privacy : 'public';

		$current_user_id = get_current_user_id();
		if ( ! $current_user_id ) {
			return new \WP_Error( 'auth_required', __( 'You must be logged in to create a group.', 'truecommunity' ) );
		}

		if ( $group_id ) {
			// Update existing group.
			$post = get_post( $group_id );
			if ( ! $post || 'compro_groups' !== $post->post_type ) {
				return new \WP_Error( 'invalid_group', __( 'Invalid group ID.', 'truecommunity' ) );
			}
			if ( (int) $post->post_author !== $current_user_id && ! $this->is_user_group_admin( $group_id, $current_user_id ) && ! current_user_can( 'edit_post', $group_id ) ) {
				return new \WP_Error( 'permission_error', __( 'You do not have permission to edit this group.', 'truecommunity' ) );
			}

			$post_data = array(
				'ID'           => $group_id,
				'post_title'   => $title,
				'post_content' => $content,
			);
			$result = wp_update_post( $post_data, true );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$this->update_group_privacy( $group_id, $privacy );
			return $group_id;
		}

		// Create new group.
		$post_data = array(
			'post_title'   => $title,
			'post_content' => $content,
			'post_type'    => 'compro_groups',
			'post_status'  => 'publish',
			'post_author'  => $current_user_id,
		);

		$post_id = wp_insert_post( $post_data, true );

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		$this->update_group_privacy( $post_id, $privacy );

		$this->update_user_role( $post_id, $current_user_id, 'admin' );

		return $post_id;
	}

	/**
	 * Add or update a user's role in a group.
	 * If member already exists in group_members, updates role, type, status; otherwise inserts.
	 * Role and type are independent (no relation between them).
	 *
	 * @param int    $group_id Group (post) ID.
	 * @param int    $user_id  User ID.
	 * @param string $role     Member role in group. Default 'member'.
	 * @param string $type     Type (e.g. 'general'). Default 'general'.
	 * @param string $status   Status: 'active', 'inactive', 'pending', 'banned'. Default 'active'.
	 * @return bool True on success, false on failure.
	 */
	public function update_user_role( int $group_id, int $user_id, string $role = 'member', string $status = 'active', string $type = 'general' ): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'compro_group_members';

		$cache_key = compro_cache_key( 'Groups::update_user_role', array( $group_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE group_id = %d AND member_id = %d LIMIT 1",
					$table,
					$group_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing_id = $cached;

		if ( $existing_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$result = $wpdb->update(
				$table,
				array(
					'role'   => $role,
					'type'   => $type,
					'status' => $status,
				),
				array( 'group_id' => $group_id, 'member_id' => $user_id ),
				array( '%s', '%s', '%s' ),
				array( '%d', '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
			if ( false !== $result ) {
				/**
				 * Fires after a group member row is added or updated.
				 *
				 * @param int    $group_id Group (post) ID.
				 * @param int    $user_id  Member user ID.
				 * @param string $status   Member status (e.g. active, invited).
				 */
				do_action( 'compro_group_member_added', $group_id, $user_id, $status );
			}
			return false !== $result;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$result = $wpdb->insert(
			$table,
			array(
				'group_id'  => $group_id,
				'member_id' => $user_id,
				'status'    => $status,
				'role'      => $role,
				'type'      => $type,
			),
			array( '%d', '%d', '%s', '%s', '%s' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( false !== $result ) {
			do_action( 'compro_group_member_added', $group_id, $user_id, $status );
		}

		return false !== $result;
	}

	/**
	 * Update a group. Delegates to create_group with group id so create/update logic stays in one place.
	 *
	 * @param int   $group_id Group (post) ID.
	 * @param array $data     Group data: title, content, privacy.
	 * @return int|\WP_Error Post ID on success, WP_Error on failure.
	 */
	public function update_group( int $group_id, array $data ) {
		$data['id'] = $group_id;

		// A partial update keeps whatever it does not send (create_group() would reset privacy to public).
		$post = get_post( $group_id );
		if ( $post && 'compro_groups' === $post->post_type ) {
			$data += array(
				'title'   => $post->post_title,
				'content' => $post->post_content,
				'privacy' => $this->get_group_privacy( $group_id ),
			);
		}

		return $this->create_group( $data );
	}

	/**
	 * Delete group privacy data when a group post is deleted.
	 *
	 * @param int $post_id Post ID being deleted.
	 * @return void
	 */
	public function delete_group_privacy_data( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post || 'compro_groups' !== $post->post_type ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'compro_group_privacy';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete( $table, array( 'group_id' => $post_id ), array( '%d' ) );
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

	/**
	 * Delete entity_relations rows when a group post is deleted.
	 *
	 * @param int $post_id Post ID being deleted.
	 * @return void
	 */
	public function delete_group_relations_data( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post || 'compro_groups' !== $post->post_type ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'compro_entity_relations';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete( $table, array( 'entity_id' => $post_id, 'type' => 'group' ), array( '%d', '%s' ) );
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

	/**
	 * Delete group_members rows when a group post is deleted.
	 *
	 * @param int $post_id Post ID being deleted.
	 * @return void
	 */
	public function delete_group_members_data( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post || 'compro_groups' !== $post->post_type ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'compro_group_members';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; read just before the delete.
		$member_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT member_id FROM %i WHERE group_id = %d', $table, $post_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete( $table, array( 'group_id' => $post_id ), array( '%d' ) );
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		foreach ( array_map( 'absint', (array) $member_ids ) as $member_id ) {
			/** This action is documented in inc/classes/class-groups.php (delete_group_member). */
			do_action( 'compro_group_member_removed', (int) $post_id, $member_id );
		}
	}

	/**
	 * Delete user-related rows from group tables when a user is deleted.
	 * Removes the user from group_members (and group_relations if user-linked in future).
	 *
	 * @param int      $user_id   ID of the user being deleted.
	 * @param int|null $reassign ID of the user to reassign content to (unused here).
	 * @return void
	 */
	public function delete_user_group_data( $user_id, $reassign = null ): void {
		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return;
		}

		global $wpdb;

		$members_table = $wpdb->prefix . 'compro_group_members';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete( $members_table, array( 'member_id' => $user_id ), array( '%d' ) );
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

	/**
	 * Check if a given request has access to create items.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access to create items, WP_Error object otherwise.
	 */
	public function create_item_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_cannot_create',
				__( 'Sorry, you are not allowed to create groups.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		// Same rule as the "Create Group" button: site admins only.
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error(
				'rest_cannot_create',
				__( 'Only site admins can create groups.', 'truecommunity' ),
				array( 'status' => 403 )
			);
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
		$title   = isset( $request['title'] ) ? sanitize_text_field( $request['title'] ) : '';
		$content = isset( $request['content'] ) ? wp_kses_post( $request['content'] ) : '';
		$privacy = isset( $request['privacy'] ) ? sanitize_text_field( $request['privacy'] ) : 'public';

		$post_id = $this->create_group( array(
			'title'   => $title,
			'content' => $content,
			'privacy' => $privacy,
		) );

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Group not found after creation.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$this->log_group_action( 'group_created', get_current_user_id(), $post_id );

		$response = $this->prepare_item_for_response( $post, $request );
		$response = rest_ensure_response( $response );
		$response->set_status( 201 );
		$response->data['message'] = __( 'Group created successfully.', 'truecommunity' );

		return $response;
	}

	/**
	 * Check if a given request has access to update items.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access to update items, WP_Error object otherwise.
	 */
	public function update_item_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_cannot_update',
				__( 'Sorry, you are not allowed to update groups.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$post_id = isset( $request['id'] ) ? absint( $request['id'] ) : 0;
		if ( ! $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Invalid group ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$post = get_post( $post_id );
		if ( ! $post || 'compro_groups' !== $post->post_type ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$current_user_id = get_current_user_id();
		$is_creator      = (int) $post->post_author === $current_user_id;
		$is_group_admin  = $this->is_user_group_admin( $post_id, $current_user_id );

		if ( ! $is_creator && ! $is_group_admin ) {
			return new \WP_Error(
				'rest_cannot_update',
				__( 'Sorry, you are not allowed to update this group.', 'truecommunity' ),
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
		$post_id = isset( $request['id'] ) ? absint( $request['id'] ) : 0;
		if ( ! $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Invalid group ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$data = array();
		if ( isset( $request['title'] ) ) {
			$data['title'] = sanitize_text_field( $request['title'] );
		}
		if ( isset( $request['content'] ) ) {
			$data['content'] = wp_kses_post( $request['content'] );
		}
		if ( isset( $request['privacy'] ) ) {
			$data['privacy'] = sanitize_text_field( $request['privacy'] );
		}

		// A settings-only save leaves the name and description alone.
		if ( ! empty( $data ) ) {
			$result = $this->update_group( $post_id, $data );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		if ( isset( $request['settings'] ) && is_array( $request['settings'] ) ) {
			compro_update_group_settings( $post_id, $request['settings'] );
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		}

		$post = get_post( $post_id );
		$this->log_group_action( 'group_updated', get_current_user_id(), $post_id );

		$response = $this->prepare_item_for_response( $post, $request );
		$response = rest_ensure_response( $response );
		$response->set_status( 200 );
		$response->data['message'] = __( 'Group updated successfully.', 'truecommunity' );

		return $response;
	}

	/**
	 * Check if a given request has access to delete items.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has access to delete items, WP_Error object otherwise.
	 */
	public function delete_item_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_cannot_delete',
				__( 'Sorry, you are not allowed to delete groups.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$post_id = isset( $request['id'] ) ? absint( $request['id'] ) : 0;
		if ( ! $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Invalid group ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$post = get_post( $post_id );
		if ( ! $post || 'compro_groups' !== $post->post_type ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$current_user_id = get_current_user_id();
		if ( ! compro_has_user_group_access_permission( $post_id, $current_user_id ) ) {
			return new \WP_Error(
				'rest_group_blocked',
				__( 'You do not have access permission to this group.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}
		// Any group admin may delete the group, like BuddyBoss.
		if ( (int) $post->post_author !== $current_user_id && ! current_user_can( 'delete_post', $post_id ) && ! $this->is_user_group_admin( $post_id, $current_user_id ) ) {
			return new \WP_Error(
				'rest_cannot_delete',
				__( 'Sorry, you are not allowed to delete this group.', 'truecommunity' ),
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
		$post_id = isset( $request['id'] ) ? absint( $request['id'] ) : 0;
		if ( ! $post_id ) {
			return new \WP_Error(
				'rest_invalid_post_id',
				__( 'Invalid group ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$post = get_post( $post_id );
		if ( ! $post || 'compro_groups' !== $post->post_type ) {
			return new \WP_Error(
				'rest_post_not_found',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$previous    = $this->prepare_item_for_response( $post, $request );
		$group_title = $post->post_title;
		$result      = wp_delete_post( $post_id, true );

		if ( ! $result ) {
			return new \WP_Error(
				'rest_cannot_delete',
				__( 'The group cannot be deleted.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		$count_query = new \WP_Query(
			array(
				'post_type'      => 'compro_groups',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		$total_remaining = (int) $count_query->found_posts;

		$this->log_group_action( 'group_deleted', get_current_user_id(), $post_id, 0, '', $group_title );

		$response = new \WP_REST_Response();
		$response->set_data(
			array(
				'deleted'      => true,
				'previous'     => $previous->get_data(),
				'message'      => __( 'Group deleted successfully.', 'truecommunity' ),
				'post_id'      => $post_id,
				'total_items'  => $total_remaining,
			)
		);
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Format a user for member/blocked/request response (avatar, display_name).
	 *
	 * @param int    $user_id   User ID.
	 * @param string $joined_at Optional. created_at from group_members.
	 * @return array Associative array with member_id, display_name, avatar_url, joined_at.
	 */
	private function format_member_for_response( int $user_id, $joined_at = '' ): array {
		$user = get_userdata( $user_id );
		$name = $user ? $user->display_name : '';
		$avatar = get_avatar_url( $user_id, array( 'size' => 96 ) );
		return array(
			'member_id'     => $user_id,
			'display_name'  => $name,
			'avatar_url'    => $avatar ? $avatar : '',
			'joined_at'     => $joined_at,
		);
	}

	/**
	 * Build user query for group members with WP_User_Query.
	 * Joins group_members table to filter users by group membership.
	 *
	 * @param int   $per_page Number of users per page. Default: the "Items Shown Per Page" setting.
	 * @param array $args {
	 *     @type int    $group_id     Group ID.
	 *     @type int    $last_item_id Optional. Last post ID for cursor pagination.
	 *     @type string $status       Member status: 'active', 'banned', 'pending', 'invited', or 'any'.
	 *     @type string $search       Optional. Search term.
	 *     @type int    $member_id    Optional. Limit to a single member ID.
	 * }
	 * @return \WP_User_Query Query object.
	 */
	private function members_build_query( int $per_page = 0, array $args = array() ): \WP_User_Query {
		$per_page = $per_page > 0 ? $per_page : Settings\General::get_content_per_page();
		$group_id     = isset( $args['group_id'] ) ? (int) $args['group_id'] : 0;
		$last_item_id = isset( $args['last_item_id'] ) && ! empty( $args['last_item_id'] ) ? absint( $args['last_item_id'] ) : 0;
		$status       = isset( $args['status'] ) ? (string) $args['status'] : 'active';
		$search       = isset( $args['search'] ) ? $args['search'] : '';
		$member_id    = isset( $args['member_id'] ) ? absint( $args['member_id'] ) : 0;
		$role         = isset( $args['role'] ) && ! empty( $args['role'] ) ? (string) $args['role'] : '';

		// Build user query arguments
		// Array fields make WP_User_Query return raw rows incl. the joined gm_* columns; no cache since membership changes don't bust it.
		$query_args = array(
			'number'        => $per_page,
			'orderby'       => 'ID',
			'order'         => 'DESC',
			'fields'        => array( 'ID' ),
			'cache_results' => false,
		);

		// Limit to a single member when member_id is provided
		if ( $member_id > 0 ) {
			$query_args['include'] = array( $member_id );
		}

		// Pass group context through to WP_User_Query so filters can read it
		$query_args['compro_group_id']     = $group_id;
		$query_args['compro_group_status'] = $status;
		$query_args['compro_group_role']   = $role;
		$query_args['last_item_id']      = $last_item_id;

		// Add search query if provided
		if ( ! empty( $search ) ) {
			$query_args['search']         = '*' . esc_attr( $search ) . '*';
			$query_args['search_columns'] = compro_user_search_columns();
		}

		// Add filter to join group_members table
		add_filter( 'pre_user_query', array( $this, 'filter_users_join_group_members' ), 10, 1 );
		add_filter( 'pre_user_query', array( $this, 'filter_users_where_group_members' ), 10, 1 );

		// Get users
		$user_query = new \WP_User_Query( $query_args );

		// Remove filters after query
		remove_filter( 'pre_user_query', array( $this, 'filter_users_join_group_members' ), 10 );
		remove_filter( 'pre_user_query', array( $this, 'filter_users_where_group_members' ), 10 );

		return $user_query;
	}

	/**
	 * Get total count of group members matching the given filters.
	 *
	 * @param int   $group_id Group ID.
	 * @param array $args     Optional. Keys: 'status', 'search'. Default status 'active'.
	 * @return int Total count.
	 */
	protected function get_group_members_count( int $group_id, array $args = array() ): int {
		$status   = isset( $args['status'] ) ? (string) $args['status'] : 'active';
		$search   = isset( $args['search'] ) ? $args['search'] : '';
		$role     = isset( $args['role'] ) ? (string) $args['role'] : '';
		$per_page = 1; // Count query: limit 1, we only need FOUND_ROWS().

		$user_query = $this->members_build_query( $per_page, array(
			'group_id'     => $group_id,
			'status'       => $status,
			'search'       => $search,
			'role'         => $role,
		) );

		return (int) $user_query->get_total();
	}

	/**
	 * Get paginated active members of a group.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error Response with items and meta (has_more, last_item_id, current_user_can_manage, totalusers).
	 */
	public function get_group_members( $request ) {
		$group_id     = (int) $request['id'];
		$per_page     = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : 20;
		$last_item_id = isset( $request['last_item_id'] ) ? absint( $request['last_item_id'] ) : 0;
		$search       = isset( $request['search'] ) ? sanitize_text_field( $request['search'] ) : '';
		$status       = isset( $request['status'] ) ? sanitize_text_field( $request['status'] ) : 'active';
		$role         = isset( $request['role'] ) && ! empty( $request['role'] ) ? sanitize_text_field( $request['role'] ) : '';
		$user_id      = get_current_user_id();

		// Build user query using members_build_query method
		$user_query = $this->members_build_query( $per_page, array(
			'group_id'     => $group_id,
			'last_item_id' => $last_item_id,
			'status'       => $status,
			'search'       => $search,
			'role'         => $role,
		) );

		// Raw rows with the joined group member columns
		$query_results = $user_query->get_results();

		$total = $this->get_group_members_count( $group_id, array(
			'status' => $status,
			'search' => $search,
			'role'   => $role,
		) );

		$formatted_users = array();
		foreach ( $query_results as $user ) {
			$formatted_users[] = $this->format_member_user_data( $user );
		}

		// Get metadata
		$get_meta = $this->get_members_meta_data( $last_item_id, $per_page, array(
			'group_id' => $group_id,
			'status'   => $status,
			'search'   => $search,
			'role'     => $role,
			'total'    => $total,
		) );

		$get_meta['totalusers']                = $total;
		$get_meta['current_user_can_manage']   = $this->is_user_group_admin( $group_id, $user_id );
		$get_meta['current_user_is_moderator'] = ! $get_meta['current_user_can_manage'] && $this->is_user_group_moderator( $group_id, $user_id );

		if ( 0 === $last_item_id && 'active' === $status ) {
			$get_meta['role_counts'] = array(
				'admin'     => $this->get_group_members_count( $group_id, array( 'status' => 'active', 'role' => 'admin' ) ),
				'moderator' => $this->get_group_members_count( $group_id, array( 'status' => 'active', 'role' => 'moderator' ) ),
				'member'    => $this->get_group_members_count( $group_id, array( 'status' => 'active', 'role' => 'member' ) ),
			);
		}

		return rest_ensure_response( array(
			'items' => $formatted_users,
			'meta'  => $get_meta,
		) );
	}

	/**
	 * Get a single group member by group_id and member_id.
	 *
	 * @param WP_REST_Request $request Request object with 'id' (group_id) and 'member_id'.
	 * @return WP_REST_Response|WP_Error Response with member data or 404 if not in group.
	 */
	public function get_group_member( $request ) {
		$group_id  = (int) $request['id'];
		$member_id = (int) $request['member_id'];

		$post = get_post( $group_id );
		if ( ! $post || 'compro_groups' !== $post->post_type ) {
			return new \WP_Error(
				'rest_group_not_found',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$user_query = $this->members_build_query( 1, array(
			'group_id'  => $group_id,
			'member_id' => $member_id,
			'status'    => 'any',
		) );

		$query_results = $user_query->get_results();
		if ( empty( $query_results ) ) {
			return new \WP_Error(
				'rest_member_not_found',
				__( 'This user is not a member of this group.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$user = $query_results[0];
		return rest_ensure_response( array(
			'id' => $member_id,
			'item' => $this->format_member_user_data( $user ),
		) );
	}

	/**
	 * Get member user data by group_id and member_id.
	 *
	 * @param int $group_id  Group ID.
	 * @param int $member_id Member (user) ID.
	 * @return array|WP_Error Formatted member user data on success, WP_Error on failure.
	 */
	public function get_group_member_user_data( $group_id, $member_id ) {
		$group_id  = absint( $group_id );
		$member_id = absint( $member_id );

		$post = get_post( $group_id );
		if ( ! $post || 'compro_groups' !== $post->post_type ) {
			return new \WP_Error(
				'rest_group_not_found',
				__( 'Group not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$user_query = $this->members_build_query( 1, array(
			'group_id'  => $group_id,
			'member_id' => $member_id,
			'status'    => 'any',
		) );

		$query_results = $user_query->get_results();
		if ( empty( $query_results ) ) {
			return new \WP_Error(
				'rest_member_not_found',
				__( 'This user is not a member of this group.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$user = $query_results[0];
		return $this->format_member_user_data( $user );
	}

	/**
	 * Allowed actions for update_group_member (update operations only).
	 *
	 * @var string[]
	 */
	private static $member_update_actions = array( 'blocked', 'accept_request' );

	/**
	 * Execute a single member update (block, accept_request).
	 *
	 * @param string          $status  One of: block, accept_request (mapped to banned/active in DB).
	 * @param WP_REST_Request $request Request object with 'id' (group_id), 'member_id'.
	 * @return WP_REST_Response|WP_Error Response on success, WP_Error on failure.
	 */
	private function execute_member_action( $status, $request ) {
		$group_id  = (int) $request['id'];
		$member_id = (int) $request['member_id'];
		global $wpdb;
		$table = $wpdb->prefix . 'compro_group_members';

		// Self-block check.
		if ( 'blocked' === $status && $member_id === get_current_user_id() ) {
			return new \WP_Error( 'rest_cannot_block_self', __( 'You cannot block yourself.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		// Map accept_request → active for the DB write.
		$db_status = 'accept_request' === $status ? 'active' : $status;

		if ( ! in_array( $db_status, array( 'blocked', 'active' ), true ) ) {
			return new \WP_Error( 'rest_invalid_status', __( 'Invalid status.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		$where  = array(
			'group_id'  => $group_id,
			'member_id' => $member_id,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$result = $wpdb->update(
			$table,
			array( 'status' => $db_status ),
			$where,
			array( '%s' ),
			array( '%d', '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( false === $result ) {
			return false;
		}

		// An accepted request is a join like any other, so it belongs in the
		// activity stream too — self-joins log it from join_group().
		if ( 'active' === $db_status ) {
			$this->log_group_action( 'group_joined', $member_id, $group_id );
		}

		do_action( 'compro_group_member_added', $group_id, $member_id, $db_status );

		return true;
	}

	/**
	 * Update a group member's role.
	 * Only active members can have their role changed.
	 * The group creator's role cannot be changed.
	 * A manager cannot change their own role via this endpoint.
	 *
	 * @param WP_REST_Request $request Request with 'id' (group_id), 'member_id', 'role'.
	 * @return WP_REST_Response|WP_Error
	 */
	private function execute_role_update( string $role, $request ) {
		$group_id  = (int) $request['id'];
		$member_id = (int) $request['member_id'];
		$current   = get_current_user_id();

		// Only known roles reach the database.
		if ( ! in_array( $role, array( 'admin', 'moderator', 'member' ), true ) ) {
			return new \WP_Error(
				'rest_invalid_role',
				__( 'Role must be admin, moderator or member.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Prevent an admin from changing their own role via this endpoint.
		if ( $member_id === $current ) {
			return new \WP_Error(
				'rest_cannot_change_own_role',
				__( 'You cannot change your own role.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		// The group creator's role is fixed.
		$post = get_post( $group_id );
		if ( $post && (int) $post->post_author === $member_id ) {
			return new \WP_Error(
				'rest_cannot_change_creator_role',
				__( 'The group creator\'s role cannot be changed.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		global $wpdb;
		$table = $wpdb->prefix . 'compro_group_members';

		$cache_key = compro_cache_key( 'Groups::execute_role_update', array( $group_id, $member_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE group_id = %d AND member_id = %d AND status = 'active' LIMIT 1",
					$table,
					$group_id,
					$member_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing = $cached;

		if ( ! $existing ) {
			return new \WP_Error(
				'rest_member_not_found',
				__( 'Active member not found in this group.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$result = $wpdb->update(
			$table,
			array( 'role' => $role ),
			array( 'group_id' => $group_id, 'member_id' => $member_id ),
			array( '%s' ),
			array( '%d', '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( false === $result ) {
			return new \WP_Error(
				'rest_role_update_failed',
				__( 'Failed to update member role.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		// Notify the member about their new role
		$this->maybe_notify_group_role_change( $group_id, $member_id, $current, $role );
		$this->log_group_action( 'group_role_changed', $current, $group_id, $member_id, $role );

		$member_data = $this->get_group_member_user_data( $group_id, $member_id );
		return rest_ensure_response( array(
			'id'   => $member_id,
			'item' => is_wp_error( $member_data ) ? null : $member_data,
		) );
	}

	/**
	 * Update a group member by status (block, accept_request) or role (admin, moderator, member).
	 * Used by PUT/PATCH groups/{id}/members/{member_id}.
	 *
	 * @param WP_REST_Request $request Request object with 'id', 'member_id', and either 'status' or 'role'.
	 * @return WP_REST_Response|WP_Error Response from the delegated handler.
	 */
	public function update_group_member( $request ) {
		$status    = isset( $request['status'] ) ? sanitize_text_field( $request['status'] ) : '';
		$role      = isset( $request['role'] ) ? sanitize_text_field( $request['role'] ) : '';
		$member_id = isset( $request['member_id'] ) ? absint( $request['member_id'] ) : 0;
		$group_id  = isset( $request['id'] ) ? absint( $request['id'] ) : 0;
		$user_id   = get_current_user_id();

		// Role update path takes precedence when no status action is requested.
		if ( $role && ! $status ) {
			return $this->execute_role_update( $role, $request );
		}

		if ( ! in_array( $status, self::$member_update_actions, true ) ) {
			return new \WP_Error(
				'rest_invalid_params',
				__( 'Provide a valid status (blocked, accept_request) or a role (admin, moderator, member).', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$result = $this->execute_member_action( $status, $request );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Notify member when their join request has been accepted
		if ( 'accept_request' === $status ) {
			$this->maybe_notify_group_join_accepted( $group_id, $member_id, $user_id );
			$this->log_group_action( 'group_join_request_accepted', $user_id, $group_id, $member_id );
		} elseif ( 'blocked' === $status ) {
			$this->log_group_action( 'group_member_blocked', $user_id, $group_id, $member_id );
		}

		$member_data = $this->get_group_member_user_data( $group_id, $member_id );
		if ( ! is_wp_error( $member_data ) ) {
			return rest_ensure_response( array(
				'id'   => $member_id,
				'item' => $member_data,
			) );
		}

		return rest_ensure_response( array(
			'id'   => 0,
			'item' => null,
		) );
	}

	/**
	 * Delete (remove) a member from the group.
	 * Used by DELETE groups/{id}/members/{member_id}.
	 *
	 * @param WP_REST_Request $request Request object with 'id' (group_id), 'member_id'.
	 * @return WP_REST_Response|WP_Error Response.
	 */
	public function delete_group_member( $request ) {
		$group_id  = (int) $request['id'];
		$member_id = (int) $request['member_id'];
		$search    = isset( $request['search'] ) ? sanitize_text_field( $request['search'] ) : '';
		$current   = get_current_user_id();

		global $wpdb;
		$table   = $wpdb->prefix . 'compro_group_members';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$deleted = $wpdb->delete(
			$table,
			array( 'group_id' => $group_id, 'member_id' => $member_id ),
			array( '%d', '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		if ( false === $deleted ) {
			return new \WP_Error(
				'rest_remove_failed',
				__( 'Could not remove member.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		if ( $member_id === $current ) {
			$this->log_group_action( 'group_left', $current, $group_id );
		} else {
			$this->log_group_action( 'group_member_removed', $current, $group_id, $member_id );
		}

		if ( $deleted ) {
			/**
			 * Fires when a member leaves a group or is removed from it.
			 *
			 * @param int $group_id  Group ID.
			 * @param int $member_id Member who is no longer in the group.
			 */
			do_action( 'compro_group_member_removed', $group_id, $member_id );
		}

		$meta = $this->get_members_meta_data( 0, Settings\General::get_content_per_page(), array(
			'group_id' => $group_id,
			'status'   => 'active',
			'search'   => $search,
		) );

		return rest_ensure_response( array(
			'id'           => $member_id,
			'total_items'  => $meta['total_items'] ?? 0,
		) );
	}

	/**
	 * Get the query params for collections.
	 *
	 * @return array Collection parameters.
	 */
	public function get_collection_params() {
		return array(
			'page'         => array(
				'description'       => __( 'Current page of the collection.', 'truecommunity' ),
				'type'              => 'integer',
				'default'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'per_page'     => array(
				'description'       => __( 'Maximum number of items to be returned in result set.', 'truecommunity' ),
				'type'              => 'integer',
				'default'           => Settings\General::get_content_per_page(),
				'minimum'           => 1,
				'maximum'           => 100,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'last_item_id' => array(
				'description'       => __( 'Last post ID for cursor-based pagination.', 'truecommunity' ),
				'type'              => 'integer',
				'default'           => 0,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'author'       => array(
				'description'       => __( 'Filter by author (username).', 'truecommunity' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'search'       => array(
				'description'       => __( 'Search groups by title/content.', 'truecommunity' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'context'      => array(
				'description'       => __( 'Filter by current user context: all, created, joined, sent_requests, received_requests.', 'truecommunity' ),
				'type'              => 'string',
				'enum'              => array( 'all', 'created-groups', 'joined-groups', 'sent-requests', 'received-requests' ),
				'default'           => 'all',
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
			'title'      => 'group',
			'type'       => 'object',
			'properties' => array(
				'title'   => array(
					'description' => __( 'Group name.', 'truecommunity' ),
					'type'       => 'string',
					'required'   => true,
				),
				'content' => array(
					'description' => __( 'Group description/content.', 'truecommunity' ),
					'type'       => 'string',
				),
				'privacy' => array(
					'description' => __( 'Group privacy.', 'truecommunity' ),
					'type'       => 'string',
					'enum'       => array( 'public', 'private', 'locked' ),
					'default'    => 'public',
				),
				'settings' => array(
					'description'          => __( 'Who may post, invite, add photos and videos, add files and message members.', 'truecommunity' ),
					'type'                 => 'object',
					'properties'           => array_map(
						static function () {
							return array(
								'type' => 'string',
								'enum' => array( 'members', 'mods', 'admins' ),
							);
						},
						compro_group_settings_defaults()
					),
					'additionalProperties' => false,
				),
			),
		);

		return $this->add_additional_fields_schema( $schema );
	}

	/**
	 * Format user data for group member response.
	 * Includes group membership information from the joined table.
	 *
	 * @param object $user User object with group_members table fields.
	 * @return array Formatted user data.
	 */
	protected function format_member_user_data( $user ) {
		$avatar_url = get_avatar_url( $user->ID, array( 'size' => 96 ) );
		$user_url   = get_author_posts_url( $user->ID );

		$formatted_data = array(
			'id'          => (int) $user->ID,
			'member_id'   => (int) $user->ID,
			'name'        => $user->display_name,
			'display_name' => $user->display_name,
			'avatar'      => $avatar_url ? $avatar_url : '',
			'avatar_url'  => $avatar_url ? $avatar_url : '',
			'email'       => compro_current_user_can_see_email( (int) $user->ID ) ? $user->user_email : '',
			'url'         => $user_url ? $user_url : '',
			'date'        => $user->user_registered,
			'membership'  => isset( $user->gm_id ) && $user->gm_id ? array(
				'id'         => (int) $user->gm_id,
				'role'       => $user->gm_role,
				'status'     => $user->gm_status,
				'type'       => $user->gm_type,
				'joined_at'  => $user->gm_created_at,
			) : null,
		);

		return $formatted_data;
	}

	/**
	 * Get metadata for group members list.
	 *
	 * @param int   $last_item_id Optional. Last post ID (cursor) to calculate has_more.
	 * @param int   $per_page     Optional. Number of users per page.
	 * @param array $args         Optional. Arguments array with keys: 'group_id', 'status', 'search', 'total'.
	 * @return array Array with 'has_more', 'last_item_id', 'total_items'.
	 */
	protected function get_members_meta_data( int $last_item_id = 0, int $per_page = 20, array $args = array() ) {
		$group_id = isset( $args['group_id'] ) ? (int) $args['group_id'] : 0;
		$status   = isset( $args['status'] ) ? $args['status'] : 'active';
		$search   = isset( $args['search'] ) ? $args['search'] : '';
		$role     = isset( $args['role'] ) ? $args['role'] : '';
		$total    = isset( $args['total'] ) ? $args['total'] : 0;

		// Calculate has_more based on last_item_id
		$has_more = false;
		$current_page_last_item_id = null;

		$total = $this->get_group_members_count( $group_id, array( 'status' => $status, 'search' => $search, 'role' => $role ) );

		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			$query_args = array(
				'group_id'     => $group_id,
				'status'       => $status,
				'search'       => $search,
				'role'         => $role,
				'last_item_id' => $last_item_id,
			);

			// Fetch per_page + 1 to see if there are more posts available
			$check_query = $this->members_build_query( $per_page + 1, $query_args );

			// If we got more than per_page posts, there are more available
			$has_more = count( $check_query->results ) > $per_page;

			// If has_more is true, get the last post id from the current page
			if ( $has_more && ! empty( $check_query->results ) && count( $check_query->results ) > $per_page ) {
				// The per_page-th item (index per_page - 1) is the last post id of the current page
				$current_page_last_post = isset( $check_query->results[ $per_page - 1 ] ) ? $check_query->results[ $per_page - 1 ] : null;
				$current_page_last_item_id = isset( $current_page_last_post->ID ) ? (int) $current_page_last_post->ID : null;
			}
		} else {
			// If last_item_id is empty, get total via get_group_members_count and check if more than per_page
			$has_more = $total > $per_page;

			$query_args = array(
				'group_id' => $group_id,
				'status'   => $status,
				'search'   => $search,
				'role'     => $role,
			);

			$check_query = $this->members_build_query( $per_page, $query_args );

			// If has_more is true, fetch the current page to get the last post id
			if ( $has_more ) {
				$check_results = $check_query->get_results();
				if ( ! empty( $check_results ) ) {
					// Get the last post id from the current page (last item in array)
					$last_post = end( $check_results );
					$current_page_last_item_id = isset( $last_post->ID ) ? (int) $last_post->ID : null;
				}
			}
		}

		$return_array = array(
			'has_more'    => $has_more,
			'total_items'  => (int) $total,
		);

		// Include last_item_id if has_more is true
		if ( $has_more && ! empty( $current_page_last_item_id ) ) {
			$return_array['last_item_id'] = $current_page_last_item_id;
		}

		return $return_array;
	}

	/**
	 * WordPress filter callback to join group_members table with users query.
	 * This modifies the SQL query generated by WP_User_Query.
	 *
	 * @param \WP_User_Query $query The query object.
	 * @return \WP_User_Query Modified query.
	 */
	public function filter_users_join_group_members( $query ) {
		global $wpdb;

		$group_id = isset( $query->query_vars['compro_group_id'] ) ? (int) $query->query_vars['compro_group_id'] : 0;
		$status   = isset( $query->query_vars['compro_group_status'] ) ? $query->query_vars['compro_group_status'] : 'active';
		$role     = isset( $query->query_vars['compro_group_role'] ) ? $query->query_vars['compro_group_role'] : '';

		if ( ! $group_id ) {
			return $query;
		}

		$members_table = $wpdb->prefix . 'compro_group_members';
		$allowed_roles = array( 'member', 'moderator', 'admin' );
		$filter_role   = ( ! empty( $role ) && in_array( $role, $allowed_roles, true ) ) ? $role : '';

		// Build JOIN condition: always filter by group_id; add status and role when specified
		if ( 'any' === $status || '' === $status ) {
			if ( $filter_role ) {
				$query->query_from .= $wpdb->prepare(
					" INNER JOIN %i AS gm ON {$wpdb->users}.ID = gm.member_id AND gm.group_id = %d AND gm.role = %s",
					$members_table,
					$group_id,
					$filter_role
				);
			} else {
				$query->query_from .= $wpdb->prepare(
					" INNER JOIN %i AS gm ON {$wpdb->users}.ID = gm.member_id AND gm.group_id = %d",
					$members_table,
					$group_id
				);
			}
		} else {
			if ( $filter_role ) {
				$query->query_from .= $wpdb->prepare(
					" INNER JOIN %i AS gm ON {$wpdb->users}.ID = gm.member_id AND gm.group_id = %d AND gm.status = %s AND gm.role = %s",
					$members_table,
					$group_id,
					$status,
					$filter_role
				);
			} else {
				$query->query_from .= $wpdb->prepare(
					" INNER JOIN %i AS gm ON {$wpdb->users}.ID = gm.member_id AND gm.group_id = %d AND gm.status = %s",
					$members_table,
					$group_id,
					$status
				);
			}
		}

		// Make sure we have user table fields
		$query->query_fields = "SQL_CALC_FOUND_ROWS {$wpdb->users}.*";
		// Add group_members columns to SELECT
		$query->query_fields .= ", gm.id AS gm_id, gm.role AS gm_role, gm.status AS gm_status, gm.type AS gm_type, gm.created_at AS gm_created_at";

		return $query;
	}

	/**
	 * WordPress filter callback to add custom WHERE clause for cursor-based pagination.
	 * This modifies the SQL query generated by WP_User_Query.
	 *
	 * @param \WP_User_Query $query The query object.
	 * @return \WP_User_Query Modified query.
	 */
	/**
	 * Notify a user that they have been invited to join a group.
	 *
	 * @param int $group_id   ID of the group.
	 * @param int $user_id    ID of the invited user (recipient).
	 * @param int $inviter_id ID of the user who sent the invitation.
	 */
	private function maybe_notify_group_invite( int $group_id, int $user_id, int $inviter_id ): void {
		if ( ! $user_id || ! $inviter_id || $inviter_id === $user_id ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $inviter_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $inviter_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$group_name         = compro_plain_title( $group_id );
		$group_slug         = get_post_field( 'post_name', $group_id );
		$group_url          = $community_base_url . '/groups/' . $group_slug;

		Notifications::add( array(
			'recipient_user_id' => $user_id,
			'actor_user_id'     => $inviter_id,
			'type'              => 'group_invite',
			'entity_type'       => 'group',
			'entity_id'         => $group_id,
			/* translators: {{actor}} and {{entity}} are link tokens replaced at render time */
			'title'             => __( '{{actor}} invited you to join the group {{entity}}', 'truecommunity' ),
			'meta_data'         => array(
				'actor'  => array( 'label' => $actor_name, 'url' => $actor_url ),
				'entity' => array( 'label' => $group_name ?: __( 'a group', 'truecommunity' ), 'url' => $group_url ),
			),
		) );
	}

	/**
	 * Notify the group creator that a user has joined the group.
	 *
	 * @param int $group_id   ID of the group.
	 * @param int $creator_id ID of the group creator (recipient).
	 * @param int $user_id    ID of the user who joined.
	 */
	private function maybe_notify_group_join( int $group_id, int $creator_id, int $user_id ): void {
		if ( ! $creator_id || ! $user_id || $creator_id === $user_id ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $user_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $user_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$group_name         = compro_plain_title( $group_id );
		$group_slug         = get_post_field( 'post_name', $group_id );
		$group_url          = $community_base_url . '/groups/' . $group_slug;

		Notifications::add( array(
			'recipient_user_id' => $creator_id,
			'actor_user_id'     => $user_id,
			'type'              => 'group_join',
			'entity_type'       => 'group',
			'entity_id'         => $group_id,
			/* translators: {{actor}} and {{entity}} are link tokens replaced at render time */
			'title'             => __( '{{actor}} joined your group {{entity}}', 'truecommunity' ),
			'meta_data'         => array(
				'actor'  => array( 'label' => $actor_name, 'url' => $actor_url ),
				'entity' => array( 'label' => $group_name ?: __( 'a group', 'truecommunity' ), 'url' => $group_url ),
			),
		) );
	}

	/**
	 * Notify the group creator that a user has requested to join the group.
	 *
	 * @param int $group_id   ID of the group.
	 * @param int $creator_id ID of the group creator (recipient).
	 * @param int $user_id    ID of the user who requested to join.
	 */
	private function maybe_notify_group_join_request( int $group_id, int $creator_id, int $user_id ): void {
		if ( ! $creator_id || ! $user_id || $creator_id === $user_id ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $user_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $user_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$group_name         = compro_plain_title( $group_id );
		$group_slug         = get_post_field( 'post_name', $group_id );
		$group_url          = $community_base_url . '/groups/' . $group_slug;

		Notifications::add( array(
			'recipient_user_id' => $creator_id,
			'actor_user_id'     => $user_id,
			'type'              => 'group_join_request',
			'entity_type'       => 'group',
			'entity_id'         => $group_id,
			/* translators: {{actor}} and {{entity}} are link tokens replaced at render time */
			'title'             => __( '{{actor}} requested to join your group {{entity}}', 'truecommunity' ),
			'meta_data'         => array(
				'actor'  => array( 'label' => $actor_name, 'url' => $actor_url ),
				'entity' => array( 'label' => $group_name ?: __( 'a group', 'truecommunity' ), 'url' => $group_url ),
			),
		) );
	}

	/**
	 * Notify a member that their join request has been accepted.
	 *
	 * @param int $group_id  ID of the group.
	 * @param int $member_id ID of the member whose request was accepted (recipient).
	 * @param int $actor_id  ID of the admin/moderator who accepted the request.
	 */
	/**
	 * Notify a member that their role in the group has been changed.
	 *
	 * @param int    $group_id  ID of the group.
	 * @param int    $member_id ID of the member whose role changed (recipient).
	 * @param int    $actor_id  ID of the admin/moderator who changed the role.
	 * @param string $new_role  The new role assigned: 'admin', 'moderator', or 'member'.
	 */
	private function maybe_notify_group_role_change( int $group_id, int $member_id, int $actor_id, string $new_role ): void {
		if ( ! $member_id || ! $actor_id || $member_id === $actor_id ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $actor_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $actor_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$group_name         = compro_plain_title( $group_id );
		$group_slug         = get_post_field( 'post_name', $group_id );
		$group_url          = $community_base_url . '/groups/' . $group_slug;

		switch ( $new_role ) {
			case 'admin':
				/* translators: {{actor}} and {{entity}} are link tokens replaced at render time */
				$title = __( '{{actor}} made you an admin of {{entity}}', 'truecommunity' );
				break;
			case 'moderator':
				/* translators: {{actor}} and {{entity}} are link tokens replaced at render time */
				$title = __( '{{actor}} made you a moderator of {{entity}}', 'truecommunity' );
				break;
			default:
				/* translators: {{actor}} and {{entity}} are link tokens replaced at render time */
				$title = __( '{{actor}} changed your role to member in {{entity}}', 'truecommunity' );
				break;
		}

		Notifications::add( array(
			'recipient_user_id' => $member_id,
			'actor_user_id'     => $actor_id,
			'type'              => 'group_role_change',
			'entity_type'       => 'group',
			'entity_id'         => $group_id,
			'title'             => $title,
			'meta_data'         => array(
				'actor'    => array( 'label' => $actor_name, 'url' => $actor_url ),
				'entity'   => array( 'label' => $group_name ?: __( 'the group', 'truecommunity' ), 'url' => $group_url ),
				'new_role' => $new_role,
			),
		) );
	}

	private function maybe_notify_group_join_accepted( int $group_id, int $member_id, int $actor_id ): void {
		if ( ! $member_id || ! $actor_id || $member_id === $actor_id ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $actor_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $actor_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$group_name         = compro_plain_title( $group_id );
		$group_slug         = get_post_field( 'post_name', $group_id );
		$group_url          = $community_base_url . '/groups/' . $group_slug;

		Notifications::add( array(
			'recipient_user_id' => $member_id,
			'actor_user_id'     => $actor_id,
			'type'              => 'group_join_accepted',
			'entity_type'       => 'group',
			'entity_id'         => $group_id,
			/* translators: {{entity}} is a link token replaced at render time */
			'title'             => __( 'Your request to join {{entity}} has been accepted', 'truecommunity' ),
			'meta_data'         => array(
				'actor'  => array( 'label' => $actor_name, 'url' => $actor_url ),
				'entity' => array( 'label' => $group_name ?: __( 'the group', 'truecommunity' ), 'url' => $group_url ),
			),
		) );
	}

	public function filter_users_where_group_members( $query ) {
		global $wpdb;

		// Check if last_item_id is set in query vars
		if ( isset( $query->query_vars['last_item_id'] ) && ! empty( $query->query_vars['last_item_id'] ) ) {
			$last_item_id = absint( $query->query_vars['last_item_id'] );
			$query->query_where .= $wpdb->prepare( " AND {$wpdb->users}.ID < %d", $last_item_id );
		}

		return $query;
	}

	/**
	 * Log a group action to the activity log.
	 *
	 * @param string $action              Action key (e.g. 'group_created', 'group_joined').
	 * @param int    $actor_id            User who performed the action.
	 * @param int    $group_id            Group (post) ID.
	 * @param int    $target_user_id      Optional. Target user for member-specific actions.
	 * @param string $new_role            Optional. New role for 'group_role_changed'.
	 * @param string $group_title_override Optional. Pre-deletion group title (for deleted groups).
	 * @return void
	 */
	private function log_group_action( string $action, int $actor_id, int $group_id, int $target_user_id = 0, string $new_role = '', string $group_title_override = '' ): void {
		$community_base = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$user_profile   = \Compro\Classes\User_Profile::get_instance();

		$actor_data     = get_userdata( $actor_id );
		$actor_name     = $actor_data ? $actor_data->display_name : '';
		$actor_username = $user_profile->user_id_to_username( $actor_id );
		$actor_url      = $community_base . '/u/' . $actor_username;

		$group_title = $group_title_override ?: compro_plain_title( $group_id );
		$group_slug  = get_post_field( 'post_name', $group_id );
		$group_url   = ( $group_id && $group_slug ) ? $community_base . '/groups/' . $group_slug : '';

		$target_name = '';
		$target_url  = '';
		if ( $target_user_id ) {
			$target_data     = get_userdata( $target_user_id );
			$target_name     = $target_data ? $target_data->display_name : '';
			$target_username = $user_profile->user_id_to_username( $target_user_id );
			$target_url      = $community_base . '/u/' . $target_username;
		}

		// For these actions {{item}} is the target user, not the group.
		$user_as_item_actions = array(
			'group_invite_sent', 'group_member_blocked', 'group_join_request_accepted',
			'group_role_changed', 'group_member_removed',
		);

		$map = array(
			'group_created'               => array( 'group_created',               'public',  __( '{{actor}} created a new group: {{item}}',        'truecommunity' ) ),
			'group_updated'               => array( 'group_updated',               'public',  __( '{{actor}} updated the group: {{item}}',           'truecommunity' ) ),
			'group_cover_updated'         => array( 'group_cover_updated',         'public',  __( '{{actor}} updated the cover photo of {{item}}',  'truecommunity' ) ),
			'group_avatar_updated'        => array( 'group_avatar_updated',        'public',  __( '{{actor}} updated the group photo of {{item}}',  'truecommunity' ) ),
			'group_deleted'               => array( 'group_deleted',               'private', __( '{{actor}} deleted the group: {{item}}',           'truecommunity' ) ),
			'group_joined'                => array( 'group_joined',                'public',  __( '{{actor}} joined the group {{item}}',             'truecommunity' ) ),
			'group_join_requested'        => array( 'group_join_requested',        'public',  __( '{{actor}} requested to join the group {{item}}',  'truecommunity' ) ),
			'group_left'                  => array( 'group_left',                  'private', __( '{{actor}} left the group {{item}}',               'truecommunity' ) ),
			'group_invite_sent'           => array( 'group_invite_sent',           'public',  __( '{{actor}} invited {{item}} to join the group',    'truecommunity' ) ),
			'group_member_blocked'        => array( 'group_member_blocked',        'private', __( '{{actor}} blocked {{item}} from the group',       'truecommunity' ) ),
			'group_join_request_accepted' => array( 'group_join_request_accepted', 'public',  __( '{{actor}} accepted {{item}}\'s join request',     'truecommunity' ) ),
			'group_role_changed'          => array( 'group_role_changed',          'public',  __( '{{actor}} changed {{item}}\'s role in the group', 'truecommunity' ) ),
			'group_member_removed'        => array( 'group_member_removed',        'private', __( '{{actor}} removed {{item}} from the group',       'truecommunity' ) ),
		);

		if ( ! isset( $map[ $action ] ) ) {
			return;
		}

		list( $activity_type, $visibility, $message ) = $map[ $action ];

		$is_user_as_item = in_array( $action, $user_as_item_actions, true );
		$item_label      = $is_user_as_item ? $target_name : $group_title;
		$item_url        = $is_user_as_item ? $target_url  : $group_url;

		$meta_value = array(
			'actor'  => array( 'label' => $actor_name, 'url' => $actor_url ),
			'target' => array( 'label' => $item_label, 'url' => $item_url ),
		);

		if ( $is_user_as_item && $group_id ) {
			$meta_value['group'] = array( 'label' => $group_title, 'url' => $group_url );
		}

		if ( $new_role ) {
			$meta_value['new_role'] = $new_role;
		}

		Activity_Logs::log(
			array(
				'user_id'         => $target_user_id ?: $actor_id,
				'actor_id'        => $actor_id,
				'module_type'     => 'groups',
				'activity_type'   => $activity_type,
				'activity_action' => $action,
				'target_type'     => $is_user_as_item ? 'user' : 'group',
				'target_id'       => $is_user_as_item ? $target_user_id : $group_id,
				'message'         => $message,
				'visibility'      => $visibility,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Activity log column name, not a meta query.
				'meta_value'      => $meta_value,
			)
		);
	}

	/**
	 * Permission check for inviting people: the group's invite setting decides who may.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function group_invite_permissions_check( $request ) {
		$allowed = $this->group_member_permissions_check( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		if ( ! compro_user_can_group_action( (int) $request['id'], get_current_user_id(), 'invite' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You are not allowed to invite people to this group.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Permission check for PUT /groups/{id}/avatar — same people who may change the cover.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function update_avatar_permissions_check( $request ) {
		$allowed = $this->group_admin_or_moderator_permissions_check( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$group_id        = (int) $request['id'];
		$avatar_image_id = absint( $request['avatar_image_id'] );
		if ( $avatar_image_id && (int) get_post_meta( $group_id, '_compro_group_avatar_id', true ) !== $avatar_image_id && ! compro_current_user_can_use_image( $avatar_image_id ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You cannot use this image.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Handle PUT /groups/{id}/avatar — set or remove the group photo.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function update_avatar( $request ) {
		$group_id        = (int) $request['id'];
		$avatar_image_id = absint( $request['avatar_image_id'] );

		if ( $avatar_image_id ) {
			update_post_meta( $group_id, '_compro_group_avatar_id', $avatar_image_id );
		} else {
			delete_post_meta( $group_id, '_compro_group_avatar_id' );
		}
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		$this->log_group_action( 'group_avatar_updated', get_current_user_id(), $group_id );

		return $this->prepare_item_for_response( get_post( $group_id ), $request );
	}

	/**
	 * URL of a group's photo (avatar), or '' when it has none.
	 *
	 * @param int $group_id Group (post) ID.
	 * @return string
	 */
	public function get_group_avatar_url( int $group_id ): string {
		$avatar_id = (int) get_post_meta( $group_id, '_compro_group_avatar_id', true );
		if ( ! $avatar_id ) {
			return '';
		}

		$url = wp_get_attachment_image_url( $avatar_id, 'medium' );

		return $url ? $url : (string) wp_get_attachment_url( $avatar_id );
	}

	/**
	 * Published courses linked to a group: courses hosted in it or enrolling its members.
	 *
	 * @param int $group_id Group (post) ID.
	 * @return int[] Course IDs.
	 */
	public function get_group_course_ids( int $group_id ): array {
		global $wpdb;

		$cache_key = compro_cache_key( 'Groups::get_group_course_ids', array( $group_id ), array( 'posts' ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom tables; no WP API available.
			$cached = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT p.ID FROM {$wpdb->posts} p
					WHERE p.post_type = 'compro-courses' AND p.post_status = 'publish'
					AND ( p.ID IN ( SELECT course_id FROM %i WHERE group_id = %d ) OR p.ID IN ( SELECT course_id FROM %i WHERE group_id = %d ) )
					ORDER BY p.ID DESC",
					$wpdb->prefix . 'compro_course_groups',
					$group_id,
					$wpdb->prefix . 'compro_course_enroll_groups',
					$group_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}

		return array_map( 'absint', (array) $cached );
	}
}
