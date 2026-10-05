<?php
/**
 * Clean Gutenberg block editor page for compro-lesson and compro-quiz posts.
 * Intercepts ?compro_block_editor=1&lesson_id=X (or &quiz_id=X) and renders a
 * minimal editor page.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Block_Editor.
 */
class Block_Editor {

	use Singleton;

	/**
	 * Post types editable through this minimal block editor.
	 *
	 * @var array
	 */
	private const EDITABLE_POST_TYPES = array( 'compro-lesson', 'compro-quiz' );

	protected function __construct() {
		add_action( 'init', array( $this, 'register' ), 2 );
	}

	/**
	 * Post types this minimal block editor may edit.
	 *
	 * Filterable so add-on plugins (e.g. topics) can register their own post type
	 * without duplicating the editor page.
	 *
	 * @return array
	 */
	private function editable_post_types(): array {
		return (array) apply_filters( 'compro_block_editor_post_types', self::EDITABLE_POST_TYPES );
	}

	public function register(): void {
		add_filter( 'map_meta_cap', array( $this, 'grant_course_admin_edit_cap' ), 10, 4 );
		foreach ( $this->editable_post_types() as $editable_post_type ) {
			add_filter( "rest_prepare_{$editable_post_type}", array( $this, 'add_publish_action_link' ), 10, 2 );
		}

		// Read-only editor page load (like core's post.php?action=edit); access is checked below.
		if ( empty( $_REQUEST['compro_block_editor'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page load.
			return;
		}

		// Accept either a lesson_id or a quiz_id. quiz_id takes precedence when present.
		$quiz_id   = absint( $_REQUEST['quiz_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page load.
		$lesson_id = absint( $_REQUEST['lesson_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page load.
		// Add-on plugins editing their own post type (e.g. topics) supply the id
		// through this filter when neither quiz_id nor lesson_id is present.
		$post_id   = absint( apply_filters( 'compro_block_editor_request_post_id', $quiz_id ?: $lesson_id ) );
		$lesson    = $post_id ? get_post( $post_id ) : null;

		if ( ! $lesson || ! in_array( $lesson->post_type, $this->editable_post_types(), true ) ) {
			wp_die( esc_html__( 'Invalid content.', 'truecommunity' ) );
		}

		if ( ! $this->current_user_can_edit_lesson( $lesson ) ) {
			wp_die( esc_html__( 'Sorry, you do not have access to edit this content.', 'truecommunity' ) );
		}

		// The editor loads through wp-admin/edit.php, whose menu access check
		// (user_can_access_admin_page in wp-admin/includes/menu.php) runs while
		// the admin menu is built — before admin_init, where render_and_exit is
		// hooked. That check requires the edit_posts capability. Course admins
		// who are otherwise subscribers lack it, so they are denied with
		// "Sorry, you are not allowed to access this page." before our renderer
		// runs. We have already verified lesson-edit access above, so grant
		// edit_posts for this request only; the request exits right after the
		// editor is rendered.
		add_filter( 'user_has_cap', array( $this, 'grant_block_editor_page_access' ), 10, 1 );

		$hook = is_admin() ? 'admin_init' : 'template_redirect';
		add_action( $hook, function () use ( $lesson ) {
			$this->render_and_exit( $lesson );
		}, -1000 );
	}

	/**
	 * Enqueue everything directly, render the page, then exit.
	 * We call exit() during admin_init, so admin_enqueue_scripts never fires.
	 * All enqueueing must happen here before wp_print_*() is called.
	 */
	private function render_and_exit( \WP_Post $lesson ): void {
		nocache_headers();

		if ( ! defined( 'IFRAME_REQUEST' ) ) {
			define( 'IFRAME_REQUEST', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core constant.
		}

		add_filter( 'should_load_separate_core_block_assets', '__return_false', 20 );
		add_filter( 'show_post_locked_dialog', '__return_false' );
		add_filter( 'user_can_richedit', '__return_true', 1000 );
		add_filter( 'get_post_metadata', function ( $value, $post_id, $meta_key ) {
			if ( '_edit_lock' !== $meta_key ) {
				return $value;
			}
			return time() . ':' . get_current_user_id();
		}, 10, 3 );

		show_admin_bar( false );

		// --- Enqueue everything directly (no hook dependency) ---
		wp_enqueue_media( array( 'post' => null ) );
		wp_enqueue_editor();
		wp_tinymce_inline_scripts();

		// The wp-edit-post SCRIPT must be enqueued, otherwise the inline
		// initializeEditor() script attached to it below never prints and
		// the editor div stays empty (blank page). Mirrors wp-admin/edit-form-blocks.php.
		wp_enqueue_script( 'wp-edit-post' );

		wp_enqueue_style( 'dashicons' );
		wp_enqueue_style( 'wp-edit-post' );
		wp_enqueue_style( 'wp-block-library' );
		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style( 'wp-block-editor' );

		// Register core (and any third-party) block assets for the editor canvas.
		do_action( 'enqueue_block_editor_assets' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

		// Already whitelisted against editable_post_types(); sanitize again so the
		// value is a known-safe key wherever it is printed or built into a URL.
		$post_type = sanitize_key( $lesson->post_type );

		// Preload REST responses so Gutenberg skips the fetches and uses local data.
		$preload_data = array(
			'/wp/v2/' . $post_type . '/' . $lesson->ID . '?context=edit' => array(
				'body' => array(
					'id'                 => $lesson->ID,
					'title'              => array( 'raw' => $lesson->post_title ),
					'content'            => array(
						'block_format' => 1,
						'raw'          => $lesson->post_content ?: '<!-- wp:paragraph --><p> </p><!-- /wp:paragraph -->',
					),
					'excerpt'            => array( 'raw' => '' ),
					'date'               => '',
					'date_gmt'           => '',
					'modified'           => '',
					'modified_gmt'       => '',
					'link'               => home_url( '/' ),
					'guid'               => array(),
					'parent'             => 0,
					'menu_order'         => 0,
					'author'             => 0,
					'featured_media'     => 0,
					'comment_status'     => 'closed',
					'ping_status'        => 'closed',
					'template'           => '',
					'meta'               => array(),
					// Gutenberg derives its publish button (and the save status it
					// sends) from _links['wp:action-publish']. Course admins and
					// instructors are subscribers without the publish_posts cap, so
					// core omits this link and the button degrades to "Submit for
					// Review", which would set the lesson to pending on save. Lesson
					// edit access was already verified in register(), so advertise the
					// publish action. (Curie-compacted key, as apiFetch returns it.)
					'_links'             => array(
						'wp:action-publish' => array(
							array( 'href' => rest_url( 'wp/v2/' . $post_type . '/' . $lesson->ID ) ),
						),
					),
					'type'               => $post_type,
					'status'             => 'publish',
					'slug'               => $lesson->post_name,
					'generated_slug'     => $lesson->post_name,
					'permalink_template' => home_url( '/' ),
				),
			),
		);

		// Preload the post type so Gutenberg learns its `supports` (title, editor,
		// thumbnail). /wp/v2/types/compro-lesson returns `supports` only in the
		// edit context, which core gates behind the edit_posts capability. Course
		// admins and instructors are subscribers without it, so that request 403s
		// and Gutenberg — never learning the type supports a title — hides the
		// title field. edit_posts is granted for this page request via
		// grant_block_editor_page_access, so rest_preload_api_request resolves the
		// full edit-context body here, exactly as it would for an administrator.
		$preload_data = rest_preload_api_request( $preload_data, '/wp/v2/types/' . $post_type . '?context=edit' );

		// Style routes the canvas reads (same paths as wp-admin/edit-form-blocks.php), resolved under this page's edit_posts grant.
		$active_theme     = get_stylesheet();
		$global_styles_id = \WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		$style_paths      = array(
			'/wp/v2/types?context=view',
			'/wp/v2/taxonomies?context=view',
			'/wp/v2/taxonomies?context=edit',
			'/wp/v2/block-patterns/categories',
			'/wp/v2/themes?context=edit&status=active',
			'/wp/v2/global-styles/themes/' . $active_theme . '?context=view',
			'/wp/v2/global-styles/themes/' . $active_theme . '/variations?context=view',
			array( '/wp/v2/global-styles/' . $global_styles_id, 'OPTIONS' ),
			'/wp/v2/global-styles/' . $global_styles_id . '?context=view',
		);
		$preload_data     = array_reduce( $style_paths, 'rest_preload_api_request', $preload_data );

		// The user global styles are read after edit-post clears its preloads, so serve them from a persistent middleware.
		$user_styles_data = array_reduce( array_slice( $style_paths, -2 ), 'rest_preload_api_request', array() );

		wp_add_inline_script(
			'wp-api-fetch',
			sprintf(
				'wp.apiFetch.use( wp.apiFetch.createPreloadingMiddleware( %1$s ) );
				( function( data ) {
					var options = data.OPTIONS || {};
					wp.apiFetch.use( function( request, next ) {
						var method = request.method || "GET";
						var path   = request.path ? wp.url.normalizePath( request.path ) : "";
						var hit    = "OPTIONS" === method ? options[ path ] : ( "GET" === method && "OPTIONS" !== path ? data[ path ] : null );
						if ( ! hit ) {
							return next( request );
						}
						if ( false !== request.parse ) {
							return Promise.resolve( hit.body );
						}
						return Promise.resolve( new window.Response( JSON.stringify( hit.body ), { status: 200, statusText: "OK", headers: hit.headers } ) );
					} );
				} )( %2$s );',
				wp_json_encode( $preload_data ),
				wp_json_encode( $user_styles_data )
			),
			'after'
		);

		// Initialize the Gutenberg editor.
		$editor_settings = $this->get_editor_settings( $lesson );
		$initial_edits   = array(
			'title'   => $lesson->post_title,
			'content' => $lesson->post_content ?: '<!-- wp:paragraph --><p> </p><!-- /wp:paragraph -->',
			'excerpt' => '',
		);

		wp_add_inline_script(
			'wp-edit-post',
			sprintf(
				"(function() {
					window._wpLoadBlockEditor = new Promise(function(resolve) {
						wp.domReady(function() {
							resolve(wp.editPost.initializeEditor('editor', %s, %d, %s, %s));
						});
					});
				})();",
				wp_json_encode( $post_type ),
				$lesson->ID,
				wp_json_encode( $editor_settings ),
				wp_json_encode( $initial_edits )
			)
		);

		// --- Render the page ---
		?>
		<!DOCTYPE html>
		<html <?php language_attributes(); ?>>
		<head>
			<title><?php esc_html_e( 'Lesson Editor', 'truecommunity' ); ?></title>
			<meta charset="utf-8">
			<meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,user-scalable=0,viewport-fit=cover">
			<meta name="robots" content="noindex">
			<?php
			wp_print_styles();
			wp_print_head_scripts();
			// Load editor UI + content styles after all WP styles.
			$css_base = COMPRO_DIR_URL . '/build/css/';
			$css_dir  = plugin_dir_path( __FILE__ ) . '../../build/css/';
			$version  = defined( 'COMPRO_VERSION' ) ? COMPRO_VERSION : '';

			// Only link what the build actually produced; a missing file would
			// otherwise be requested on every editor load and 404.
			foreach ( array( 'lesson-editor', 'lesson-editor-content' ) as $stylesheet ) {
				if ( ! is_readable( $css_dir . $stylesheet . '.css' ) ) {
					continue;
				}

				$handle = 'compro-' . $stylesheet;
				wp_enqueue_style( $handle, $css_base . $stylesheet . '.css', array(), $version ? $version : filemtime( $css_dir . $stylesheet . '.css' ), 'screen' );
				wp_print_styles( $handle );
			}
			// Hide the editor header "back" button / fullscreen-close site icon, the same way FluentCommunity does it: display:none plus collapsing the header's first grid track to 0 so no empty space is left behind.
			// Also hide the "View Post" link (PostViewLink): the only target="_blank" anchor child of .editor-header__settings — matched by structure, not the translatable aria-label.
			// And hide the Preview dropdown (.editor-preview-dropdown) in the header.
			wp_register_style( 'compro-lesson-editor-overrides', false, array(), COMPRO_VERSION );
			wp_add_inline_style( 'compro-lesson-editor-overrides', '.editor-header__back-button,.editor-header .edit-post-fullscreen-mode-close{display:none !important;}.editor-header__settings>a.components-button[target="_blank"]{display:none !important;}.editor-header .editor-preview-dropdown{display:none !important;}@media(min-width:782px){.editor-header:has(>.editor-header__center){grid-template:auto/0 minmax(min-content,1fr) 2fr minmax(min-content,1fr) 60px;}}' );
			wp_print_styles( 'compro-lesson-editor-overrides' );
			?>
		</head>
		<body class="compro-block-editor-page block-editor-page wp-toolbar">
			<div class="wp-site-blocks">
				<div id="editor" class="gutenberg__editor"></div>
			</div>
			<?php
			// This page renders on template_redirect, where the media templates
			// are not loaded yet; load them and print them right away.
			if ( ! function_exists( 'wp_print_media_templates' ) ) {
				require_once ABSPATH . WPINC . '/media-template.php';
			}
			wp_underscore_playlist_templates();
			wp_print_footer_scripts();
			wp_print_media_templates();
			?>
		</body>
		</html>
		<?php
		exit( 200 );
	}

	private function get_editor_settings( \WP_Post $lesson ): array {
		// Inject content CSS into the editor iframe via the styles array —
		// same approach as FluentCommunity (editor.css + editor-iframe-styles.css injected as 'theme' / 'user' styles).
		$content_css_path = plugin_dir_path( __FILE__ ) . '../../build/css/lesson-editor-content.css';
		$content_css      = is_readable( $content_css_path ) ? ( file_get_contents( $content_css_path ) ?: '' ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return array(
			'maxUploadFileSize'     => wp_max_upload_size(),
			'allowedMimeTypes'      => get_allowed_mime_types(),
			'postLock'              => array( 'isLocked' => false, 'user' => '' ),
			'postLockUtils'         => array(
				'nonce'       => wp_create_nonce( 'lock-post_' . $lesson->ID ),
				'unlockNonce' => wp_create_nonce( 'update-post_' . $lesson->ID ),
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
			),
			'fullscreenMode'        => 1,
			'richEditingEnabled'    => true,
			'autosaveInterval'      => 60,
			'localAutosaveInterval' => 15,
			'titlePlaceholder'      => __( 'Add lesson title', 'truecommunity' ),
			'bodyPlaceholder'       => __( 'Start writing your lesson content…', 'truecommunity' ),
			'disablePostFormats'    => true,
			'enableCustomFields'    => false,
			'imageSizes'            => array(
				array( 'slug' => 'thumbnail', 'name' => 'Thumbnail' ),
				array( 'slug' => 'medium',    'name' => 'Medium' ),
				array( 'slug' => 'large',     'name' => 'Large' ),
				array( 'slug' => 'full',      'name' => 'Full Size' ),
			),
			// Inject styles directly into the editor iframe canvas (title + body area).
			'styles'                => array(
				array(
					'css'            => $content_css,
					'__unstableType' => 'theme',
					'isGlobalStyles' => true,
				),
			),
			// Provide the core block/editor CSS and base typography directly in the
			// settings, the way FluentCommunity's block editor does. Gutenberg
			// otherwise styles the iframe canvas only after its browser-side fetch
			// of /wp/v2/global-styles succeeds — which it does for administrators
			// but 403s for course admins and instructors (subscribers without
			// edit_posts), leaving their canvas unstyled. Supplying the assets here
			// makes the canvas render identically for every role, with no REST or
			// capability dependency.
			'__unstableResolvedAssets' => $this->get_resolved_assets(),
			'defaultEditorStyles'      => $this->get_default_editor_styles(),
		);
	}

	private function current_user_can_edit_lesson( \WP_Post $lesson ): bool {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		$course_id = $this->get_course_id_for_lesson( $lesson );
		return $course_id && $this->current_user_is_course_admin_or_instructor( $course_id );
	}

	/**
	 * Resolve the course ID for an editable post.
	 *
	 * A quiz's post_parent is the course directly; a lesson's post_parent is a
	 * section whose post_parent is the course.
	 *
	 * @param \WP_Post $lesson Lesson or quiz post.
	 * @return int Course ID, or 0 when it cannot be resolved.
	 */
	private function get_course_id_for_lesson( \WP_Post $lesson ): int {
		// Add-on post types (e.g. topics) resolve their own course through this
		// filter; a non-null return short-circuits the lesson/quiz walk below.
		$external = apply_filters( 'compro_block_editor_course_id', null, $lesson );
		if ( null !== $external ) {
			return (int) $external;
		}

		if ( 'compro-quiz' === $lesson->post_type ) {
			$course = $lesson->post_parent ? get_post( (int) $lesson->post_parent ) : null;
			return ( $course && 'compro-courses' === $course->post_type ) ? (int) $course->ID : 0;
		}

		$section = $lesson->post_parent ? get_post( (int) $lesson->post_parent ) : null;
		if ( ! $section || 'compro-section' !== $section->post_type ) {
			return 0;
		}
		$course = $section->post_parent ? get_post( (int) $section->post_parent ) : null;
		if ( ! $course || 'compro-courses' !== $course->post_type ) {
			return 0;
		}
		return (int) $course->ID;
	}

	private function current_user_is_course_admin_or_instructor( int $course_id ): bool {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'compro_course_members';
		$cache_key = compro_cache_key( 'Block_Editor::current_user_is_course_admin_or_instructor', array( $course_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT role FROM %i WHERE course_id = %d AND member_id = %d AND status = 'active' LIMIT 1",
					$table,
					$course_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$role = $cached;
		return in_array( $role, array( 'admin', 'instructor' ), true );
	}

	public function grant_course_admin_edit_cap( array $caps, string $cap, int $user_id, array $args ): array {
		if ( ! in_array( $cap, array( 'edit_post', 'edit_published_post' ), true ) ) {
			return $caps;
		}
		$post_id = $args[0] ?? 0;
		if ( ! $post_id ) {
			return $caps;
		}
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, $this->editable_post_types(), true ) ) {
			return $caps;
		}
		$course_id = $this->get_course_id_for_lesson( $post );
		if ( ! $course_id ) {
			return $caps;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'compro_course_members';
		$cache_key = compro_cache_key( 'Block_Editor::grant_course_admin_edit_cap', array( $course_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT role FROM %i WHERE course_id = %d AND member_id = %d AND status = 'active' LIMIT 1",
					$table,
					$course_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$role = $cached;
		if ( in_array( $role, array( 'admin', 'instructor' ), true ) ) {
			return array( 'exist' );
		}
		return $caps;
	}

	/**
	 * Grant edit_posts for the current block editor request only.
	 *
	 * Lets the wp-admin/edit.php menu access check pass for course admins who
	 * are otherwise subscribers. Added to user_has_cap solely inside register()
	 * after the lesson-edit permission has already been verified, and the
	 * request exits right after rendering the editor, so the grant is scoped to
	 * this single request.
	 *
	 * @param array $allcaps All capabilities for the current user.
	 * @return array
	 */
	public function grant_block_editor_page_access( array $allcaps ): array {
		$allcaps['edit_posts'] = true;
		return $allcaps;
	}

	/**
	 * Advertise the publish action on lesson REST responses for course admins
	 * and instructors.
	 *
	 * Gutenberg shows the "Publish"/"Update" button (and saves with the correct
	 * status) only when the post carries the wp:action-publish link. Core adds it
	 * via current_user_can( publish_posts ), which course admins and instructors
	 * lack because they are subscribers, so their button falls back to "Submit
	 * for Review". Lessons are always created as published, so updating one needs
	 * only the edit_post capability that grant_course_admin_edit_cap already
	 * grants — adding the link here makes the editor reflect that. Skipped for
	 * administrators since core already adds it for them.
	 *
	 * @param \WP_REST_Response $response The REST response object.
	 * @param \WP_Post          $post     The lesson being prepared.
	 * @return \WP_REST_Response
	 */
	public function add_publish_action_link( $response, $post ) {
		if ( ! $response instanceof \WP_REST_Response || ! $post instanceof \WP_Post ) {
			return $response;
		}
		if ( current_user_can( 'manage_options' ) ) {
			return $response;
		}
		if ( $this->current_user_can_edit_lesson( $post ) ) {
			$response->add_link(
				'https://api.w.org/action-publish',
				rest_url( 'wp/v2/' . $post->post_type . '/' . $post->ID )
			);
		}
		return $response;
	}

	/**
	 * Core block/editor stylesheets for the editor iframe canvas.
	 *
	 * Returned as the editor settings' __unstableResolvedAssets, which Gutenberg
	 * injects into the canvas document. Mirrors FluentCommunity's approach so the
	 * canvas is styled without depending on the browser-side /wp/v2/global-styles
	 * fetch, which 403s for course admins and instructors.
	 *
	 * @return array
	 */
	private function get_resolved_assets(): array {
		global $wp_version;

		$styles = array(
			'wp-components-css'           => includes_url( '/css/dist/components/style.min.css' ),
			'wp-preferences-css'          => includes_url( '/css/dist/preferences/style.min.css' ),
			'wp-block-editor-css'         => includes_url( '/css/dist/block-editor/style.min.css' ),
			'wp-reusable-blocks-css'      => includes_url( '/css/dist/reusable-blocks/style.min.css' ),
			'wp-patterns-css'             => includes_url( '/css/dist/patterns/style.min.css' ),
			'wp-editor-css'               => includes_url( '/css/dist/editor/style.min.css' ),
			'wp-block-library-css'        => includes_url( '/css/dist/block-library/style.min.css' ),
			'wp-block-editor-content-css' => includes_url( '/css/dist/block-editor/content.min.css' ),
			'wp-edit-blocks-css'          => includes_url( '/css/dist/block-library/editor.min.css' ),
		);

		// Iframe canvas assets are passed as markup in editor settings, printed through a private WP_Styles as core does.
		$canvas_styles             = new \WP_Styles();
		$canvas_styles->registered = array();
		$handles                   = array();
		foreach ( $styles as $id => $href ) {
			$handles[] = preg_replace( '/-css$/', '', $id );
			$canvas_styles->add( end( $handles ), $href, array(), $wp_version );
		}

		ob_start();
		$canvas_styles->do_items( $handles );
		$css_links = ob_get_clean();

		return array(
			'scripts' => wp_get_script_tag(
				array(
					'src' => includes_url( '/js/dist/vendor/wp-polyfill.min.js' ),
					'id'  => 'wp-polyfill-js',
				)
			),
			'styles'  => $css_links,
		);
	}

	/**
	 * Base editor typography and admin theme color variables for the canvas.
	 *
	 * Returned as the editor settings' defaultEditorStyles. Mirrors the generic
	 * (non-branded) defaults FluentCommunity ships so the title and body have a
	 * consistent baseline for every role.
	 *
	 * @return array
	 */
	private function get_default_editor_styles(): array {
		return array(
			array(
				'__unstableType' => 'user',
				'css'            => ':root{--wp-admin-theme-color:#007cba;--wp-admin-theme-color--rgb:0, 124, 186;--wp-admin-theme-color-darker-10:#006ba1;--wp-admin-theme-color-darker-10--rgb:0, 107, 161;--wp-admin-theme-color-darker-20:#005a87;--wp-admin-theme-color-darker-20--rgb:0, 90, 135;--wp-admin-border-width-focus:2px;--wp-block-synced-color:#7a00df;--wp-block-synced-color--rgb:122, 0, 223;--wp-bound-block-color:var(--wp-block-synced-color);}@media (min-resolution:192dpi){:root{--wp-admin-border-width-focus:1.5px;}}body{font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Oxygen-Sans,Ubuntu,Cantarell,Helvetica Neue,sans-serif;font-size:18px;line-height:1.5;--wp--style--block-gap:2em;}p{line-height:1.8;}.editor-post-title__block{font-size:2.5em;font-weight:800;margin-bottom:1em;margin-top:2em;}',
			),
		);
	}
}
