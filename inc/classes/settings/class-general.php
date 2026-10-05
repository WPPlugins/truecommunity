<?php
/**
 * General settings page.
 *
 * "General" submenu under the TrueCommunity menu where an admin sets the light
 * and dark site logos, the number of items loaded per page, and the upload
 * limits (max file size and max files). Logos are uploaded through the plugin's
 * own /files REST endpoint and every value is persisted through the /general
 * REST endpoint — everything over the API.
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
 * Class General.
 */
class General {

	use Singleton;

	/**
	 * Parent menu slug the settings page lives under.
	 *
	 * @var string
	 */
	const PARENT_SLUG = 'compro-settings';

	/**
	 * Submenu page slug (shares the parent slug so it is the default screen).
	 *
	 * @var string
	 */
	const PAGE_SLUG = 'compro-settings';

	/**
	 * Option key for the light-background logo (attachment ID).
	 *
	 * @var string
	 */
	const OPTION_LOGO_LIGHT = 'compro_site_logo_light';

	/**
	 * Option key for the dark-mode logo (attachment ID).
	 *
	 * @var string
	 */
	const OPTION_LOGO_DARK = 'compro_site_logo_dark';

	/**
	 * Option key for the number of items loaded per page.
	 *
	 * @var string
	 */
	const OPTION_CONTENT_PER_PAGE = 'compro_content_per_page';

	/**
	 * Default items per page.
	 *
	 * @var int
	 */
	const DEFAULT_CONTENT_PER_PAGE = 10;

	/**
	 * Minimum allowed items per page.
	 *
	 * @var int
	 */
	const MIN_CONTENT_PER_PAGE = 2;

	/**
	 * Maximum allowed items per page.
	 *
	 * @var int
	 */
	const MAX_CONTENT_PER_PAGE = 100;

	/**
	 * Option key for the maximum upload size, in kilobytes.
	 *
	 * @var string
	 */
	const OPTION_MAX_FILE_SIZE = 'compro_max_file_size_kb';

	/**
	 * Option key for the maximum number of files per upload.
	 *
	 * @var string
	 */
	const OPTION_MAX_FILES = 'compro_max_files';

	/**
	 * Default number of files per upload.
	 *
	 * @var int
	 */
	const DEFAULT_MAX_FILES = 8;

	/**
	 * Maximum number of files per upload an admin may set.
	 *
	 * @var int
	 */
	const FILES_HARD_LIMIT = 20;

	/**
	 * REST route for reading and writing the general settings.
	 *
	 * @var string
	 */
	const REST_ROUTE = '/general';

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
	 * Resolve a logo option to an id/url pair.
	 *
	 * @param string $option Option key holding the attachment ID.
	 * @return array{id: int, url: string}
	 */
	public static function get_logo( string $option ): array {
		$id  = absint( get_option( $option, 0 ) );
		$url = $id ? (string) wp_get_attachment_url( $id ) : '';

		return array(
			'id'  => $id,
			'url' => $url ? $url : '',
		);
	}

	/**
	 * Current items-per-page value, clamped to the allowed range.
	 *
	 * @return int
	 */
	public static function get_content_per_page(): int {
		$value = (int) get_option( self::OPTION_CONTENT_PER_PAGE, self::DEFAULT_CONTENT_PER_PAGE );
		return max( self::MIN_CONTENT_PER_PAGE, min( self::MAX_CONTENT_PER_PAGE, $value ) );
	}

	/**
	 * Server-imposed maximum upload size, in whole kilobytes.
	 *
	 * @return int
	 */
	public static function server_max_kb(): int {
		return max( 1, (int) floor( wp_max_upload_size() / 1024 ) );
	}

	/**
	 * Configured maximum upload size in kilobytes, clamped to the server limit.
	 *
	 * @return int
	 */
	public static function get_max_file_size_kb(): int {
		$server = self::server_max_kb();
		$value  = (int) get_option( self::OPTION_MAX_FILE_SIZE, $server );
		return max( 1, min( $server, $value ) );
	}

	/**
	 * Configured maximum upload size in bytes, never above the server limit.
	 *
	 * @return int
	 */
	public static function get_max_file_size_bytes(): int {
		return (int) min( self::get_max_file_size_kb() * 1024, wp_max_upload_size() );
	}

	/**
	 * Configured number of files per upload, clamped to the allowed range.
	 *
	 * @return int
	 */
	public static function get_max_files(): int {
		$value = (int) get_option( self::OPTION_MAX_FILES, self::DEFAULT_MAX_FILES );
		return max( 1, min( self::FILES_HARD_LIMIT, $value ) );
	}

	/**
	 * Add the "General" page under the TrueCommunity menu.
	 *
	 * @return void
	 */
	public function register_admin_page(): void {
		$this->page_hook = (string) add_submenu_page(
			self::PARENT_SLUG,
			__( 'General', 'truecommunity' ),
			__( 'General', 'truecommunity' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Register the REST endpoints for reading and updating general settings.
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
	 * REST GET /general — return the current logos and items-per-page.
	 *
	 * @return WP_REST_Response
	 */
	public function rest_get_settings(): WP_REST_Response {
		return new WP_REST_Response( $this->build_payload(), 200 );
	}

	/**
	 * REST POST /general — persist the logo selections and items-per-page.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function rest_update_settings( WP_REST_Request $request ): WP_REST_Response {
		$logo_light = absint( $request->get_param( 'logo_light_id' ) );
		$logo_dark  = absint( $request->get_param( 'logo_dark_id' ) );
		$per_page   = (int) $request->get_param( 'content_per_page' );
		$per_page   = max( self::MIN_CONTENT_PER_PAGE, min( self::MAX_CONTENT_PER_PAGE, $per_page ) );

		$max_size  = max( 1, min( self::server_max_kb(), (int) $request->get_param( 'max_file_size_kb' ) ) );
		$max_files = max( 1, min( self::FILES_HARD_LIMIT, (int) $request->get_param( 'max_files' ) ) );

		update_option( self::OPTION_LOGO_LIGHT, $logo_light );
		update_option( self::OPTION_LOGO_DARK, $logo_dark );
		update_option( self::OPTION_CONTENT_PER_PAGE, $per_page );
		update_option( self::OPTION_MAX_FILE_SIZE, $max_size );
		update_option( self::OPTION_MAX_FILES, $max_files );

		return new WP_REST_Response( $this->build_payload(), 200 );
	}

	/**
	 * Build the settings payload returned by the REST endpoints.
	 *
	 * @return array
	 */
	private function build_payload(): array {
		return array(
			'logo_light'       => self::get_logo( self::OPTION_LOGO_LIGHT ),
			'logo_dark'        => self::get_logo( self::OPTION_LOGO_DARK ),
			'content_per_page' => self::get_content_per_page(),
			'max_file_size_kb' => self::get_max_file_size_kb(),
			'server_max_kb'    => self::server_max_kb(),
			'max_files'        => self::get_max_files(),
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
			'var comproGeneralData = ' . wp_json_encode(
				array(
					'filesUrl' => rest_url( COMPRO_REST_NAMESPACE . '/files' ),
					'saveUrl'  => rest_url( COMPRO_REST_NAMESPACE . self::REST_ROUTE ),
					'nonce'    => wp_create_nonce( 'wp_rest' ),
					'i18n'     => array(
						'saved'    => __( 'Settings saved successfully.', 'truecommunity' ),
						'error'    => __( 'Something went wrong. Please try again.', 'truecommunity' ),
						'uploading' => __( 'Uploading…', 'truecommunity' ),
					),
				)
			) . ';',
			'before'
		);

		wp_enqueue_style( 'compro-settings-general', COMPRO_DIR_URL . '/assets/css/admin/settings-general.css', array(), COMPRO_VERSION );
		wp_enqueue_script( 'compro-settings-general', COMPRO_DIR_URL . '/assets/js/admin/settings-general.js', array( 'wp-api-fetch', 'jquery' ), COMPRO_VERSION, true );
	}


	/**
	 * Render a single logo upload field.
	 *
	 * @param string $target Field key ('light' or 'dark').
	 * @param string $label  Field label.
	 * @param string $hint   Recommended-size hint.
	 * @param array  $logo   Current logo id/url pair.
	 * @return void
	 */
	private function render_logo_field( string $target, string $label, string $hint, array $logo ): void {
		$has_logo = ! empty( $logo['url'] );
		$field_id = 'compro-logo-' . $target;
		?>
		<div class="compro-settings__row">
			<div class="compro-settings__label">
				<label for="<?php echo esc_attr( $field_id ); ?>-file"><?php echo esc_html( $label ); ?></label>
				<p class="description"><?php echo esc_html( $hint ); ?></p>
			</div>

			<div class="compro-settings__control">
				<div class="compro-logo">
					<div id="<?php echo esc_attr( $field_id ); ?>-box"
					     class="compro-logo__bar compro-logo__bar--<?php echo esc_attr( $target ); ?>"
					     style="display:<?php echo $has_logo ? 'flex' : 'none'; ?>;">
						<img id="<?php echo esc_attr( $field_id ); ?>-preview"
						     src="<?php echo esc_url( $logo['url'] ); ?>"
						     alt="" />
					</div>

					<input type="hidden"
					       id="<?php echo esc_attr( $field_id ); ?>-id"
					       value="<?php echo esc_attr( (string) $logo['id'] ); ?>" />

					<div class="compro-logo__actions">
						<input type="file"
						       id="<?php echo esc_attr( $field_id ); ?>-file"
						       class="compro-logo-file"
						       data-target="<?php echo esc_attr( $target ); ?>"
						       accept="image/*"
						       hidden />
						<label for="<?php echo esc_attr( $field_id ); ?>-file" class="button">
							<?php esc_html_e( 'Upload Image', 'truecommunity' ); ?>
						</label>
						<button type="button"
						        class="button-link compro-logo-remove"
						        data-target="<?php echo esc_attr( $target ); ?>"
						        style="display:<?php echo $has_logo ? 'inline-block' : 'none'; ?>;">
							<?php esc_html_e( 'Remove', 'truecommunity' ); ?>
						</button>
						<span class="compro-logo-status" data-target="<?php echo esc_attr( $target ); ?>"></span>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the General settings page (card layout).
	 *
	 * @return void
	 */
	public function render_page(): void {
		$logo_light = self::get_logo( self::OPTION_LOGO_LIGHT );
		$logo_dark  = self::get_logo( self::OPTION_LOGO_DARK );
		$per_page   = self::get_content_per_page();
		$max_size   = self::get_max_file_size_kb();
		$server_max = self::server_max_kb();
		$max_files  = self::get_max_files();

		?>
		<div class="wrap compro-settings">
			<h1><?php esc_html_e( 'General', 'truecommunity' ); ?></h1>

			<form id="compro-general-form" class="compro-settings__card">
				<div class="compro-settings__header">
					<h2><?php esc_html_e( 'Community Branding', 'truecommunity' ); ?></h2>
					<p><?php esc_html_e( 'Manage your community logos, content display, and upload limits.', 'truecommunity' ); ?></p>
				</div>

				<div id="compro-general-notice" class="compro-settings__notice"></div>

				<div class="compro-settings__body">
					<?php
					$this->render_logo_field(
						'light',
						__( 'Brand Logo — Light Background', 'truecommunity' ),
						__( 'Shown at the top-left of the community top bar, about 32px tall. For a crisp fit, use a wide 4:1 logo — recommended 480 × 120 px, transparent PNG or SVG.', 'truecommunity' ),
						$logo_light
					);

					$this->render_logo_field(
						'dark',
						__( 'Brand Logo — Dark Mode', 'truecommunity' ),
						__( 'Replaces the top bar logo while dark mode is active, about 32px tall. Use a light-colored, wide 4:1 logo — recommended 480 × 120 px, transparent PNG or SVG.', 'truecommunity' ),
						$logo_dark
					);
					?>

					<div class="compro-settings__row">
						<div class="compro-settings__label">
							<label for="compro-content-per-page"><?php esc_html_e( 'Items Shown Per Page', 'truecommunity' ); ?></label>
							<p class="description">
								<?php
								printf(
									/* translators: 1: minimum value, 2: maximum value. */
									esc_html__( 'How many items load per page. Allowed range: %1$d–%2$d.', 'truecommunity' ),
									(int) self::MIN_CONTENT_PER_PAGE,
									(int) self::MAX_CONTENT_PER_PAGE
								);
								?>
							</p>
						</div>
						<div class="compro-settings__control">
							<input type="number"
							       id="compro-content-per-page"
							       class="small-text"
							       min="<?php echo esc_attr( (string) self::MIN_CONTENT_PER_PAGE ); ?>"
							       max="<?php echo esc_attr( (string) self::MAX_CONTENT_PER_PAGE ); ?>"
							       step="1"
							       value="<?php echo esc_attr( (string) $per_page ); ?>" />
						</div>
					</div>

					<div class="compro-settings__row">
						<div class="compro-settings__label">
							<label for="compro-max-file-size"><?php esc_html_e( 'Maximum Upload Size', 'truecommunity' ); ?></label>
							<p class="description">
								<?php
								printf(
									/* translators: %d: server maximum upload size in kilobytes. */
									esc_html__( 'Largest size allowed per file, in KB. The maximum is your server upload limit (wp_max_upload_size), currently %d KB — higher values are automatically capped to this.', 'truecommunity' ),
									(int) $server_max
								);
								?>
							</p>
						</div>
						<div class="compro-settings__control">
							<input type="number"
							       id="compro-max-file-size"
							       class="small-text"
							       min="1"
							       max="<?php echo esc_attr( (string) $server_max ); ?>"
							       step="1"
							       value="<?php echo esc_attr( (string) $max_size ); ?>" />
							<span class="compro-settings__suffix"><?php esc_html_e( 'KB', 'truecommunity' ); ?></span>
						</div>
					</div>

					<div class="compro-settings__row">
						<div class="compro-settings__label">
							<label for="compro-max-files"><?php esc_html_e( 'Maximum Files Per Upload', 'truecommunity' ); ?></label>
							<p class="description">
								<?php
								printf(
									/* translators: %d: hard limit on files per upload. */
									esc_html__( 'How many files a member can attach at once. Allowed range: 1–%d.', 'truecommunity' ),
									(int) self::FILES_HARD_LIMIT
								);
								?>
							</p>
						</div>
						<div class="compro-settings__control">
							<input type="number"
							       id="compro-max-files"
							       class="small-text"
							       min="1"
							       max="<?php echo esc_attr( (string) self::FILES_HARD_LIMIT ); ?>"
							       step="1"
							       value="<?php echo esc_attr( (string) $max_files ); ?>" />
						</div>
					</div>
				</div>

				<div class="compro-settings__footer">
					<button type="submit" id="compro-general-save" class="button button-primary button-large">
						<?php esc_html_e( 'Save Changes', 'truecommunity' ); ?>
					</button>
				</div>
			</form>
		</div>
		<?php
	}

}
