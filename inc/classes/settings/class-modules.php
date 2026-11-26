<?php
/**
 * Modules settings page.
 *
 * "Modules" submenu under the TrueCommunity menu where an admin toggles whole
 * features (Stories, Groups, Courses, Notifications, Messages) on or off. The
 * on/off state of every module is stored in a single option and exposed to the
 * frontend app. All reads and writes happen over the REST API.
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
 * Class Modules.
 */
class Modules {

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
	const PAGE_SLUG = 'compro-modules';

	/**
	 * Option key holding the per-module on/off map.
	 *
	 * @var string
	 */
	const OPTION_MODULES = 'compro_modules';

	/**
	 * REST route for reading and writing the module toggles.
	 *
	 * @var string
	 */
	const REST_ROUTE = '/modules';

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
	 * Toggleable modules with their label and description.
	 *
	 * @param bool $with_labels Whether to translate labels; state lookups skip them so they can run before init.
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function module_definitions( bool $with_labels = true ): array {
		if ( ! $with_labels ) {
			$modules = array_fill_keys( array( 'stories', 'groups', 'courses', 'notifications', 'messages', 'documents' ), array( '', '' ) );

			/** This filter is documented below. */
			return (array) apply_filters( 'compro_module_definitions', $modules );
		}

		$modules = array(
			'stories'       => array(
				__( 'Stories', 'truecommunity' ),
				__( 'Short story posts shown on the community feed.', 'truecommunity' ),
			),
			'groups'        => array(
				__( 'Groups', 'truecommunity' ),
				__( 'Let members create and join groups.', 'truecommunity' ),
			),
			'courses'       => array(
				__( 'Courses', 'truecommunity' ),
				__( 'Enable the courses and lessons system.', 'truecommunity' ),
			),
			'notifications' => array(
				__( 'Notifications', 'truecommunity' ),
				__( 'In-app notifications and the notification bell.', 'truecommunity' ),
			),
			'messages'      => array(
				__( 'Messages', 'truecommunity' ),
				__( 'Direct and group chat between members.', 'truecommunity' ),
			),
			'documents'     => array(
				__( 'Documents', 'truecommunity' ),
				__( 'A Documents page where members find, organize and share files.', 'truecommunity' ),
			),
		);

		/**
		 * Let add-ons register their own toggleable module.
		 *
		 * @param array<string, array{0: string, 1: string}> $modules Module key => [ label, description ].
		 */
		return (array) apply_filters( 'compro_module_definitions', $modules );
	}

	/**
	 * Default on/off state per module, used until an admin saves the screen.
	 *
	 * Core modules ship enabled; an add-on can opt its own module out so the
	 * screen never shows a toggle as on while the feature is actually off.
	 *
	 * @return array<string, bool>
	 */
	public static function module_defaults(): array {
		$defaults = array_fill_keys( array_keys( self::module_definitions( false ) ), true );

		/**
		 * Filter the default state of each module.
		 *
		 * @param array<string, bool> $defaults Module key => enabled by default.
		 */
		return (array) apply_filters( 'compro_module_defaults', $defaults );
	}

	/**
	 * Current on/off state for every module.
	 *
	 * @return array<string, bool>
	 */
	public static function get_modules(): array {
		$stored = get_option( self::OPTION_MODULES, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$defaults = self::module_defaults();

		$result = array();
		foreach ( array_keys( self::module_definitions( false ) ) as $key ) {
			$result[ $key ] = array_key_exists( $key, $stored )
				? (bool) $stored[ $key ]
				: ! empty( $defaults[ $key ] );
		}

		return $result;
	}

	/**
	 * Whether a single module is enabled.
	 *
	 * @param string $module Module key.
	 * @return bool
	 */
	public static function is_enabled( string $module ): bool {
		$modules = self::get_modules();
		return isset( $modules[ $module ] ) ? $modules[ $module ] : true;
	}

	/**
	 * Add the "Modules" page under the TrueCommunity menu.
	 *
	 * @return void
	 */
	public function register_admin_page(): void {
		$this->page_hook = (string) add_submenu_page(
			self::PARENT_SLUG,
			__( 'Modules', 'truecommunity' ),
			__( 'Modules', 'truecommunity' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Register the REST endpoints for reading and updating module toggles.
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
	 * REST GET /modules — return the current module states.
	 *
	 * @return WP_REST_Response
	 */
	public function rest_get_settings(): WP_REST_Response {
		return new WP_REST_Response( $this->build_payload(), 200 );
	}

	/**
	 * REST POST /modules — persist the module toggles.
	 *
	 * Only known module keys are stored; each value is coerced to a boolean.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function rest_update_settings( WP_REST_Request $request ): WP_REST_Response {
		$input = (array) $request->get_param( 'modules' );
		$saved = array();

		foreach ( array_keys( self::module_definitions( false ) ) as $key ) {
			$saved[ $key ] = isset( $input[ $key ] ) ? (bool) rest_sanitize_boolean( $input[ $key ] ) : false;
		}

		update_option( self::OPTION_MODULES, $saved );

		return new WP_REST_Response( $this->build_payload(), 200 );
	}

	/**
	 * Build the settings payload returned by the REST endpoints.
	 *
	 * @return array{modules: array<string, bool>}
	 */
	private function build_payload(): array {
		return array(
			'modules' => self::get_modules(),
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
			'var comproModulesData = ' . wp_json_encode(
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

		wp_enqueue_style( 'compro-settings-modules', COMPRO_DIR_URL . '/assets/css/admin/settings-modules.css', array(), COMPRO_VERSION );
		wp_enqueue_script( 'compro-settings-modules', COMPRO_DIR_URL . '/assets/js/admin/settings-modules.js', array( 'wp-api-fetch', 'jquery' ), COMPRO_VERSION, true );
	}


	/**
	 * Render the Modules settings page (card layout with a toggle per module).
	 *
	 * @return void
	 */
	public function render_page(): void {
		$modules = self::get_modules();

		?>
		<div class="wrap compro-settings compro-settings--modules">
			<h1><?php esc_html_e( 'Modules', 'truecommunity' ); ?></h1>

			<p class="compro-modules__intro"><?php esc_html_e( 'Turn individual community features on or off.', 'truecommunity' ); ?></p>

			<form id="compro-modules-form" class="compro-modules">
				<div id="compro-modules-notice" class="compro-modules__notice"><?php if ( isset( $_GET['compro-saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag. ?><div class="notice notice-success inline"><p><?php esc_html_e( 'Settings saved successfully.', 'truecommunity' ); ?></p></div><?php endif; ?></div>

				<div class="compro-modules__grid">
					<?php foreach ( self::module_definitions() as $key => $def ) : ?>
						<?php
						$enabled = ! empty( $modules[ $key ] );
						$icon    = ! empty( $def[2] ) ? $def[2] : ( self::module_icons()[ $key ] ?? 'dashicons-admin-plugins' );
						$field   = 'compro-module-' . $key;
						?>
						<div class="compro-module-card<?php echo $enabled ? ' is-active' : ''; ?>">
							<span class="compro-module-card__icon dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
							<div class="compro-module-card__body">
								<label class="compro-module-card__title" for="<?php echo esc_attr( $field ); ?>"><?php echo esc_html( $def[0] ); ?></label>
								<p class="compro-module-card__desc"><?php echo esc_html( $def[1] ); ?></p>
							</div>
							<label class="compro-toggle">
								<input type="checkbox"
								       id="<?php echo esc_attr( $field ); ?>"
								       class="compro-module-toggle"
								       data-module="<?php echo esc_attr( $key ); ?>"
								       <?php checked( $enabled ); ?> />
								<span class="compro-toggle__slider"></span>
							</label>
						</div>
					<?php endforeach; ?>
				</div>

				<div class="compro-modules__footer">
					<button type="submit" id="compro-modules-save" class="button button-primary button-large">
						<?php esc_html_e( 'Save Changes', 'truecommunity' ); ?>
					</button>
				</div>
			</form>
		</div>
		<?php
	}

	/**
	 * Default dashicon per module; an add-on can pass its own as the third definition item.
	 *
	 * @return array<string, string>
	 */
	public static function module_icons(): array {
		return array(
			'stories'       => 'dashicons-megaphone',
			'groups'        => 'dashicons-groups',
			'courses'       => 'dashicons-welcome-learn-more',
			'notifications' => 'dashicons-bell',
			'messages'      => 'dashicons-email-alt',
		);
	}
}
