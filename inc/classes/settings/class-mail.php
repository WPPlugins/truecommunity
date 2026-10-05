<?php
/**
 * Mail settings page.
 *
 * "Mail" submenu under the TrueCommunity menu where an admin configures the
 * sender identity (from / reply-to), branding (logo, accent colour, footer)
 * and per-type email toggles used by the plugin's notification emails. The
 * values are stored in a single option and read back through get_settings(),
 * mirroring the approach FluentCommunity uses for its email notifications.
 * All reads and writes happen over the REST API.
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
 * Class Mail.
 */
class Mail {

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
	const PAGE_SLUG = 'compro-mail';

	/**
	 * Option key that stores the whole settings array.
	 *
	 * @var string
	 */
	const OPTION_NAME = 'compro_email_settings';

	/**
	 * REST route for reading and writing the settings.
	 *
	 * @var string
	 */
	const REST_ROUTE = '/mail-settings';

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
	 * Default settings values.
	 *
	 * @return array<string, string>
	 */
	public static function get_defaults(): array {
		return array(
			'send_from_name'  => '',
			'send_from_email' => '',
			'reply_to_name'   => '',
			'reply_to_email'  => '',
			'logo'            => '',
			'accent_color'    => '#6d28d9',
			'footer_text'     => __( 'You are receiving this email because you are a member of {{community_name}}.', 'truecommunity' ),

			// Per-type notification email toggles. All default to "yes" (on).
			'mention_mail'         => 'yes',
			'comment_mail'         => 'yes',
			'comment_reply_mail'   => 'yes',

			'group_invite_mail'    => 'yes',
			'group_request_mail'   => 'yes',
			'group_accepted_mail'  => 'yes',
			'group_role_mail'      => 'yes',

			'course_invite_mail'   => 'yes',
			'course_request_mail'  => 'yes',
			'course_accepted_mail' => 'yes',
			'course_role_mail'     => 'yes',
			'course_enrolled_mail' => 'yes',
		);
	}

	/**
	 * The list of per-type notification email toggle keys.
	 *
	 * @return string[]
	 */
	public static function toggle_keys(): array {
		return array(
			'mention_mail',
			'comment_mail',
			'comment_reply_mail',
			'group_invite_mail',
			'group_request_mail',
			'group_accepted_mail',
			'group_role_mail',
			'course_invite_mail',
			'course_request_mail',
			'course_accepted_mail',
			'course_role_mail',
			'course_enrolled_mail',
		);
	}

	/**
	 * Merged settings (stored values on top of defaults).
	 *
	 * @return array<string, string>
	 */
	public static function get_settings(): array {
		$stored = get_option( self::OPTION_NAME, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return wp_parse_args( $stored, self::get_defaults() );
	}

	/**
	 * Whether a given email type toggle is turned on.
	 *
	 * @param string $key Toggle key (e.g. 'mention_mail').
	 * @return bool
	 */
	public static function is_enabled( string $key ): bool {
		$settings = self::get_settings();
		return isset( $settings[ $key ] ) && 'yes' === $settings[ $key ];
	}

	/**
	 * Add the "Mail" page under the TrueCommunity menu.
	 *
	 * @return void
	 */
	public function register_admin_page(): void {
		$this->page_hook = (string) add_submenu_page(
			self::PARENT_SLUG,
			__( 'TrueCommunity Mail', 'truecommunity' ),
			__( 'Mail', 'truecommunity' ),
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
	 * REST GET — return the current settings.
	 *
	 * @return WP_REST_Response
	 */
	public function rest_get_settings(): WP_REST_Response {
		return new WP_REST_Response( self::get_settings(), 200 );
	}

	/**
	 * REST POST — persist the settings.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function rest_update_settings( WP_REST_Request $request ): WP_REST_Response {
		$defaults = self::get_defaults();

		$clean = array(
			'send_from_name'  => sanitize_text_field( (string) $request->get_param( 'send_from_name' ) ),
			'send_from_email' => sanitize_email( (string) $request->get_param( 'send_from_email' ) ),
			'reply_to_name'   => sanitize_text_field( (string) $request->get_param( 'reply_to_name' ) ),
			'reply_to_email'  => sanitize_email( (string) $request->get_param( 'reply_to_email' ) ),
			'logo'            => esc_url_raw( (string) $request->get_param( 'logo' ) ),
			'accent_color'    => $this->sanitize_hex_color( (string) $request->get_param( 'accent_color' ), $defaults['accent_color'] ),
			'footer_text'     => wp_kses_post( (string) $request->get_param( 'footer_text' ) ),
		);

		// Per-type notification email toggles (checkbox => 'yes' / 'no').
		foreach ( self::toggle_keys() as $toggle ) {
			$clean[ $toggle ] = $request->get_param( $toggle ) ? 'yes' : 'no';
		}

		update_option( self::OPTION_NAME, $clean );

		return new WP_REST_Response( self::get_settings(), 200 );
	}

	/**
	 * Validate a hex colour, falling back to a default when invalid.
	 *
	 * @param string $color    Candidate colour.
	 * @param string $fallback Fallback colour.
	 * @return string
	 */
	private function sanitize_hex_color( string $color, string $fallback ): string {
		$color = sanitize_text_field( $color );
		return preg_match( '/^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$/', $color ) ? $color : $fallback;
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
		wp_enqueue_media();

		wp_add_inline_script(
			'wp-api-fetch',
			'var comproMailSettingsData = ' . wp_json_encode(
				array(
					'saveUrl' => rest_url( COMPRO_REST_NAMESPACE . self::REST_ROUTE ),
					'nonce'   => wp_create_nonce( 'wp_rest' ),
					'i18n'    => array(
						'saved'      => __( 'Mail settings saved successfully.', 'truecommunity' ),
						'error'      => __( 'Something went wrong. Please try again.', 'truecommunity' ),
						'mediaTitle' => __( 'Select or upload a logo', 'truecommunity' ),
						'mediaBtn'   => __( 'Use this logo', 'truecommunity' ),
					),
				)
			) . ';',
			'before'
		);

		wp_enqueue_script( 'compro-settings-mail', COMPRO_DIR_URL . '/assets/js/admin/settings-mail.js', array( 'wp-api-fetch', 'jquery' ), COMPRO_VERSION, true );
	}


	/**
	 * Render the Mail settings page.
	 *
	 * @return void
	 */
	public function render_page(): void {
		$settings = self::get_settings();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'TrueCommunity Mail', 'truecommunity' ); ?></h1>

			<div class="card" style="max-width:680px; margin-top:20px; padding:24px 28px;">
				<p class="description" style="margin-bottom:20px;">
					<?php esc_html_e( 'Configure the sender identity, branding and notifications used by community emails.', 'truecommunity' ); ?>
				</p>

				<form id="compro-mail-form">
					<div id="compro-mail-notice"></div>

					<h2 style="font-size:15px; margin:6px 0 14px;"><?php esc_html_e( 'Sender', 'truecommunity' ); ?></h2>

					<div style="display:flex; gap:16px; margin-bottom:18px; flex-wrap:wrap;">
						<div style="flex:1; min-width:220px;">
							<label for="compro-mail-from-name" style="display:block; font-weight:600; margin-bottom:6px;">
								<?php esc_html_e( 'From Name', 'truecommunity' ); ?>
							</label>
							<input type="text" id="compro-mail-from-name" class="regular-text" style="width:100%;"
							       value="<?php echo esc_attr( $settings['send_from_name'] ); ?>" />
						</div>
						<div style="flex:1; min-width:220px;">
							<label for="compro-mail-from-email" style="display:block; font-weight:600; margin-bottom:6px;">
								<?php esc_html_e( 'From Email', 'truecommunity' ); ?>
							</label>
							<input type="email" id="compro-mail-from-email" class="regular-text" style="width:100%;"
							       value="<?php echo esc_attr( $settings['send_from_email'] ); ?>" />
						</div>
					</div>

					<h2 style="font-size:15px; margin:6px 0 14px;"><?php esc_html_e( 'Reply-To', 'truecommunity' ); ?></h2>

					<div style="display:flex; gap:16px; margin-bottom:18px; flex-wrap:wrap;">
						<div style="flex:1; min-width:220px;">
							<label for="compro-mail-reply-name" style="display:block; font-weight:600; margin-bottom:6px;">
								<?php esc_html_e( 'Reply-To Name', 'truecommunity' ); ?>
							</label>
							<input type="text" id="compro-mail-reply-name" class="regular-text" style="width:100%;"
							       value="<?php echo esc_attr( $settings['reply_to_name'] ); ?>" />
						</div>
						<div style="flex:1; min-width:220px;">
							<label for="compro-mail-reply-email" style="display:block; font-weight:600; margin-bottom:6px;">
								<?php esc_html_e( 'Reply-To Email', 'truecommunity' ); ?>
							</label>
							<input type="email" id="compro-mail-reply-email" class="regular-text" style="width:100%;"
							       value="<?php echo esc_attr( $settings['reply_to_email'] ); ?>" />
						</div>
					</div>

					<h2 style="font-size:15px; margin:6px 0 14px;"><?php esc_html_e( 'Branding', 'truecommunity' ); ?></h2>

					<div style="margin-bottom:18px;">
						<label style="display:block; font-weight:600; margin-bottom:6px;">
							<?php esc_html_e( 'Logo', 'truecommunity' ); ?>
						</label>

						<div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin-bottom:10px;">
							<input type="url" id="compro-mail-logo" class="regular-text" style="flex:1; min-width:260px;"
							       placeholder="https://example.com/logo.png"
							       value="<?php echo esc_attr( $settings['logo'] ); ?>" />
							<button type="button" class="button" id="compro-mail-logo-upload"
							        data-add="<?php esc_attr_e( 'Upload logo', 'truecommunity' ); ?>"
							        data-change="<?php esc_attr_e( 'Change logo', 'truecommunity' ); ?>">
								<?php esc_html_e( 'Upload logo', 'truecommunity' ); ?>
							</button>
							<button type="button" class="button-link" id="compro-mail-logo-remove"
							        style="color:#b32d2e;<?php echo '' === $settings['logo'] ? ' display:none;' : ''; ?>">
								<?php esc_html_e( 'Remove', 'truecommunity' ); ?>
							</button>
						</div>

						<div id="compro-mail-logo-preview" style="margin-bottom:10px; padding:12px; background:#f6f7f7; border:1px solid #dcdcde; border-radius:6px; display:inline-block;<?php echo '' === $settings['logo'] ? ' display:none;' : ''; ?>">
							<img src="<?php echo esc_url( $settings['logo'] ); ?>" alt="" style="max-height:60px; max-width:240px; display:block;" />
						</div>

						<p class="description">
							<?php esc_html_e( 'Upload/select an image or paste a logo URL. Shown at the top of every email; leave empty to hide.', 'truecommunity' ); ?>
							<?php esc_html_e( 'Recommended size: 200 × 50 px (displayed at max 50 px height). PNG with a transparent background works best.', 'truecommunity' ); ?>
						</p>
					</div>

					<div style="margin-bottom:18px;">
						<label for="compro-mail-accent" style="display:block; font-weight:600; margin-bottom:6px;">
							<?php esc_html_e( 'Accent Color', 'truecommunity' ); ?>
						</label>
						<div style="display:flex; align-items:center; gap:10px;">
							<input type="color" id="compro-mail-accent-picker"
							       value="<?php echo esc_attr( $settings['accent_color'] ); ?>"
							       style="width:42px; height:34px; padding:2px; border:1px solid #ccd0d4; border-radius:4px;" />
							<input type="text" id="compro-mail-accent" class="regular-text" style="max-width:140px;"
							       value="<?php echo esc_attr( $settings['accent_color'] ); ?>" />
						</div>
						<p class="description"><?php esc_html_e( 'Used for the email header band and buttons.', 'truecommunity' ); ?></p>
					</div>

					<div style="margin-bottom:22px;">
						<label for="compro-mail-footer" style="display:block; font-weight:600; margin-bottom:6px;">
							<?php esc_html_e( 'Footer Text', 'truecommunity' ); ?>
						</label>
						<textarea id="compro-mail-footer" class="large-text" rows="3" style="width:100%;"><?php echo esc_textarea( $settings['footer_text'] ); ?></textarea>
						<p class="description">
							<?php esc_html_e( 'Available placeholders:', 'truecommunity' ); ?>
							<code>{{community_name}}</code> <code>{{site_url}}</code>
						</p>
					</div>

					<h2 style="font-size:15px; margin:6px 0 6px;"><?php esc_html_e( 'Notification Emails', 'truecommunity' ); ?></h2>
					<p class="description" style="margin:0 0 16px;">
						<?php esc_html_e( 'Choose which notifications also send an email. High-frequency notifications (likes, reactions, poll votes, new stories) are in-app only and never emailed.', 'truecommunity' ); ?>
					</p>

					<?php
					$toggle_groups = array(
						__( 'Posts &amp; Comments', 'truecommunity' ) => array(
							'mention_mail'       => __( 'A member mentions you in a post or comment', 'truecommunity' ),
							'comment_mail'       => __( 'A member comments on your post', 'truecommunity' ),
							'comment_reply_mail' => __( 'A member replies to your comment', 'truecommunity' ),
						),
						__( 'Groups', 'truecommunity' ) => array(
							'group_invite_mail'   => __( 'You are invited to a group', 'truecommunity' ),
							'group_request_mail'  => __( 'A member requests to join your group', 'truecommunity' ),
							'group_accepted_mail' => __( 'Your group join request is accepted', 'truecommunity' ),
							'group_role_mail'     => __( 'Your role in a group changes', 'truecommunity' ),
						),
						__( 'Courses', 'truecommunity' ) => array(
							'course_invite_mail'   => __( 'You are invited to a course', 'truecommunity' ),
							'course_request_mail'  => __( 'A member requests to join your course', 'truecommunity' ),
							'course_accepted_mail' => __( 'Your course join request is accepted', 'truecommunity' ),
							'course_role_mail'     => __( 'Your role in a course changes', 'truecommunity' ),
							'course_enrolled_mail' => __( 'You are enrolled in a course', 'truecommunity' ),
						),
					);

					foreach ( $toggle_groups as $group_label => $toggles ) :
						?>
						<h3 style="font-size:13px; text-transform:uppercase; letter-spacing:0.4px; color:#646970; margin:16px 0 8px;">
							<?php echo wp_kses_post( $group_label ); ?>
						</h3>
						<div style="margin-bottom:8px;">
							<?php foreach ( $toggles as $key => $label ) : ?>
								<label style="display:flex; align-items:center; gap:8px; margin-bottom:8px;">
									<input type="checkbox" class="compro-mail-toggle" data-key="<?php echo esc_attr( $key ); ?>"
										<?php checked( 'yes', isset( $settings[ $key ] ) ? $settings[ $key ] : 'yes' ); ?> />
									<?php echo esc_html( $label ); ?>
								</label>
							<?php endforeach; ?>
						</div>
					<?php endforeach; ?>

					<button type="submit" id="compro-mail-save" class="button button-primary" style="margin-top:16px;">
						<?php esc_html_e( 'Save Changes', 'truecommunity' ); ?>
					</button>
				</form>
			</div>
		</div>
		<?php
	}
}
