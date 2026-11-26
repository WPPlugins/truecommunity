<?php
/**
 * Main handler.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use Compro\Classes\Stories;
use Compro\Classes\Entity_Stories;
use Compro\Classes\Files;
use Compro\Classes\Post_Likes;
use Compro\Classes\Post_Bookmark;
use Compro\Classes\Post_Sticky;
use Compro\Classes\Post_Comment;
use Compro\Classes\Post_Reactions;
use Compro\Classes\User_Mention;
use Compro\Classes\Members;
use Compro\Classes\Groups;
use Compro\Classes\Email;
use Compro\Classes\Cron;
use Compro\Classes\User_Profile;
use Compro\Classes\Courses;
use Compro\Classes\Notifications;
use Compro\Classes\Messages;
use Compro\Classes\Activity_Logs;
use Compro\Classes\Authenticators;
use Compro\Classes\Block_Editor;
use Compro\Classes\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Main handler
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
		$this->instantiate_classes();
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Translations are loaded just-in-time by WordPress (4.6+).
		add_action( 'pre_get_posts', array( $this, 'salt_post_query_cache' ) );
	}

	/**
	 * Instantiate all plugin classes.
	 *
	 * @return void
	 */
	public function instantiate_classes() {
		Assets::get_instance();
		Rewrite_Rules::get_instance();
		Post_Type::get_instance();
		Files::get_instance(); // Image upload and delete handlers
		Stories::get_instance(); // Stories (Ay Khan) REST API endpoints - /compro/v1/stories
		Entity_Stories::get_instance(); // Entity stories functionality and REST API endpoints (group, course)
		Groups::get_instance(); // Groups functionality and REST API endpoints
		Post_Likes::get_instance(); // Post likes (like/unlike) functionality and REST API endpoints
		Post_Bookmark::get_instance(); // Post bookmark functionality and REST API endpoints
		Post_Sticky::get_instance(); // Post sticky functionality and REST API endpoints
		Post_Comment::get_instance(); // Post comment functionality and REST API endpoints
		Post_Reactions::get_instance(); // Post reactions (emoji reactions) functionality and REST API endpoints
		User_Mention::get_instance(); // User mention functionality and REST API endpoints
		Members::get_instance(); // Members functionality and REST API endpoints
		Email::get_instance(); // Email functionality
		Cron::get_instance(); // User migration cron (wp_users → compro_users)
		User_Profile::get_instance(); // User profile REST API + compro_users lifecycle (new user / deleted user)
		Courses::get_instance(); // Courses create REST API + course meta tables
		Courses\Quiz::get_instance(); // Quiz REST API (questions, attempts, grading, results) — extends Courses
		Courses\Course_Activity::get_instance(); // Dated lesson / topic completions for admin reports
		Notifications::get_instance(); // Notifications CRUD + REST API endpoints
		Messages::get_instance(); // Messages: 1-on-1 + group chat, Heartbeat realtime
		Message_Files::get_instance(); // Private storage + access-checked delivery of message files
		Activity_Logs::get_instance(); // Activity logs (insert + read only) + REST API endpoints
		Authenticators::get_instance(); // JWT authentication: login endpoint + token generation
		Block_Editor::get_instance(); // Clean Gutenberg editor page for lesson editing
		Settings::get_instance(); // Top-level "TrueCommunity" admin menu
		Media_Folders::get_instance(); // Photos/Files media index + nested folders REST API
		Documents::get_instance(); // Documents directory, profile and group files REST API
	}

	/**
	 * Tie core's WP_Query result cache to the plugin tables.
	 *
	 * Plugin queries join membership, sticky and visibility tables that core does
	 * not watch, so without this a cached post list outlives those rows changing.
	 *
	 * @param \WP_Query $query Query being prepared.
	 * @return void
	 */
	public function salt_post_query_cache( \WP_Query $query ): void {
		$post_types = array_filter( (array) $query->get( 'post_type' ), 'is_string' );
		foreach ( $post_types as $post_type ) {
			if ( 0 === strpos( $post_type, 'compro' ) ) {
				$query->set( 'compro_last_changed', wp_cache_get_last_changed( COMPRO_CACHE_CHANGED_GROUP ) );
				return;
			}
		}
	}
}
