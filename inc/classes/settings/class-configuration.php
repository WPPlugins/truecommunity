<?php
/**
 * Configuration settings page.
 *
 * "Configuration" submenu under the TrueCommunity menu where an admin sets the
 * community display name and URL slug. Both values are stored as options and
 * read back through Config so they apply across the whole plugin. All reads
 * and writes happen over the REST API.
 *
 * @package Compro
 */

namespace Compro\Classes\Settings;

use Compro\Traits\Singleton;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Configuration.
 */
class Configuration {

	use Singleton;

	/**
	 * Parent menu slug the settings page lives under.
	 *
	 * @var string
	 */
	const PARENT_SLUG = 'compro-settings';

	/**
	 * Submenu page slug.
	 *
	 * @var string
	 */
	const PAGE_SLUG = 'compro-configuration';

	/**
	 * Option key for the community display name.
	 *
	 * @var string
	 */
	const OPTION_NAME = 'compro_community_name';

	/**
	 * Option key for the community URL slug.
	 *
	 * @var string
	 */
	const OPTION_SLUG = 'compro_community_slug';

	/**
	 * Default community display name.
	 *
	 * @var string
	 */
	const DEFAULT_NAME = 'TrueCommunity';

	/**
	 * Default community URL slug.
	 *
	 * @var string
	 */
	const DEFAULT_SLUG = 'community';

	/**
	 * REST route for reading and writing the settings.
	 *
	 * @var string
	 */
	const REST_ROUTE = '/configuration';

	/**
	 * Hook suffix returned by add_submenu_page(), used to scope script enqueues.
	 *
	 * @var string
	 */
	private $page_hook = '';

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		add_action( 'admin_menu', array( $this, 'register_admin_page' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_page_scripts' ) );
	}

	/**
	 * Current community display name (option value or default).
	 *
	 * @return string
	 */
	public static function get_community_name(): string {
		$name = trim( (string) get_option( self::OPTION_NAME, self::DEFAULT_NAME ) );
		return '' !== $name ? $name : self::DEFAULT_NAME;
	}

	/**
	 * Current community URL slug (option value or default).
	 *
	 * @return string
	 */
	public static function get_community_slug(): string {
		$slug = sanitize_title( (string) get_option( self::OPTION_SLUG, self::DEFAULT_SLUG ) );
		return '' !== $slug ? $slug : self::DEFAULT_SLUG;
	}

	/**
	 * Add the "Settings" page under the TrueCommunity menu.
	 *
	 * @return void
	 */
	public function register_admin_page(): void {
		$this->page_hook = (string) add_submenu_page(
			self::PARENT_SLUG,
			__( 'TrueCommunity Settings', 'truecommunity' ),
			__( 'Configuration', 'truecommunity' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Register the REST endpoints for reading and updating settings.
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		register_rest_route(
			COMPRO_REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rest_get_settings' ),
					'permission_callback' => array( $this, 'rest_permission_check' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_update_settings' ),
					'permission_callback' => array( $this, 'rest_permission_check' ),
				),
			)
		);
	}

	/**
	 * Permission callback — administrators only.
	 *
	 * @return bool|WP_Error
	 */
	public function rest_permission_check() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to manage these settings.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * REST GET /settings — return the current name, slug and resulting URL.
	 *
	 * @return WP_REST_Response
	 */
	public function rest_get_settings(): WP_REST_Response {
		return new WP_REST_Response( $this->build_payload(), 200 );
	}

	/**
	 * REST POST /settings — persist the community name and slug.
	 *
	 * When the slug changes, a flag is stored so the rewrite rules are flushed
	 * on the next request (once the new slug rule has been registered).
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function rest_update_settings( WP_REST_Request $request ): WP_REST_Response {
		$name = sanitize_text_field( (string) $request->get_param( 'community_name' ) );
		$slug = sanitize_title( (string) $request->get_param( 'community_slug' ) );

		$name = '' !== trim( $name ) ? trim( $name ) : self::DEFAULT_NAME;
		$slug = '' !== $slug ? $slug : self::DEFAULT_SLUG;

		$old_slug = self::get_community_slug();

		update_option( self::OPTION_NAME, $name );
		update_option( self::OPTION_SLUG, $slug );

		if ( $slug !== $old_slug ) {
			update_option( 'compro_flush_rewrite_rules', 1 );
		}

		return new WP_REST_Response( $this->build_payload(), 200 );
	}

	/**
	 * Build the settings payload returned by the REST endpoints.
	 *
	 * @return array{community_name: string, community_slug: string, community_url: string}
	 */
	private function build_payload(): array {
		$slug = self::get_community_slug();

		return array(
			'community_name' => self::get_community_name(),
			'community_slug' => $slug,
			'community_url'  => home_url( $slug ),
		);
	}

	/**
	 * Enqueue wp-api-fetch + jQuery and attach the settings form JS on this page only.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_page_scripts( string $hook ): void {
		if ( $hook !== $this->page_hook ) {
			return;
		}

		wp_enqueue_script( 'wp-api-fetch' );
		wp_enqueue_script( 'jquery' );

		wp_add_inline_script(
			'wp-api-fetch',
			'var comproSettingsData = ' . wp_json_encode(
				array(
					'saveUrl' => rest_url( COMPRO_REST_NAMESPACE . self::REST_ROUTE ),
					'nonce'   => wp_create_nonce( 'wp_rest' ),
					'i18n'    => array(
						'saved' => __( 'Settings saved successfully.', 'truecommunity' ),
						'error' => __( 'Something went wrong. Please try again.', 'truecommunity' ),
					),
				)
			) . ';',
			'before'
		);

		wp_enqueue_script( 'compro-settings-configuration', COMPRO_DIR_URL . '/assets/js/admin/settings-configuration.js', array( 'wp-api-fetch', 'jquery' ), COMPRO_VERSION, true );
	}


	/**
	 * Render the General settings page (card layout with two fields).
	 *
	 * @return void
	 */
	public function render_page(): void {
		$name = self::get_community_name();
		$slug = self::get_community_slug();
		$url  = home_url( $slug );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'TrueCommunity Settings', 'truecommunity' ); ?></h1>

			<div class="card" style="max-width:680px; margin-top:20px; padding:24px 28px;">
				<p class="description" style="margin-bottom:20px;">
					<?php esc_html_e( 'Configure how your community is named and where it lives.', 'truecommunity' ); ?>
				</p>

				<form id="compro-settings-form">
					<div id="compro-settings-notice"></div>

					<div style="margin-bottom:22px;">
						<label for="compro-community-name" style="display:block; font-weight:600; margin-bottom:6px;">
							<?php esc_html_e( 'Community Name', 'truecommunity' ); ?>
						</label>
						<input type="text"
						       id="compro-community-name"
						       class="regular-text"
						       style="width:100%; max-width:100%;"
						       value="<?php echo esc_attr( $name ); ?>" />
						<p class="description">
							<?php esc_html_e( 'The display name shown in the admin bar and across your community.', 'truecommunity' ); ?>
						</p>
					</div>

					<div style="margin-bottom:24px;">
						<label for="compro-community-slug" style="display:block; font-weight:600; margin-bottom:6px;">
							<?php esc_html_e( 'Community URL Slug', 'truecommunity' ); ?>
						</label>
						<input type="text"
						       id="compro-community-slug"
						       class="regular-text"
						       style="width:100%; max-width:100%;"
						       value="<?php echo esc_attr( $slug ); ?>" />
						<p class="description">
							<?php esc_html_e( 'Your community will be available at:', 'truecommunity' ); ?>
							<code id="compro-slug-preview"><?php echo esc_html( $url ); ?></code>
						</p>
					</div>

					<button type="submit" id="compro-settings-save" class="button button-primary">
						<?php esc_html_e( 'Save Changes', 'truecommunity' ); ?>
					</button>
				</form>
			</div>
		</div>
		<?php
	}
}
