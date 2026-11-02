<?php
/**
 * App → web login bridge.
 *
 * The app signs in with a JWT, but web pages need WordPress' login cookie, and
 * a web view can't attach the JWT to later page loads. So the app trades its
 * JWT for a short-lived, single-use code (POST /auth/web-session) and opens the
 * returned URL; handle_app_login() exchanges the code for the cookie. The JWT
 * itself never goes into a URL, and only a hash of the code is stored.
 *
 * @package Compro
 */

namespace Compro\App;

use Compro\Traits\Singleton;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Web_Session
 */
class Web_Session {

	use Singleton;

	/**
	 * How long a login code stays valid. It is used once, straight away, by the
	 * app's web view.
	 *
	 * @var int
	 */
	const TTL = MINUTE_IN_SECONDS;

	/**
	 * Register hooks.
	 */
	protected function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'admin_post_compro_app_login', array( $this, 'handle_app_login' ) );
		add_action( 'admin_post_nopriv_compro_app_login', array( $this, 'handle_app_login' ) );
	}

	/**
	 * POST /auth/web-session — requires the app's JWT (core authenticates it on
	 * `determine_current_user`); returns a one-time URL that signs a web view in.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			COMPRO_REST_NAMESPACE,
			'/auth/web-session',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_web_session' ),
					'permission_callback' => 'is_user_logged_in',
					'args'                => array(
						'redirect' => array(
							'type'              => 'string',
							'sanitize_callback' => 'esc_url_raw',
						),
					),
				),
			)
		);
	}

	/**
	 * Create a one-time login link for the app's web view.
	 *
	 * @param WP_REST_Request $request Request; optional `redirect` (same site only).
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_web_session( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return new WP_Error( 'rest_forbidden', __( 'You must be logged in.', 'truecommunity' ), array( 'status' => 401 ) );
		}

		$fallback = home_url( '/' . COMPRO_COMMUNITY_SLUG );
		$redirect = wp_validate_redirect( (string) $request->get_param( 'redirect' ), $fallback );

		$code = bin2hex( random_bytes( 32 ) );
		set_transient(
			$this->transient_key( $code ),
			array(
				'user_id'  => $user_id,
				'redirect' => $redirect,
			),
			self::TTL
		);

		return rest_ensure_response(
			array(
				'url'        => add_query_arg(
					array(
						'action' => 'compro_app_login',
						'code'   => $code,
					),
					admin_url( 'admin-post.php' )
				),
				'expires_in' => self::TTL,
			)
		);
	}

	/**
	 * Exchange a one-time code for a login cookie, then go to the page the app
	 * asked for (same site only). Runs on admin-post.php for logged-in and
	 * logged-out visitors alike; the code is deleted on first use, valid or not.
	 *
	 * @return void
	 */
	public function handle_app_login(): void {
		$fallback = home_url( '/' . COMPRO_COMMUNITY_SLUG );

		// The code is the credential here (like a password reset key), so there's no nonce.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$code    = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$session = false;

		if ( 64 === strlen( $code ) && ctype_xdigit( $code ) ) {
			$key     = $this->transient_key( $code );
			$session = get_transient( $key );
			delete_transient( $key );
		}

		$user_id = is_array( $session ) && ! empty( $session['user_id'] ) ? (int) $session['user_id'] : 0;
		if ( ! $user_id || ! get_userdata( $user_id ) ) {
			wp_safe_redirect( wp_login_url( $fallback ) );
			exit;
		}

		wp_clear_auth_cookie();
		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, false, is_ssl() );
		// Only the app uses this bridge, so its pages render in in-app mode.
		In_App_Mode::remember();

		wp_safe_redirect( ! empty( $session['redirect'] ) ? $session['redirect'] : $fallback );
		exit;
	}

	/**
	 * Transient key for a login code. Only a hash of the code is stored.
	 *
	 * @param string $code The one-time code.
	 * @return string
	 */
	protected function transient_key( string $code ): string {
		return 'compro_web_session_' . hash( 'sha256', $code );
	}
}
