<?php
/**
 * Authenticators handler.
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
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Authenticators.
 * Handles authentication and JWT token generation.
 */
class Authenticators extends WP_REST_Controller {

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
	protected $rest_base = 'auth';

	/**
	 * Failed login attempts allowed from one address before it is locked out.
	 *
	 * @var int
	 */
	const MAX_LOGIN_ATTEMPTS = 5;

	/**
	 * How long a lockout lasts, and the window failures are counted over.
	 *
	 * @var int
	 */
	const LOGIN_LOCKOUT_WINDOW = 15 * MINUTE_IN_SECONDS;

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
		add_filter( 'determine_current_user', array( $this, 'authenticate_jwt_token' ) );
		add_filter( 'rest_pre_dispatch', array( $this, 'require_login_for_community_routes' ), 10, 3 );
		add_filter( 'rest_pre_dispatch', array( $this, 'require_site_member_for_community_routes' ), 11, 3 );
	}

	/**
	 * Community routes are members-only, like the community pages; only the app bootstrap and auth routes stay public.
	 *
	 * @param mixed           $result  Response to replace the requested version with.
	 * @param WP_REST_Server  $server  Server instance.
	 * @param WP_REST_Request $request Request used to generate the response.
	 * @return mixed
	 */
	public function require_login_for_community_routes( $result, $server, $request ) {
		if ( null !== $result || is_user_logged_in() ) {
			return $result;
		}

		// Core matches routes case-insensitively, so compare lowercased to stop /Compro/v1/ slipping past.
		$prefix = strtolower( '/' . $this->namespace );
		$route  = strtolower( untrailingslashit( $request->get_route() ) );

		if ( $prefix !== $route && 0 !== strpos( $route, $prefix . '/' ) ) {
			return $result;
		}

		$public_routes = array(
			$prefix,
			$prefix . '/app-config',
			$prefix . '/app-init',
			$prefix . '/' . $this->rest_base . '/login',
			$prefix . '/' . $this->rest_base . '/refresh',
			$prefix . '/' . $this->rest_base . '/logout',
		);

		if ( in_array( $route, $public_routes, true ) ) {
			return $result;
		}

		return new WP_Error(
			'rest_forbidden',
			__( 'You must be logged in.', 'truecommunity' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Register REST API routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// Auth routes are public like wp-login.php: login checks credentials (with lockout),
		// refresh/logout only act on a token the caller already holds and verify its signature.
		// POST /auth/login
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/login',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'login' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'username' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_user',
						),
						'password' => array(
							'required' => true,
							'type'     => 'string',
						),
					),
				),
			)
		);

		// POST /auth/refresh
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/refresh',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'refresh_token' ),
					'permission_callback' => '__return_true',
				),
			)
		);

		// POST /auth/logout
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/logout',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'revoke_token' ),
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * Handle user login and return JWT token.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function login( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$username = $request->get_param( 'username' );
		$password = $request->get_param( 'password' );

		$attempts_key = $this->login_attempts_key();

		if ( (int) get_transient( $attempts_key ) >= self::MAX_LOGIN_ATTEMPTS ) {
			return new WP_Error(
				'too_many_attempts',
				__( 'Too many failed login attempts. Please try again later.', 'truecommunity' ),
				array( 'status' => 429 )
			);
		}

		$user = wp_authenticate( $username, $password );

		if ( is_wp_error( $user ) ) {
			$this->record_failed_login( $attempts_key );

			return new WP_Error(
				'invalid_credentials',
				__( 'Invalid username or password.', 'truecommunity' ),
				array( 'status' => 401 )
			);
		}

		delete_transient( $attempts_key );

		// A network user from another site has no place in this community.
		if ( ! compro_is_site_member( (int) $user->ID ) ) {
			return new WP_Error(
				'rest_not_site_member',
				__( 'You are not a member of this site.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		$token = $this->generate_token( $user );

		return new WP_REST_Response(
			array(
				'token'   => $token,
				'user_id' => $user->ID,
				'email'   => $user->user_email,
			),
			200
		);
	}

	/**
	 * Authenticate request by verifying Bearer JWT token from Authorization header.
	 * Hooked into `determine_current_user` so is_user_logged_in() works for JWT requests.
	 *
	 * Left untyped because other plugins (e.g. Jetpack) pass null through this filter.
	 *
	 * @param int|false|null $user_id Current user ID, or false/null when not determined.
	 * @return int|false|null User ID if token valid, otherwise original value.
	 */
	public function authenticate_jwt_token( $user_id ) {
		// Already authenticated via cookie — don't override.
		if ( ! empty( $user_id ) ) {
			return $user_id;
		}

		$token = $this->extract_bearer_token();

		if ( empty( $token ) ) {
			return $user_id;
		}

		try {
			$decoded = JWT::decode( $token, new Key( COMPRO_JWT_SECRET_KEY, 'HS256' ) );

			// Reject if token is blacklisted.
			if ( get_transient( $this->blacklist_key( $token ) ) ) {
				return $user_id;
			}

			$user = $this->get_token_user( $decoded );

			return $user ? (int) $user->ID : $user_id;
		} catch ( \Exception $e ) {
			return $user_id;
		}
	}

	/**
	 * Refresh the JWT token.
	 * Requires a valid Bearer token. Old token is blacklisted and a new one is returned.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function refresh_token( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$token = $this->extract_bearer_token();

		if ( empty( $token ) ) {
			return new WP_Error(
				'missing_token',
				__( 'Authorization token is required.', 'truecommunity' ),
				array( 'status' => 401 )
			);
		}

		try {
			$decoded = JWT::decode( $token, new Key( COMPRO_JWT_SECRET_KEY, 'HS256' ) );

			if ( get_transient( $this->blacklist_key( $token ) ) ) {
				return new WP_Error(
					'token_revoked',
					__( 'Token has been revoked.', 'truecommunity' ),
					array( 'status' => 401 )
				);
			}

			$user = $this->get_token_user( $decoded );

			if ( ! $user ) {
				return new WP_Error(
					'invalid_user',
					__( 'User not found.', 'truecommunity' ),
					array( 'status' => 401 )
				);
			}

			// Blacklist the old token for its remaining TTL.
			$remaining_ttl = (int) $decoded->exp - time();
			if ( $remaining_ttl > 0 ) {
				set_transient( $this->blacklist_key( $token ), 1, $remaining_ttl );
			}

			$new_token = $this->generate_token( $user );

			return new WP_REST_Response(
				array(
					'token'   => $new_token,
					'user_id' => $user->ID,
					'email'   => $user->user_email,
				),
				200
			);
		} catch ( \Exception $e ) {
			return new WP_Error(
				'invalid_token',
				__( 'Token is invalid or expired.', 'truecommunity' ),
				array( 'status' => 401 )
			);
		}
	}

	/**
	 * Revoke (logout) the JWT token.
	 * Blacklists the token so it can no longer be used.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function revoke_token( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$token = $this->extract_bearer_token();

		if ( empty( $token ) ) {
			return new WP_Error(
				'missing_token',
				__( 'Authorization token is required.', 'truecommunity' ),
				array( 'status' => 401 )
			);
		}

		try {
			$decoded      = JWT::decode( $token, new Key( COMPRO_JWT_SECRET_KEY, 'HS256' ) );
			$remaining_ttl = (int) $decoded->exp - time();

			if ( $remaining_ttl > 0 ) {
				set_transient( $this->blacklist_key( $token ), 1, $remaining_ttl );
			}

			return new WP_REST_Response(
				array( 'message' => __( 'Logged out successfully.', 'truecommunity' ) ),
				200
			);
		} catch ( \Exception $e ) {
			return new WP_Error(
				'invalid_token',
				__( 'Token is invalid or expired.', 'truecommunity' ),
				array( 'status' => 401 )
			);
		}
	}

	/**
	 * Extracts the Bearer token from the Authorization header.
	 *
	 * @return string
	 */
	protected function extract_bearer_token(): string {
		$auth_header = isset( $_SERVER['HTTP_AUTHORIZATION'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) ) : '';

		if ( empty( $auth_header ) && function_exists( 'apache_request_headers' ) ) {
			$headers     = apache_request_headers();
			$auth_header = isset( $headers['Authorization'] ) ? sanitize_text_field( $headers['Authorization'] ) : '';
		}

		if ( empty( $auth_header ) || ! str_starts_with( $auth_header, 'Bearer ' ) ) {
			return '';
		}

		return trim( substr( $auth_header, 7 ) );
	}

	/**
	 * Builds the transient key for a token using its SHA256 hash.
	 *
	 * @param string $token JWT token string.
	 * @return string Transient key.
	 */
	protected function blacklist_key( string $token ): string {
		return 'compro_jwt_bl_' . hash( 'sha256', $token );
	}

	/**
	 * Generate a JWT token for the given user.
	 *
	 * @param \WP_User $user WordPress user object.
	 * @return string Signed JWT token.
	 */
	protected function generate_token( \WP_User $user ): string {
		$issued_at  = time();
		$expires_at = $issued_at + ( 7 * DAY_IN_SECONDS );

		$payload = array(
			'iss'  => get_bloginfo( 'url' ),
			'iat'  => $issued_at,
			'exp'  => $expires_at,
			'sub'  => $user->ID,
			'pwh'  => $this->password_fingerprint( $user ),
			'data' => array(
				'user_id'    => $user->ID,
				'user_email' => $user->user_email,
				'user_login' => $user->user_login,
			),
		);

		return JWT::encode( $payload, COMPRO_JWT_SECRET_KEY, 'HS256' );
	}

	/**
	 * Short fingerprint of the user's password hash; changing the password invalidates old tokens.
	 *
	 * @param \WP_User $user WordPress user object.
	 * @return string
	 */
	protected function password_fingerprint( \WP_User $user ): string {
		return substr( wp_hash( $user->ID . '|' . $user->user_pass ), 0, 16 );
	}

	/**
	 * User a decoded token belongs to, or null when the user is gone or the password changed.
	 *
	 * @param object $decoded Decoded JWT payload.
	 * @return \WP_User|null
	 */
	protected function get_token_user( object $decoded ): ?\WP_User {
		$user = get_user_by( 'id', (int) ( $decoded->sub ?? 0 ) );

		if ( ! $user || empty( $decoded->pwh ) || ! hash_equals( $this->password_fingerprint( $user ), (string) $decoded->pwh ) ) {
			return null;
		}

		return $user;
	}

	/**
	 * Transient key counting failed logins for the requesting address.
	 *
	 * @return string
	 */
	protected function login_attempts_key(): string {
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		return 'compro_login_fail_' . md5( $address );
	}

	/**
	 * Count one failed login without extending an existing window.
	 *
	 * @param string $attempts_key Transient key from login_attempts_key().
	 * @return void
	 */
	protected function record_failed_login( string $attempts_key ): void {
		$attempts = (int) get_transient( $attempts_key );

		set_transient( $attempts_key, $attempts + 1, self::LOGIN_LOCKOUT_WINDOW );
	}

	/**
	 * Community routes are for this site's own users: a logged-in network user
	 * from another site is refused everywhere a guest would be.
	 *
	 * @param mixed           $result  Response to replace the requested version with.
	 * @param WP_REST_Server  $server  Server instance.
	 * @param WP_REST_Request $request Request used to generate the response.
	 * @return mixed
	 */
	public function require_site_member_for_community_routes( $result, $server, $request ) {
		if ( null !== $result || ! is_user_logged_in() || compro_is_site_member( get_current_user_id() ) ) {
			return $result;
		}

		$route = strtolower( untrailingslashit( $request->get_route() ) );

		/**
		 * REST namespaces closed to users who are not members of the site.
		 *
		 * @param string[] $namespaces Namespaces such as "compro/v1".
		 */
		$namespaces = (array) apply_filters( 'compro_site_member_rest_namespaces', array( $this->namespace ) );

		foreach ( $namespaces as $namespace ) {
			$prefix = strtolower( '/' . $namespace );

			if ( $prefix !== $route && 0 !== strpos( $route, $prefix . '/' ) ) {
				continue;
			}

			// Same public routes as for guests, so the app can still load and sign out.
			$public_routes = array(
				strtolower( '/' . $this->namespace ),
				strtolower( '/' . $this->namespace ) . '/app-config',
				strtolower( '/' . $this->namespace ) . '/app-init',
				strtolower( '/' . $this->namespace . '/' . $this->rest_base ) . '/logout',
			);

			if ( in_array( $route, $public_routes, true ) ) {
				return $result;
			}

			return new WP_Error(
				'rest_not_site_member',
				__( 'You are not a member of this site.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return $result;
	}
}
