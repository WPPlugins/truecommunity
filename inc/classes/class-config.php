<?php
/**
 * Config handler.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Config.
 * Handles plugin configuration settings.
 */
class Config {

	use Singleton;

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		$this->define_constants();
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Define plugin constants.
	 *
	 * @return void
	 */
	protected function define_constants(): void {
		foreach ( $this->constants_map() as $constant_name => $constant_value ) {
			if ( ! defined( $constant_name ) ) {
				define( $constant_name, $constant_value ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- All names are COMPRO_ prefixed.
			}
		}
	}

	/**
	 * Single source of truth for all plugin constants.
	 * Update values here and they apply everywhere automatically.
	 *
	 * @return array
	 */
	protected function constants_map(): array {
		return array(
			// Community name and slug are admin-editable via the TrueCommunity settings page.
			'COMPRO_COMMUNITY_NAME'             => get_option( 'compro_community_name', 'TrueCommunity' ),
			'COMPRO_COMMUNITY_SLUG'             => get_option( 'compro_community_slug', 'community' ),
			'COMPRO_COMMUNITY_QUERY_VAR'        => 'compro_community',
			'COMPRO_REST_NAMESPACE'             => 'compro/v1',
			'COMPRO_STORIES_PER_PAGE'           => 2,
			// Comments use the "Items Shown Per Page" setting instead of a constant.
			'COMPRO_STORIES_REACTIONS_PER_PAGE' => 2,
			'COMPRO_STORIES_LIKERS_PER_PAGE'    => 2,
			// Members and groups use the "Items Shown Per Page" setting instead of a constant.
			'COMPRO_JWT_SECRET_KEY'             => $this->get_jwt_secret_key(),
		);
	}

	/**
	 * Per-site JWT secret, generated once and stored in an option.
	 *
	 * @return string
	 */
	protected function get_jwt_secret_key(): string {
		$secret = get_option( 'compro_jwt_secret_key' );

		if ( ! is_string( $secret ) || strlen( $secret ) < 32 ) {
			$secret = bin2hex( random_bytes( 32 ) );
			update_option( 'compro_jwt_secret_key', $secret, false );
		}

		return $secret;
	}

	/**
	 * Register REST API routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// Intentionally public: the app reads these constants before the login
		// screen renders. get_constants() strips every secret key, so the payload
		// is public site configuration only.
		register_rest_route(
			COMPRO_REST_NAMESPACE,
			'/app-config',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_config' ),
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * Return all plugin constants as a config payload for mobile apps.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response
	 */
	public function get_config( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response(
			$this->get_constants(),
			200
		);
	}

	/**
	 * Build the config array from constants_map() for the REST response.
	 * Secret keys are excluded from the public output.
	 *
	 * @return array
	 */
	public function get_constants(): array {
		$secret_keys = array( 'COMPRO_JWT_SECRET_KEY' );

		$result = array();

		foreach ( $this->constants_map() as $constant_name => $constant_value ) {
			if ( in_array( $constant_name, $secret_keys, true ) ) {
				continue;
			}

			$result[ $constant_name ] = $constant_value;
		}

		return $result;
	}
}

