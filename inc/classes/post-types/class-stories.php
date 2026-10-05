<?php
/**
 * Stories post type handler.
 *
 * @package Compro
 */

namespace Compro\Classes\Post_Types;

use Compro\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Stories.
 * Handles Stories custom post type registration.
 */
class Stories {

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
	 * Register WordPress hooks for post type.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'init', array( $this, 'register_stories_post_type' ) );
		add_filter( 'wp_editor_settings', array( $this, 'simplify_editor_settings' ), 10, 2 );
		add_filter( 'user_can_richedit', array( $this, 'disable_richedit_for_stories' ), 10, 1 );
		add_action( 'admin_enqueue_scripts', array( $this, 'customize_visibility_options_css' ) );
		add_action( 'post_submitbox_misc_actions', array( $this, 'add_custom_visibility_options' ) );
		add_action( 'save_post', array( $this, 'save_custom_visibility' ), 10, 2 );
	}

	/**
	 * Register 'compro-community' custom post type.
	 *
	 * @return void
	 */
	public function register_stories_post_type(): void {
		$labels = array(
			'name'                  => _x( 'Stories', 'Post Type General Name', 'truecommunity' ),
			'singular_name'         => _x( 'Stories', 'Post Type Singular Name', 'truecommunity' ),
			'menu_name'             => __( 'Stories', 'truecommunity' ),
			'name_admin_bar'        => __( 'Stories', 'truecommunity' ),
			'archives'              => __( 'Stories Archives', 'truecommunity' ),
			'attributes'            => __( 'Stories Attributes', 'truecommunity' ),
			'parent_item_colon'     => __( 'Parent Stories:', 'truecommunity' ),
			'all_items'             => __( 'All Stories', 'truecommunity' ),
			'add_new_item'          => __( 'Add New Stories', 'truecommunity' ),
			'add_new'               => __( 'Add New', 'truecommunity' ),
			'new_item'              => __( 'New Stories', 'truecommunity' ),
			'edit_item'             => __( 'Edit Stories', 'truecommunity' ),
			'update_item'           => __( 'Update Stories', 'truecommunity' ),
			'view_item'             => __( 'View Stories', 'truecommunity' ),
			'view_items'            => __( 'View Stories', 'truecommunity' ),
			'search_items'          => __( 'Search Stories', 'truecommunity' ),
			'not_found'             => __( 'Not found', 'truecommunity' ),
			'not_found_in_trash'    => __( 'Not found in Trash', 'truecommunity' ),
			'featured_image'        => __( 'Featured Image', 'truecommunity' ),
			'set_featured_image'    => __( 'Set featured image', 'truecommunity' ),
			'remove_featured_image' => __( 'Remove featured image', 'truecommunity' ),
			'use_featured_image'    => __( 'Use as featured image', 'truecommunity' ),
			'insert_into_item'      => __( 'Insert into Stories', 'truecommunity' ),
			'uploaded_to_this_item' => __( 'Uploaded to this Stories', 'truecommunity' ),
			'items_list'            => __( 'Stories list', 'truecommunity' ),
			'items_list_navigation' => __( 'Stories list navigation', 'truecommunity' ),
			'filter_items_list'     => __( 'Filter Stories list', 'truecommunity' ),
		);

		$args = array(
			'label'                 => __( 'Stories', 'truecommunity' ),
			'description'           => __( 'Stories post type', 'truecommunity' ),
			'labels'                => $labels,
			'supports'              => array( 'title', 'editor', 'comments' ),
			'taxonomies'            => array(),
			'hierarchical'          => false,
			'public'                => true,
			'show_ui'               => true,
			'show_in_menu'          => false,
			'menu_position'         => 5,
			'menu_icon'             => 'dashicons-groups',
			'show_in_admin_bar'     => true,
			'show_in_nav_menus'     => true,
			'can_export'            => true,
			'has_archive'           => true,
			'exclude_from_search'   => false,
			'publicly_queryable'    => true,
			'capability_type'       => 'post',
			'show_in_rest'          => false,
		);

		register_post_type( 'compro-stories', $args );
	}

	/**
	 * Simplify editor settings to plain textarea for Stories post type.
	 *
	 * @param array  $settings Editor settings.
	 * @param string $editor_id Editor ID.
	 * @return array Modified editor settings.
	 */
	public function simplify_editor_settings( array $settings, string $editor_id ): array {
		$current_post_type = $this->get_current_post_type();

		if ( 'compro-stories' === $current_post_type && 'content' === $editor_id ) {
			$settings['textarea_rows'] = 10;
			$settings['teeny']          = true;
			$settings['quicktags']      = false;
			$settings['media_buttons']  = false;
			$settings['tinymce']        = false;
		}

		return $settings;
	}

	/**
	 * Disable rich text editing for Stories post type.
	 *
	 * @param bool $can_richedit Whether rich editing is enabled.
	 * @return bool Modified value.
	 */
	public function disable_richedit_for_stories( bool $can_richedit ): bool {
		$current_post_type = $this->get_current_post_type();

		if ( 'compro-stories' === $current_post_type ) {
			return false;
		}

		return $can_richedit;
	}

	/**
	 * Get current post type.
	 *
	 * @return string|false Current post type or false.
	 */
	protected function get_current_post_type() {
		global $post, $post_type;

		if ( $post_type ) {
			return $post_type;
		}

		if ( isset( $_GET['post_type'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin screen detection.
			return sanitize_key( wp_unslash( $_GET['post_type'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin screen detection.
		}

		$screen = get_current_screen();
		if ( $screen && isset( $screen->post_type ) ) {
			return $screen->post_type;
		}

		if ( $post && isset( $post->post_type ) ) {
			return $post->post_type;
		}

		return false;
	}

	/**
	 * Enqueue CSS to hide default visibility options and style custom ones.
	 *
	 * @return void
	 */
	public function customize_visibility_options_css(): void {
		$current_post_type = $this->get_current_post_type();

		if ( 'compro-stories' !== $current_post_type ) {
			return;
		}

		wp_enqueue_style( 'compro-stories-visibility', COMPRO_DIR_URL . '/assets/css/admin/stories-visibility.css', array(), COMPRO_VERSION );
	}

	/**
	 * Add custom visibility options to publish meta box.
	 *
	 * @return void
	 */
	public function add_custom_visibility_options(): void {
		global $post;

		$current_post_type = $this->get_current_post_type();

		if ( 'compro-stories' !== $current_post_type ) {
			return;
		}

		$current_visibility = get_post_meta( $post->ID, '_compro_post_visibility', true );
		if ( empty( $current_visibility ) ) {
			$current_visibility = 'public';
		}

		// Get visibility labels from method
		$visibility_labels = $this->get_visibility_labels();

		// Get current label
		$current_label = $this->get_visibility_label( $current_visibility );

		// Output the HTML template
		$this->get_visibility_html_template( $current_visibility, $current_label, $visibility_labels );
		wp_enqueue_script( 'compro-stories-visibility', COMPRO_DIR_URL . '/assets/js/admin/stories-visibility.js', array( 'jquery' ), COMPRO_VERSION, true );
		wp_add_inline_script(
			'compro-stories-visibility',
			'var comproStoryVisibility = ' . wp_json_encode(
				array(
					'labels'  => $visibility_labels,
					'current' => $current_visibility,
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Get all visibility labels.
	 *
	 * @return array Visibility labels array.
	 */
	protected function get_visibility_labels(): array {
		return array(
			'public'   => __( 'Public', 'truecommunity' ),
			'only_me'  => __( 'Only me', 'truecommunity' ),
			'friends'  => __( 'Friends', 'truecommunity' ),
		);
	}

	/**
	 * Get visibility label by value.
	 *
	 * @param string $value Visibility value.
	 * @return string Visibility label.
	 */
	protected function get_visibility_label( string $value ): string {
		$labels = $this->get_visibility_labels();
		return isset( $labels[ $value ] ) ? $labels[ $value ] : $labels['public'];
	}

	/**
	 * Get allowed visibility values.
	 *
	 * @return array Allowed visibility values.
	 */
	protected function get_allowed_visibility_values(): array {
		return array_keys( $this->get_visibility_labels() );
	}

	/**
	 * Get visibility template data for wp.template.
	 *
	 * @param string $current_visibility Current visibility value.
	 * @return array Template data array.
	 */
	protected function get_visibility_template_data( string $current_visibility ): array {
		$visibility_labels = $this->get_visibility_labels();
		$current_label = $this->get_visibility_label( $current_visibility );

		// Generate visibility options array for template
		$visibility_options = array();
		foreach ( $visibility_labels as $key => $label ) {
			$visibility_options[] = array(
				'value'   => $key,
				'label'   => $label,
				'checked' => ( $current_visibility === $key ),
			);
		}

		return array(
			'currentLabel'      => $current_label,
			'visibilityOptions' => $visibility_options,
		);
	}

	/**
	 * Get visibility HTML template.
	 * Outputs HTML template with dynamic values rendered by PHP.
	 *
	 * @param string $current_visibility Current visibility value.
	 * @param string $current_label      Current visibility label.
	 * @param array  $visibility_labels  All visibility labels.
	 * @return void
	 */
	protected function get_visibility_html_template( string $current_visibility, string $current_label, array $visibility_labels ): void {
		?>
		<template id="tmpl-compro-custom-visibility">
			<div class="misc-pub-section compro-custom-visibility">
				<?php wp_nonce_field( 'compro_save_post_visibility', 'compro_post_visibility_nonce', false ); ?>
				<span class="dashicons dashicons-visibility compro-visibility-icon"></span>
				<span class="compro-visibility-label"><?php echo esc_html__( 'Visibility:', 'truecommunity' ); ?></span>
				<span class="compro-visibility-display"><?php echo esc_html( $current_label ); ?></span>
				<a href="#" class="edit-compro-visibility hide-if-no-js"><?php echo esc_html__( 'Edit', 'truecommunity' ); ?></a>
				<div id="compro-visibility-select" class="hide-if-js" style="display:none; margin-top:10px;">
					<?php
					foreach ( $visibility_labels as $key => $label ) {
						?>
						<label><input type="radio" name="compro_post_visibility" value="<?php echo esc_attr( $key ); ?>" <?php checked( $current_visibility, $key ); ?> /> <?php echo esc_html( $label ); ?></label>
						<?php
					}
					?>
					<p>
						<a href="#" class="save-compro-visibility hide-if-no-js button"><?php echo esc_html__( 'OK', 'truecommunity' ); ?></a>
						<a href="#" class="cancel-compro-visibility hide-if-no-js"><?php echo esc_html__( 'Cancel', 'truecommunity' ); ?></a>
					</p>
				</div>
			</div>
		</template>
		<?php
	}

	/**
	 * Save custom visibility value.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 * @return void
	 */
	public function save_custom_visibility( int $post_id, $post ): void {
		// Check autosave.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		// Check permissions.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// Check post type.
		if ( 'compro-stories' !== $post->post_type ) {
			return;
		}

		// Check if visibility is set.
		if ( ! isset( $_POST['compro_post_visibility'] ) ) {
			return;
		}

		// Verify nonce.
		if ( ! isset( $_POST['compro_post_visibility_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['compro_post_visibility_nonce'] ) ), 'compro_save_post_visibility' ) ) {
			return;
		}

		$visibility = sanitize_text_field( wp_unslash( $_POST['compro_post_visibility'] ) );
		$allowed_values = $this->get_allowed_visibility_values();

		if ( in_array( $visibility, $allowed_values, true ) ) {
			// Save custom visibility in post meta.
			update_post_meta( $post_id, '_compro_post_visibility', $visibility );
		}
	}
}

