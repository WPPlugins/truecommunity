<?php
/**
 * Cron class.
 *
 * Schedules and runs user migration from wp_users to compro_users every minute.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Cron.
 * Handles cron schedule and user migration to compro_users.
 */
class Cron {

	use Singleton;

	/**
	 * Option name for last pulled user ID.
	 *
	 * @var string
	 */
	const OPTION_LAST_PULL_USER_ID = 'compro_last_pull_user_id';

	/**
	 * Cron event hook name.
	 *
	 * @var string
	 */
	const CRON_HOOK = 'compro_pull_users_to_compro_users';

	/**
	 * Custom cron schedule identifier.
	 *
	 * @var string
	 */
	const CRON_SCHEDULE = 'compro_every_fifteen_minutes';

	/**
	 * Batch size for users per run.
	 *
	 * @var int
	 */
	const BATCH_SIZE = 100;

	/**
	 * Max PHP runtime per cron run (seconds). Stop run and save progress when exceeded.
	 *
	 * @var int
	 */
	const RUNTIME_LIMIT_SEC = 20;

	/**
	 * Option value when all users are migrated.
	 *
	 * @var string
	 */
	const OPTION_VALUE_DONE = 'done';

	/**
	 * Transient key used as a concurrency lock for pull_users().
	 *
	 * @var string
	 */
	const LOCK_KEY = 'compro_pull_users_lock';

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		add_filter( 'cron_schedules', array( $this, 'add_cron_schedule' ) );
		add_action( self::CRON_HOOK, array( $this, 'pull_users' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ), 20 );
		// Fallback for sites where DISABLE_WP_CRON is true and no server cron is configured.
		add_action( 'shutdown', array( $this, 'maybe_run_as_fallback' ) );
	}

	/**
	 * Add custom "every 15 minutes" cron schedule.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules Cron schedules.
	 * @return array<string, array{interval: int, display: string}>
	 */
	public function add_cron_schedule( $schedules ) {
		$schedules[ self::CRON_SCHEDULE ] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 Minutes', 'truecommunity' ),
		);
		return $schedules;
	}

	/**
	 * Ensure the cron event is scheduled. Call on init and activation.
	 * Do not schedule if migration is already "done".
	 *
	 * @return void
	 */
	public function ensure_scheduled(): void {
		if ( self::OPTION_VALUE_DONE === get_option( self::OPTION_LAST_PULL_USER_ID, 0 ) ) {
			$this->unschedule();
			return;
		}
		if ( wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}
		wp_schedule_event( time(), self::CRON_SCHEDULE, self::CRON_HOOK );
	}

	/**
	 * Unschedule the cron event. Call on deactivation.
	 *
	 * @return void
	 */
	public function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Fallback runner for sites where DISABLE_WP_CRON is true and no server cron is configured.
	 * Fires on shutdown so it does not block page rendering. Uses a transient lock to run
	 * at most once per minute and prevent concurrent executions.
	 *
	 * @return void
	 */
	public function maybe_run_as_fallback(): void {
		// Only needed when WP-Cron is explicitly disabled.
		if ( ! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON ) {
			return;
		}

		// Skip background/non-frontend contexts — WP-Cron or CLI handles those.
		if ( wp_doing_cron() || wp_doing_ajax() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		if ( self::OPTION_VALUE_DONE === get_option( self::OPTION_LAST_PULL_USER_ID, 0 ) ) {
			return;
		}

		// Transient acts as both a rate limiter (once per ~minute) and a concurrency lock.
		if ( get_transient( self::LOCK_KEY ) ) {
			return;
		}
		set_transient( self::LOCK_KEY, 1, self::RUNTIME_LIMIT_SEC + 40 );

		$this->pull_users();
	}

	/**
	 * Cron callback: get last pull user ID, fetch users after it (ASC by ID), migrate to compro_users.
	 * Keeps pulling batches of BATCH_SIZE users until RUNTIME_LIMIT_SEC (20s) is reached or no users left.
	 * When no users left, sets option to "done" and unschedules cron.
	 *
	 * @return void
	 */
	public function pull_users(): void {
		global $wpdb;

		$opt = get_option( self::OPTION_LAST_PULL_USER_ID, 0 );
		if ( self::OPTION_VALUE_DONE === $opt ) {
			$this->unschedule();
			return;
		}

		$last_id = (int) $opt;
		$start   = time();

		while ( ( time() - $start ) < self::RUNTIME_LIMIT_SEC ) {
			$cache_key = compro_cache_key( 'Cron::pull_users', array( $last_id ), array( 'users' ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Keyset batch over every network user; get_users() has no ID cursor.
				$cached = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT ID, display_name, user_login FROM {$wpdb->users} WHERE ID > %d ORDER BY ID ASC LIMIT %d",
						$last_id,
						self::BATCH_SIZE
					),
					OBJECT_K
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$rows = compro_cache_copy( $cached );

			if ( empty( $rows ) ) {
				update_option( self::OPTION_LAST_PULL_USER_ID, self::OPTION_VALUE_DONE );
				$this->unschedule();
				return;
			}

			$max_id = max( array_map( 'intval', array_keys( $rows ) ) );
			$count  = count( $rows );

			$user_profile = User_Profile::get_instance();

			foreach ( $rows as $user_id => $row ) {
				$user_id = (int) $user_id;

				$user_profile->user_migrate( $user_id );

				if ( ( time() - $start ) >= self::RUNTIME_LIMIT_SEC ) {
					update_option( self::OPTION_LAST_PULL_USER_ID, $user_id );
					return;
				}
			}

			$last_id = $max_id;

			if ( $count < self::BATCH_SIZE ) {
				update_option( self::OPTION_LAST_PULL_USER_ID, self::OPTION_VALUE_DONE );
				$this->unschedule();
				return;
			}
		}

		update_option( self::OPTION_LAST_PULL_USER_ID, $last_id );
	}
}
