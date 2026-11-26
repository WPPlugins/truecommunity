<?php
/**
 * Uninstall routine.
 *
 * Removes every option, user meta, custom table, post and scheduled event the
 * plugin created. Runs only when the user deletes the plugin from the admin.
 *
 * @package Compro
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Custom tables created by the activation routine, without the table prefix.
 *
 * @var string[]
 */
const COMPRO_UNINSTALL_TABLES = array(
	'compro_activity_logs',
	'compro_course_activity',
	'compro_course_enroll_groups',
	'compro_course_enrollment',
	'compro_course_groups',
	'compro_course_lessons',
	'compro_course_members',
	'compro_entity_relations',
	'compro_friends',
	'compro_group_members',
	'compro_group_privacy',
	'compro_media_folders',
	'compro_media_items',
	'compro_message_participants',
	'compro_message_threads',
	'compro_messages',
	'compro_notifications',
	'compro_post_bookmark',
	'compro_post_likes',
	'compro_post_likes_count',
	'compro_post_reactions',
	'compro_post_sticky',
	'compro_quiz_answers',
	'compro_quiz_options',
	'compro_quiz_questions',
	'compro_quiz_submissions',
	'compro_search_index',
	'compro_stories_visibility',
	'compro_users',
);

/**
 * Post types registered by the plugin. Their content is unusable without it.
 *
 * @var string[]
 */
const COMPRO_UNINSTALL_POST_TYPES = array(
	'compro-courses',
	'compro-group-stories',
	'compro-lesson',
	'compro-lessons',
	'compro-quiz',
	'compro-section',
	'compro-stories',
	'compro_group_stories',
	'compro_groups',
	'compro_video_embed',
	// Legacy slug earlier versions stored entity stories under.
	'compro-stories-group',
);

/**
 * Delete all plugin data for the current site.
 *
 * @return void
 */
function compro_uninstall_site(): void {
	global $wpdb;

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	// Posts of the plugin's own post types, with their meta and comments. The
	// plugin is already deactivated here, so its post types are no longer
	// registered and the query has to go straight to the table.
	foreach ( COMPRO_UNINSTALL_POST_TYPES as $post_type ) {
		$post_ids = $wpdb->get_col(
			$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", $post_type )
		);

		foreach ( $post_ids as $post_id ) {
			wp_delete_post( (int) $post_id, true );
		}
	}

	// Options and transients.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'compro\_%'" );
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_compro\_%'" );
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_timeout\_compro\_%'" );

	// User meta.
	$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE 'compro\_%' OR meta_key LIKE '\_compro\_%'" );

	// Custom tables.
	foreach ( COMPRO_UNINSTALL_TABLES as $table ) {
		$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	wp_clear_scheduled_hook( 'compro_pull_users_to_compro_users' );
	wp_clear_scheduled_hook( 'compro_search_index_backfill_stories' );
	wp_cache_flush();
}

/**
 * Run the uninstall routine across every site of the install.
 *
 * @return void
 */
function compro_uninstall(): void {
	if ( ! is_multisite() ) {
		compro_uninstall_site();
		return;
	}

	$compro_site_ids = get_sites(
		array(
			'fields'   => 'ids',
			'number'   => 0,
			'spam'     => 0,
			'deleted'  => 0,
			'archived' => 0,
		)
	);

	foreach ( $compro_site_ids as $compro_site_id ) {
		switch_to_blog( (int) $compro_site_id );
		compro_uninstall_site();
		restore_current_blog();
	}
}

compro_uninstall();
