<?php
/**
 * Rewrite rules handler.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Rewrite_Rules.
 * Handles custom rewrite rules.
 */
class Rewrite_Rules {

	use Singleton;

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register WordPress hooks for rewrite rules.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'init', array( $this, 'register_rewrite_rules' ) );
		add_filter( 'query_vars', array( $this, 'add_query_vars' ) );
		add_action( 'template_redirect', array( $this, 'handle_community_rewrite' ) );
		add_action( 'admin_bar_menu', array( $this, 'add_admin_bar_link' ), 100 );
	}

	/**
	 * Register custom rewrite rules.
	 *
	 * @return void
	 */
	public function register_rewrite_rules(): void {
		// Register 'my-community' rewrite rule - matches my-community and any sub-paths
		add_rewrite_rule(
			'^' . COMPRO_COMMUNITY_SLUG . '(?:/.*)?$',
			'index.php?' . COMPRO_COMMUNITY_QUERY_VAR . '=1',
			'top'
		);

		// Add query var for my-community
		add_rewrite_tag( '%' . COMPRO_COMMUNITY_QUERY_VAR . '%', '([^&]+)' );

		// When the community slug was changed on the settings page, the new rule is
		// registered above; flush now so the new URL resolves and the old one stops.
		if ( get_option( 'compro_flush_rewrite_rules' ) ) {
			flush_rewrite_rules();
			delete_option( 'compro_flush_rewrite_rules' );
		}
	}

	/**
	 * Add custom query vars.
	 *
	 * @param array $vars Existing query vars.
	 * @return array Modified query vars.
	 */
	public function add_query_vars( array $vars ): array {
		$vars[] = COMPRO_COMMUNITY_QUERY_VAR;
		return $vars;
	}

	/**
	 * Handle my-community rewrite rule callback.
	 *
	 * @return void
	 */
	public function handle_community_rewrite(): void {
		$community = get_query_var( COMPRO_COMMUNITY_QUERY_VAR );

		if ( ! empty( $community ) ) {
			if ( ! is_user_logged_in() ) {
				// Send the visitor back to the exact community route they asked for.
				// REQUEST_URI is already absolute from the domain root, so it must not go through home_url().
				$requested_path = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
				$request_host   = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
				$redirect_to    = ( $requested_path && $request_host )
					? set_url_scheme( '//' . $request_host . $requested_path )
					: home_url( COMPRO_COMMUNITY_SLUG );

				wp_safe_redirect( wp_login_url( $redirect_to ) );
				exit;
			}

			// Logged in on the network but not a user of this site.
			if ( ! compro_is_site_member( get_current_user_id() ) ) {
				wp_die(
					esc_html__( 'You are not a member of this site.', 'truecommunity' ),
					esc_html__( 'Access denied', 'truecommunity' ),
					array( 'response' => 403 )
				);
			}

			$this->render_community_template();
		}
	}

	/**
	 * Render my-community template.
	 *
	 * @return void
	 */
	protected function render_community_template(): void {
		$template_path = COMPRO_DIR_PATH . 'inc/classes/templates/my-community.php';
		$error_template_path = COMPRO_DIR_PATH . 'inc/classes/templates/template-not-found.php';
		
		if ( file_exists( $template_path ) ) {
			load_template( $template_path );
		} else {
			// Fallback if template file doesn't exist
			if ( file_exists( $error_template_path ) ) {
				load_template( $error_template_path );
			}
		}
	}

	/**
	 * Add a "Visit TrueCommunity" link to the admin bar site-name dropdown.
	 *
	 * Sits alongside the core "Visit Site" / "Manage Site" nodes and the
	 * Fluent Community portal link.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar The admin bar instance.
	 * @return void
	 */
	public function add_admin_bar_link( \WP_Admin_Bar $wp_admin_bar ): void {
		$wp_admin_bar->add_node(
			array(
				'parent' => 'site-name',
				'id'     => 'compro-community-link',
				/* translators: %s: community display name. */
				'title'  => sprintf( __( 'Visit %s', 'truecommunity' ), COMPRO_COMMUNITY_NAME ),
				'href'   => home_url( COMPRO_COMMUNITY_SLUG ),
			)
		);
	}
}
