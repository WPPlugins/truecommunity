<?php
/**
 * Admin Migration page.
 *
 * Browser-based batch user migration from wp_users to compro_users.
 * Provides a TrueCommunity submenu page and REST endpoints so admins can
 * migrate users without WP-Cron or WP-CLI. Already-migrated users are skipped.
 *
 * @package Compro
 */

namespace Compro\Classes\Settings;

use Compro\Traits\Singleton;
use Compro\Classes\Cron;
use Compro\Classes\User_Profile;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Migration.
 */
class Migration {

	use Singleton;

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	const REST_NAMESPACE = 'compro/v1';

	/**
	 * REST route for a single migration batch.
	 *
	 * @var string
	 */
	const REST_ROUTE = '/migrate-batch';

	/**
	 * REST route for migration stats.
	 *
	 * @var string
	 */
	const REST_STATS = '/migration-stats';

	/**
	 * Parent menu slug the migration page lives under.
	 *
	 * @var string
	 */
	const PARENT_SLUG = 'compro-settings';

	/**
	 * Submenu page slug.
	 *
	 * @var string
	 */
	const PAGE_SLUG = 'compro-migrate-users';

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
	 * Add "Migrate Community Users" under the TrueCommunity menu.
	 *
	 * @return void
	 */
	public function register_admin_page(): void {
		$this->page_hook = (string) add_submenu_page(
			self::PARENT_SLUG,
			__( 'Migrate Users', 'truecommunity' ),
			__( 'Migrate Users', 'truecommunity' ),
			self::required_capability(),
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue wp-api-fetch and attach our migration JS on our submenu page only.
	 *
	 * wp_add_inline_script 'after' guarantees our code runs after wp-api-fetch
	 * defines window.wp.apiFetch. DOMContentLoaded inside the script waits for
	 * the page body (rendered by render_page()) to be in the DOM.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_page_scripts( string $hook ): void {
		if ( $hook !== $this->page_hook ) {
			return;
		}

		wp_enqueue_script( 'wp-api-fetch' );

		// Inline data block — runs before wp-api-fetch so comproBatchData is set.
		wp_add_inline_script(
			'wp-api-fetch',
			'var comproBatchData = ' . wp_json_encode(
				array(
					'batchUrl' => rest_url( self::REST_NAMESPACE . self::REST_ROUTE ),
					'nonce'    => wp_create_nonce( 'wp_rest' ),
					'i18n'     => array(
						'paused'  => __( 'Migration paused. Click Start Migration to resume.', 'truecommunity' ),
						'done'    => __( 'Migration complete! All users have been migrated.', 'truecommunity' ),
						'error'   => __( 'An error occurred. Click Start Migration to retry.', 'truecommunity' ),
						'rerun'   => __( 'Re-run Migration Check', 'truecommunity' ),
					),
				)
			) . ';',
			'before'
		);

		// Main script — runs after wp-api-fetch, waits for DOM via DOMContentLoaded.
		wp_enqueue_script( 'compro-settings-migration', COMPRO_DIR_URL . '/assets/js/admin/settings-migration.js', array( 'wp-api-fetch', 'jquery' ), COMPRO_VERSION, true );
	}


	/**
	 * Register the REST endpoints for migration batch and stats.
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		$permission = array( 'permission_callback' => array( $this, 'rest_permission_check' ) );

		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array_merge(
				$permission,
				array(
					'methods'  => 'POST',
					'callback' => array( $this, 'rest_run_batch' ),
				)
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_STATS,
			array_merge(
				$permission,
				array(
					'methods'  => 'GET',
					'callback' => array( $this, 'rest_get_stats' ),
				)
			)
		);
	}

	/**
	 * Capability needed to migrate users: the user table is network-wide on multisite.
	 *
	 * @return string
	 */
	public static function required_capability(): string {
		return is_multisite() ? 'manage_network_users' : 'manage_options';
	}

	/**
	 * Permission callback — administrators only.
	 *
	 * @return bool|WP_Error
	 */
	public function rest_permission_check() {
		if ( ! current_user_can( self::required_capability() ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to run migrations.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * REST GET /migration-stats — return current migration counts.
	 *
	 * @return WP_REST_Response
	 */
	public function rest_get_stats(): WP_REST_Response {
		return new WP_REST_Response( $this->get_migration_counts(), 200 );
	}

	/**
	 * REST POST /migrate-batch — migrate one batch of non-migrated users.
	 *
	 * Uses LEFT JOIN so only users absent from compro_users are fetched,
	 * making every run idempotent regardless of prior progress or option state.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function rest_run_batch( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;

		$table = $wpdb->base_prefix . 'compro_users';

		$cache_key = compro_cache_key( 'Migration::rest_run_batch', array(), array( 'users' ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Anti-join against the plugin's users table; no WP API equivalent.
			$cached = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT u.ID
					 FROM {$wpdb->users} u
					 LEFT JOIN %i cu ON cu.user_id = u.ID
					 WHERE cu.user_id IS NULL
					 ORDER BY u.ID ASC
					 LIMIT %d",
					$table,
					Cron::BATCH_SIZE
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$user_ids = $cached;

		if ( empty( $user_ids ) ) {
			$counts = $this->get_migration_counts();
			return new WP_REST_Response(
				array(
					'done'      => true,
					'migrated'  => 0,
					'remaining' => 0,
					'total'     => $counts['total'],
				),
				200
			);
		}

		$user_profile = User_Profile::get_instance();
		foreach ( $user_ids as $user_id ) {
			$user_profile->user_migrate( (int) $user_id );
		}

		$counts = $this->get_migration_counts();

		return new WP_REST_Response(
			array(
				'done'      => ( 0 === $counts['remaining'] ),
				'migrated'  => count( $user_ids ),
				'remaining' => $counts['remaining'],
				'total'     => $counts['total'],
			),
			200
		);
	}

	/**
	 * Return total, migrated, and remaining user counts.
	 *
	 * @return array{total: int, migrated: int, remaining: int}
	 */
	private function get_migration_counts(): array {
		global $wpdb;

		$table    = $wpdb->base_prefix . 'compro_users';
		$cache_key = compro_cache_key( 'Migration::get_migration_counts', array(), array( 'users' ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Exact network user count; get_user_count() is cached and can be stale.
			$cached = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$total = (int) $cached;
		$cache_key = compro_cache_key( 'Migration::get_migration_counts:2', array() );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $table ) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$migrated = (int) $cached;
		$migrated = min( $migrated, $total );

		return array(
			'total'     => $total,
			'migrated'  => $migrated,
			'remaining' => max( 0, $total - $migrated ),
		);
	}

	/**
	 * Render the admin page HTML.
	 *
	 * @return void
	 */
	public function render_page(): void {
		$counts   = $this->get_migration_counts();
		$all_done = ( 0 === $counts['remaining'] );
		$percent  = $counts['total'] > 0
			? (int) round( ( $counts['migrated'] / $counts['total'] ) * 100 )
			: 100;
		?>
		<div class="wrap" id="compro-migration-wrap">
			<h1><?php esc_html_e( 'Migrate Community Users', 'truecommunity' ); ?></h1>
			<p>
				<?php esc_html_e( 'Migrates WordPress users into the community users table in batches. Already-migrated users are skipped automatically.', 'truecommunity' ); ?>
			</p>

			<table class="widefat striped" style="max-width:400px; margin-bottom:20px;">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Total WordPress Users', 'truecommunity' ); ?></th>
						<td id="compro-stat-total"><?php echo esc_html( number_format_i18n( $counts['total'] ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Already Migrated', 'truecommunity' ); ?></th>
						<td id="compro-stat-migrated"><?php echo esc_html( number_format_i18n( $counts['migrated'] ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Remaining', 'truecommunity' ); ?></th>
						<td id="compro-stat-remaining"><?php echo esc_html( number_format_i18n( $counts['remaining'] ) ); ?></td>
					</tr>
				</tbody>
			</table>

			<div style="max-width:400px; margin-bottom:16px;">
				<div style="background:#ddd; border-radius:4px; height:26px; overflow:hidden;">
					<div id="compro-migration-bar"
					     style="background:#2271b1; height:26px; width:<?php echo esc_attr( $percent ); ?>%; transition:width 0.4s ease; display:flex; align-items:center; justify-content:center; min-width:<?php echo $percent > 0 ? '32px' : '0'; ?>;">
						<span id="compro-migration-pct" style="color:#fff; font-size:12px; font-weight:600;">
							<?php echo esc_html( $percent ); ?>%
						</span>
					</div>
				</div>
			</div>

			<div id="compro-migration-status" style="margin-bottom:12px;"></div>

			<p>
				<button id="compro-migration-start" class="button <?php echo $all_done ? 'button-secondary' : 'button-primary'; ?>"<?php echo $all_done ? ' disabled' : ''; ?>>
					<?php
					if ( $all_done ) {
						esc_html_e( 'Re-run Migration Check', 'truecommunity' );
					} else {
						esc_html_e( 'Start Migration', 'truecommunity' );
					}
					?>
				</button>
				<button id="compro-migration-stop" class="button" style="display:none; margin-left:8px;">
					<?php esc_html_e( 'Pause', 'truecommunity' ); ?>
				</button>
				<?php if ( $all_done ) : ?>
					<span style="margin-left:10px; color:#46b450; font-weight:600;">
						&#10003; <?php esc_html_e( 'All users are migrated.', 'truecommunity' ); ?>
					</span>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}
}
