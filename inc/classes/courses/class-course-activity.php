<?php
/**
 * Course activity log.
 *
 * Dates each lesson and topic completion so admin reports can count course
 * activity over a time window. The completion lists in user meta keep no dates.
 *
 * @package Compro
 */

namespace Compro\Classes\Courses;

use Compro\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Course_Activity.
 */
class Course_Activity {

	use Singleton;

	/**
	 * Option holding the installed table schema version for this site.
	 *
	 * @var string
	 */
	const DB_OPTION = 'compro_course_activity_db';

	/**
	 * Current table schema version.
	 *
	 * @var string
	 */
	const DB_VERSION = '1';

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		add_action( 'admin_init', array( $this, 'maybe_install' ) );
		add_action( 'compro_lesson_completed', array( $this, 'on_lesson_completed' ), 10, 3 );
		// Fired by TrueCommunity Pro; never fires without it.
		add_action( 'comproplus_topic_completed', array( $this, 'on_topic_completed' ), 10, 4 );
	}

	/**
	 * Table name for the current site.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'compro_course_activity';
	}

	/**
	 * Create the table when missing, since plugin updates do not re-run activation.
	 *
	 * @return void
	 */
	public function maybe_install(): void {
		global $wpdb;

		if ( self::DB_VERSION === get_option( self::DB_OPTION ) ) {
			return;
		}

		$table           = self::table();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			course_id bigint(20) UNSIGNED NOT NULL,
			user_id bigint(20) UNSIGNED NOT NULL,
			object_type varchar(20) NOT NULL,
			object_id bigint(20) UNSIGNED NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY user_object (user_id, object_type, object_id),
			KEY course_created (course_id, created_at),
			KEY created_at (created_at)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( self::DB_OPTION, self::DB_VERSION );
	}

	/**
	 * Record a completion once per user and item, keeping the first date.
	 *
	 * @param string $object_type lesson or topic.
	 * @param int    $object_id   Lesson or topic ID.
	 * @param int    $course_id   Course the item belongs to.
	 * @param int    $user_id     Member who completed it.
	 * @return void
	 */
	public function record( string $object_type, int $object_id, int $course_id, int $user_id ): void {
		global $wpdb;

		if ( $object_id <= 0 || $course_id <= 0 || $user_id <= 0 ) {
			return;
		}

		$this->maybe_install();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table; IGNORE keeps the first completion date.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (course_id, user_id, object_type, object_id, created_at) VALUES (%d, %d, %s, %d, %s)',
				self::table(),
				$course_id,
				$user_id,
				$object_type,
				$object_id,
				current_time( 'mysql' )
			)
		);
		// phpcs:enable
	}

	/**
	 * Log a lesson completion.
	 *
	 * @param int $lesson_id Lesson.
	 * @param int $course_id Course.
	 * @param int $user_id   Member.
	 * @return void
	 */
	public function on_lesson_completed( $lesson_id, $course_id, $user_id ): void {
		$this->record( 'lesson', (int) $lesson_id, (int) $course_id, (int) $user_id );
	}

	/**
	 * Log a topic completion.
	 *
	 * @param int $topic_id  Topic.
	 * @param int $lesson_id Lesson the topic belongs to.
	 * @param int $course_id Course.
	 * @param int $user_id   Member.
	 * @return void
	 */
	public function on_topic_completed( $topic_id, $lesson_id, $course_id, $user_id ): void {
		$this->record( 'topic', (int) $topic_id, (int) $course_id, (int) $user_id );
	}

	/**
	 * Lessons and topics completed per course since a site-time date.
	 *
	 * @param string   $from  Start, Y-m-d H:i:s in site time.
	 * @param string[] $types Object types to count (lesson, topic); empty for all.
	 * @return array<int, int> Course ID => completions.
	 */
	public static function completions_by_course( string $from, array $types = array() ): array {
		global $wpdb;

		if ( self::DB_VERSION !== get_option( self::DB_OPTION ) ) {
			return array();
		}

		$where = $types ? ' AND object_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')' : '';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table; admin-only aggregate; $where holds placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT course_id AS id, COUNT(*) AS c FROM %i WHERE created_at >= %s{$where} GROUP BY course_id", array_merge( array( self::table(), $from ), $types ) ) );
		// phpcs:enable
		$out  = array();

		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->id ] = (int) $row->c;
		}

		return $out;
	}
}
