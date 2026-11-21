<?php
/**
 * Dashboard page.
 *
 * The first screen under the TrueCommunity menu: headline numbers with
 * 14-day trends, a 30-day activity chart, items that need the admin, top
 * contributors, popular groups, recent stories, newest members and the module
 * overview. Read-only; every change still happens on its own screen.
 *
 * @package Compro
 */

namespace Compro\Classes\Settings;

use Compro\Traits\Singleton;
use Compro\Classes\Members;
use Compro\Classes\User_Profile;
use Compro\Classes\Courses\Course_Activity;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Dashboard.
 */
class Dashboard {

	use Singleton;

	/**
	 * Parent menu slug the page lives under.
	 *
	 * @var string
	 */
	const PARENT_SLUG = 'compro-settings';

	/**
	 * Submenu page slug.
	 *
	 * @var string
	 */
	const PAGE_SLUG = 'compro-dashboard';

	/**
	 * Post types that count as stories.
	 *
	 * @var string[]
	 */
	const STORY_TYPES = array( 'compro-stories', 'compro-group-stories', 'compro-stories-group' ); // Last is the slug the app saves group posts under.

	/**
	 * Hook suffix returned by add_submenu_page(), used to scope enqueues.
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
		// After General, which shares the parent slug and so stops WP adding a duplicate parent entry.
		add_action( 'admin_menu', array( $this, 'register_admin_page' ), 11 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_page_assets' ) );
	}

	/**
	 * Add the "Dashboard" page and move it to the top, so the TrueCommunity menu opens on it.
	 *
	 * @return void
	 */
	public function register_admin_page(): void {
		$this->page_hook = (string) add_submenu_page(
			self::PARENT_SLUG,
			__( 'TrueCommunity Dashboard', 'truecommunity' ),
			__( 'Dashboard', 'truecommunity' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			0
		);
	}

	/**
	 * Load the page styles and the chart / copy-link script.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_page_assets( string $hook ): void {
		if ( $hook !== $this->page_hook ) {
			return;
		}

		wp_enqueue_style( 'compro-settings-dashboard', COMPRO_DIR_URL . '/assets/css/admin/settings-dashboard.css', array(), COMPRO_VERSION );
		wp_enqueue_script( 'compro-settings-dashboard', COMPRO_DIR_URL . '/assets/js/admin/settings-dashboard.js', array( 'jquery' ), COMPRO_VERSION, true );
		wp_localize_script(
			'compro-settings-dashboard',
			'comproDashboardData',
			array(
				'copied' => __( 'Copied', 'truecommunity' ),
			)
		);
	}

	/**
	 * Front-end address of the community.
	 *
	 * @return string
	 */
	public static function community_url(): string {
		return home_url( '/' . Configuration::get_community_slug() . '/' );
	}

	/**
	 * Community path under the front-end address.
	 *
	 * @param string $path Path such as "u/name" or "groups/slug".
	 * @return string
	 */
	public static function community_link( string $path ): string {
		return untrailingslashit( self::community_url() ) . '/' . ltrim( $path, '/' );
	}

	/**
	 * Published count across post types.
	 *
	 * @param string[] $post_types Post types.
	 * @return int
	 */
	private static function count_published( array $post_types ): int {
		global $wpdb;

		// Direct count: wp_count_posts() returns nothing for unregistered slugs like 'compro-stories-group'.
		$types = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Admin-only aggregate; placeholders built above.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ($types) AND post_status = 'publish'", $post_types ) );
		// phpcs:enable
	}

	/**
	 * Empty day => 0 map for the last N days, oldest first, in site time.
	 *
	 * @param int $days Number of days.
	 * @return array<string, int>
	 */
	public static function empty_days( int $days ): array {
		$today = current_datetime()->setTime( 0, 0 );
		$map   = array();

		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$map[ $today->modify( "-{$i} days" )->format( 'Y-m-d' ) ] = 0;
		}

		return $map;
	}

	/**
	 * Published posts per day for the last N days.
	 *
	 * @param string[] $post_types Post types.
	 * @param int      $days       Number of days.
	 * @return array<string, int>
	 */
	private static function daily_posts( array $post_types, int $days ): array {
		global $wpdb;

		$map   = self::empty_days( $days );
		$from  = array_key_first( $map ) . ' 00:00:00';
		$types = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Admin-only aggregate; placeholders built above.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(post_date) AS d, COUNT(*) AS c FROM {$wpdb->posts} WHERE post_type IN ($types) AND post_status = 'publish' AND post_date >= %s GROUP BY d", array_merge( $post_types, array( $from ) ) ) );
		// phpcs:enable

		foreach ( (array) $rows as $row ) {
			if ( isset( $map[ $row->d ] ) ) {
				$map[ $row->d ] = (int) $row->c;
			}
		}

		return $map;
	}

	/**
	 * Members of this site who joined per day for the last N days.
	 *
	 * @param int $days Number of days.
	 * @return array<string, int>
	 */
	private static function daily_members( int $days ): array {
		global $wpdb;

		$map    = self::empty_days( $days );
		$offset = (int) round( (float) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS );
		$from   = gmdate( 'Y-m-d H:i:s', strtotime( array_key_first( $map ) . ' 00:00:00 UTC' ) - $offset );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Admin-only aggregate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(DATE_ADD(u.user_registered, INTERVAL %d SECOND)) AS d, COUNT(*) AS c
				FROM {$wpdb->users} u
				INNER JOIN {$wpdb->usermeta} m ON m.user_id = u.ID AND m.meta_key = %s
				WHERE u.user_registered >= %s
				GROUP BY d",
				$offset,
				$wpdb->get_blog_prefix() . 'capabilities',
				$from
			)
		);
		// phpcs:enable

		foreach ( (array) $rows as $row ) {
			if ( isset( $map[ $row->d ] ) ) {
				$map[ $row->d ] = (int) $row->c;
			}
		}

		return $map;
	}

	/**
	 * Members seen on the community within the last week.
	 *
	 * @return int
	 */
	private static function count_active_members(): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Admin-only count on an indexed meta key.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = %s AND CAST(meta_value AS UNSIGNED) >= %d",
				Members::presence_meta_key(),
				time() - WEEK_IN_SECONDS
			)
		);
		// phpcs:enable
	}

	/**
	 * Headline numbers with a 14-day trend, each tied to the module that owns it.
	 *
	 * @return array<string, array>
	 */
	public static function get_stats(): array {
		$users = count_users();

		$stats = array(
			'members' => array(
				'label'  => __( 'Members', 'truecommunity' ),
				'icon'   => 'dashicons-admin-users',
				'value'  => (int) ( $users['total_users'] ?? 0 ),
				'trend'  => self::daily_members( 14 ),
				/* translators: %s: number of members active this week. */
				'note'   => sprintf( __( '%s active this week', 'truecommunity' ), number_format_i18n( self::count_active_members() ) ),
				'module' => '',
			),
			'stories' => array(
				'label'  => __( 'Stories', 'truecommunity' ),
				'icon'   => Modules::module_icons()['stories'],
				'value'  => self::count_published( self::STORY_TYPES ),
				'trend'  => self::daily_posts( self::STORY_TYPES, 14 ),
				'note'   => __( 'On feeds and in groups', 'truecommunity' ),
				'module' => 'stories',
			),
			'groups'  => array(
				'label'  => __( 'Groups', 'truecommunity' ),
				'icon'   => Modules::module_icons()['groups'],
				'value'  => self::count_published( array( 'compro_groups' ) ),
				'trend'  => self::daily_posts( array( 'compro_groups' ), 14 ),
				'note'   => __( 'Created by members', 'truecommunity' ),
				'module' => 'groups',
			),
			'courses' => array(
				'label'  => __( 'Courses', 'truecommunity' ),
				'icon'   => Modules::module_icons()['courses'],
				'value'  => self::count_published( array( 'compro-courses' ) ),
				'trend'  => self::daily_posts( array( 'compro-courses' ), 14 ),
				'note'   => __( 'Published courses', 'truecommunity' ),
				'module' => 'courses',
			),
		);

		/**
		 * Filter the dashboard numbers. Set "module" to tie a number to a module switch;
		 * "trend" is an optional date => count map.
		 *
		 * @param array<string, array> $stats Stat key => label, icon, value, trend, note, module.
		 */
		return (array) apply_filters( 'compro_dashboard_stats', $stats );
	}

	/**
	 * Setup steps an admin usually completes before inviting members.
	 *
	 * @return array<string, array>
	 */
	public static function get_checklist(): array {
		$mail    = Mail::get_settings();
		$modules = Modules::get_modules();

		$items = array(
			'name'    => array(
				'label' => __( 'Name your community and set its address', 'truecommunity' ),
				'done'  => false !== get_option( Configuration::OPTION_NAME ),
				'url'   => admin_url( 'admin.php?page=' . Configuration::PAGE_SLUG ),
			),
			'logo'    => array(
				'label' => __( 'Upload your brand logo', 'truecommunity' ),
				'done'  => '' !== General::get_logo( General::OPTION_LOGO_LIGHT )['url'],
				'url'   => admin_url( 'admin.php?page=' . General::PAGE_SLUG ),
			),
			'mail'    => array(
				'label' => __( 'Set the sender for community emails', 'truecommunity' ),
				'done'  => '' !== trim( (string) ( $mail['send_from_email'] ?? '' ) ),
				'url'   => admin_url( 'admin.php?page=' . Mail::PAGE_SLUG ),
			),
			'modules' => array(
				'label' => __( 'Choose which modules to run', 'truecommunity' ),
				'done'  => false !== get_option( Modules::OPTION_MODULES ),
				'url'   => admin_url( 'admin.php?page=' . Modules::PAGE_SLUG ),
			),
		);

		if ( ! empty( $modules['groups'] ) ) {
			$items['group'] = array(
				'label' => __( 'Create the first group', 'truecommunity' ),
				'done'  => self::count_published( array( 'compro_groups' ) ) > 0,
				'url'   => self::community_url(),
			);
		}

		/**
		 * Filter the setup checklist.
		 *
		 * @param array<string, array> $items Step key => label, done, url.
		 */
		return (array) apply_filters( 'compro_dashboard_checklist', $items );
	}

	/**
	 * Community profile link for a user, or '' when they have no community username.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	public static function profile_url( int $user_id ): string {
		$username = User_Profile::get_instance()->user_id_to_username( $user_id );

		return $username ? self::community_link( 'u/' . rawurlencode( $username ) ) : '';
	}

	/**
	 * Newest members with their community profile link.
	 *
	 * @param int $limit How many.
	 * @return array<int, array>
	 */
	private static function get_new_members( int $limit = 5 ): array {
		$users   = get_users(
			array(
				'number'  => $limit,
				// ID breaks ties between members registered in the same second (imports).
				'orderby' => array(
					'registered' => 'DESC',
					'ID'         => 'DESC',
				),
				'fields'  => array( 'ID', 'display_name', 'user_registered' ),
			)
		);
		$members = array();

		foreach ( $users as $user ) {
			$members[] = array(
				'id'         => (int) $user->ID,
				'name'       => $user->display_name,
				'registered' => strtotime( $user->user_registered . ' UTC' ),
				'profile'    => self::profile_url( (int) $user->ID ),
				'edit'       => get_edit_user_link( (int) $user->ID ),
			);
		}

		return $members;
	}

	/**
	 * Members who posted the most stories in the last 30 days.
	 *
	 * @param int $limit How many.
	 * @return array<int, array>
	 */
	private static function get_top_contributors( int $limit = 5 ): array {
		global $wpdb;

		$types = implode( ',', array_fill( 0, count( self::STORY_TYPES ), '%s' ) );
		$from  = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Admin-only aggregate; placeholders built above.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_author AS id, COUNT(*) AS c FROM {$wpdb->posts} WHERE post_type IN ($types) AND post_status = 'publish' AND post_date_gmt >= %s GROUP BY post_author ORDER BY c DESC LIMIT %d", array_merge( self::STORY_TYPES, array( $from, $limit ) ) ) );
		// phpcs:enable
		$out  = array();

		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'      => (int) $row->id,
				'name'    => get_the_author_meta( 'display_name', (int) $row->id ),
				'count'   => (int) $row->c,
				'profile' => self::profile_url( (int) $row->id ),
			);
		}

		return $out;
	}

	/**
	 * Groups ranked by a member status count.
	 *
	 * @param string $status Membership status (active, pending).
	 * @param int    $limit  How many.
	 * @return array<int, array>
	 */
	private static function get_groups_by_status( string $status, int $limit = 5 ): array {
		global $wpdb;

		$where = 'pending' === $status ? self::private_group_clause( 'gm.group_id' ) . self::not_site_admin_clause( 'gm.member_id' ) : '';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table; admin-only aggregate; $where from a constant table name and integer IDs.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT gm.group_id AS id, COUNT(*) AS c
				FROM %i gm
				INNER JOIN {$wpdb->posts} p ON p.ID = gm.group_id AND p.post_status = 'publish'" . self::site_member_join( 'gm.member_id' ) . "
				WHERE gm.status = %s{$where}
				GROUP BY gm.group_id
				ORDER BY c DESC
				LIMIT %d",
				$wpdb->prefix . 'compro_group_members',
				$status,
				$limit
			)
		);
		// phpcs:enable
		$out  = array();

		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'    => (int) $row->id,
				'title' => compro_plain_title( (int) $row->id ),
				'count' => (int) $row->c,
				'url'   => self::community_link( 'groups/' . get_post_field( 'post_name', (int) $row->id ) ),
			);
		}

		return $out;
	}

	/**
	 * Total pending join requests across all groups.
	 *
	 * @return int
	 */
	private static function count_pending_requests(): int {
		global $wpdb;

		$where = self::private_group_clause( 'gm.group_id' ) . self::not_site_admin_clause( 'gm.member_id' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table; admin-only count; $where from a constant table name and integer IDs.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i gm INNER JOIN {$wpdb->posts} p ON p.ID = gm.group_id AND p.post_status = 'publish'" . self::site_member_join( 'gm.member_id' ) . " WHERE gm.status = %s{$where}", $wpdb->prefix . 'compro_group_members', 'pending' ) );
		// phpcs:enable
	}

	/**
	 * Course members table.
	 *
	 * @return string
	 */
	private static function course_members_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'compro_course_members';
	}

	/**
	 * Student enrollments with a status, optionally only in the last N days.
	 *
	 * @param string $status Enrollment status (active, pending).
	 * @param int    $days   Look-back window; 0 for all time.
	 * @return int
	 */
	private static function count_enrollments( string $status, int $days = 0 ): int {
		global $wpdb;

		$since = $days ? " AND created_at >= DATE_SUB( NOW(), INTERVAL {$days} DAY )" : '';
		$where = 'pending' === $status ? self::reviewable_clause( 'cm.course_id' ) . self::not_site_admin_clause( 'cm.member_id' ) : '';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table; $since is built from an int, $where from a constant table name and integer IDs.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i cm INNER JOIN {$wpdb->posts} p ON p.ID = cm.course_id AND p.post_status = 'publish'" . self::site_member_join( 'cm.member_id' ) . " WHERE cm.role = 'student' AND cm.status = %s{$since}{$where}", self::course_members_table(), $status ) );
		// phpcs:enable
	}

	/**
	 * Courses ranked by student enrollments with a status.
	 *
	 * @param string $status Enrollment status (active, pending).
	 * @param int    $limit  How many.
	 * @return array<int, array>
	 */
	private static function get_courses_by_status( string $status, int $limit = 5 ): array {
		global $wpdb;

		$where = 'pending' === $status ? self::reviewable_clause( 'cm.course_id' ) . self::not_site_admin_clause( 'cm.member_id' ) : '';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table; admin-only aggregate; $where from a constant table name and integer IDs.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cm.course_id AS id, COUNT(*) AS c
				FROM %i cm
				INNER JOIN {$wpdb->posts} p ON p.ID = cm.course_id AND p.post_status = 'publish'" . self::site_member_join( 'cm.member_id' ) . "
				WHERE cm.role = 'student' AND cm.status = %s{$where}
				GROUP BY cm.course_id
				ORDER BY c DESC
				LIMIT %d",
				self::course_members_table(),
				$status,
				$limit
			)
		);
		// phpcs:enable
		$out  = array();

		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'    => (int) $row->id,
				'title' => compro_plain_title( (int) $row->id ),
				'count' => (int) $row->c,
				'url'   => self::community_link( 'courses/' . get_post_field( 'post_name', (int) $row->id ) ),
			);
		}

		return $out;
	}

	/**
	 * Student enrollments per day for the last N days.
	 *
	 * @param int $days Number of days.
	 * @return array<string, int>
	 */
	private static function daily_enrollments( int $days ): array {
		global $wpdb;

		$map   = self::empty_days( $days );
		$shift = self::db_clock_shift();
		$from  = gmdate( 'Y-m-d H:i:s', strtotime( array_key_first( $map ) . ' 00:00:00 UTC' ) - $shift );

		// created_at is stamped by the database clock, so shift it to site time before bucketing.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table; admin-only aggregate.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(DATE_ADD(created_at, INTERVAL %d SECOND)) AS d, COUNT(*) AS c FROM %i WHERE role = 'student' AND status = 'active' AND created_at >= %s GROUP BY d", $shift, self::course_members_table(), $from ) );
		// phpcs:enable

		foreach ( (array) $rows as $row ) {
			if ( isset( $map[ $row->d ] ) ) {
				$map[ $row->d ] = (int) $row->c;
			}
		}

		return $map;
	}

	/**
	 * Latest feed stories with author and a short excerpt.
	 *
	 * @param int $limit How many.
	 * @return array<int, array>
	 */
	private static function get_recent_stories( int $limit = 4 ): array {
		$posts   = get_posts(
			array(
				'post_type'      => 'compro-stories',
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
		$stories = array();

		foreach ( $posts as $post ) {
			// Space after block-level ends so paragraphs don't run together once tags are stripped.
			$html = preg_replace( '#</(p|div|li|h[1-6]|blockquote|pre|tr)>|<br\s*/?>#i', '$0 ', strip_shortcodes( $post->post_content ) );
			$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $html ) ) );

			$stories[] = array(
				'author_id' => (int) $post->post_author,
				'author'    => get_the_author_meta( 'display_name', (int) $post->post_author ),
				'profile'   => self::profile_url( (int) $post->post_author ),
				'excerpt'   => $text ? wp_trim_words( $text, 22, '…' ) : $post->post_title,
				'time'      => (int) get_post_time( 'U', true, $post ),
				'url'       => self::community_link( 'posts/' . (int) $post->ID ),
			);
		}

		return $stories;
	}

	/**
	 * Time-of-day greeting for the current admin.
	 *
	 * @return string
	 */
	private static function greeting(): string {
		$hour = (int) current_time( 'G' );
		$user = wp_get_current_user();
		$name = $user->first_name ? $user->first_name : $user->display_name;

		if ( $hour < 12 ) {
			/* translators: %s: first name. */
			return sprintf( __( 'Good morning, %s', 'truecommunity' ), $name );
		}

		if ( $hour < 18 ) {
			/* translators: %s: first name. */
			return sprintf( __( 'Good afternoon, %s', 'truecommunity' ), $name );
		}

		/* translators: %s: first name. */
		return sprintf( __( 'Good evening, %s', 'truecommunity' ), $name );
	}

	/**
	 * An even axis maximum at or above a value, so the midline tick is a whole number.
	 *
	 * @param int $max Largest value.
	 * @return int
	 */
	private static function nice_max( int $max ): int {
		if ( $max <= 4 ) {
			return 4;
		}

		$step = (int) pow( 10, floor( log10( $max ) ) );

		foreach ( array( 1, 2, 4, 6, 8, 10 ) as $m ) {
			$candidate = $step * $m;

			if ( $candidate >= $max && 0 === $candidate % 2 ) {
				return $candidate;
			}
		}

		return $step * 10;
	}

	/**
	 * Render one 30-day bar chart panel with a hover layer and a table view.
	 *
	 * @param string             $key      Panel key.
	 * @param string             $label    Series name.
	 * @param array<string, int> $series   Date => count.
	 * @param bool               $active   Whether the panel shows first.
	 * @param array<string, int> $previous Date => count for the 30 days before, oldest first; empty to skip the comparison.
	 * @return void
	 */
	private static function render_chart( string $key, string $label, array $series, bool $active, array $previous = array() ): void {
		$previous = count( $previous ) === count( $series ) ? array_values( array_map( 'intval', $previous ) ) : array();
		$w        = 720;
		$h        = 200;
		$left     = 32;
		$top      = 8;
		$plotw    = $w - $left;
		$ploth    = $h - $top - 24;
		$max      = self::nice_max( max( $series ) );
		$count    = count( $series );
		$slot     = $plotw / $count;
		$bar      = max( 4, $slot - 4 );
		$total    = array_sum( $series );
		$change   = $previous ? self::period_change( $total, array_sum( $previous ) ) : null;
		$busiest  = self::busiest_weekday( $series, $previous );
		$i        = 0;
		?>
		<div class="compro-dash__chart<?php echo $active ? ' is-active' : ''; ?>" data-panel="<?php echo esc_attr( $key ); ?>">
			<div class="compro-dash__chart-head">
				<?php
				$dates  = array_keys( $series );
				$before = array_sum( $previous );
				$range  = static function ( string $from, string $to ): string {
					return wp_date( 'M j', strtotime( $from . ' 12:00:00' ) ) . ' – ' . wp_date( 'M j', strtotime( $to . ' 12:00:00' ) );
				};
				$first  = strtotime( $dates[0] . ' 12:00:00 UTC' );
				?>
				<div class="compro-dash__chart-total">
					<p class="compro-dash__chart-label"><?php echo esc_html( $label ); ?></p>
					<div class="compro-dash__periods">
						<p class="compro-dash__period">
							<span class="compro-dash__period-name"><?php esc_html_e( 'Last 30 days', 'truecommunity' ); ?></span>
							<span class="compro-dash__chart-num"><?php echo esc_html( number_format_i18n( $total ) ); ?></span>
							<span class="compro-dash__period-dates"><?php echo esc_html( $range( $dates[0], $dates[ $count - 1 ] ) ); ?></span>
						</p>
						<?php if ( $previous ) : ?>
							<p class="compro-dash__period is-prev">
								<span class="compro-dash__period-name"><?php esc_html_e( 'The 30 days before', 'truecommunity' ); ?></span>
								<span class="compro-dash__chart-num"><?php echo esc_html( number_format_i18n( $before ) ); ?></span>
								<span class="compro-dash__period-dates"><?php echo esc_html( $range( gmdate( 'Y-m-d', $first - $count * DAY_IN_SECONDS ), gmdate( 'Y-m-d', $first - DAY_IN_SECONDS ) ) ); ?></span>
							</p>
						<?php endif; ?>
					</div>
					<?php if ( $previous && ( $total || $before ) ) : ?>
						<p class="compro-dash__change is-<?php echo esc_attr( $total > $before ? 'up' : ( $total < $before ? 'down' : 'flat' ) ); ?>"<?php echo null !== $change ? ' title="' . esc_attr( sprintf( /* translators: %s: percent change. */ __( '%s%% change', 'truecommunity' ), ( $change > 0 ? '+' : '' ) . number_format_i18n( $change ) ) ) . '"' : ''; ?>>
							<?php
							if ( $total > $before ) {
								/* translators: %s: how much higher than the 30 days before. */
								echo esc_html( sprintf( __( '↑ Up by %s from the 30 days before', 'truecommunity' ), number_format_i18n( $total - $before ) ) );
							} elseif ( $total < $before ) {
								/* translators: %s: how much lower than the 30 days before. */
								echo esc_html( sprintf( __( '↓ Down by %s from the 30 days before', 'truecommunity' ), number_format_i18n( $before - $total ) ) );
							} else {
								esc_html_e( 'Same as the 30 days before', 'truecommunity' );
							}
							?>
						</p>
					<?php endif; ?>
				</div>
				<?php if ( $busiest ) : ?>
					<p class="compro-dash__busiest">
						<span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span>
						<span>
							<?php
							$sentences = array(
								/* translators: %s: plural weekday name, e.g. "Sundays". */
								'stories'     => __( 'Most new stories are posted on %s', 'truecommunity' ),
								/* translators: %s: plural weekday name, e.g. "Sundays". */
								'engagement'  => __( 'Members comment and react the most on %s', 'truecommunity' ),
								/* translators: %s: plural weekday name, e.g. "Sundays". */
								'members'     => __( 'Most new members sign up on %s', 'truecommunity' ),
								/* translators: %s: plural weekday name, e.g. "Sundays". */
								'enrollments' => __( 'Most course enrollments happen on %s', 'truecommunity' ),
							);
							if ( isset( $sentences[ $key ] ) ) {
								echo esc_html( sprintf( $sentences[ $key ], $busiest['days'] ) );
							} else {
								/* translators: 1: series name, e.g. "XP earned", 2: plural weekday name, e.g. "Sundays". */
								echo esc_html( sprintf( __( '%1$s is highest on %2$s', 'truecommunity' ), $label, $busiest['days'] ) );
							}
							?>
							<small>
								<?php
								/* translators: 1: weekday name, 2: average on that day, 3: average on other days, 4: number of days looked at. */
								echo esc_html( sprintf( __( 'On average %2$s on a %1$s, %3$s on other days (last %4$s days)', 'truecommunity' ), $busiest['day'], number_format_i18n( $busiest['avg'], 1 ), number_format_i18n( $busiest['other'], 1 ), number_format_i18n( $count + count( $previous ) ) ) );
								?>
							</small>
						</span>
					</p>
				<?php endif; ?>
			</div>
			<div class="compro-dash__plot">
				<svg viewBox="0 0 <?php echo (int) $w; ?> <?php echo (int) $h; ?>" preserveAspectRatio="none" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: series name. */ __( '%s per day, last 30 days', 'truecommunity' ), $label ) ); ?>">
					<?php foreach ( array( 0, 0.5, 1 ) as $tick ) : ?>
						<?php $y = $top + $ploth - $tick * $ploth; ?>
						<line class="compro-dash__grid" x1="<?php echo (int) $left; ?>" x2="<?php echo (int) $w; ?>" y1="<?php echo esc_attr( $y ); ?>" y2="<?php echo esc_attr( $y ); ?>" />
						<text class="compro-dash__axis" x="<?php echo (int) ( $left - 8 ); ?>" y="<?php echo esc_attr( $y + 4 ); ?>" text-anchor="end"><?php echo esc_html( number_format_i18n( (int) round( $max * $tick ) ) ); ?></text>
					<?php endforeach; ?>
					<?php foreach ( $series as $date => $value ) : ?>
						<?php
						$x      = $left + $i * $slot + ( $slot - $bar ) / 2;
						$bh     = $value > 0 ? max( 3, $value / $max * $ploth ) : 0;
						$y      = $top + $ploth - $bh;
						$r      = min( 4, $bar / 2, $bh );
						$pretty = wp_date( get_option( 'date_format' ), strtotime( $date . ' 12:00:00' ) );
						?>
						<g class="compro-dash__bar" data-label="<?php echo esc_attr( $pretty ); ?>" data-value="<?php echo esc_attr( number_format_i18n( $value ) ); ?>">
							<rect class="compro-dash__hit" x="<?php echo esc_attr( $left + $i * $slot ); ?>" y="<?php echo (int) $top; ?>" width="<?php echo esc_attr( $slot ); ?>" height="<?php echo (int) $ploth; ?>" />
							<?php if ( $bh > 0 ) : ?>
								<path d="<?php echo esc_attr( sprintf( 'M%1$s,%2$s v%3$s a%4$s,%4$s 0 0 1 %4$s,-%4$s h%5$s a%4$s,%4$s 0 0 1 %4$s,%4$s v%6$s Z', round( $x, 2 ), round( $top + $ploth, 2 ), round( -( $bh - $r ), 2 ), round( $r, 2 ), round( $bar - 2 * $r, 2 ), round( $bh - $r, 2 ) ) ); ?>" />
							<?php endif; ?>
						</g>
						<?php ++$i; ?>
					<?php endforeach; ?>
				</svg>
				<div class="compro-dash__xaxis">
					<?php $dates = array_keys( $series ); ?>
					<span><?php echo esc_html( wp_date( 'M j', strtotime( $dates[0] . ' 12:00:00' ) ) ); ?></span>
					<span><?php echo esc_html( wp_date( 'M j', strtotime( $dates[ (int) floor( $count / 2 ) ] . ' 12:00:00' ) ) ); ?></span>
					<span><?php esc_html_e( 'Today', 'truecommunity' ); ?></span>
				</div>
				<div class="compro-dash__tip" hidden></div>
			</div>
			<details class="compro-dash__table">
				<summary><?php esc_html_e( 'View as table', 'truecommunity' ); ?></summary>
				<table>
					<thead><tr><th scope="col"><?php esc_html_e( 'Date', 'truecommunity' ); ?></th><th scope="col"><?php echo esc_html( $label ); ?></th><?php if ( $previous ) : ?><th scope="col"><?php esc_html_e( 'Previous 30 days', 'truecommunity' ); ?></th><?php endif; ?></tr></thead>
					<tbody>
						<?php $i = $count; ?>
						<?php foreach ( array_reverse( $series, true ) as $date => $value ) : ?>
							<?php --$i; ?>
							<tr><td><?php echo esc_html( wp_date( get_option( 'date_format' ), strtotime( $date . ' 12:00:00' ) ) ); ?></td><td><?php echo esc_html( number_format_i18n( $value ) ); ?></td><?php if ( $previous ) : ?><td><?php echo esc_html( number_format_i18n( $previous[ $i ] ) ); ?></td><?php endif; ?></tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</details>
		</div>
		<?php
	}

	/**
	 * Render the dashboard.
	 *
	 * @return void
	 */
	public function render_page(): void {
		$modules   = Modules::get_modules();
		$groups_on = ! empty( $modules['groups'] );
		$stats     = self::get_stats();
		$pending   =$groups_on ? self::count_pending_requests() : 0;
		$waiting   = $pending ? self::get_groups_by_status( 'pending', 50 ) : array();
		$popular   = $groups_on ? self::get_groups_by_status( 'active', 5 ) : array();
		$top       = ! empty( $modules['stories'] ) ? self::get_top_contributors() : array();
		$stories   = ! empty( $modules['stories'] ) ? self::get_recent_stories() : array();
		$members   = self::get_new_members();
		$logo      = General::get_logo( General::OPTION_LOGO_LIGHT )['url'];
		$url       = self::community_url();
		$charts    = array();

		if ( ! empty( $modules['stories'] ) ) {
			$charts['stories']    = self::chart_panel( __( 'Stories', 'truecommunity' ), __( 'New stories', 'truecommunity' ), self::daily_posts( self::STORY_TYPES, 60 ) );
			$charts['engagement'] = self::chart_panel( __( 'Engagement', 'truecommunity' ), __( 'Comments and reactions', 'truecommunity' ), self::daily_engagement( 60 ) );
		}
		$charts['members'] = self::chart_panel( __( 'Members', 'truecommunity' ), __( 'New members', 'truecommunity' ), self::daily_members( 60 ) );

		$courses_on     = ! empty( $modules['courses'] );
		$course_pending = $courses_on ? self::count_enrollments( 'pending' ) : 0;
		$course_waiting = $course_pending ? self::get_courses_by_status( 'pending', 50 ) : array();

		if ( $courses_on ) {
			$charts['enrollments'] = self::chart_panel( __( 'Enrollments', 'truecommunity' ), __( 'New enrollments', 'truecommunity' ), self::daily_enrollments( 60 ) );
		}

		/**
		 * Filter the activity chart panels.
		 *
		 * @param array<string, array> $charts Panel key => [ tab label, series label, date => count map for 30 days, optional date => count map for the 30 days before ].
		 * @param array<string, bool>  $modules Module states.
		 */
		$charts = (array) apply_filters( 'compro_dashboard_charts', $charts, $modules );

		?>
		<div class="wrap compro-dash">
			<h1 class="screen-reader-text"><?php esc_html_e( 'TrueCommunity Dashboard', 'truecommunity' ); ?></h1>

			<header class="compro-dash__header">
				<div class="compro-dash__id">
					<?php if ( $logo ) : ?>
						<img class="compro-dash__logo" src="<?php echo esc_url( $logo ); ?>" alt="" />
					<?php else : ?>
						<span class="compro-dash__logo compro-dash__logo--empty dashicons dashicons-groups" aria-hidden="true"></span>
					<?php endif; ?>
					<div>
						<p class="compro-dash__greeting"><?php echo esc_html( self::greeting() ); ?></p>
						<p class="compro-dash__title">
							<?php
							/* translators: %s: community name. */
							echo esc_html( sprintf( __( "Here's how %s is doing", 'truecommunity' ), Configuration::get_community_name() ) );
							?>
						</p>
					</div>
				</div>
				<div class="compro-dash__header-actions">
					<div class="compro-dash__address">
						<span class="compro-dash__live" aria-hidden="true"></span>
						<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( preg_replace( '#^https?://#', '', untrailingslashit( $url ) ) ); ?></a>
						<button type="button" class="compro-dash__copy" data-copy="<?php echo esc_attr( $url ); ?>" aria-label="<?php esc_attr_e( 'Copy community address', 'truecommunity' ); ?>">
							<span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
							<span class="compro-dash__copy-label"><?php esc_html_e( 'Copy', 'truecommunity' ); ?></span>
						</button>
					</div>
					<a class="compro-dash__btn" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener">
						<?php esc_html_e( 'Open community', 'truecommunity' ); ?>
						<span class="dashicons dashicons-arrow-right-alt" aria-hidden="true"></span>
					</a>
				</div>
			</header>

			<div class="compro-dash__bento">
				<?php foreach ( $stats as $key => $stat ) : ?>
					<?php
					$off = ! empty( $stat['module'] ) && empty( $modules[ $stat['module'] ] );
					?>
					<div class="compro-dash__tile compro-dash__kpi is-<?php echo esc_attr( sanitize_html_class( (string) $key ) ); ?><?php echo $off ? ' is-off' : ''; ?>">
						<div class="compro-dash__kpi-head">
							<span class="compro-dash__kpi-icon dashicons <?php echo esc_attr( $stat['icon'] ); ?>" aria-hidden="true"></span>
							<span class="compro-dash__kpi-label"><?php echo esc_html( $stat['label'] ); ?></span>
						</div>
						<p class="compro-dash__kpi-value"><?php echo $off ? '&mdash;' : esc_html( number_format_i18n( (int) $stat['value'] ) ); ?></p>
						<?php if ( $off ) : ?>
							<a class="compro-dash__kpi-note is-warn" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Modules::PAGE_SLUG ) ); ?>"><?php esc_html_e( 'Module is off — turn on', 'truecommunity' ); ?></a>
						<?php else : ?>
							<p class="compro-dash__kpi-note"><?php echo esc_html( $stat['note'] ); ?></p>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>

				<section class="compro-dash__tile compro-dash__activity">
					<header class="compro-dash__tile-head">
						<h2><?php esc_html_e( 'Activity', 'truecommunity' ); ?></h2>
						<?php if ( count( $charts ) > 1 ) : ?>
							<div class="compro-dash__seg" role="tablist" aria-label="<?php esc_attr_e( 'Chart metric', 'truecommunity' ); ?>">
								<?php $first = true; ?>
								<?php foreach ( $charts as $key => $chart ) : ?>
									<button type="button" role="tab" class="<?php echo $first ? 'is-active' : ''; ?>" aria-selected="<?php echo $first ? 'true' : 'false'; ?>" data-panel="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $chart[0] ); ?></button>
									<?php $first = false; ?>
								<?php endforeach; ?>
							</div>
						<?php endif; ?>
					</header>
					<?php $first = true; ?>
					<?php foreach ( $charts as $key => $chart ) : ?>
						<?php
						self::render_chart( $key, $chart[1], $chart[2], $first, (array) ( $chart[3] ?? array() ) );
						$first = false;
						?>
					<?php endforeach; ?>
				</section>

				<section class="compro-dash__tile compro-dash__attention">
					<header class="compro-dash__tile-head">
						<h2><?php esc_html_e( 'Needs your attention', 'truecommunity' ); ?></h2>
					</header>

					<?php if ( ! $pending && ! $course_pending ) : ?>
						<div class="compro-dash__allclear">
							<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
							<p class="compro-dash__strong"><?php esc_html_e( "You're all caught up", 'truecommunity' ); ?></p>
							<p class="compro-dash__muted"><?php esc_html_e( 'No group or course is waiting on a request.', 'truecommunity' ); ?></p>
						</div>
					<?php else : ?>
						<?php if ( $course_pending ) : ?>
							<div class="compro-dash__alert">
								<span class="compro-dash__alert-num"><?php echo esc_html( number_format_i18n( $course_pending ) ); ?></span>
								<div>
									<p class="compro-dash__strong"><?php echo esc_html( _n( 'Course enrollment request waiting', 'Course enrollment requests waiting', $course_pending, 'truecommunity' ) ); ?></p>
									<p class="compro-dash__muted"><?php esc_html_e( 'Course admins approve these on the course page.', 'truecommunity' ); ?></p>
								</div>
							</div>
							<ul class="compro-dash__list">
								<?php foreach ( $course_waiting as $course ) : ?>
									<li>
										<a href="<?php echo esc_url( $course['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $course['title'] ); ?></a>
										<span class="compro-dash__count"><?php echo esc_html( number_format_i18n( $course['count'] ) ); ?></span>
									</li>
								<?php endforeach; ?>
							</ul>
							<?php if ( count( $course_waiting ) > 5 ) : ?>
								<p class="compro-dash__scroll-hint">
									<?php
									/* translators: %s: number of courses. */
									echo esc_html( sprintf( __( '%s courses have requests — scroll the list to see all', 'truecommunity' ), number_format_i18n( count( $course_waiting ) ) ) );
									?>
								</p>
							<?php endif; ?>
						<?php endif; ?>
						<?php if ( $pending ) : ?>
							<div class="compro-dash__alert">
								<span class="compro-dash__alert-num"><?php echo esc_html( number_format_i18n( $pending ) ); ?></span>
								<div>
									<p class="compro-dash__strong"><?php echo esc_html( _n( 'Group join request waiting', 'Group join requests waiting', $pending, 'truecommunity' ) ); ?></p>
									<p class="compro-dash__muted"><?php esc_html_e( 'Group admins approve these on the group page.', 'truecommunity' ); ?></p>
								</div>
							</div>
							<ul class="compro-dash__list">
								<?php foreach ( $waiting as $group ) : ?>
									<li>
										<a href="<?php echo esc_url( $group['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $group['title'] ); ?></a>
										<span class="compro-dash__count"><?php echo esc_html( number_format_i18n( $group['count'] ) ); ?></span>
									</li>
								<?php endforeach; ?>
							</ul>
							<?php if ( count( $waiting ) > 5 ) : ?>
								<p class="compro-dash__scroll-hint">
									<?php
									/* translators: %s: number of groups. */
									echo esc_html( sprintf( __( '%s groups have requests — scroll the list to see all', 'truecommunity' ), number_format_i18n( count( $waiting ) ) ) );
									?>
								</p>
							<?php endif; ?>
						<?php endif; ?>
					<?php endif; ?>
				</section>

				<div class="compro-dash__duo">
					<?php if ( $courses_on ) : ?>
						<?php $top_courses = self::get_courses_by_status( 'active', 5 ); ?>
						<section class="compro-dash__tile compro-dash__learning">
							<header class="compro-dash__tile-head">
								<h2><span class="dashicons <?php echo esc_attr( Modules::module_icons()['courses'] ); ?>" aria-hidden="true"></span><?php esc_html_e( 'Learning', 'truecommunity' ); ?></h2>
								<a href="<?php echo esc_url( self::community_link( 'courses' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'All courses', 'truecommunity' ); ?></a>
							</header>
							<?php $active_courses = self::get_active_courses( 30, 5 ); ?>
							<p class="compro-dash__sub"><?php esc_html_e( 'Most active courses in the last 30 days', 'truecommunity' ); ?></p>
							<p class="compro-dash__sub-note"><?php self::has_topics() ? esc_html_e( 'Ranked by new students + lessons and topics completed + quizzes taken, added together.', 'truecommunity' ) : esc_html_e( 'Ranked by new students + lessons completed + quizzes taken, added together.', 'truecommunity' ); ?></p>
							<?php if ( $active_courses ) : ?>
								<?php $lead = max( 1, $active_courses[0]['total'] ); ?>
								<ul class="compro-dash__meter compro-dash__active-courses">
									<?php foreach ( $active_courses as $course ) : ?>
										<?php
										$parts = array();
										if ( $course['enrollments'] ) {
											/* translators: %s: number of students. */
											$parts[] = sprintf( _n( '%s new student', '%s new students', $course['enrollments'], 'truecommunity' ), number_format_i18n( $course['enrollments'] ) );
										}
										if ( $course['completions'] && self::has_topics() ) {
											/* translators: %s: number of lessons and topics completed. */
											$parts[] = sprintf( _n( '%s lesson or topic completed', '%s lessons and topics completed', $course['completions'], 'truecommunity' ), number_format_i18n( $course['completions'] ) );
										} elseif ( $course['completions'] ) {
											/* translators: %s: number of lessons completed. */
											$parts[] = sprintf( _n( '%s lesson completed', '%s lessons completed', $course['completions'], 'truecommunity' ), number_format_i18n( $course['completions'] ) );
										}
										if ( $course['quizzes'] ) {
											/* translators: %s: number of quiz submissions. */
											$parts[] = sprintf( _n( '%s quiz taken', '%s quizzes taken', $course['quizzes'], 'truecommunity' ), number_format_i18n( $course['quizzes'] ) );
										}
										?>
										<li>
											<div class="compro-dash__meter-row">
												<a href="<?php echo esc_url( $course['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $course['title'] ); ?></a>
											</div>
											<p class="compro-dash__muted"><?php echo esc_html( implode( ' · ', $parts ) ); ?></p>
											<span class="compro-dash__meter-track"><span style="width: <?php echo esc_attr( round( $course['total'] / $lead * 100, 1 ) ); ?>%"></span></span>
										</li>
									<?php endforeach; ?>
								</ul>
							<?php else : ?>
								<p class="compro-dash__empty"><?php esc_html_e( 'No new students, completed lessons or quizzes in the last 30 days.', 'truecommunity' ); ?></p>
							<?php endif; ?>
							<p class="compro-dash__sub"><?php esc_html_e( 'Most enrolled courses', 'truecommunity' ); ?></p>
							<?php if ( $top_courses ) : ?>
								<?php $lead = max( 1, $top_courses[0]['count'] ); ?>
								<ul class="compro-dash__meter">
									<?php foreach ( $top_courses as $course ) : ?>
										<li>
											<div class="compro-dash__meter-row">
												<a href="<?php echo esc_url( $course['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $course['title'] ); ?></a>
												<span class="compro-dash__count"><?php echo esc_html( number_format_i18n( $course['count'] ) ); ?></span>
											</div>
											<span class="compro-dash__meter-track"><span style="width: <?php echo esc_attr( round( $course['count'] / $lead * 100, 1 ) ); ?>%"></span></span>
										</li>
									<?php endforeach; ?>
								</ul>
							<?php else : ?>
								<p class="compro-dash__empty"><?php esc_html_e( 'No enrollments yet.', 'truecommunity' ); ?></p>
							<?php endif; ?>
						</section>
					<?php endif; ?>

					<?php
					/**
					 * Print extra dashboard tiles (e.g. from add-ons) beside Learning.
					 * Wrap each in <section class="compro-dash__tile">.
					 *
					 * @param array<string, bool> $modules Module states.
					 */
					do_action( 'compro_dashboard_tiles', $modules );
					?>
				</div>

				<section class="compro-dash__tile compro-dash__stories">
					<header class="compro-dash__tile-head">
						<h2><?php esc_html_e( 'Recent stories', 'truecommunity' ); ?></h2>
						<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View feed', 'truecommunity' ); ?></a>
					</header>
					<?php if ( $stories ) : ?>
						<ul class="compro-dash__feed">
							<?php foreach ( $stories as $story ) : ?>
								<li>
									<?php echo get_avatar( $story['author_id'], 36, '', '', array( 'class' => 'compro-dash__avatar' ) ); ?>
									<div class="compro-dash__feed-body">
										<p class="compro-dash__feed-meta">
											<?php if ( $story['profile'] ) : ?>
												<a class="compro-dash__strong" href="<?php echo esc_url( $story['profile'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $story['author'] ); ?></a>
											<?php else : ?>
												<span class="compro-dash__strong"><?php echo esc_html( $story['author'] ); ?></span>
											<?php endif; ?>
											<span class="compro-dash__muted">
												<?php
												/* translators: %s: human-readable time difference. */
												echo esc_html( sprintf( __( '%s ago', 'truecommunity' ), human_time_diff( $story['time'] ) ) );
												?>
											</span>
										</p>
										<a class="compro-dash__feed-text" href="<?php echo esc_url( $story['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $story['excerpt'] ); ?></a>
									</div>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php else : ?>
						<p class="compro-dash__empty"><?php echo empty( $modules['stories'] ) ? esc_html__( 'The Stories module is off.', 'truecommunity' ) : esc_html__( 'No stories yet. They will show up here as members post.', 'truecommunity' ); ?></p>
					<?php endif; ?>
				</section>

				<section class="compro-dash__tile compro-dash__top">
					<header class="compro-dash__tile-head">
						<h2><?php esc_html_e( 'Top contributors', 'truecommunity' ); ?></h2>
						<span class="compro-dash__muted"><?php esc_html_e( '30 days', 'truecommunity' ); ?></span>
					</header>
					<?php if ( $top ) : ?>
						<ol class="compro-dash__rank">
							<?php foreach ( $top as $n => $person ) : ?>
								<li>
									<span class="compro-dash__rank-n"><?php echo (int) $n + 1; ?></span>
									<?php echo get_avatar( $person['id'], 28, '', '', array( 'class' => 'compro-dash__avatar' ) ); ?>
									<?php if ( $person['profile'] ) : ?>
										<a class="compro-dash__rank-name" href="<?php echo esc_url( $person['profile'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $person['name'] ); ?></a>
									<?php else : ?>
										<span class="compro-dash__rank-name"><?php echo esc_html( $person['name'] ); ?></span>
									<?php endif; ?>
									<span class="compro-dash__count" title="<?php esc_attr_e( 'Stories', 'truecommunity' ); ?>"><?php echo esc_html( number_format_i18n( $person['count'] ) ); ?></span>
								</li>
							<?php endforeach; ?>
						</ol>
					<?php else : ?>
						<p class="compro-dash__empty"><?php echo empty( $modules['stories'] ) ? esc_html__( 'The Stories module is off.', 'truecommunity' ) : esc_html__( 'No stories in the last 30 days.', 'truecommunity' ); ?></p>
					<?php endif; ?>
				</section>

				<section class="compro-dash__tile compro-dash__people">
					<header class="compro-dash__tile-head">
						<h2><?php esc_html_e( 'Newest members', 'truecommunity' ); ?></h2>
						<a href="<?php echo esc_url( admin_url( 'users.php?orderby=registered&order=desc' ) ); ?>"><?php esc_html_e( 'View all', 'truecommunity' ); ?></a>
					</header>
					<?php if ( $members ) : ?>
						<ul class="compro-dash__rank">
							<?php foreach ( $members as $member ) : ?>
								<li>
									<?php echo get_avatar( $member['id'], 28, '', '', array( 'class' => 'compro-dash__avatar' ) ); ?>
									<a class="compro-dash__rank-name" href="<?php echo esc_url( $member['profile'] ? $member['profile'] : $member['edit'] ); ?>"<?php echo $member['profile'] ? ' target="_blank" rel="noopener"' : ''; ?>><?php echo esc_html( $member['name'] ); ?></a>
									<span class="compro-dash__muted">
										<?php
										/* translators: %s: human-readable time difference. */
										echo esc_html( sprintf( __( '%s ago', 'truecommunity' ), human_time_diff( $member['registered'] ) ) );
										?>
									</span>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php else : ?>
						<p class="compro-dash__empty"><?php esc_html_e( 'No members yet.', 'truecommunity' ); ?></p>
					<?php endif; ?>
				</section>

				<?php if ( $groups_on ) : ?>
					<section class="compro-dash__tile compro-dash__groups">
						<header class="compro-dash__tile-head">
							<h2><?php esc_html_e( 'Popular groups', 'truecommunity' ); ?></h2>
							<div class="compro-dash__seg" role="tablist" aria-label="<?php esc_attr_e( 'Rank groups by', 'truecommunity' ); ?>">
								<button type="button" role="tab" class="is-active" aria-selected="true" data-panel="members"><?php esc_html_e( 'By members', 'truecommunity' ); ?></button>
								<button type="button" role="tab" aria-selected="false" data-panel="posts"><?php esc_html_e( 'By posts', 'truecommunity' ); ?></button>
							</div>
						</header>
						<?php
						$panels = array(
							'members' => array( $popular, __( 'Members in each group', 'truecommunity' ), __( 'No group members yet.', 'truecommunity' ) ),
							'posts'   => array( self::get_groups_by_posts( 5 ), __( 'Posts in each group, all time', 'truecommunity' ), __( 'No group posts yet.', 'truecommunity' ) ),
						);
						?>
						<?php foreach ( $panels as $panel => $data ) : ?>
							<div class="compro-dash__group-panel<?php echo 'members' === $panel ? ' is-active' : ''; ?>" data-panel="<?php echo esc_attr( $panel ); ?>">
								<p class="compro-dash__sub-note"><?php echo esc_html( $data[1] ); ?></p>
								<?php if ( $data[0] ) : ?>
									<?php $lead = max( 1, $data[0][0]['count'] ); ?>
									<ul class="compro-dash__meter">
										<?php foreach ( $data[0] as $group ) : ?>
											<li>
												<div class="compro-dash__meter-row">
													<a href="<?php echo esc_url( $group['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $group['title'] ); ?></a>
													<span class="compro-dash__count"><?php echo esc_html( number_format_i18n( $group['count'] ) ); ?></span>
												</div>
												<span class="compro-dash__meter-track"><span style="width: <?php echo esc_attr( round( $group['count'] / $lead * 100, 1 ) ); ?>%"></span></span>
											</li>
										<?php endforeach; ?>
									</ul>
								<?php else : ?>
									<p class="compro-dash__empty"><?php echo esc_html( $data[2] ); ?></p>
								<?php endif; ?>
							</div>
						<?php endforeach; ?>
					</section>
				<?php endif; ?>

				<section class="compro-dash__tile compro-dash__mods<?php echo $groups_on ? '' : ' is-wide'; ?>">
					<header class="compro-dash__tile-head">
						<h2><?php esc_html_e( 'Modules', 'truecommunity' ); ?></h2>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Modules::PAGE_SLUG ) ); ?>"><?php esc_html_e( 'Manage', 'truecommunity' ); ?></a>
					</header>
					<ul class="compro-dash__chips">
						<?php foreach ( Modules::module_definitions() as $key => $def ) : ?>
							<?php
							$icon = ! empty( $def[2] ) ? $def[2] : ( Modules::module_icons()[ $key ] ?? 'dashicons-admin-plugins' );
							$on   = ! empty( $modules[ $key ] );
							?>
							<li class="<?php echo $on ? 'is-on' : 'is-off'; ?>">
								<span class="dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
								<?php echo esc_html( $def[0] ); ?>
								<span class="screen-reader-text"><?php echo $on ? esc_html__( '(on)', 'truecommunity' ) : esc_html__( '(off)', 'truecommunity' ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
				</section>
			</div>
		</div>
		<?php
	}

	/**
	 * Build a chart panel from a 60-day map: the last 30 days plus the 30 days before.
	 *
	 * @param string             $tab   Tab label.
	 * @param string             $label Series name.
	 * @param array<string, int> $map   Date => count for 60 days, oldest first.
	 * @return array
	 */
	public static function chart_panel( string $tab, string $label, array $map ): array {
		$half = (int) floor( count( $map ) / 2 );

		return array( $tab, $label, array_slice( $map, $half, null, true ), array_slice( $map, 0, $half, true ) );
	}

	/**
	 * Comments and reactions on stories per day for the last N days.
	 *
	 * @param int $days Number of days.
	 * @return array<string, int>
	 */
	private static function daily_engagement( int $days ): array {
		global $wpdb;

		$map   = self::empty_days( $days );
		$from  = array_key_first( $map ) . ' 00:00:00';
		$types = implode( ',', array_fill( 0, count( self::STORY_TYPES ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Admin-only aggregate; placeholders built above.
		$comments = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(c.comment_date) AS d, COUNT(*) AS c FROM {$wpdb->comments} c INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID AND p.post_type IN ($types) WHERE c.comment_approved = '1' AND c.comment_type = 'comment' AND c.comment_date >= %s GROUP BY d", array_merge( self::STORY_TYPES, array( $from ) ) ) );
		// phpcs:enable
		$likes     = self::daily_story_reactions( $wpdb->prefix . 'compro_post_likes', $from );
		$reactions = self::daily_story_reactions( $wpdb->prefix . 'compro_post_reactions', $from );

		foreach ( array_merge( (array) $comments, (array) $likes, (array) $reactions ) as $row ) {
			if ( isset( $map[ $row->d ] ) ) {
				$map[ $row->d ] += (int) $row->c;
			}
		}

		return $map;
	}

	/**
	 * Whole-percent change from the previous period, or null when there is nothing to compare with.
	 *
	 * @param int $current  Current total.
	 * @param int $previous Previous total.
	 * @return int|null
	 */
	private static function period_change( int $current, int $previous ): ?int {
		if ( $previous <= 0 ) {
			return null;
		}

		return (int) round( ( $current - $previous ) / $previous * 100 );
	}

	/**
	 * Weekday with the highest daily average, or empty when there is too little data to say.
	 *
	 * @param array<string, int> $series   Date => count, oldest first.
	 * @param int[]              $previous Counts for the same number of days before, oldest first.
	 * @return array{day?: string, days?: string, avg?: float, other?: float}
	 */
	private static function busiest_weekday( array $series, array $previous ): array {
		$sums  = array_fill( 0, 7, 0 );
		$days  = array_fill( 0, 7, 0 );
		$count = count( $series );
		$i     = 0;

		foreach ( $series as $date => $value ) {
			$ts  = strtotime( $date . ' 12:00:00 UTC' );
			$day = (int) gmdate( 'w', $ts );

			$sums[ $day ] += (int) $value;
			++$days[ $day ];

			if ( $previous ) {
				$prev_day           = (int) gmdate( 'w', $ts - $count * DAY_IN_SECONDS );
				$sums[ $prev_day ] += $previous[ $i ];
				++$days[ $prev_day ];
			}

			++$i;
		}

		if ( array_sum( $sums ) < 10 ) {
			return array();
		}

		$best = 0;
		$avg  = -1;

		foreach ( $sums as $day => $sum ) {
			if ( $days[ $day ] && $sum / $days[ $day ] > $avg ) {
				$avg  = $sum / $days[ $day ];
				$best = $day;
			}
		}

		$rest  = array_sum( $days ) - $days[ $best ];
		$names = array(
			__( 'Sundays', 'truecommunity' ),
			__( 'Mondays', 'truecommunity' ),
			__( 'Tuesdays', 'truecommunity' ),
			__( 'Wednesdays', 'truecommunity' ),
			__( 'Thursdays', 'truecommunity' ),
			__( 'Fridays', 'truecommunity' ),
			__( 'Saturdays', 'truecommunity' ),
		);

		return array(
			// 2024-01-07 was a Sunday (w = 0).
			'day'   => date_i18n( 'l', strtotime( '2024-01-07 12:00:00 UTC' ) + $best * DAY_IN_SECONDS, true ),
			'days'  => $names[ $best ],
			'avg'   => $avg,
			'other' => $rest ? ( array_sum( $sums ) - $sums[ $best ] ) / $rest : 0.0,
		);
	}

	/**
	 * Published courses ranked by new students, lesson / topic completions and quiz submissions in the last N days.
	 *
	 * @param int $days  Look-back window.
	 * @param int $limit How many.
	 * @return array<int, array>
	 */
	private static function get_active_courses( int $days, int $limit ): array {
		global $wpdb;

		$from    = current_datetime()->setTime( 0, 0 )->modify( '-' . ( $days - 1 ) . ' days' )->format( 'Y-m-d H:i:s' );
		$db_from = gmdate( 'Y-m-d H:i:s', strtotime( $from . ' UTC' ) - self::db_clock_shift() );
		$counts  = array();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin-only aggregates.
		$sources = array(
			// Enrollment created_at is stamped by the database clock.
			'enrollments' => $wpdb->get_results( $wpdb->prepare( "SELECT course_id AS id, COUNT(*) AS c FROM %i WHERE role = 'student' AND status = 'active' AND created_at >= %s GROUP BY course_id", self::course_members_table(), $db_from ) ),
			'quizzes'     => $wpdb->get_results( $wpdb->prepare( "SELECT q.post_parent AS id, COUNT(*) AS c FROM %i s INNER JOIN {$wpdb->posts} q ON q.ID = s.quiz_id WHERE s.status = 'completed' AND s.completed_at >= %s GROUP BY q.post_parent", $wpdb->prefix . 'compro_quiz_submissions', $from ) ),
		);
		// phpcs:enable

		$sources['completions'] = array();
		foreach ( Course_Activity::completions_by_course( $from, self::has_topics() ? array() : array( 'lesson' ) ) as $id => $c ) {
			$sources['completions'][] = (object) array(
				'id' => $id,
				'c'  => $c,
			);
		}

		foreach ( $sources as $source => $rows ) {
			foreach ( (array) $rows as $row ) {
				$id = (int) $row->id;

				if ( $id <= 0 ) {
					continue;
				}

				$counts[ $id ]            = $counts[ $id ] ?? array_fill_keys( array( 'enrollments', 'completions', 'quizzes' ), 0 );
				$counts[ $id ][ $source ] = (int) $row->c;
			}
		}

		if ( ! $counts ) {
			return array();
		}

		$published = get_posts(
			array(
				'post_type'      => 'compro-courses',
				'post_status'    => 'publish',
				'post__in'       => array_keys( $counts ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		$out       = array();

		foreach ( $published as $id ) {
			$out[] = array_merge(
				$counts[ $id ],
				array(
					'title' => compro_plain_title( $id ),
					'url'   => self::community_link( 'courses/' . get_post_field( 'post_name', $id ) ),
					'total' => array_sum( $counts[ $id ] ),
				)
			);
		}

		usort(
			$out,
			static function ( $a, $b ) {
				return $b['total'] <=> $a['total'];
			}
		);

		return array_slice( $out, 0, $limit );
	}

	/**
	 * SQL limiting rows to courses that take join requests; open courses hide the Join Requests tab.
	 *
	 * @param string $column Course ID column, e.g. "cm.course_id".
	 * @return string
	 */
	private static function reviewable_clause( string $column ): string {
		global $wpdb;

		return " AND EXISTS ( SELECT 1 FROM {$wpdb->prefix}compro_course_enrollment e WHERE e.course_id = {$column} AND e.enrollment_type IN ( 'private', 'locked' ) )";
	}

	/**
	 * Published groups with the most published posts, all time.
	 *
	 * @param int $limit How many.
	 * @return array<int, array>
	 */
	private static function get_groups_by_posts( int $limit = 5 ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table; admin-only aggregate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.entity_id AS id, COUNT(*) AS c
				FROM %i r
				INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id AND p.post_status = 'publish'
				INNER JOIN {$wpdb->posts} g ON g.ID = r.entity_id AND g.post_type = 'compro_groups' AND g.post_status = 'publish'
				WHERE r.type = 'group' AND r.status = 'active'
				GROUP BY r.entity_id
				ORDER BY c DESC
				LIMIT %d",
				$wpdb->prefix . 'compro_entity_relations',
				$limit
			)
		);
		// phpcs:enable
		$out  = array();

		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'    => (int) $row->id,
				'title' => compro_plain_title( (int) $row->id ),
				'count' => (int) $row->c,
				'url'   => self::community_link( 'groups/' . get_post_field( 'post_name', (int) $row->id ) ),
			);
		}

		return $out;
	}

	/**
	 * SQL leaving out site administrators, whose own requests need no approval.
	 *
	 * @param string $column Member ID column, e.g. "gm.member_id".
	 * @return string
	 */
	private static function not_site_admin_clause( string $column ): string {
		$ids = get_users( array( 'capability' => 'manage_options', 'fields' => 'ID' ) );

		// Super admins hold every capability without a role on the site.
		foreach ( is_multisite() ? get_super_admins() : array() as $login ) {
			$user  = get_user_by( 'login', $login );
			$ids[] = $user ? $user->ID : 0;
		}

		$ids = array_filter( array_unique( array_map( 'intval', $ids ) ) );

		return $ids ? " AND {$column} NOT IN ( " . implode( ',', $ids ) . ' )' : '';
	}

	/**
	 * Seconds to add to a database-clock timestamp (DEFAULT CURRENT_TIMESTAMP) to get site time.
	 *
	 * @return int
	 */
	private static function db_clock_shift(): int {
		global $wpdb;
		static $shift = null;

		if ( null === $shift ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Reads the server clock.
			$diff  = strtotime( current_time( 'mysql' ) . ' UTC' ) - strtotime( (string) $wpdb->get_var( 'SELECT NOW()' ) . ' UTC' );
			// phpcs:enable
			$shift = (int) ( round( $diff / 900 ) * 900 );
		}

		return $shift;
	}

	/**
	 * Likes or reactions per site day on stories and on comments under stories.
	 *
	 * @param string $table Likes or reactions table.
	 * @param string $from  Window start in site time.
	 * @return array<int, object>
	 */
	private static function daily_story_reactions( string $table, string $from ): array {
		global $wpdb;

		$shift = self::db_clock_shift();
		$types = implode( ',', array_fill( 0, count( self::STORY_TYPES ), '%s' ) );
		$args  = array_merge( array( $shift, $table ), self::STORY_TYPES, array( gmdate( 'Y-m-d H:i:s', strtotime( $from . ' UTC' ) - $shift ) ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table; admin-only aggregate; placeholders built above.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(DATE_ADD(r.created_at, INTERVAL %d SECOND)) AS d, COUNT(*) AS c
				FROM %i r
				LEFT JOIN {$wpdb->comments} cm ON r.type = 'comment' AND cm.comment_ID = r.post_id
				INNER JOIN {$wpdb->posts} p ON p.ID = IF( r.type = 'comment', cm.comment_post_ID, r.post_id ) AND p.post_type IN ($types)
				WHERE r.created_at >= %s
				GROUP BY d",
				$args
			)
		);
		// phpcs:enable
	}

	/**
	 * SQL limiting rows to private groups; only those show a Join Requests tab, and a privacy change keeps old requests.
	 *
	 * @param string $column Group ID column, e.g. "gm.group_id".
	 * @return string
	 */
	private static function private_group_clause( string $column ): string {
		global $wpdb;

		return " AND ( SELECT gp.privacy FROM {$wpdb->prefix}compro_group_privacy gp WHERE gp.group_id = {$column} ORDER BY gp.id DESC LIMIT 1 ) = 'private'";
	}

	/**
	 * Whether lesson topics exist; an add-on registers the post type, so without it topic completions are left out.
	 *
	 * @return bool
	 */
	private static function has_topics(): bool {
		return post_type_exists( 'compro_topics' );
	}

	/**
	 * SQL join keeping only users who belong to this site, as the group and course member pages count them.
	 *
	 * @param string $column User ID column, e.g. "gm.member_id".
	 * @return string
	 */
	private static function site_member_join( string $column ): string {
		global $wpdb;

		return " INNER JOIN {$wpdb->usermeta} sm ON sm.user_id = {$column} AND sm.meta_key = '" . esc_sql( $wpdb->get_blog_prefix() . 'capabilities' ) . "'";
	}
}
