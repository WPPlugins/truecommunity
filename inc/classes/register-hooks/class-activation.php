<?php
/**
 * Activation class.
 *
 * @package Compro
 */

namespace Compro\Classes\Register_Hooks;

use Compro\Traits\Singleton;
use Compro\Classes\Rewrite_Rules;
use Compro\Classes\Cron;
use Compro\Classes\Version;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Activation.
 * Handles plugin activation.
 */
class Activation {

	use Singleton;

	/**
	 * Initialize class.
	 *
	 * @return void
	 */
	protected function __construct() {
		// Constructor for singleton
	}

	/**
	 * Plugin activation hook.
	 *
	 * @return void
	 */
	public function handle(): void {
		// Register rewrite rules before flushing
		Rewrite_Rules::get_instance()->register_rewrite_rules();

		// Flush rewrite rules on activation
		flush_rewrite_rules( true );

		// Create database tables
		$this->create_story_visibility_table();
		$this->create_post_reaction_table();
		$this->create_post_reactions_table();
		$this->create_post_bookmark_table();
		$this->create_post_sticky_table();
		$this->create_friends_table();
		$this->create_compro_users_table();
		$this->create_compro_group_meta_table();
		$this->create_entity_relation_table();
		$this->create_group_lesson_relations_table();
		$this->create_group_members_table();
		$this->create_course_enrollment_table();
		$this->create_course_members_table();
		$this->create_course_group_relations_table();
		$this->create_course_enroll_groups_table();
		$this->create_quiz_questions_table();
		$this->create_quiz_options_table();
		$this->create_quiz_submissions_table();
		$this->create_quiz_answers_table();
		$this->create_compro_notifications_table();
		$this->create_compro_message_threads_table();
		$this->create_compro_message_participants_table();
		$this->create_compro_messages_table();
		$this->create_activity_logs_table();
		\Compro\Classes\Courses\Course_Activity::get_instance()->maybe_install();
		\Compro\Classes\Media_Folders::get_instance()->maybe_install();

		// Schedule user-migration cron (runs every minute).
		Cron::get_instance()->ensure_scheduled();

		Version::get_instance()->save();
	}

	/**
	 * Create compro story visibility table.
	 *
	 * @return void
	 */
	private function create_story_visibility_table(): void {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_stories_visibility';

		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id bigint(20) UNSIGNED NOT NULL,
			post_id bigint(20) UNSIGNED NOT NULL,
			visibility tinyint(1) NOT NULL DEFAULT 1 COMMENT '1 = Publish, 2 = Only me, 3 = Friends',
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY post_id (post_id)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create post_reaction tables.
	 *
	 * @return void
	 */
	private function create_post_reaction_table(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();

		// Create post_likes table
		$table_name = $wpdb->prefix . 'compro_post_likes';
		$sql = "CREATE TABLE $table_name (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			post_id bigint(20) NOT NULL,
			user_id bigint(20) NOT NULL DEFAULT 0,
			ip_address varchar(45) NOT NULL,
			type varchar(30) NOT NULL DEFAULT '',
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY unique_post_reaction (post_id, user_id, ip_address, type),
			KEY post_id (post_id),
			KEY user_id (user_id),
			KEY type (type)
		) $charset_collate;";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		// Older installs carry the unique key without `type`, so a post and a
		// comment sharing an ID collide and liking the comment silently fails.
		// dbDelta leaves an existing key of that name alone, so redo it here.
		$cache_key = compro_cache_key( 'Activation::create_post_reaction_table', array() );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Activation-time schema check.
			$cached = $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'unique_post_reaction'", $table_name ), 4 );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$unique_columns = $cached;
		if ( $unique_columns && ! in_array( 'type', $unique_columns, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- One-time index migration for older installs.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX unique_post_reaction, ADD UNIQUE KEY unique_post_reaction (post_id, user_id, ip_address, type)', $table_name ) );
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		}

		// Create post_reaction_count table
		$table_name = $wpdb->prefix . 'compro_post_likes_count';
		$sql = "CREATE TABLE $table_name (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			post_id bigint(20) NOT NULL,
			type varchar(30) NOT NULL DEFAULT '',
			count bigint(20) NOT NULL DEFAULT 0,
			updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY post_id_type (post_id, type),
			KEY type (type)
		) $charset_collate;";
		dbDelta( $sql );
	}

	/**
	 * Create post_reactions table and post_reaction_users table.
	 *
	 * @return void
	 */
	private function create_post_reactions_table(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();

		// Create post_reactions table
		$table_name = $wpdb->prefix . 'compro_post_reactions';
		$sql = "CREATE TABLE $table_name (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			post_id bigint(20) NOT NULL,
			user_id bigint(20) NOT NULL DEFAULT 0,
			emoji_id varchar(100) NOT NULL DEFAULT '',
			emoji_name varchar(255) NOT NULL DEFAULT '',
			emoji_native varchar(10) NOT NULL DEFAULT '',
			emoji_unified varchar(20) NOT NULL DEFAULT '',
			emoji_keywords text NULL,
			emoji_shortcodes text NULL,
			type varchar(30) NOT NULL DEFAULT '',
			ip_address varchar(45) NOT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY post_id (post_id),
			KEY user_id (user_id),
			KEY type (type),
			KEY emoji_id (emoji_id),
			KEY emoji_unified (emoji_unified)
		) $charset_collate;";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create post bookmark table.
	 *
	 * @return void
	 */
	private function create_post_bookmark_table(): void {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_post_bookmark';

		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id bigint(20) UNSIGNED NOT NULL,
			post_id bigint(20) UNSIGNED NOT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY unique_user_post (user_id, post_id),
			KEY user_id (user_id),
			KEY post_id (post_id)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create post sticky table.
	 *
	 * @return void
	 */
	private function create_post_sticky_table(): void {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_post_sticky';

		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id bigint(20) UNSIGNED NOT NULL,
			post_id bigint(20) UNSIGNED NOT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY unique_user_post (user_id, post_id),
			KEY user_id (user_id),
			KEY post_id (post_id)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create friends table.
	 *
	 * @return void
	 */
	private function create_friends_table(): void {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_friends';

		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id bigint(20) UNSIGNED NOT NULL,
			friend_user_id bigint(20) UNSIGNED NOT NULL,
			type varchar(20) NOT NULL DEFAULT 'friend' COMMENT 'relationship type',
			status varchar(20) NOT NULL DEFAULT 'pending' COMMENT 'pending, approved, blocked',
			blocked_by bigint(20) UNSIGNED DEFAULT NULL,
			updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY unique_friendship (user_id, friend_user_id),
			KEY user_id (user_id),
			KEY friend_user_id (friend_user_id),
			KEY type (type),
			KEY status (status),
			KEY blocked_by (blocked_by)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create compro_users table.
	 *
	 * @return void
	 */
	private function create_compro_users_table(): void {
		global $wpdb;

		$table_name = $wpdb->base_prefix . 'compro_users';

		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id bigint(20) UNSIGNED NOT NULL,
			user_name varchar(255) NOT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			UNIQUE KEY user_name (user_name)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create compro_group_meta table.
	 *
	 * @return void
	 */
	private function create_compro_group_meta_table(): void {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_group_privacy';

		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			group_id bigint(20) UNSIGNED NOT NULL,
			privacy varchar(20) NOT NULL DEFAULT 'public' COMMENT 'public, private, locked',
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY group_id (group_id),
			KEY privacy (privacy)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create entity_relations table.
	 * Reusable for group, course, etc.
	 *
	 * @return void
	 */
	private function create_entity_relation_table(): void {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_entity_relations';

		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			entity_id bigint(20) UNSIGNED NOT NULL,
			post_id bigint(20) UNSIGNED NOT NULL,
			type varchar(20) NOT NULL DEFAULT 'group' COMMENT 'group, course, etc.',
			status varchar(20) NOT NULL DEFAULT 'active' COMMENT 'active, inactive, etc.',
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY entity_id (entity_id),
			KEY post_id (post_id),
			KEY type (type),
			KEY status (status),
			KEY entity_type (entity_id, type)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create group_members table.
	 *
	 * @return void
	 */
	private function create_group_members_table(): void {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_group_members';

		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			group_id bigint(20) UNSIGNED NOT NULL,
			member_id bigint(20) UNSIGNED NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'active' COMMENT 'e.g. active, inactive, pending, banned, invited',
			role varchar(20) NOT NULL DEFAULT '' COMMENT 'member role in group',
			type varchar(20) NOT NULL DEFAULT 'member' COMMENT 'e.g. member, admin, moderator',
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY group_id (group_id),
			KEY member_id (member_id),
			KEY status (status),
			KEY role (role),
			KEY type (type)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create group_lesson_relations table.
	 *
	 * @return void
	 */
	private function create_group_lesson_relations_table(): void {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_course_lessons';

		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			group_id bigint(20) UNSIGNED NOT NULL,
			lesson_id bigint(20) UNSIGNED NOT NULL,
			lesson_parent_id bigint(20) UNSIGNED NOT NULL DEFAULT 0 COMMENT 'parent lesson id, 0 for top-level',
			status varchar(20) NOT NULL DEFAULT 'active' COMMENT 'active, inactive, etc.',
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY group_id (group_id),
			KEY lesson_id (lesson_id),
			KEY lesson_parent_id (lesson_parent_id),
			KEY status (status)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create compro_course_enrollment table.
	 *
	 * @return void
	 */
	private function create_course_enrollment_table(): void {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_course_enrollment';

		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			course_id bigint(20) UNSIGNED NOT NULL,
			enrollment_type varchar(20) NOT NULL DEFAULT 'open' COMMENT 'open, private, locked',
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY course_id (course_id),
			KEY enrollment_type (enrollment_type)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create course_members table.
	 *
	 * @return void
	 */
	private function create_course_members_table(): void {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_course_members';

		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			course_id bigint(20) UNSIGNED NOT NULL,
			member_id bigint(20) UNSIGNED NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'active',
			role varchar(20) NOT NULL DEFAULT '' COMMENT 'Admin, Instructor, Student',
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY course_id (course_id),
			KEY member_id (member_id),
			KEY status (status),
			KEY role (role)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create course_group_relations table.
	 *
	 * @return void
	 */
	private function create_course_group_relations_table(): void {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_course_groups';

		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			course_id bigint(20) UNSIGNED NOT NULL,
			group_id bigint(20) UNSIGNED NOT NULL,
			enrolled_type varchar(50) NOT NULL DEFAULT '' COMMENT 'enrollment type for course-group relation',
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY course_id (course_id),
			KEY group_id (group_id),
			KEY enrolled_type (enrolled_type)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create course_enroll_groups table.
	 *
	 * Maps a course to groups whose members are auto-enrolled. Distinct from
	 * compro_course_groups (which links a course to the groups hosting its
	 * lessons/content). Kept separate so lesson/section logic is unaffected.
	 *
	 * @return void
	 */
	private function create_course_enroll_groups_table(): void {
		global $wpdb;

		$table_name = $wpdb->prefix . 'compro_course_enroll_groups';

		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			course_id bigint(20) UNSIGNED NOT NULL,
			group_id bigint(20) UNSIGNED NOT NULL,
			group_role varchar(20) NOT NULL DEFAULT 'all' COMMENT 'which group members: all, member, moderator, admin',
			course_role varchar(20) NOT NULL DEFAULT 'student' COMMENT 'course role assigned to enrolled members',
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY course_group (course_id, group_id),
			KEY course_id (course_id),
			KEY group_id (group_id)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create compro_message_threads table.
	 * One row per conversation. type = direct (2 users) | group (3+ users).
	 *
	 * @return void
	 */
	private function create_compro_message_threads_table(): void {
		global $wpdb;

		$table_name      = $wpdb->base_prefix . 'compro_message_threads';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			type varchar(20) NOT NULL DEFAULT 'direct' COMMENT 'direct | group',
			title varchar(255) NULL COMMENT 'group thread title',
			creator_user_id bigint(20) UNSIGNED NOT NULL,
			last_message_id bigint(20) UNSIGNED NULL,
			last_message_at datetime NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY type (type),
			KEY last_message_at (last_message_at)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create compro_message_participants table.
	 * Links users to threads with per-user read state.
	 *
	 * @return void
	 */
	private function create_compro_message_participants_table(): void {
		global $wpdb;

		$table_name      = $wpdb->base_prefix . 'compro_message_participants';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			thread_id bigint(20) UNSIGNED NOT NULL,
			user_id bigint(20) UNSIGNED NOT NULL,
			last_read_message_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			role varchar(20) NOT NULL DEFAULT 'member' COMMENT 'member | admin',
			joined_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY unique_thread_user (thread_id, user_id),
			KEY thread_id (thread_id),
			KEY user_id (user_id)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create compro_messages table.
	 *
	 * @return void
	 */
	private function create_compro_messages_table(): void {
		global $wpdb;

		$table_name      = $wpdb->base_prefix . 'compro_messages';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			thread_id bigint(20) UNSIGNED NOT NULL,
			sender_user_id bigint(20) UNSIGNED NOT NULL,
			message_type varchar(20) NOT NULL DEFAULT 'text' COMMENT 'text | image | file | system',
			content longtext NULL,
			meta_data text NULL,
			is_deleted tinyint(1) NOT NULL DEFAULT 0,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY thread_id (thread_id),
			KEY sender_user_id (sender_user_id),
			KEY thread_created (thread_id, id)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create compro_activity_logs table.
	 *
	 * @return void
	 */
	private function create_activity_logs_table(): void {
		global $wpdb;

		$table_name      = $wpdb->prefix . 'compro_activity_logs';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id bigint(20) UNSIGNED NOT NULL,
			actor_id bigint(20) UNSIGNED NULL,
			module_type varchar(50) NULL,
			activity_type varchar(100) NOT NULL,
			activity_action varchar(100) NULL,
			target_type varchar(100) NULL,
			target_id bigint(20) UNSIGNED NULL,
			message text NULL,
			ip_address varchar(45) NULL,
			user_agent text NULL,
			visibility enum('public','friends','private') NOT NULL DEFAULT 'public',
			status tinyint(1) NOT NULL DEFAULT 1,
			meta_value json NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY actor_id (actor_id),
			KEY module_type (module_type),
			KEY activity_type (activity_type),
			KEY target (target_type, target_id),
			KEY visibility (visibility),
			KEY status (status),
			KEY created_at (created_at)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	private function create_compro_notifications_table(): void {
		global $wpdb;

		$table_name      = $wpdb->prefix . 'compro_notifications';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			recipient_user_id bigint(20) NOT NULL COMMENT 'user who receives the notification',
			actor_user_id bigint(20) NULL COMMENT 'user who performed the action',
			type varchar(50) NOT NULL COMMENT 'like, comment, follow, message',
			title varchar(255) NULL,
			message text NULL,
			entity_type varchar(50) NULL COMMENT 'post, comment, photo',
			entity_id bigint(20) NULL COMMENT 'related entity id',
			is_read tinyint(1) NOT NULL DEFAULT 0,
			read_at datetime NULL,
			meta_data text NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY recipient_user_id (recipient_user_id),
			KEY actor_user_id (actor_user_id),
			KEY type (type),
			KEY is_read (is_read),
			KEY entity (entity_type, entity_id)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create compro quiz questions table.
	 *
	 * Stores quiz questions. The quiz itself is a compro-quiz post whose
	 * post_parent is the course. Each row is one question belonging to a quiz.
	 *
	 * @return void
	 */
	private function create_quiz_questions_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'compro_quiz_questions';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			quiz_id bigint(20) UNSIGNED NOT NULL,
			question_type varchar(20) NOT NULL DEFAULT 'single' COMMENT 'single, multiple, truefalse, short, fillblank, sorting, matching',
			question_text text NOT NULL,
			explanation text NULL COMMENT 'shown in answer review',
			incorrect_explanation text NULL COMMENT 'shown instead of explanation on a wrong answer',
			points int(11) NOT NULL DEFAULT 1,
			menu_order int(11) NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'active' COMMENT 'active, inactive',
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY quiz_id (quiz_id),
			KEY status (status)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create compro quiz options table.
	 *
	 * Stores the answer building blocks for a question. Usage varies by question
	 * type: choice options (single/multiple/truefalse), accepted answers
	 * (short/fillblank), ordered items (sorting), or prompt-match pairs
	 * (matching, where match_text holds the correct right-hand value).
	 *
	 * @return void
	 */
	private function create_quiz_options_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'compro_quiz_options';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			question_id bigint(20) UNSIGNED NOT NULL,
			option_text text NOT NULL,
			match_text text NULL COMMENT 'correct right-hand value for matching questions',
			is_correct tinyint(1) NOT NULL DEFAULT 0,
			menu_order int(11) NOT NULL DEFAULT 0 COMMENT 'blank index / correct sort order',
			PRIMARY KEY  (id),
			KEY question_id (question_id),
			KEY is_correct (is_correct)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create compro quiz submissions table.
	 *
	 * One row per attempt a user makes at a quiz. time_taken stores elapsed
	 * seconds; there is no time restriction.
	 *
	 * @return void
	 */
	private function create_quiz_submissions_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'compro_quiz_submissions';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			quiz_id bigint(20) UNSIGNED NOT NULL,
			user_id bigint(20) UNSIGNED NOT NULL,
			attempt int(11) NOT NULL DEFAULT 1,
			score int(11) NOT NULL DEFAULT 0,
			max_score int(11) NOT NULL DEFAULT 0,
			passed tinyint(1) NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'in_progress' COMMENT 'in_progress, completed',
			time_taken int(11) NOT NULL DEFAULT 0 COMMENT 'elapsed seconds',
			started_at datetime NULL,
			completed_at datetime NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY quiz_id (quiz_id),
			KEY user_id (user_id),
			KEY status (status)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create compro quiz answers table.
	 *
	 * One row per question answered within a submission. selected_options holds
	 * chosen option ids (single/multiple/truefalse), the submitted order id list
	 * (sorting), or a prompt->match JSON map (matching). answer_text holds the
	 * typed answer (short/fillblank).
	 *
	 * @return void
	 */
	private function create_quiz_answers_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'compro_quiz_answers';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			submission_id bigint(20) UNSIGNED NOT NULL,
			question_id bigint(20) UNSIGNED NOT NULL,
			answer_text text NULL,
			selected_options text NULL,
			is_correct tinyint(1) NOT NULL DEFAULT 0,
			points_awarded int(11) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY submission_id (submission_id),
			KEY question_id (question_id)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}
}

