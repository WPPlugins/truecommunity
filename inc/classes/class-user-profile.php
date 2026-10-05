<?php
/**
 * User profile REST API and compro_users lifecycle.
 *
 * GET/PUT profile data by username (WP user + user meta + compro_users).
 * Handles new user migration to compro_users and removal on user deletion.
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
 * Class User_Profile.
 * REST API for profile get/update (same fields as About form).
 */
class User_Profile extends WP_REST_Controller {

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
	protected $rest_base = 'user-profile';

	/**
	 * User meta keys for profile fields.
	 *
	 * @var string[]
	 */
	protected static $meta_keys = array(
		'short_bio'      => 'compro_short_bio',
		'twitter'        => 'compro_twitter',
		'linkedin'       => 'compro_linkedin',
		'facebook'       => 'compro_facebook',
		'cover_photo_id' => 'compro_cover_photo_id',
		'avatar_photo_id' => 'compro_avatar_photo_id',
		'address'        => 'compro_address',
		'location'       => 'compro_location',
		'birthday'       => 'compro_birthday',
		'skills'         => 'compro_skills',
		'dark_mode'      => 'compro_dark_mode',
	);

	/**
	 * Initialize and register REST routes and user lifecycle hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'user_register', array( $this, 'handle_new_user' ), 10, 1 );
		add_action( 'add_user_to_blog', array( $this, 'handle_new_user' ), 10, 1 );
		add_action( 'deleted_user', array( $this, 'handle_deleted_user' ), 10, 1 );
	}

	/**
	 * Register REST routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// GET /user-profile/(?P<username>[a-zA-Z0-9_-]+)
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<username>[a-zA-Z0-9_-]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_profile' ),
					'permission_callback' => array( $this, 'get_profile_permissions_check' ),
					'args'                => array(
						'username' => array(
							'description' => __( 'Community username (user_name from compro_users).', 'truecommunity' ),
							'type'        => 'string',
							'required'    => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_profile' ),
					'permission_callback' => array( $this, 'update_profile_permissions_check' ),
					'args'                => $this->get_update_args(),
				),
			)
		);

		// GET/POST /dark-mode - read or toggle the current user's dark mode preference.
		register_rest_route(
			$this->namespace,
			'/dark-mode',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_dark_mode' ),
					'permission_callback' => array( $this, 'dark_mode_permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_dark_mode' ),
					'permission_callback' => array( $this, 'dark_mode_permissions_check' ),
					'args'                => array(
						'enabled' => array(
							'description' => __( 'Whether dark mode is enabled. Omit to toggle the current value.', 'truecommunity' ),
							'type'        => 'boolean',
							'required'    => false,
						),
					),
				),
			)
		);
	}

	/**
	 * Get request args for update.
	 *
	 * @return array
	 */
	protected function get_update_args(): array {
		$args = array(
			'username' => array(
				'description' => __( 'Community username.', 'truecommunity' ),
				'type'        => 'string',
				'required'    => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'firstName' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => function( $value ) {
					if ( '' === trim( (string) $value ) ) {
						return new WP_Error(
							'rest_first_name_required',
							__( 'First name is required.', 'truecommunity' ),
							array( 'status' => 400 )
						);
					}
					return true;
				},
			),
			'lastName' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'email' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_email',
			),
			'websiteUrl' => array(
				'type'              => 'string',
				'sanitize_callback' => 'esc_url_raw',
			),
			'shortBio' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_textarea_field',
			),
			'twitter' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'linkedin' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'facebook' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'coverPhotoId' => array(
				'type'              => 'integer',
				'sanitize_callback' => 'absint',
			),
			'avatarPhotoId' => array(
				'type'              => 'integer',
				'sanitize_callback' => 'absint',
			),
			'communityUsername' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'address' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'location' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'birthday' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'skills' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_textarea_field',
			),
		);
		return $args;
	}

	/**
	 * Handle new user registration - migrate to compro_users.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return void
	 */
	public function handle_new_user( int $user_id ): void {
		$this->user_migrate( $user_id );
	}

	/**
	 * Handle user deletion - remove from compro_users table.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return void
	 */
	public function handle_deleted_user( int $user_id ): void {
		$this->remove_from_compro_users( $user_id );
	}

	/**
	 * Remove user from compro_users table.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return void
	 */
	public function remove_from_compro_users( int $user_id ): void {
		global $wpdb;

		$table = $wpdb->base_prefix . 'compro_users';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete(
			$table,
			array( 'user_id' => $user_id ),
			array( '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

	/**
	 * Generate a unique user_name for the given user ID.
	 * Fetches display_name/user_login from WordPress and ensures uniqueness in compro_users.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return string Sanitized unique user_name.
	 */
	public function generate_unique_user_name( int $user_id ): string {
		global $wpdb;

		$user = get_userdata( $user_id );
		$source = '';
		if ( $user ) {
			$source = ! empty( $user->display_name ) ? $user->display_name : ( $user->user_login ?? '' );
			$source = trim( (string) $source );
		}
		if ( '' === $source ) {
			$source = 'user_' . $user_id;
		}

		$table   = $wpdb->base_prefix . 'compro_users';
		$base    = $this->sanitize_user_name( $source );
		if ( '' === $base ) {
			$base = 'user_' . $user_id;
		}

		$candidate = $base;
		$suffix    = 0;

		while ( true ) {
			$cache_key = compro_cache_key( 'User_Profile::generate_unique_user_name', array( $candidate ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT 1 FROM %i WHERE user_name = %s LIMIT 1",
						$table,
						$candidate
					)
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$exists = (int) $cached;

			if ( ! $exists ) {
				return $candidate;
			}

			++$suffix;
			$candidate = $base . '_' . $suffix;
		}
	}

	/**
	 * Migrate user to compro_users: generate unique user_name and insert if not present.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return void
	 */
	public function user_migrate( int $user_id ): void {
		global $wpdb;

		$table     = $wpdb->base_prefix . 'compro_users';
		$user_name = $this->generate_unique_user_name( $user_id );

		$cache_key = compro_cache_key( 'User_Profile::user_migrate', array( $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT 1 FROM %i WHERE user_id = %d LIMIT 1",
					$table,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$exists = (int) $cached;

		if ( ! $exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->insert(
				$table,
				array(
					'user_id'   => $user_id,
					'user_name' => $user_name,
				),
				array( '%d', '%s' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		}
	}

	/**
	 * Sanitize a string for use as user_name in compro_users (lowercase, alphanumeric + underscores).
	 *
	 * @param string $name Raw username.
	 * @return string Sanitized user_name.
	 */
	protected function sanitize_user_name( string $name ): string {
		// Transliterate first, so "Ámélie" becomes "amelie" instead of "mlie".
		$name = remove_accents( $name );
		$name = preg_replace( '/[^a-zA-Z0-9\s\-_]/', '', $name );
		$name = preg_replace( '/[\s\-]+/', '_', $name );
		$name = trim( $name, '_' );
		$name = strtolower( $name );
		$name = substr( $name, 0, 240 );
		return '' === $name ? '' : $name;
	}

	/**
	 * Resolve username (user_name) to WordPress user ID.
	 *
	 * @param string $username user_name from compro_users.
	 * @return int|null User ID or null if not found.
	 */
	public function username_to_user_id( string $username ): ?int {
		global $wpdb;
		$table = $wpdb->base_prefix . 'compro_users';
		$cache_key = compro_cache_key( 'User_Profile::username_to_user_id', array( $username ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT user_id FROM %i WHERE user_name = %s LIMIT 1",
					$table,
					$username
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$id = $cached;
		return $id ? absint( $id ) : null;
	}

	/**
	 * Get community username (user_name) for a user ID.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return string
	 */
	public function user_id_to_username( int $user_id ): string {
		global $wpdb;
		$table = $wpdb->base_prefix . 'compro_users';
		$cache_key = compro_cache_key( 'User_Profile::user_id_to_username', array( $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT user_name FROM %i WHERE user_id = %d LIMIT 1",
					$table,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$name = $cached;
		return is_string( $name ) ? $name : '';
	}

	/**
	 * Permission check for GET profile.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function get_profile_permissions_check( $request ) {
		$logged_in = compro_rest_logged_in_check();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		$user_id = $this->username_to_user_id( (string) $request->get_param( 'username' ) );
		if ( ! $user_id || ! get_userdata( $user_id ) || ! is_user_member_of_blog( $user_id ) ) {
			return new WP_Error(
				'rest_user_not_found',
				__( 'User not found for this username.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// Someone who blocked the viewer stays hidden from them, same as the member directory.
		$viewer_id = get_current_user_id();
		if ( $user_id !== $viewer_id && ! current_user_can( 'edit_user', $user_id ) && $this->has_blocked( $user_id, $viewer_id ) ) {
			return new WP_Error(
				'rest_user_not_found',
				__( 'User not found for this username.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		return true;
	}

	/**
	 * Whether $blocker has blocked $user_id.
	 *
	 * @param int $blocker User who may have created the block.
	 * @param int $user_id The other user.
	 * @return bool
	 */
	protected function has_blocked( int $blocker, int $user_id ): bool {
		global $wpdb;
		$cache_key = compro_cache_key( 'User_Profile::has_blocked', array( $blocker, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT 1 FROM %i WHERE status = 'blocked' AND blocked_by = %d AND ( ( user_id = %d AND friend_user_id = %d ) OR ( user_id = %d AND friend_user_id = %d ) ) LIMIT 1",
					$wpdb->prefix . 'compro_friends',
					$blocker,
					$blocker,
					$user_id,
					$user_id,
					$blocker
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return ! empty( $cached );
	}

	/**
	 * GET profile by username.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_profile( $request ) {
		$username = $request->get_param( 'username' );
		$user_id  = $this->username_to_user_id( $username );
		if ( ! $user_id ) {
			return new WP_Error(
				'rest_user_not_found',
				__( 'User not found for this username.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return new WP_Error(
				'rest_user_invalid',
				__( 'Invalid user.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$community_username = $this->user_id_to_username( $user_id );

		// Short bio: prefer compro_short_bio, fallback to WP core 'description' (Biographical Info).
		$short_bio = get_user_meta( $user_id, self::$meta_keys['short_bio'], true );
		if ( '' === (string) $short_bio ) {
			$short_bio = get_user_meta( $user_id, 'description', true );
		}
		$short_bio = (string) $short_bio;

		$cover_photo_id  = absint( get_user_meta( $user_id, self::$meta_keys['cover_photo_id'], true ) );
		$cover_photo_url = '';
		if ( $cover_photo_id ) {
			$cover_photo_url = wp_get_attachment_url( $cover_photo_id ) ?: '';
		}

		$avatar_photo_id  = absint( get_user_meta( $user_id, self::$meta_keys['avatar_photo_id'], true ) );
		$avatar_photo_url = '';
		if ( $avatar_photo_id ) {
			$avatar_photo_url = wp_get_attachment_url( $avatar_photo_id ) ?: '';
		}
		if ( ! $avatar_photo_url ) {
			$avatar_photo_url = get_avatar_url( $user_id, array( 'size' => 96 ) ) ?: '';
		}

		$data = array(
			'userId'            => $user_id,
			'firstName'         => $user->first_name ?: '',
			'lastName'          => $user->last_name ?: '',
			'email'             => compro_current_user_can_see_email( (int) $user->ID ) ? $user->user_email : '',
			'websiteUrl'        => $user->user_url ?: '',
			'joinedDate'        => $user->user_registered ?: '',
			'shortBio'          => $short_bio,
			'twitter'           => get_user_meta( $user_id, self::$meta_keys['twitter'], true ) ?: '',
			'linkedin'          => get_user_meta( $user_id, self::$meta_keys['linkedin'], true ) ?: '',
			'facebook'          => get_user_meta( $user_id, self::$meta_keys['facebook'], true ) ?: '',
			'communityUsername' => $community_username,
			'coverPhotoId'      => $cover_photo_id ?: null,
			'coverPhotoUrl'     => $cover_photo_url,
			'avatarPhotoId'     => $avatar_photo_id ?: null,
			'avatarPhotoUrl'    => $avatar_photo_url,
			'address'           => get_user_meta( $user_id, self::$meta_keys['address'], true ) ?: '',
			'location'          => get_user_meta( $user_id, self::$meta_keys['location'], true ) ?: '',
			'birthday'          => get_user_meta( $user_id, self::$meta_keys['birthday'], true ) ?: '',
			'skills'            => get_user_meta( $user_id, self::$meta_keys['skills'], true ) ?: '',
		);

		return new WP_REST_Response( $data, 200 );
	}

	/**
	 * Permission check for PUT profile.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function update_profile_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_not_logged_in',
				__( 'You must be logged in to update profile.', 'truecommunity' ),
				array( 'status' => 401 )
			);
		}

		$username = $request->get_param( 'username' );
		$user_id  = $this->username_to_user_id( $username );
		if ( ! $user_id ) {
			return new WP_Error(
				'rest_user_not_found',
				__( 'User not found for this username.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// Meta capability, so role limits (e.g. editing an administrator) still apply.
		if ( (int) $user_id !== get_current_user_id() && ! current_user_can( 'edit_user', $user_id ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You can only edit your own profile.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		// A changed photo must be an image the current user owns; re-sending the stored one is fine.
		$photo_keys = array(
			'coverPhotoId'  => self::$meta_keys['cover_photo_id'],
			'avatarPhotoId' => self::$meta_keys['avatar_photo_id'],
		);
		foreach ( $photo_keys as $photo_param => $meta_key ) {
			$photo_id = absint( $request->get_param( $photo_param ) );
			if ( $photo_id && (int) get_user_meta( $user_id, $meta_key, true ) !== $photo_id && ! compro_current_user_can_use_image( $photo_id ) ) {
				return new WP_Error(
					'rest_forbidden',
					__( 'You cannot use this image.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
		}

		return true;
	}

	/**
	 * PUT profile update.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_profile( $request ) {
		$username = $request->get_param( 'username' );
		$user_id  = $this->username_to_user_id( $username );
		if ( ! $user_id ) {
			return new WP_Error(
				'rest_user_not_found',
				__( 'User not found for this username.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return new WP_Error(
				'rest_user_invalid',
				__( 'Invalid user.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// Build wp_update_user payload.
		$user_data = array( 'ID' => $user_id );
		if ( $request->has_param( 'firstName' ) ) {
			$user_data['first_name'] = $request->get_param( 'firstName' );
		}
		if ( $request->has_param( 'lastName' ) ) {
			$user_data['last_name'] = $request->get_param( 'lastName' );
		}
		if ( $request->has_param( 'email' ) && is_email( $request->get_param( 'email' ) ) ) {
			$user_data['user_email'] = $request->get_param( 'email' );
		}
		if ( $request->has_param( 'websiteUrl' ) ) {
			$user_data['user_url'] = $request->get_param( 'websiteUrl' );
		}

		$update_user = wp_update_user( $user_data );
		if ( is_wp_error( $update_user ) ) {
			return $update_user;
		}

		// User meta – short_bio saved to both compro_short_bio and WP core 'description'.
		if ( $request->has_param( 'shortBio' ) ) {
			$short_bio_value = $request->get_param( 'shortBio' );
			$short_bio_value = is_string( $short_bio_value ) ? $short_bio_value : '';
			update_user_meta( $user_id, self::$meta_keys['short_bio'], $short_bio_value );
			update_user_meta( $user_id, 'description', $short_bio_value );
		}
		if ( $request->has_param( 'twitter' ) ) {
			update_user_meta( $user_id, self::$meta_keys['twitter'], $request->get_param( 'twitter' ) );
		}
		if ( $request->has_param( 'linkedin' ) ) {
			update_user_meta( $user_id, self::$meta_keys['linkedin'], $request->get_param( 'linkedin' ) );
		}
		if ( $request->has_param( 'facebook' ) ) {
			update_user_meta( $user_id, self::$meta_keys['facebook'], $request->get_param( 'facebook' ) );
		}
		if ( $request->has_param( 'coverPhotoId' ) ) {
			$cover_id = absint( $request->get_param( 'coverPhotoId' ) );
			if ( $cover_id ) {
				update_user_meta( $user_id, self::$meta_keys['cover_photo_id'], $cover_id );
			} else {
				delete_user_meta( $user_id, self::$meta_keys['cover_photo_id'] );
			}
		}
		if ( $request->has_param( 'avatarPhotoId' ) ) {
			$avatar_id = absint( $request->get_param( 'avatarPhotoId' ) );
			if ( $avatar_id ) {
				update_user_meta( $user_id, self::$meta_keys['avatar_photo_id'], $avatar_id );
			} else {
				delete_user_meta( $user_id, self::$meta_keys['avatar_photo_id'] );
			}
		}

		if ( $request->has_param( 'address' ) ) {
			update_user_meta( $user_id, self::$meta_keys['address'], $request->get_param( 'address' ) );
		}
		if ( $request->has_param( 'location' ) ) {
			update_user_meta( $user_id, self::$meta_keys['location'], $request->get_param( 'location' ) );
		}
		if ( $request->has_param( 'birthday' ) ) {
			$birthday_raw   = $request->get_param( 'birthday' );
			$birthday_value = is_string( $birthday_raw ) ? substr( $birthday_raw, 0, 10 ) : '';
			update_user_meta( $user_id, self::$meta_keys['birthday'], $birthday_value );
		}
		if ( $request->has_param( 'skills' ) ) {
			update_user_meta( $user_id, self::$meta_keys['skills'], $request->get_param( 'skills' ) );
		}

		// Update compro_users.user_name if communityUsername changed.
		if ( $request->has_param( 'communityUsername' ) ) {
			$new_username_raw = $request->get_param( 'communityUsername' );
			$new_username_raw = is_string( $new_username_raw ) ? trim( $new_username_raw ) : '';
			$new_username     = $this->sanitize_user_name( $new_username_raw );

			if ( '' !== $new_username ) {
				$current_username = $this->user_id_to_username( $user_id );
				if ( $new_username !== $current_username ) {
					global $wpdb;
					$table = $wpdb->base_prefix . 'compro_users';

					// Check if new username is already taken by another user.
					$cache_key = compro_cache_key( 'User_Profile::update_profile', array( $new_username, $user_id ) );
					$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
					if ( ! $found ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
						$cached = $wpdb->get_var(
							$wpdb->prepare(
								"SELECT user_id FROM %i WHERE user_name = %s AND user_id != %d LIMIT 1",
								$table,
								$new_username,
								$user_id
							)
						);
						wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
					}
					$existing_user_id = $cached;

					if ( $existing_user_id ) {
						return new WP_Error(
							'rest_username_taken',
							__( 'This username is already in use.', 'truecommunity' ),
							array( 'status' => 400 )
						);
					}

					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
					$wpdb->update(
						$table,
						array( 'user_name' => $new_username ),
						array( 'user_id' => $user_id ),
						array( '%s' ),
						array( '%d' )
					);
					wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

					// Response will use new username for communityUsername.
					$request->set_param( 'username', $new_username );
				}
			}
		}

		// Return updated profile.
		$request->set_param( 'username', $username );
		return $this->get_profile( $request );
	}

	/**
	 * Whether dark mode is enabled for a given user.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return bool
	 */
	public function is_dark_mode( int $user_id ): bool {
		return (bool) get_user_meta( $user_id, self::$meta_keys['dark_mode'], true );
	}

	/**
	 * Permission check for dark mode routes - must be logged in.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function dark_mode_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_not_logged_in',
				__( 'You must be logged in to change dark mode.', 'truecommunity' ),
				array( 'status' => 401 )
			);
		}
		return true;
	}

	/**
	 * GET the current user's dark mode preference.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_dark_mode( $request ) {
		$user_id = get_current_user_id();
		return new WP_REST_Response( array( 'enabled' => $this->is_dark_mode( $user_id ) ), 200 );
	}

	/**
	 * Update (set or toggle) the current user's dark mode preference.
	 *
	 * If the 'enabled' param is provided it is used directly; otherwise the
	 * stored value is toggled.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function update_dark_mode( $request ) {
		$user_id = get_current_user_id();

		if ( $request->has_param( 'enabled' ) ) {
			$enabled = rest_sanitize_boolean( $request->get_param( 'enabled' ) );
		} else {
			$enabled = ! $this->is_dark_mode( $user_id );
		}

		update_user_meta( $user_id, self::$meta_keys['dark_mode'], $enabled ? 1 : 0 );

		return new WP_REST_Response( array( 'enabled' => $enabled ), 200 );
	}
}
