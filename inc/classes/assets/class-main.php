<?php
/**
 * Main assets handler.
 *
 * @package Compro
 */

namespace Compro\Classes\Assets;

use Compro\Traits\Singleton;
use Compro\Classes\User_Profile;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Main.
 * Handles main script and style enqueuing.
 */
class Main {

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
	 * Register WordPress hooks for main assets.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_main_script' ) );
		add_action( 'enqueue_block_assets', array( $this, 'enqueue_gutenberg_styles' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST API routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// Intentionally public: the app must bootstrap before the login screen can
		// render. The payload is public site configuration, and `currentUser` is
		// built from wp_get_current_user(), so a request only ever sees its own
		// account — logged-out callers get null. Every other route in this
		// namespace is members-only (see Authenticators::require_login_for_community_routes).
		register_rest_route(
			COMPRO_REST_NAMESPACE,
			'/app-init',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_app_init' ),
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * REST API callback: returns app initialization data.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response
	 */
	public function get_app_init( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->get_localize_data(), 200 );
	}

	/**
	 * Enqueue main.js script.
	 *
	 * @return void
	 */
	public function enqueue_main_script(): void {
		// The app only mounts on community pages, so load nothing elsewhere.
		$community = get_query_var( COMPRO_COMMUNITY_QUERY_VAR );
		if ( empty( $community ) ) {
			return;
		}

		$asset_file = COMPRO_DIR_PATH . 'build/main.asset.php';

		if ( file_exists( $asset_file ) ) {
			$asset = require $asset_file;
			$dependencies = isset( $asset['dependencies'] ) ? $asset['dependencies'] : array();
			$version      = isset( $asset['version'] ) ? $asset['version'] : filemtime( COMPRO_DIR_PATH . 'build/main.js' );

			// Enqueue WP Heartbeat for realtime messaging.
			wp_enqueue_script( 'heartbeat' );
			if ( ! in_array( 'heartbeat', $dependencies, true ) ) {
				$dependencies[] = 'heartbeat';
			}

			wp_enqueue_script(
				'compro-main',
				COMPRO_DIR_URL . '/build/main.js',
				$dependencies,
				$version,
				true
			);

			// Localize script with data
			$this->localize_main_script();
		}

		// Prevent the WordPress emoji script from mangling rich-text editors.
		$this->disable_wp_emoji();

		// Enqueue main style (includes members and stories)
		$main_style_path = COMPRO_DIR_PATH . 'build/main-style.css';
		if ( file_exists( $main_style_path ) ) {
			wp_enqueue_style(
				'compro-main-style',
				COMPRO_DIR_URL . '/build/main-style.css',
				array(),
				filemtime( $main_style_path )
			);
		}

		// Load WordPress Media Library modal on the frontend.
		// Required for Image / Video / Audio / File blocks to show
		// "Upload" and "Media Library" buttons.
		wp_enqueue_media();
	}

	/**
	 * Localize main script with current user data.
	 *
	 * @return void
	 */
	public function localize_main_script(): void {
		wp_localize_script( 'compro-main', 'comproMainData', $this->get_localize_data() );
	}

	/**
	 * Build and return the app initialization data array.
	 * Used by both wp_localize_script and the REST API endpoint.
	 *
	 * @return array
	 */
	public function get_localize_data(): array {
		$current_user = wp_get_current_user();
		$is_logged_in = $current_user->ID > 0;
		$user_info    = null;

		// Nonces only mean anything for a logged-in session, so a logged-out
		// caller never receives one.
		$ajax_nonce = $is_logged_in ? wp_create_nonce( 'compro-main' ) : '';
		$rest_nonce = $is_logged_in ? wp_create_nonce( 'wp_rest' ) : '';

		if ( $is_logged_in ) {
			$avatar_urls = array(
				'24'  => get_avatar_url( $current_user->ID, array( 'size' => 24 ) ),
				'48'  => get_avatar_url( $current_user->ID, array( 'size' => 48 ) ),
				'96'  => get_avatar_url( $current_user->ID, array( 'size' => 96 ) ),
				'192' => get_avatar_url( $current_user->ID, array( 'size' => 192 ) ),
			);

			$compro_user_name = User_Profile::get_instance()->user_id_to_username( $current_user->ID );

			$user_info = array(
				'id'           => $current_user->ID,
				'name'         => $current_user->display_name,
				'displayName'  => $current_user->display_name,
				'firstName'    => $current_user->first_name,
				'lastName'     => $current_user->last_name,
				'comproUserName' => $compro_user_name,
				'email'        => $current_user->user_email,
				'avatarUrls'   => $avatar_urls,
				'isAdmin'      => current_user_can( 'manage_options' ),
				'darkMode'     => User_Profile::get_instance()->is_dark_mode( $current_user->ID ),
			);
		}

		// Match the depth the comment endpoint enforces.
		$comment_depth            = (int) get_option( 'thread_comments_depth', 3 );
		$allowed_image_extensions = compro_get_allowed_image_extensions();
		$allowed_file_extensions  = compro_get_allowed_file_extensions();

		$parsed_path = wp_parse_url( get_site_url(), PHP_URL_PATH );
		$site_path   = ( $parsed_path && $parsed_path !== '/' ) ? rtrim( $parsed_path, '/' ) : '';

		$data = array(
			'nonce'                  => $ajax_nonce,
			'restNonce'              => $rest_nonce,
			'currentUser'            => $user_info,
			'ajaxUrl'                => admin_url( 'admin-ajax.php' ),
			'restUrl'                => rest_url() . COMPRO_REST_NAMESPACE,
			'restRoot'               => rest_url(),
			'restNamespace'          => COMPRO_REST_NAMESPACE,
			'maxFileSize'            => \Compro\Classes\Settings\General::get_max_file_size_bytes(),
			'maxFiles'               => \Compro\Classes\Settings\General::get_max_files(),
			'commentDepth'           => (int) $comment_depth,
			'allowedImageExtensions' => $allowed_image_extensions,
			'acceptImageAttributes'  => implode( ',', $allowed_image_extensions ),
			'allowedFileExtensions'  => $allowed_file_extensions,
			'acceptFileAttributes'   => implode( ',', $allowed_file_extensions ),
			'siteUrl'                => home_url(),
			'sitePath'               => $site_path,
			'logoutUrl'              => wp_logout_url( home_url() ),
			'communitySlug'          => \Compro\Classes\Settings\Configuration::get_community_slug(),
			'postsPerPage'           => \Compro\Classes\Settings\General::get_content_per_page(),
			// Shortest story search word; the feed asks for more before sending the search.
			'searchMinLength'        => \Compro\Classes\Stories::get_instance()->search_index_min_length(),
			// Members follow the "Items Shown Per Page" setting, like the feed.
			'membersPerPage'         => \Compro\Classes\Settings\General::get_content_per_page(),
			// Groups and group/course member lists follow the "Items Shown Per Page" setting too.
			'groupsPerPage'          => \Compro\Classes\Settings\General::get_content_per_page(),
			// Lesson-view outline: sections per page, and lessons per page inside
			// an opened section. Both extend with a Load More button.
			'sidebarSectionsPerPage' => defined( 'COMPRO_SIDEBAR_SECTIONS_PER_PAGE' ) ? \COMPRO_SIDEBAR_SECTIONS_PER_PAGE : 20,
			'sidebarLessonsPerPage'  => defined( 'COMPRO_SIDEBAR_LESSONS_PER_PAGE' ) ? \COMPRO_SIDEBAR_LESSONS_PER_PAGE : 20,
			'pagination'             => 'loadmoreBtn',
			// Comments follow the "Items Shown Per Page" setting, like the feed.
			'commentsPerPage'        => \Compro\Classes\Settings\General::get_content_per_page(),
			'reactionsPerPage'       => defined( 'COMPRO_STORIES_REACTIONS_PER_PAGE' ) ? \COMPRO_STORIES_REACTIONS_PER_PAGE : 2,
			'likersPerPage'          => defined( 'COMPRO_STORIES_LIKERS_PER_PAGE' ) ? \COMPRO_STORIES_LIKERS_PER_PAGE : 2,
			'editorRestNamespace'    => 'wp/v2',
			'lessonEditorBase'       => admin_url( 'edit.php' ),
			'communityName'          => defined( 'COMPRO_COMMUNITY_NAME' ) ? COMPRO_COMMUNITY_NAME : '',
			'communityLogos'         => array(
				'light' => \Compro\Classes\Settings\General::get_logo( \Compro\Classes\Settings\General::OPTION_LOGO_LIGHT )['url'],
				'dark'  => \Compro\Classes\Settings\General::get_logo( \Compro\Classes\Settings\General::OPTION_LOGO_DARK )['url'],
			),
			'communityHome'          => home_url( COMPRO_COMMUNITY_SLUG ),
			'modules'                => \Compro\Classes\Settings\Modules::get_modules(),
		);

		/**
		 * Filter the data localized to the community app before it mounts.
		 *
		 * @param array $data Localized app data.
		 */
		return (array) apply_filters( 'compro_main_data', $data );
	}

	/**
	 * Enqueue ALL Gutenberg editor CSS on the frontend community pages.
	 *
	 * WordPress normally loads these only in wp-admin. For our standalone
	 * block editor on the frontend we need every one of them:
	 *
	 *  1. wp-components          – Button, Modal, Popover, DropdownMenu …
	 *  2. wp-block-editor        – BlockList, WritingFlow, Inserter, ListVew …
	 *  3. wp-block-library       – frontend block styles (paragraph, heading …)
	 *  4. wp-block-library-theme – theme-level block overrides
	 *  5. block-library/editor   – editor-only block styles (placeholders etc.)
	 *  6. wp-editor              – EditorProvider chrome
	 *  7. wp-edit-post           – post-editor sidebar / header
	 *  8. wp-format-library      – inline format toolbar (bold, italic, link …)
	 *  9. wp-list-reusable-blocks – reusable-block list styles
	 *
	 * Strategy: try the registered handle first; if WordPress didn't register
	 * it on the frontend, load the CSS file from wp-includes/css/dist/ directly.
	 *
	 * @return void
	 */
	public function enqueue_gutenberg_styles(): void {
		$community = get_query_var( COMPRO_COMMUNITY_QUERY_VAR );

		// Only enqueue on community pages.
		if ( empty( $community ) ) {
			return;
		}

		$wp_version = get_bloginfo( 'version' );

		/*
		 * Map of: handle ⇒ relative path inside wp-includes/css/dist/
		 * If the handle is already registered we just enqueue it.
		 * Otherwise we register + enqueue from the filesystem.
		 */
		$editor_styles = array(
			'wp-components'            => 'components/style.min.css',
			'wp-block-editor'          => 'block-editor/style.min.css',
			'wp-block-library'         => 'block-library/style.min.css',
			'wp-block-library-theme'   => 'block-library/theme.min.css',
			'wp-editor'                => 'editor/style.min.css',
			'wp-edit-post'             => 'edit-post/style.min.css',
			'wp-format-library'        => 'format-library/style.min.css',
			'wp-list-reusable-blocks'  => 'list-reusable-blocks/style.min.css',
		);

		foreach ( $editor_styles as $handle => $relative_path ) {
			// Already registered by core – just enqueue.
			if ( wp_style_is( $handle, 'registered' ) ) {
				wp_enqueue_style( $handle );
				continue;
			}

			// Not registered – load from filesystem.
			$abs_path = ABSPATH . WPINC . '/css/dist/' . $relative_path;
			if ( file_exists( $abs_path ) ) {
				wp_enqueue_style(
					$handle,
					includes_url( 'css/dist/' . $relative_path ),
					array(),
					$wp_version
				);
			}
		}

		// Block-library EDITOR css (editor-only block styles, separate file).
		$block_lib_editor = ABSPATH . WPINC . '/css/dist/block-library/editor.min.css';
		if ( file_exists( $block_lib_editor ) ) {
			wp_enqueue_style(
				'compro-block-library-editor',
				includes_url( 'css/dist/block-library/editor.min.css' ),
				array( 'wp-block-library' ),
				$wp_version
			);
		}
	}

	/**
	 * Disable the WordPress core emoji script on community frontend pages.
	 *
	 * The core emoji script (twemoji) rewrites native unicode emoji into
	 * <img class="emoji"> tags via a MutationObserver. Inside the TipTap /
	 * ProseMirror editors used across the community (posts, comments, messages)
	 * those images are not part of the schema, so ProseMirror discards them on
	 * reparse — which silently wipes an emoji inserted into an otherwise empty
	 * editor. The community has its own emoji picker and modern browsers render
	 * native emoji fine, so the core script is unnecessary here.
	 *
	 * Runs during wp_enqueue_scripts (wp_head priority 1), before
	 * print_emoji_detection_script fires at wp_head priority 7.
	 *
	 * @return void
	 */
	public function disable_wp_emoji(): void {
		remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
		remove_action( 'wp_print_styles', 'print_emoji_styles' );
		remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
		remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );

		// Prevent TinyMCE from loading the emoji plugin.
		add_filter( 'tiny_mce_plugins', array( $this, 'remove_tinymce_emoji_plugin' ) );
	}

	/**
	 * Remove the wpemoji plugin from the TinyMCE plugin list.
	 *
	 * @param array $plugins Registered TinyMCE plugins.
	 * @return array Filtered plugin list.
	 */
	public function remove_tinymce_emoji_plugin( $plugins ) {
		if ( is_array( $plugins ) ) {
			return array_diff( $plugins, array( 'wpemoji' ) );
		}
		return array();
	}
}

