<?php
/**
 * Media folders for an entity's Photos and Files tabs.
 *
 * Keeps an index of every attachment on an entity's posts (one row per file)
 * so the tabs page in SQL, and lets members sort those files into nested folders.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use WP_REST_Controller;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Media_Folders.
 */
class Media_Folders extends WP_REST_Controller {

	use Singleton;

	/**
	 * Option holding the installed table schema version for this site.
	 *
	 * @var string
	 */
	const DB_OPTION = 'compro_media_folders_db';

	/**
	 * Current table schema version.
	 *
	 * @var string
	 */
	const DB_VERSION = '2';

	/**
	 * Owners a folder or file can belong to: a group, or a member's own Documents.
	 *
	 * @var string[]
	 */
	const ENTITY_TYPES = array( 'group', 'user' );

	/**
	 * Who may see a member's folder (same values as story visibility).
	 *
	 * @var string[]
	 */
	const PRIVACY_LEVELS = array( 'public', 'friends', 'only_me' );

	/**
	 * Who may see a group folder: every member, admins and moderators, or only its creator.
	 *
	 * @var string[]
	 */
	const GROUP_PRIVACY_LEVELS = array( 'members', 'mods', 'only_me' );

	/**
	 * Group post meta holding who may see the post (and so its files); absent = every member.
	 *
	 * @var string
	 */
	const GROUP_VISIBILITY_META = '_compro_group_visibility';

	/**
	 * Option holding the last post ID the index backfill reached, or 'done'.
	 *
	 * @var string
	 */
	const BACKFILL_OPTION = 'compro_media_index_backfill';

	/**
	 * Posts indexed per backfill batch.
	 *
	 * @var int
	 */
	const BACKFILL_BATCH = 200;

	/**
	 * Deepest folder level allowed (root folders are level 1).
	 *
	 * @var int
	 */
	const MAX_DEPTH = 5;

	/**
	 * Longest folder name allowed.
	 *
	 * @var int
	 */
	const NAME_MAX = 80;

	/**
	 * Post meta keys that change what a post contributes to the index.
	 *
	 * @var string[]
	 */
	const WATCHED_META = array( '_compro_post_images', '_compro_entity_id', '_compro_entity_type' );

	/**
	 * The namespace of this controller's route.
	 *
	 * @var string
	 */
	protected $namespace = COMPRO_REST_NAMESPACE;

	/**
	 * The base of this controller's route.
	 *
	 * @var string
	 */
	protected $rest_base = 'media-folders';

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'admin_init', array( $this, 'maybe_install' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'added_post_meta', array( $this, 'on_post_meta_change' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'on_post_meta_change' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'on_post_meta_change' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'on_before_delete_post' ), 10, 2 );
		add_action( 'delete_attachment', array( $this, 'on_delete_attachment' ) );
		add_action( 'deleted_user', array( $this, 'on_deleted_user' ) );
	}

	/**
	 * Folders table name for the current site.
	 *
	 * @return string
	 */
	public static function folders_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'compro_media_folders';
	}

	/**
	 * Media index table name for the current site.
	 *
	 * @return string
	 */
	public static function items_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'compro_media_items';
	}

	/**
	 * Create the tables when missing, since plugin updates do not re-run activation.
	 *
	 * @return void
	 */
	public function maybe_install(): void {
		global $wpdb;

		$installed = get_option( self::DB_OPTION );
		if ( self::DB_VERSION === $installed ) {
			return;
		}

		$folders         = self::folders_table();
		$items           = self::items_table();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $folders (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			entity_type varchar(20) NOT NULL DEFAULT 'group',
			entity_id bigint(20) UNSIGNED NOT NULL,
			kind varchar(10) NOT NULL,
			parent_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			name varchar(191) NOT NULL,
			privacy varchar(20) NOT NULL DEFAULT 'public',
			created_by bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY entity_parent (entity_id, entity_type, kind, parent_id),
			KEY parent_id (parent_id)
		) $charset_collate;
		CREATE TABLE $items (
			attachment_id bigint(20) UNSIGNED NOT NULL,
			post_id bigint(20) UNSIGNED NOT NULL,
			entity_type varchar(20) NOT NULL DEFAULT 'group',
			entity_id bigint(20) UNSIGNED NOT NULL,
			kind varchar(10) NOT NULL,
			folder_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			post_date datetime NOT NULL,
			PRIMARY KEY  (attachment_id),
			KEY listing (entity_id, entity_type, kind, folder_id, post_date),
			KEY post_id (post_id),
			KEY folder_id (folder_id)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( self::DB_OPTION, self::DB_VERSION, true );

		// Older schemas skipped members' own posts, so index everything again.
		if ( $installed ) {
			update_option( self::BACKFILL_OPTION, '0', true );
		} else {
			add_option( self::BACKFILL_OPTION, '0', '', true );
		}
	}

	/**
	 * Install the tables and index posts written before the index existed.
	 *
	 * @return void
	 */
	public function ensure_ready(): void {
		$this->maybe_install();

		if ( 'done' !== get_option( self::BACKFILL_OPTION ) ) {
			$this->backfill();
		}
	}

	/**
	 * Index existing posts a few batches per request, resuming where the last run stopped.
	 *
	 * @param int $max_batches Batches to run in this request.
	 * @return void
	 */
	public function backfill( int $max_batches = 10 ): void {
		global $wpdb;

		$cursor = get_option( self::BACKFILL_OPTION );
		if ( 'done' === $cursor ) {
			return;
		}
		$cursor = absint( $cursor );

		for ( $batch = 0; $batch < $max_batches; $batch++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time index backfill.
			$post_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_compro_post_images' AND post_id > %d ORDER BY post_id ASC LIMIT %d",
					$cursor,
					self::BACKFILL_BATCH
				)
			);

			foreach ( $post_ids as $post_id ) {
				$this->sync_post( (int) $post_id );
				$cursor = (int) $post_id;
			}

			if ( count( $post_ids ) < self::BACKFILL_BATCH ) {
				update_option( self::BACKFILL_OPTION, 'done', true );
				return;
			}

			update_option( self::BACKFILL_OPTION, (string) $cursor, true );
		}
	}

	/**
	 * Re-index a post when its attachments or entity change.
	 *
	 * @param int|int[] $meta_ids  Meta ID(s).
	 * @param int       $object_id Post ID.
	 * @param string    $meta_key  Meta key.
	 * @return void
	 */
	public function on_post_meta_change( $meta_ids, $object_id, $meta_key ): void {
		if ( in_array( $meta_key, self::WATCHED_META, true ) ) {
			$this->sync_post( (int) $object_id );
		}
	}

	/**
	 * Drop index rows and folders that belong to a post or entity being deleted.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post object.
	 * @return void
	 */
	public function on_before_delete_post( $post_id, $post = null ): void {
		global $wpdb;

		if ( self::DB_VERSION !== get_option( self::DB_OPTION ) ) {
			return;
		}

		$post = $post instanceof \WP_Post ? $post : get_post( $post_id );
		if ( ! $post ) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom tables; no WP API available.
		if ( 'compro_groups' === $post->post_type ) {
			$wpdb->delete( self::folders_table(), array( 'entity_id' => $post->ID, 'entity_type' => 'group' ), array( '%d', '%s' ) );
			$wpdb->delete( self::items_table(), array( 'entity_id' => $post->ID, 'entity_type' => 'group' ), array( '%d', '%s' ) );
			self::bust_cache();
		} elseif ( in_array( $post->post_type, self::indexed_post_types(), true ) ) {
			$orphans = $this->indexed_attachments( (int) $post->ID );
			$wpdb->delete( self::items_table(), array( 'post_id' => $post->ID ), array( '%d' ) );
			$this->rehome( $orphans, (int) $post->ID );
			self::bust_cache();
		}
		// phpcs:enable
	}

	/**
	 * Drop the index row of a deleted attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function on_delete_attachment( $attachment_id ): void {
		global $wpdb;

		if ( self::DB_VERSION !== get_option( self::DB_OPTION ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; no WP API available.
		if ( $wpdb->delete( self::items_table(), array( 'attachment_id' => absint( $attachment_id ) ), array( '%d' ) ) ) {
			self::bust_cache();
		}
	}

	/**
	 * Bring a post's index rows in line with its attachments, keeping the folders files were sorted into.
	 *
	 * @param int $post_id Story post ID.
	 * @return void
	 */
	public function sync_post( int $post_id ): void {
		global $wpdb;

		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, self::indexed_post_types(), true ) ) {
			return;
		}

		$this->maybe_install();

		$table = self::items_table();
		list( $entity_type, $entity_id ) = self::post_entity( $post );
		$ids        = array_values( array_unique( array_filter( array_map( 'absint', (array) get_post_meta( $post_id, '_compro_post_images', true ) ) ) ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Plugin custom table; IN list placeholders built inline.
		if ( ! $entity_id || ! $ids ) {
			$orphans = $this->indexed_attachments( $post_id );
			$wpdb->delete( $table, array( 'post_id' => $post_id ), array( '%d' ) );
			$this->rehome( $orphans, $post_id );
			self::bust_cache();
			return;
		}

		$in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// Files taken off the post leave the index, unless another post still shows them.
		$orphans = array_values( array_diff( $this->indexed_attachments( $post_id ), $ids ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE post_id = %d AND attachment_id NOT IN ( {$in} )", array_merge( array( $table, $post_id ), $ids ) ) );
		$this->rehome( $orphans, $post_id );

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_mime_type FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID IN ( {$in} )", $ids ) );

		$values = array();
		$args   = array( $table );
		foreach ( (array) $rows as $row ) {
			$values[] = '( %d, %d, %s, %d, %s, 0, %s )';
			array_push( $args, (int) $row->ID, $post_id, $entity_type, $entity_id, 0 === strpos( (string) $row->post_mime_type, 'image/' ) ? 'photo' : 'file', $post->post_date );
		}

		if ( $values ) {
			// A file keeps its folder unless it moved to another entity or changed kind.
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i ( attachment_id, post_id, entity_type, entity_id, kind, folder_id, post_date ) VALUES ' . implode( ', ', $values ) . '
					ON DUPLICATE KEY UPDATE
						folder_id = IF( entity_id = VALUES( entity_id ) AND entity_type = VALUES( entity_type ) AND kind = VALUES( kind ), folder_id, 0 ),
						post_id = VALUES( post_id ),
						entity_type = VALUES( entity_type ),
						entity_id = VALUES( entity_id ),
						kind = VALUES( kind ),
						post_date = VALUES( post_date )',
					$args
				)
			);
		}
		// phpcs:enable

		self::bust_cache();
	}

	/**
	 * Invalidate every cached plugin read.
	 *
	 * @return void
	 */
	public static function bust_cache(): void {
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

	/**
	 * SQL that keeps index rows the viewer may see: the post is published and, for
	 * group posts, still shared to a group the viewer belongs to; for members' own
	 * posts, the post's visibility lets the viewer in.
	 *
	 * @param int $viewer Viewing user ID.
	 * @return string Fully prepared JOIN + WHERE fragment (no placeholders left).
	 */
	private static function visible_items_sql( int $viewer ): string {
		global $wpdb;

		$is_admin = $viewer && user_can( $viewer, 'manage_options' );

		$member = $is_admin ? '1 = 1' : $wpdb->prepare(
			'EXISTS ( SELECT 1 FROM %i gm WHERE gm.group_id = mi.entity_id AND gm.member_id = %d AND gm.status = %s )',
			$wpdb->prefix . 'compro_group_members',
			$viewer,
			'active'
		);

		// Site admins see every member file except other people's Only Me.
		$own = $is_admin ? $wpdb->prepare(
			'( p.post_author = %d OR COALESCE( ( SELECT sv.visibility FROM %i sv WHERE sv.post_id = mi.post_id LIMIT 1 ), 1 ) <> 2 )',
			$viewer,
			$wpdb->prefix . 'compro_stories_visibility'
		) : $wpdb->prepare(
			"( p.post_author = %d
				OR COALESCE( ( SELECT sv.visibility FROM %i sv WHERE sv.post_id = mi.post_id LIMIT 1 ), 1 ) = 1
				OR ( COALESCE( ( SELECT sv.visibility FROM %i sv WHERE sv.post_id = mi.post_id LIMIT 1 ), 1 ) = 3
					AND EXISTS ( SELECT 1 FROM %i f WHERE ( ( f.user_id = p.post_author AND f.friend_user_id = %d ) OR ( f.friend_user_id = p.post_author AND f.user_id = %d ) ) AND f.status IN ( 'approved', 'approve', '2' ) ) ) )",
			$viewer,
			$wpdb->prefix . 'compro_stories_visibility',
			$wpdb->prefix . 'compro_stories_visibility',
			$wpdb->prefix . 'compro_friends',
			$viewer,
			$viewer
		);

		$shared = $wpdb->prepare(
			'EXISTS ( SELECT 1 FROM %i er WHERE er.post_id = mi.post_id AND er.entity_id = mi.entity_id AND er.type = mi.entity_type AND er.status = %s )',
			$wpdb->prefix . 'compro_entity_relations',
			'active'
		);

		// A group post (and so its files) can be limited to admins and moderators, or to its author.
		$group_post = self::group_post_visible_sql( 'mi.post_id', 'p.post_author', 'mi.entity_id', $viewer );

		return "INNER JOIN {$wpdb->posts} p ON p.ID = mi.post_id AND p.post_status = 'publish'
			INNER JOIN {$wpdb->posts} att ON att.ID = mi.attachment_id
			WHERE ( ( mi.entity_type = 'user' AND {$own} )
				OR ( mi.entity_type <> 'user' AND {$shared} AND ( mi.entity_type <> 'group' OR ( {$member} AND {$group_post} ) ) ) )";
	}

	/**
	 * Build the WHERE tail and its values for an item listing.
	 *
	 * @param array $args Listing arguments (entity_id, type, kind, folder_id, search).
	 * @return array{0:string,1:array} SQL tail and its placeholder values.
	 */
	private static function items_where( array $args ): array {
		global $wpdb;

		$sql    = ' AND mi.kind = %s';
		$values = array( (string) $args['kind'] );

		// 'any' with no entity lists every owner the viewer can see (the Documents directory).
		if ( 'any' !== $args['type'] ) {
			$sql     .= ' AND mi.entity_type = %s';
			$values[] = (string) $args['type'];
		}
		if ( $args['entity_id'] ) {
			$sql     .= ' AND mi.entity_id = %d';
			$values[] = (int) $args['entity_id'];
		}

		// With the Groups module off, the directory lists members' files only.
		if ( 'any' === $args['type'] && ! $args['groups_on'] ) {
			$sql .= " AND mi.entity_type = 'user'";
		}

		// Every group's files ("My Groups"): only groups the viewer belongs to, site admins included.
		if ( 'group' === $args['type'] && ! $args['entity_id'] ) {
			$sql     .= ' AND EXISTS ( SELECT 1 FROM %i mg WHERE mg.group_id = mi.entity_id AND mg.member_id = %d AND mg.status = %s )';
			$values[] = $wpdb->prefix . 'compro_group_members';
			$values[] = (int) $args['viewer'];
			$values[] = 'active';
		}

		if ( '' !== $args['search'] ) {
			// Search covers every folder of the entity.
			$sql     .= " AND EXISTS ( SELECT 1 FROM {$wpdb->posts} a WHERE a.ID = mi.attachment_id AND a.post_title LIKE %s )";
			$values[] = '%' . $wpdb->esc_like( $args['search'] ) . '%';
		} elseif ( null !== $args['folder_id'] ) {
			$sql     .= ' AND mi.folder_id = %d';
			$values[] = (int) $args['folder_id'];
		}

		return array( $sql, $values );
	}

	/**
	 * Normalize item listing arguments.
	 *
	 * @param array $args Raw arguments.
	 * @return array
	 */
	private static function normalize_item_args( array $args ): array {
		$orderby = $args['orderby'] ?? 'date';

		return array(
			'entity_id' => absint( $args['entity_id'] ?? 0 ),
			'type'      => sanitize_key( $args['type'] ?? 'group' ) ?: 'group',
			'kind'      => 'photo' === ( $args['kind'] ?? '' ) ? 'photo' : 'file',
			'folder_id' => isset( $args['folder_id'] ) && null !== $args['folder_id'] ? absint( $args['folder_id'] ) : null,
			'search'    => trim( (string) ( $args['search'] ?? '' ) ),
			'per_page'  => min( 101, max( 1, absint( $args['per_page'] ?? 20 ) ) ),
			// Cursor: the last file of the previous page (0 = start); replaces page when set.
			'last_item_id' => absint( $args['last_item_id'] ?? 0 ),
			'orderby'   => in_array( $orderby, array( 'date', 'title' ), true ) ? $orderby : 'date',
			'order'     => 'ASC' === strtoupper( (string) ( $args['order'] ?? '' ) ) ? 'ASC' : 'DESC',
			// Visibility depends on who is looking, so the viewer is part of every cache key.
			'viewer'    => isset( $args['viewer'] ) ? absint( $args['viewer'] ) : get_current_user_id(),
			// Part of the cache key so turning the Groups module off shows at once.
			'groups_on' => Settings\Modules::is_enabled( 'groups' ),
		);
	}

	/**
	 * One page of an entity's indexed files, newest post first.
	 *
	 * @param array $args entity_id (0 = any), type (group|user|any), kind (photo|file), folder_id (null = every folder), search, last_item_id, per_page, orderby (date|title), order.
	 * @return array[] Rows of id, post_id, author, date, folder_id, entity_type and entity_id.
	 */
	public static function query_items( array $args ): array {
		global $wpdb;

		self::get_instance()->ensure_ready();

		$f         = self::normalize_item_args( $args );
		$cache_key = compro_cache_key( 'Media_Folders::query_items', array( $f ), array( 'posts' ) );
		$rows      = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );

		if ( ! $found ) {
			list( $where, $values ) = self::items_where( $f );

			$order = 'title' === $f['orderby']
				? "att.post_title {$f['order']}, mi.attachment_id {$f['order']}"
				: "mi.post_date {$f['order']}, mi.attachment_id {$f['order']}";

			if ( $f['last_item_id'] ) {
				$cursor_value = 'title' === $f['orderby']
					? $wpdb->prepare( "SELECT c.post_title FROM {$wpdb->posts} c WHERE c.ID = %d", $f['last_item_id'] )
					: $wpdb->prepare( 'SELECT c.post_date FROM %i c WHERE c.attachment_id = %d', self::items_table(), $f['last_item_id'] );

				$where .= self::cursor_sql( 'title' === $f['orderby'] ? 'att.post_title' : 'mi.post_date', $cursor_value, 'mi.attachment_id', $f['last_item_id'], $f['order'] );
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom tables; fragments are prepared or hold placeholders only; ORDER BY is whitelisted.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT mi.attachment_id, mi.post_id, mi.folder_id, mi.entity_type, mi.entity_id, p.post_author, p.post_date FROM %i mi ' . self::visible_items_sql( $f['viewer'] ) . $where . " ORDER BY {$order} LIMIT %d",
					array_merge( array( self::items_table() ), $values, array( $f['per_page'] ) )
				)
			);
			// phpcs:enable
			wp_cache_set( $cache_key, compro_cache_copy( $rows ), COMPRO_CACHE_GROUP );
		}

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'          => (int) $row->attachment_id,
				'post_id'     => (int) $row->post_id,
				'author'      => (int) $row->post_author,
				'date'        => $row->post_date,
				'folder_id'   => (int) $row->folder_id,
				'entity_type' => $row->entity_type,
				'entity_id'   => (int) $row->entity_id,
			);
		}

		return $out;
	}

	/**
	 * Number of indexed files matching a listing.
	 *
	 * @param array $args Same as query_items(); last_item_id and per_page are ignored.
	 * @return int
	 */
	public static function count_items( array $args ): int {
		global $wpdb;

		self::get_instance()->ensure_ready();

		$f = self::normalize_item_args( $args );
		unset( $f['per_page'], $f['last_item_id'], $f['orderby'], $f['order'] );

		$cache_key = compro_cache_key( 'Media_Folders::count_items', array( $f ), array( 'posts' ) );
		$total     = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );

		if ( ! $found ) {
			list( $where, $values ) = self::items_where( $f );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom tables; fragments are prepared or hold placeholders only.
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i mi ' . self::visible_items_sql( $f['viewer'] ) . $where,
					array_merge( array( self::items_table() ), $values )
				)
			);
			// phpcs:enable
			wp_cache_set( $cache_key, $total, COMPRO_CACHE_GROUP );
		}

		return (int) $total;
	}

	/**
	 * Put a new post's files of one kind into a folder.
	 *
	 * @param int $post_id   Story post ID.
	 * @param int $folder_id Folder ID.
	 * @return void
	 */
	public static function assign_post_items( int $post_id, int $folder_id ): void {
		global $wpdb;

		$folder = self::get_folder( $folder_id );
		if ( ! $folder ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; no WP API available.
		$wpdb->update(
			self::items_table(),
			array( 'folder_id' => $folder_id ),
			array(
				'post_id'     => $post_id,
				'entity_id'   => (int) $folder->entity_id,
				'entity_type' => $folder->entity_type,
				'kind'        => $folder->kind,
			),
			array( '%d' ),
			array( '%d', '%d', '%s', '%s' )
		);

		// A post saved into a folder takes the folder's privacy, like the files already there.
		self::set_posts_privacy( array( $post_id ), self::folder_privacy( $folder ) );
		self::bust_cache();
	}

	/**
	 * A folder row, or null when it does not exist.
	 *
	 * @param int $folder_id Folder ID.
	 * @return object|null
	 */
	public static function get_folder( int $folder_id ) {
		global $wpdb;

		if ( $folder_id <= 0 ) {
			return null;
		}

		self::get_instance()->maybe_install();

		$cache_key = compro_cache_key( 'Media_Folders::get_folder', array( $folder_id ) );
		$row       = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::folders_table(), $folder_id ) );
			wp_cache_set( $cache_key, $row ? clone $row : null, COMPRO_CACHE_GROUP );
		}

		return $row ? clone $row : null;
	}

	/**
	 * A folder and its ancestors, root first.
	 *
	 * @param int $folder_id Folder ID.
	 * @return object[]
	 */
	public static function get_path( int $folder_id ): array {
		$path = array();
		$seen = array();

		while ( $folder_id > 0 && ! isset( $seen[ $folder_id ] ) && count( $path ) <= self::MAX_DEPTH ) {
			$seen[ $folder_id ] = true;
			$folder             = self::get_folder( $folder_id );
			if ( ! $folder ) {
				break;
			}
			array_unshift( $path, $folder );
			$folder_id = (int) $folder->parent_id;
		}

		return $path;
	}

	/**
	 * Levels of folders below a folder (0 when it has no subfolders).
	 *
	 * @param int $folder_id Folder ID.
	 * @return int
	 */
	private static function subtree_height( int $folder_id ): int {
		global $wpdb;

		$height = 0;
		$level  = array( $folder_id );

		while ( $level && $height <= self::MAX_DEPTH ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Write-path check; IN list placeholders built inline.
			$level = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE parent_id IN ( ' . implode( ', ', array_fill( 0, count( $level ), '%d' ) ) . ' )', array_merge( array( self::folders_table() ), $level ) ) );
			if ( $level ) {
				++$height;
			}
		}

		return $height;
	}

	/**
	 * Register the routes for the objects of the controller.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$entity_args = array(
			'entity_id' => array(
				'description' => __( 'Group or member ID the folders belong to.', 'truecommunity' ),
				'type'        => 'integer',
				'required'    => true,
				'minimum'     => 1,
			),
			'type'      => array(
				'description' => __( 'Entity type: a group, or a member\'s own Documents.', 'truecommunity' ),
				'type'        => 'string',
				'default'     => 'group',
				'enum'        => self::ENTITY_TYPES,
			),
			'kind'      => array(
				'description' => __( 'Which tab the folders belong to.', 'truecommunity' ),
				'type'        => 'string',
				'required'    => true,
				'enum'        => array( 'photo', 'file' ),
			),
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array_merge(
						$entity_args,
						array(
							'parent'   => array(
								'description' => __( 'Folder whose subfolders to list (0 for the top level).', 'truecommunity' ),
								'type'        => 'integer',
								'default'     => 0,
								'minimum'     => 0,
							),
							'last_item_id' => array(
								'description'       => __( 'Last folder ID of the previous page for cursor-based pagination.', 'truecommunity' ),
								'type'              => 'integer',
								'default'           => 0,
								'sanitize_callback' => 'absint',
								'validate_callback' => 'rest_validate_request_arg',
							),
							'per_page' => array(
								'description' => __( 'Maximum number of folders to return.', 'truecommunity' ),
								'type'        => 'integer',
								'default'     => 24,
								'minimum'     => 1,
								'maximum'     => 100,
							),
						)
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => array_merge(
						$entity_args,
						array(
							'parent' => array(
								'description' => __( 'Folder to create the new folder in (0 for the top level).', 'truecommunity' ),
								'type'        => 'integer',
								'default'     => 0,
								'minimum'     => 0,
							),
							'name'    => array(
								'description' => __( 'Folder name.', 'truecommunity' ),
								'type'        => 'string',
								'required'    => true,
							),
							'privacy' => array(
								'description' => __( 'Who can see a top-level folder (members: public, friends, only_me; groups: members, mods, only_me); subfolders follow their parent.', 'truecommunity' ),
								'type'        => 'string',
								'enum'        => array_values( array_unique( array_merge( self::PRIVACY_LEVELS, self::GROUP_PRIVACY_LEVELS ) ) ),
							),
						)
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => array(
						'name'   => array(
							'description' => __( 'New folder name.', 'truecommunity' ),
							'type'        => 'string',
						),
						'parent'  => array(
							'description' => __( 'Folder to move this folder into (0 for the top level).', 'truecommunity' ),
							'type'        => 'integer',
							'minimum'     => 0,
						),
						'privacy' => array(
							'description' => __( 'Who can see a top-level folder; applies to everything inside it.', 'truecommunity' ),
							'type'        => 'string',
							'enum'        => array_values( array_unique( array_merge( self::PRIVACY_LEVELS, self::GROUP_PRIVACY_LEVELS ) ) ),
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/move',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'move_items' ),
					'permission_callback' => array( $this, 'move_items_permissions_check' ),
					'args'                => array_merge(
						$entity_args,
						array(
							'attachment_ids' => array(
								'description' => __( 'Files to move.', 'truecommunity' ),
								'type'        => 'array',
								'required'    => true,
								'items'       => array( 'type' => 'integer' ),
							),
							'folder_id'      => array(
								'description' => __( 'Destination folder (0 for the top level).', 'truecommunity' ),
								'type'        => 'integer',
								'required'    => true,
								'minimum'     => 0,
							),
						)
					),
				),
			)
		);
	}

	/**
	 * The current user's role in a group, or null when not an active member.
	 *
	 * @param int $group_id Group ID.
	 * @param int $user_id  User ID.
	 * @return string|null
	 */
	private static function member_role( int $group_id, int $user_id ) {
		global $wpdb;

		$cache_key = compro_cache_key( 'Media_Folders::member_role', array( $group_id, $user_id ) );
		$role      = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$role = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT role FROM %i WHERE group_id = %d AND member_id = %d AND status = 'active' LIMIT 1",
					$wpdb->prefix . 'compro_group_members',
					$group_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $role, COMPRO_CACHE_GROUP );
		}

		return $role;
	}

	/**
	 * Whether a user runs the group: site admin, group admin or moderator.
	 *
	 * @param int $group_id Group ID.
	 * @param int $user_id  User ID.
	 * @return bool
	 */
	public static function is_group_staff( int $group_id, int $user_id ): bool {
		if ( ! $user_id ) {
			return false;
		}
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		return in_array( self::member_role( $group_id, $user_id ), array( 'admin', 'moderator' ), true );
	}

	/**
	 * Whether a user may add folders and files to one tab of a group.
	 *
	 * @param int    $group_id Group ID.
	 * @param string $kind     photo or file.
	 * @param int    $user_id  User ID.
	 * @return bool
	 */
	public static function can_add( int $group_id, string $kind, int $user_id, string $type = 'group' ): bool {
		// A member's own Documents: only that member adds to them.
		if ( 'user' === $type ) {
			return $user_id > 0 && $group_id === $user_id;
		}

		return compro_user_can_group_action( $group_id, $user_id, 'photo' === $kind ? 'media' : 'document' );
	}

	/**
	 * Whether a user runs an entity's media: group staff, or the member who owns the Documents.
	 *
	 * @param string $type      group or user.
	 * @param int    $entity_id Entity ID.
	 * @param int    $user_id   User ID.
	 * @return bool
	 */
	public static function is_entity_staff( string $type, int $entity_id, int $user_id ): bool {
		if ( 'user' === $type ) {
			return $user_id > 0 && ( $entity_id === $user_id || user_can( $user_id, 'manage_options' ) );
		}

		return self::is_group_staff( $entity_id, $user_id );
	}

	/**
	 * Whether a user may rename, move or delete a folder: its creator (still allowed to add) or group staff.
	 *
	 * @param object $folder  Folder row.
	 * @param int    $user_id User ID.
	 * @return bool
	 */
	public static function can_manage_folder( $folder, int $user_id ): bool {
		if ( self::is_entity_staff( $folder->entity_type, (int) $folder->entity_id, $user_id ) ) {
			return true;
		}

		return (int) $folder->created_by === $user_id && self::can_add( (int) $folder->entity_id, $folder->kind, $user_id, $folder->entity_type );
	}

	/**
	 * Whether two members are approved connections.
	 *
	 * @param int $user_a User A.
	 * @param int $user_b User B.
	 * @return bool
	 */
	public static function are_friends( int $user_a, int $user_b ): bool {
		global $wpdb;

		if ( ! $user_a || ! $user_b ) {
			return false;
		}

		$cache_key = compro_cache_key( 'Media_Folders::are_friends', array( min( $user_a, $user_b ), max( $user_a, $user_b ) ) );
		$found_row = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$found_row = (bool) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT 1 FROM %i WHERE ( ( user_id = %d AND friend_user_id = %d ) OR ( user_id = %d AND friend_user_id = %d ) ) AND status IN ( 'approved', 'approve', '2' ) LIMIT 1",
					$wpdb->prefix . 'compro_friends',
					$user_a,
					$user_b,
					$user_b,
					$user_a
				)
			);
			wp_cache_set( $cache_key, $found_row, COMPRO_CACHE_GROUP );
		}

		return (bool) $found_row;
	}

	/**
	 * Folder privacy levels a viewer may see on one member's Documents.
	 *
	 * @param int $owner_id Member who owns the Documents.
	 * @param int $viewer   Viewing user ID.
	 * @return string[]
	 */
	public static function visible_privacies( int $owner_id, int $viewer ): array {
		if ( $viewer && $viewer === $owner_id ) {
			return self::PRIVACY_LEVELS;
		}
		// Site admins see everything but another member's Only Me.
		if ( $viewer && user_can( $viewer, 'manage_options' ) ) {
			return array( 'public', 'friends' );
		}

		return self::are_friends( $owner_id, $viewer ) ? array( 'public', 'friends' ) : array( 'public' );
	}

	/**
	 * Whether a user may open a folder.
	 *
	 * @param object $folder Folder row.
	 * @param int    $viewer User ID.
	 * @return bool
	 */
	public static function can_view_folder( $folder, int $viewer ): bool {
		if ( 'user' === $folder->entity_type ) {
			return in_array( $folder->privacy, self::visible_privacies( (int) $folder->entity_id, $viewer ), true );
		}

		if ( ! $viewer ) {
			return false;
		}
		// Site admins open every group folder except someone else's Only Me.
		if ( user_can( $viewer, 'manage_options' ) ) {
			return 'only_me' !== self::folder_privacy( $folder ) || (int) $folder->created_by === $viewer;
		}
		if ( ! compro_has_user_group_access_permission( (int) $folder->entity_id, $viewer ) ) {
			return false;
		}

		// Restricted group folders: admins and moderators, or only the member who made it.
		$privacy = self::folder_privacy( $folder );
		if ( 'only_me' === $privacy ) {
			return (int) $folder->created_by === $viewer;
		}
		if ( 'mods' === $privacy ) {
			return (int) $folder->created_by === $viewer || self::is_group_staff( (int) $folder->entity_id, $viewer );
		}

		return true;
	}

	/**
	 * Permission helper: the current user may see the entity's media.
	 *
	 * @param int    $entity_id Group or member ID.
	 * @param string $type      group or user.
	 * @return true|WP_Error
	 */
	private function check_view_access( int $entity_id, string $type = 'group' ) {
		$logged_in = compro_rest_logged_in_check();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		if ( 'user' === $type ) {
			if ( ! get_userdata( $entity_id ) ) {
				return new WP_Error( 'rest_entity_not_found', __( 'Member not found.', 'truecommunity' ), array( 'status' => 404 ) );
			}

			return true;
		}

		if ( 'compro_groups' !== get_post_type( $entity_id ) ) {
			return new WP_Error( 'rest_entity_not_found', __( 'Group not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}

		if ( current_user_can( 'manage_options' ) || compro_has_user_group_access_permission( $entity_id, get_current_user_id() ) ) {
			return true;
		}

		return new WP_Error( 'rest_entity_blocked', __( 'You do not have access permission to this group.', 'truecommunity' ), array( 'status' => 403 ) );
	}

	/**
	 * Permission helper: the folder of the request exists and the user may see it.
	 *
	 * @param WP_REST_Request $request Request with an id.
	 * @return object|WP_Error Folder row.
	 */
	private function get_viewable_folder( $request ) {
		$folder = self::get_folder( absint( $request['id'] ) );
		if ( ! $folder ) {
			return new WP_Error( 'rest_folder_not_found', __( 'Folder not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}

		$access = $this->check_view_access( (int) $folder->entity_id, $folder->entity_type );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		// A private folder looks the same as a missing one.
		if ( ! self::can_view_folder( $folder, get_current_user_id() ) ) {
			return new WP_Error( 'rest_folder_not_found', __( 'Folder not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}

		return $folder;
	}

	/**
	 * A parent folder of the given entity and tab, or an error (0 means the top level).
	 *
	 * @param int    $parent_id Parent folder ID.
	 * @param int    $entity_id Group or member ID.
	 * @param string $kind      photo or file.
	 * @param string $type      group or user.
	 * @return object|null|WP_Error Folder row, null for the top level.
	 */
	private function resolve_parent( int $parent_id, int $entity_id, string $kind, string $type = 'group' ) {
		if ( 0 === $parent_id ) {
			return null;
		}

		$parent = self::get_folder( $parent_id );
		if ( ! $parent || (int) $parent->entity_id !== $entity_id || $parent->entity_type !== $type || $parent->kind !== $kind || ! self::can_view_folder( $parent, get_current_user_id() ) ) {
			return new WP_Error( 'rest_folder_not_found', __( 'Folder not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}

		return $parent;
	}

	/**
	 * Check if a given request can list folders.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return $this->check_view_access( absint( $request['entity_id'] ), (string) $request['type'] );
	}

	/**
	 * List one level of folders, with the open folder's path.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$group_id = absint( $request['entity_id'] );
		$kind     = (string) $request['kind'];
		$type     = (string) $request['type'];
		$parent   = $this->resolve_parent( absint( $request['parent'] ), $group_id, $kind, $type );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}

		$this->ensure_ready();

		$user_id = get_current_user_id();
		$args    = array(
			'entity_id' => $group_id,
			'type'      => $type,
			'kind'      => $kind,
			'parent'    => $parent ? (int) $parent->id : 0,
			'privacy'   => 'user' === $type ? self::visible_privacies( $group_id, $user_id ) : array(),
			// Group folders: restricted ones only for those they are open to.
			'group_sql' => 'group' === $type ? 'AND ' . self::group_folder_visible_sql( '', $group_id, $user_id ) : '',
			'last_item_id' => absint( $request['last_item_id'] ),
			'per_page'  => min( 100, max( 1, absint( $request['per_page'] ) ) ),
		);

		$per_page     = $args['per_page'];
		$last_item_id = $args['last_item_id'];

		$folders  = $this->build_folders_query( $args );
		$has_more = count( $folders ) > $per_page;

		if ( $has_more ) {
			$folders = array_slice( $folders, 0, $per_page );
		}

		$items = $this->prepare_folders_for_response( $folders );

		// Get metadata using get_folders_metadata method (same pattern as Groups and Courses).
		$meta_data = $this->get_folders_metadata( $last_item_id, $per_page, $args );

		$meta = array(
			'total'    => isset( $meta_data['total_items'] ) ? $meta_data['total_items'] : 0,
			'has_more' => isset( $meta_data['has_more'] ) ? $meta_data['has_more'] : false,
		);
		if ( isset( $meta_data['last_item_id'] ) && ! empty( $meta_data['last_item_id'] ) && $meta['has_more'] ) {
			$meta['last_item_id'] = $meta_data['last_item_id'];
		}

		$total = $meta['total'];

		$response = rest_ensure_response(
			array(
				'items'       => $items,
				'meta'        => $meta,
				'folder'      => $parent ? $this->prepare_folder_for_response( $parent ) : null,
				'path'        => $parent ? $this->prepare_path_for_response( (int) $parent->id ) : array(),
				'permissions' => array(
					'can_add'    => self::can_add( $group_id, $kind, $user_id, $type ),
					'can_manage' => self::is_entity_staff( $type, $group_id, $user_id ),
					'can_nest'   => count( $parent ? self::get_path( (int) $parent->id ) : array() ) < self::MAX_DEPTH,
				),
			)
		);
		$response->header( 'X-WP-Total', $total );
		$response->header( 'X-WP-TotalPages', (int) ceil( $total / $per_page ) );

		return $response;
	}

	/**
	 * One page of folders under a parent, by name.
	 *
	 * @param array $args entity_id, kind, parent, last_item_id, per_page.
	 * @return object[]
	 */
	private function build_folders_query( array $args ): array {
		global $wpdb;

		$cache_key = compro_cache_key( 'Media_Folders::build_folders_query', array( $args ) );
		$rows      = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			list( $privacy_sql, $privacy ) = self::privacy_filter( $args );

			// Cursor: folders after the last one of the previous page, by name.
			$cursor_sql   = '';
			$last_item_id = absint( $args['last_item_id'] ?? 0 );
			if ( $last_item_id ) {
				$cursor_sql = self::cursor_sql( 'name', $wpdb->prepare( 'SELECT c.name FROM %i c WHERE c.id = %d', self::folders_table(), $last_item_id ), 'id', $last_item_id, 'ASC' );
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table; $privacy_sql holds placeholders only, group_sql and cursor_sql are prepared.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE entity_id = %d AND entity_type = %s AND kind = %s AND parent_id = %d {$privacy_sql} {$args['group_sql']} {$cursor_sql} ORDER BY name ASC, id ASC LIMIT %d",
					array_merge(
						array( self::folders_table(), $args['entity_id'], $args['type'], $args['kind'], $args['parent'] ),
						$privacy,
						array( $args['per_page'] )
					)
				)
			);
			// phpcs:enable
			wp_cache_set( $cache_key, compro_cache_copy( $rows ), COMPRO_CACHE_GROUP );
		}

		return (array) $rows;
	}

	/**
	 * Number of folders under a parent.
	 *
	 * @param array $args entity_id, kind, parent.
	 * @return int
	 */
	private function get_folders_total( array $args ): int {
		global $wpdb;

		$cache_key = compro_cache_key( 'Media_Folders::get_folders_total', array( $args['entity_id'], $args['type'], $args['kind'], $args['parent'], $args['privacy'], $args['group_sql'] ) );
		$total     = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			list( $privacy_sql, $privacy ) = self::privacy_filter( $args );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table; $privacy_sql holds placeholders only, group_sql is prepared.
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE entity_id = %d AND entity_type = %s AND kind = %s AND parent_id = %d {$privacy_sql} {$args['group_sql']}",
					array_merge( array( self::folders_table(), $args['entity_id'], $args['type'], $args['kind'], $args['parent'] ), $privacy )
				)
			);
			// phpcs:enable
			wp_cache_set( $cache_key, $total, COMPRO_CACHE_GROUP );
		}

		return (int) $total;
	}

	/**
	 * Privacy condition for a folder listing (members' Documents only).
	 *
	 * @param array $args Listing arguments with a privacy list (empty = no filter).
	 * @return array{0:string,1:string[]} SQL tail with placeholders and its values.
	 */
	private static function privacy_filter( array $args ): array {
		$privacy = array_values( (array) ( $args['privacy'] ?? array() ) );
		if ( ! $privacy ) {
			return array( '', array() );
		}

		return array( 'AND privacy IN ( ' . implode( ', ', array_fill( 0, count( $privacy ), '%s' ) ) . ' )', $privacy );
	}

	/**
	 * Get metadata for the folders collection (can be used without API request).
	 *
	 * @param int   $last_item_id Optional. Last folder ID to calculate has_more.
	 * @param int   $per_page     Optional. Number of folders per page.
	 * @param array $args         Optional. Folder listing arguments.
	 * @return array Array with 'total_items', 'has_more', 'last_item_id' on success.
	 */
	public function get_folders_metadata( int $last_item_id = 0, int $per_page = 24, array $args = array() ): array {
		$meta_args = $args;
		unset( $meta_args['last_item_id'], $meta_args['per_page'] );

		$total = $this->get_folders_total( $meta_args );

		$has_more             = false;
		$current_page_last_id = null;

		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			$query_args = array_merge(
				$meta_args,
				array(
					'last_item_id' => $last_item_id,
					'per_page'     => $per_page + 1,
				)
			);

			// Fetch per_page + 1 to see if there are more folders available.
			$check_rows = $this->build_folders_query( $query_args );
			$has_more   = count( $check_rows ) > $per_page;

			if ( $has_more && ! empty( $check_rows ) && count( $check_rows ) > $per_page ) {
				$current_page_last_id = isset( $check_rows[ $per_page - 1 ]->id )
					? (int) $check_rows[ $per_page - 1 ]->id
					: null;
			}
		} else {
			$has_more = $total > $per_page;

			if ( $has_more ) {
				$check_rows = $this->build_folders_query( array_merge( $meta_args, array( 'per_page' => $per_page ) ) );
				if ( ! empty( $check_rows ) ) {
					$last_item            = end( $check_rows );
					$current_page_last_id = $last_item ? (int) $last_item->id : null;
				}
			}
		}

		$return_array = array(
			'total_items' => $total,
			'has_more'    => $has_more,
		);

		if ( $has_more && ! empty( $current_page_last_id ) ) {
			$return_array['last_item_id'] = $current_page_last_id;
		}

		return $return_array;
	}

	/**
	 * File count, subfolder count and newest photo of each folder, in three grouped queries.
	 *
	 * @param int[] $folder_ids Folder IDs.
	 * @return array<int, array{files:int, folders:int, cover:int}>
	 */
	private function get_folder_stats( array $folder_ids ): array {
		global $wpdb;

		$stats = array();
		foreach ( $folder_ids as $id ) {
			$stats[ $id ] = array( 'files' => 0, 'folders' => 0, 'cover' => 0 );
		}
		if ( ! $folder_ids ) {
			return $stats;
		}

		$viewer    = get_current_user_id();
		$cache_key = compro_cache_key( 'Media_Folders::get_folder_stats', array( $folder_ids, $viewer ), array( 'posts' ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( $found ) {
			return $cached;
		}

		$in = implode( ', ', array_fill( 0, count( $folder_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Cached above; IN list placeholders built inline.
		$files = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT mi.folder_id, COUNT(*) AS c, MAX( mi.attachment_id ) AS cover FROM %i mi ' . self::visible_items_sql( $viewer ) . " AND mi.folder_id IN ( {$in} ) GROUP BY mi.folder_id",
				array_merge( array( self::items_table() ), $folder_ids )
			)
		);
		$subs  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT parent_id, COUNT(*) AS c FROM %i WHERE parent_id IN ( {$in} ) GROUP BY parent_id",
				array_merge( array( self::folders_table() ), $folder_ids )
			)
		);
		// phpcs:enable

		foreach ( (array) $files as $row ) {
			$stats[ (int) $row->folder_id ]['files'] = (int) $row->c;
			$stats[ (int) $row->folder_id ]['cover'] = (int) $row->cover;
		}
		foreach ( (array) $subs as $row ) {
			$stats[ (int) $row->parent_id ]['folders'] = (int) $row->c;
		}

		wp_cache_set( $cache_key, $stats, COMPRO_CACHE_GROUP );

		return $stats;
	}

	/**
	 * Prepare a page of folders for the REST response.
	 *
	 * @param object[] $folders Folder rows.
	 * @return array[]
	 */
	private function prepare_folders_for_response( array $folders ): array {
		$stats = $this->get_folder_stats( array_map( 'intval', wp_list_pluck( $folders, 'id' ) ) );
		cache_users( array_unique( array_map( 'intval', wp_list_pluck( $folders, 'created_by' ) ) ) );

		$items = array();
		foreach ( $folders as $folder ) {
			$items[] = $this->prepare_folder_for_response( $folder, $stats[ (int) $folder->id ] ?? null );
		}

		return $items;
	}

	/**
	 * Prepare one folder for the REST response.
	 *
	 * @param object     $folder Folder row.
	 * @param array|null $stats  Counts from get_folder_stats() (looked up when null).
	 * @return array
	 */
	private function prepare_folder_for_response( $folder, $stats = null ): array {
		if ( null === $stats ) {
			$all   = $this->get_folder_stats( array( (int) $folder->id ) );
			$stats = $all[ (int) $folder->id ];
		}

		$cover = '';
		if ( 'photo' === $folder->kind && $stats['cover'] ) {
			$cover = (string) ( wp_get_attachment_image_url( $stats['cover'], 'medium_large' ) ?: wp_get_attachment_url( $stats['cover'] ) );
		}

		return array(
			'id'           => (int) $folder->id,
			'name'         => $folder->name,
			'parent'       => (int) $folder->parent_id,
			'kind'         => $folder->kind,
			'entity_type'  => $folder->entity_type,
			'entity_id'    => (int) $folder->entity_id,
			'privacy'      => self::folder_privacy( $folder ),
			'created_by'   => (int) $folder->created_by,
			'author_name'  => get_the_author_meta( 'display_name', (int) $folder->created_by ),
			'created_at'   => $folder->created_at,
			'updated_at'   => $folder->updated_at,
			'file_count'   => $stats['files'],
			'folder_count' => $stats['folders'],
			'cover'        => $cover,
			'can_manage'   => self::can_manage_folder( $folder, get_current_user_id() ),
			// Shareable ZIP link of a files folder (Copy download link).
			'download_url' => 'file' === $folder->kind ? Documents::folder_download_url( (int) $folder->id ) : '',
		);
	}

	/**
	 * Breadcrumb trail of a folder, root first.
	 *
	 * @param int $folder_id Folder ID.
	 * @return array[] Items of id and name.
	 */
	private function prepare_path_for_response( int $folder_id ): array {
		$path = array();
		foreach ( self::get_path( $folder_id ) as $folder ) {
			$path[] = array(
				'id'   => (int) $folder->id,
				'name' => $folder->name,
			);
		}

		return $path;
	}

	/**
	 * Check if a given request can read a folder.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		$folder = $this->get_viewable_folder( $request );

		return is_wp_error( $folder ) ? $folder : true;
	}

	/**
	 * Read one folder with its path.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response
	 */
	public function get_item( $request ) {
		$folder = self::get_folder( absint( $request['id'] ) );

		$tree = self::subtree_ids( (int) $folder->id );

		return rest_ensure_response(
			array(
				'item'   => $this->prepare_folder_for_response( $folder ),
				'path'   => $this->prepare_path_for_response( (int) $folder->id ),
				// Everything a delete would remove, at every level.
				'totals' => array(
					'files'   => self::count_tree_items( $tree ),
					'folders' => count( $tree ) - 1,
				),
			)
		);
	}

	/**
	 * Clean a requested folder name, or an error when nothing usable is left.
	 *
	 * @param mixed $name Raw name.
	 * @return string|WP_Error
	 */
	private function sanitize_name( $name ) {
		$name = trim( preg_replace( '/\s+/', ' ', sanitize_text_field( (string) $name ) ) );
		$name = mb_substr( $name, 0, self::NAME_MAX );

		if ( '' === $name ) {
			return new WP_Error( 'rest_folder_name_required', __( 'Please enter a folder name.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		return $name;
	}

	/**
	 * Whether a sibling folder already uses a name (ignoring case).
	 *
	 * @param object|array $scope      Object or array with entity_id, entity_type, kind.
	 * @param int          $parent_id  Parent folder ID.
	 * @param string       $name       Name to check.
	 * @param int          $exclude_id Folder to skip (the one being renamed).
	 * @return bool
	 */
	private function name_taken( $scope, int $parent_id, string $name, int $exclude_id = 0 ): bool {
		global $wpdb;

		$scope = (object) $scope;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write-path check; must read fresh.
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE entity_id = %d AND entity_type = %s AND kind = %s AND parent_id = %d AND LOWER( name ) = LOWER( %s ) AND id <> %d LIMIT 1',
				self::folders_table(),
				(int) $scope->entity_id,
				$scope->entity_type ?? 'group',
				$scope->kind,
				$parent_id,
				$name,
				$exclude_id
			)
		);
	}

	/**
	 * Error for a duplicate folder name.
	 *
	 * @param string $name Name.
	 * @return WP_Error
	 */
	private function name_taken_error( string $name ): WP_Error {
		return new WP_Error(
			'rest_folder_name_taken',
			/* translators: %s: folder name. */
			sprintf( __( 'There is already a folder called "%s" here.', 'truecommunity' ), $name ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Check if a given request can create a folder.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return true|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		$group_id = absint( $request['entity_id'] );
		$type     = (string) $request['type'];
		$access   = $this->check_view_access( $group_id, $type );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		if ( ! self::can_add( $group_id, (string) $request['kind'], get_current_user_id(), $type ) ) {
			return new WP_Error(
				'rest_folder_forbidden',
				'user' === $type ? __( 'You can only add folders to your own documents.', 'truecommunity' ) : __( 'You are not allowed to add folders in this group.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Create a folder.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		global $wpdb;

		$group_id = absint( $request['entity_id'] );
		$kind     = (string) $request['kind'];
		$type     = (string) $request['type'];
		$parent   = $this->resolve_parent( absint( $request['parent'] ), $group_id, $kind, $type );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}

		$parent_id = $parent ? (int) $parent->id : 0;

		// A subfolder takes its parent's privacy; a top-level folder takes the chosen one.
		$levels  = self::privacy_levels_for( $type );
		$privacy = $parent ? self::folder_privacy( $parent ) : ( in_array( $request['privacy'], $levels, true ) ? $request['privacy'] : $levels[0] );
		if ( $parent && count( self::get_path( $parent_id ) ) >= self::MAX_DEPTH ) {
			return new WP_Error(
				'rest_folder_too_deep',
				/* translators: %d: maximum folder levels. */
				sprintf( __( 'Folders can be nested up to %d levels deep.', 'truecommunity' ), self::MAX_DEPTH ),
				array( 'status' => 400 )
			);
		}

		$name = $this->sanitize_name( $request['name'] );
		if ( is_wp_error( $name ) ) {
			return $name;
		}

		$scope = array( 'entity_id' => $group_id, 'entity_type' => $type, 'kind' => $kind );
		if ( $this->name_taken( $scope, $parent_id, $name ) ) {
			return $this->name_taken_error( $name );
		}

		$this->ensure_ready();

		$now = current_time( 'mysql' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$inserted = $wpdb->insert(
			self::folders_table(),
			array(
				'entity_type' => $type,
				'entity_id'   => $group_id,
				'kind'        => $kind,
				'parent_id'   => $parent_id,
				'name'        => $name,
				'privacy'     => $privacy,
				'created_by'  => get_current_user_id(),
				'created_at'  => $now,
				'updated_at'  => $now,
			),
			array( '%s', '%d', '%s', '%d', '%s', '%s', '%d', '%s', '%s' )
		);

		if ( ! $inserted ) {
			return new WP_Error( 'rest_folder_create_failed', __( 'Could not create the folder. Please try again.', 'truecommunity' ), array( 'status' => 500 ) );
		}

		self::bust_cache();

		$response = rest_ensure_response( array( 'item' => $this->prepare_folder_for_response( self::get_folder( (int) $wpdb->insert_id ) ) ) );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * Check if a given request can rename, move or delete a folder.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		$folder = $this->get_viewable_folder( $request );
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}

		if ( ! self::can_manage_folder( $folder, get_current_user_id() ) ) {
			return new WP_Error( 'rest_folder_forbidden', __( 'Only the folder creator or a group admin can change this folder.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Rename and/or move a folder.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		global $wpdb;

		$folder    = self::get_folder( absint( $request['id'] ) );
		$name      = $folder->name;
		$parent_id = (int) $folder->parent_id;

		if ( compro_request_has_input( $request, 'name' ) ) {
			$name = $this->sanitize_name( $request['name'] );
			if ( is_wp_error( $name ) ) {
				return $name;
			}
		}

		$privacy = $folder->privacy;
		$parent  = null;

		if ( compro_request_has_input( $request, 'parent' ) && absint( $request['parent'] ) !== $parent_id ) {
			$parent = $this->resolve_parent( absint( $request['parent'] ), (int) $folder->entity_id, $folder->kind, $folder->entity_type );
			if ( is_wp_error( $parent ) ) {
				return $parent;
			}
			$parent_id   = $parent ? (int) $parent->id : 0;
			$parent_path = $parent ? self::get_path( $parent_id ) : array();

			if ( in_array( (int) $folder->id, array_map( 'intval', wp_list_pluck( $parent_path, 'id' ) ), true ) ) {
				return new WP_Error( 'rest_folder_move_into_self', __( 'A folder cannot be moved into itself or one of its subfolders.', 'truecommunity' ), array( 'status' => 400 ) );
			}

			if ( count( $parent_path ) + 1 + self::subtree_height( (int) $folder->id ) > self::MAX_DEPTH ) {
				return new WP_Error(
					'rest_folder_too_deep',
					/* translators: %d: maximum folder levels. */
					sprintf( __( 'Folders can be nested up to %d levels deep.', 'truecommunity' ), self::MAX_DEPTH ),
					array( 'status' => 400 )
				);
			}
		}

		if ( $this->name_taken( $folder, $parent_id, $name, (int) $folder->id ) ) {
			return $this->name_taken_error( $name );
		}

		// A subfolder follows its parent; only top-level folders pick their own privacy.
		$privacy = self::folder_privacy( $folder );
		if ( compro_request_has_input( $request, 'privacy' ) && $request['privacy'] !== $privacy ) {
			if ( $parent_id ) {
				return new WP_Error( 'rest_folder_privacy_inherited', __( 'This folder follows the privacy of the folder it is in.', 'truecommunity' ), array( 'status' => 400 ) );
			}
			if ( ! in_array( $request['privacy'], self::privacy_levels_for( $folder->entity_type ), true ) ) {
				return new WP_Error( 'rest_invalid_param', __( 'That privacy does not apply to this folder.', 'truecommunity' ), array( 'status' => 400 ) );
			}
			$privacy = (string) $request['privacy'];
		} elseif ( $parent ) {
			$privacy = self::folder_privacy( $parent );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; no WP API available.
		$wpdb->update(
			self::folders_table(),
			array(
				'name'       => $name,
				'parent_id'  => $parent_id,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => (int) $folder->id ),
			array( '%s', '%d', '%s' ),
			array( '%d' )
		);

		if ( $privacy !== self::folder_privacy( $folder ) ) {
			self::apply_folder_privacy( (int) $folder->id, $privacy );
		}
		self::bust_cache();

		return rest_ensure_response( array( 'item' => $this->prepare_folder_for_response( self::get_folder( (int) $folder->id ) ) ) );
	}

	/**
	 * Delete a folder with everything inside it, like BuddyBoss: its subfolders, and
	 * every file in them (each file also leaves the post it was shared in).
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response
	 */
	public function delete_item( $request ) {
		global $wpdb;

		$folder    = self::get_folder( absint( $request['id'] ) );
		$folder_id = (int) $folder->id;
		$tree      = self::subtree_ids( $folder_id );
		$in        = implode( ', ', array_fill( 0, count( $tree ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Write path; IN list placeholders built inline.
		$files = $wpdb->get_results( $wpdb->prepare( "SELECT attachment_id, post_id FROM %i WHERE folder_id IN ( {$in} )", array_merge( array( self::items_table() ), $tree ) ) );

		$deleted = 0;
		$posts   = 0;
		foreach ( (array) $files as $file ) {
			$result = Documents::delete_file( (int) $file->attachment_id, (int) $file->post_id );
			if ( null !== $result ) {
				++$deleted;
				$posts += $result ? 1 : 0;
			}
		}

		// Files that could not be deleted stay, one level above the removed folder.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET folder_id = %d WHERE folder_id IN ( {$in} )", array_merge( array( self::items_table(), (int) $folder->parent_id ), $tree ) ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ( {$in} )", array_merge( array( self::folders_table() ), $tree ) ) );
		// phpcs:enable

		self::bust_cache();

		return rest_ensure_response(
			array(
				'deleted'         => true,
				'id'              => $folder_id,
				'parent'          => (int) $folder->parent_id,
				'deleted_files'   => $deleted,
				'deleted_folders' => count( $tree ) - 1,
				'deleted_posts'   => $posts,
			)
		);
	}

	/**
	 * Check if a given request can move files between folders.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return true|WP_Error
	 */
	public function move_items_permissions_check( $request ) {
		$group_id = absint( $request['entity_id'] );
		$type     = (string) $request['type'];
		$access   = $this->check_view_access( $group_id, $type );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		if ( ! self::can_add( $group_id, (string) $request['kind'], get_current_user_id(), $type ) && ! self::is_entity_staff( $type, $group_id, get_current_user_id() ) ) {
			return new WP_Error( 'rest_folder_forbidden', __( 'You are not allowed to move files in this group.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Move files into a folder; members move their own files, group staff any file.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function move_items( $request ) {
		global $wpdb;

		$group_id = absint( $request['entity_id'] );
		$kind     = (string) $request['kind'];
		$type     = (string) $request['type'];
		$folder   = $this->resolve_parent( absint( $request['folder_id'] ), $group_id, $kind, $type );
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}

		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'absint', (array) $request['attachment_ids'] ) ) ) ), 0, 100 );
		if ( ! $ids ) {
			return new WP_Error( 'rest_invalid_param', __( 'Choose at least one file to move.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		$this->ensure_ready();

		$user_id  = get_current_user_id();
		$is_staff = self::is_entity_staff( $type, $group_id, $user_id );
		$in       = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Plugin custom table; IN list placeholders built inline.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT mi.attachment_id, mi.post_id, p.post_author FROM %i mi INNER JOIN {$wpdb->posts} p ON p.ID = mi.post_id WHERE mi.entity_id = %d AND mi.entity_type = %s AND mi.kind = %s AND mi.attachment_id IN ( {$in} )",
				array_merge( array( self::items_table(), $group_id, $type, $kind ), $ids )
			)
		);

		$allowed  = array();
		$post_ids = array();
		foreach ( (array) $rows as $row ) {
			if ( $is_staff || (int) $row->post_author === $user_id ) {
				$allowed[]  = (int) $row->attachment_id;
				$post_ids[] = (int) $row->post_id;
			}
		}

		if ( ! $allowed ) {
			return new WP_Error( 'rest_folder_forbidden', __( 'You can only move files you shared.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		$target = $folder ? (int) $folder->id : 0;
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET folder_id = %d WHERE attachment_id IN ( ' . implode( ', ', array_fill( 0, count( $allowed ), '%d' ) ) . ' )',
				array_merge( array( self::items_table(), $target ), $allowed )
			)
		);
		// phpcs:enable

		// A file takes the privacy of the folder it moves into; the privacy lives on its post.
		if ( $folder ) {
			self::set_posts_privacy( $post_ids, self::folder_privacy( $folder ) );
		}

		self::bust_cache();

		return rest_ensure_response(
			array(
				'moved'     => $allowed,
				'skipped'   => array_values( array_diff( $ids, $allowed ) ),
				'folder_id' => $target,
			)
		);
	}

	/**
	 * Attachment IDs indexed under a post.
	 *
	 * @param int $post_id Story post ID.
	 * @return int[]
	 */
	private function indexed_attachments( int $post_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; read right before a write.
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT attachment_id FROM %i WHERE post_id = %d', self::items_table(), $post_id ) ) );
	}

	/**
	 * Index files dropped from one post under another story that still shows them.
	 *
	 * The index keeps one row per file, so without this a file shared by two posts
	 * would vanish from the tab when the post holding its row lost it.
	 *
	 * @param int[] $attachment_ids Files whose row was just removed.
	 * @param int   $old_post_id    Post that no longer holds them.
	 * @return void
	 */
	private function rehome( array $attachment_ids, int $old_post_id ): void {
		global $wpdb;

		$types = self::indexed_post_types();
		if ( ! $attachment_ids || ! $types ) {
			return;
		}

		$type_in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$added   = false;

		foreach ( $attachment_ids as $attachment_id ) {
			// Serialized ID lists hold each value as "i:<id>;"; the match is confirmed after unserializing.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $type_in holds placeholders only.
			$candidates = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_compro_post_images' AND pm.post_id <> %d AND pm.meta_value LIKE %s AND p.post_status = 'publish' AND p.post_type IN ( {$type_in} ) ORDER BY pm.post_id DESC",
					array_merge( array( $old_post_id, '%' . $wpdb->esc_like( 'i:' . (int) $attachment_id . ';' ) . '%' ), $types )
				)
			);
			// phpcs:enable

			foreach ( (array) $candidates as $candidate ) {
				$ids = array_map( 'absint', (array) maybe_unserialize( $candidate->meta_value ) );
				if ( ! in_array( (int) $attachment_id, $ids, true ) ) {
					continue;
				}

				$post_id = (int) $candidate->post_id;
				list( $entity_type, $entity_id ) = self::post_entity( get_post( $post_id ) );
				if ( ! $entity_id ) {
					continue;
				}

				// Only this file's row: the other post's files keep their rows and folders.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; no WP API available.
				$wpdb->query(
					$wpdb->prepare(
						'INSERT IGNORE INTO %i ( attachment_id, post_id, entity_type, entity_id, kind, folder_id, post_date ) VALUES ( %d, %d, %s, %d, %s, 0, %s )',
						self::items_table(),
						(int) $attachment_id,
						$post_id,
						$entity_type,
						$entity_id,
						0 === strpos( (string) get_post_mime_type( (int) $attachment_id ), 'image/' ) ? 'photo' : 'file',
						get_post_field( 'post_date', $post_id )
					)
				);
				$added = true;
				break;
			}
		}

		if ( $added ) {
			self::bust_cache();
		}
	}

	/**
	 * Post types whose attachments are indexed: group posts and members' own posts.
	 *
	 * @return string[]
	 */
	public static function indexed_post_types(): array {
		return array_values( array_unique( array_merge( compro_get_allowed_story_post_types( 'entity-stories' ), compro_get_allowed_story_post_types( 'stories' ) ) ) );
	}

	/**
	 * Who a post's files belong to: the group it was shared to, or its author for a member's own post.
	 *
	 * @param \WP_Post|null $post Post.
	 * @return array{0:string,1:int} Entity type and ID (ID 0 when it has none).
	 */
	public static function post_entity( $post ): array {
		if ( ! $post instanceof \WP_Post ) {
			return array( 'group', 0 );
		}

		if ( in_array( $post->post_type, compro_get_allowed_story_post_types( 'stories' ), true ) ) {
			return array( 'user', (int) $post->post_author );
		}

		return array(
			sanitize_key( (string) get_post_meta( $post->ID, '_compro_entity_type', true ) ) ?: 'group',
			(int) get_post_meta( $post->ID, '_compro_entity_id', true ),
		);
	}

	/**
	 * Give members' posts a visibility (files share their post's privacy).
	 *
	 * @param int[]  $post_ids Post IDs.
	 * @param string $privacy  public, friends or only_me.
	 * @return void
	 */
	public static function set_posts_privacy( array $post_ids, string $privacy ): void {
		$story_types = compro_get_allowed_story_post_types( 'stories' );
		$group_types = compro_get_allowed_story_post_types( 'entity-stories' );

		foreach ( array_unique( array_map( 'intval', $post_ids ) ) as $post_id ) {
			$type = get_post_type( $post_id );
			if ( in_array( $type, $story_types, true ) && in_array( $privacy, self::PRIVACY_LEVELS, true ) ) {
				Stories::get_instance()->set_story_visibility( $post_id, $privacy );
			} elseif ( in_array( $type, $group_types, true ) && in_array( $privacy, self::GROUP_PRIVACY_LEVELS, true ) ) {
				// Every member is the default, so it needs no meta.
				if ( 'members' === $privacy ) {
					delete_post_meta( $post_id, self::GROUP_VISIBILITY_META );
				} else {
					update_post_meta( $post_id, self::GROUP_VISIBILITY_META, $privacy );
				}
			}
		}
		self::bust_cache();
	}

	/**
	 * Set a member's folder privacy on it, its subfolders and the posts of every file inside.
	 *
	 * @param int    $folder_id Folder ID.
	 * @param string $privacy   public, friends or only_me.
	 * @return void
	 */
	public static function apply_folder_privacy( int $folder_id, string $privacy ): void {
		global $wpdb;

		$ids = self::subtree_ids( $folder_id );
		$in  = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Write path; IN list placeholders built inline.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET privacy = %s, updated_at = %s WHERE id IN ( {$in} )", array_merge( array( self::folders_table(), $privacy, current_time( 'mysql' ) ), $ids ) ) );
		$post_ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM %i WHERE folder_id IN ( {$in} )", array_merge( array( self::items_table() ), $ids ) ) );
		// phpcs:enable

		self::set_posts_privacy( array_map( 'intval', $post_ids ), $privacy );
		self::bust_cache();
	}

	/**
	 * WHERE tail for the Documents directory folders: what the viewer may open, across owners.
	 *
	 * @param array $args type (any|group), search, viewer.
	 * @return string Fully prepared SQL tail.
	 */
	private static function directory_folders_where( array $args ): string {
		global $wpdb;

		$viewer   = (int) $args['viewer'];
		$is_admin = $viewer && user_can( $viewer, 'manage_options' );

		$own = $is_admin ? $wpdb->prepare( "( f.entity_id = %d OR f.privacy <> 'only_me' )", $viewer ) : $wpdb->prepare(
			"( f.entity_id = %d OR f.privacy = 'public'
				OR ( f.privacy = 'friends' AND EXISTS ( SELECT 1 FROM %i fr WHERE ( ( fr.user_id = f.entity_id AND fr.friend_user_id = %d ) OR ( fr.friend_user_id = f.entity_id AND fr.user_id = %d ) ) AND fr.status IN ( 'approved', 'approve', '2' ) ) ) )",
			$viewer,
			$wpdb->prefix . 'compro_friends',
			$viewer,
			$viewer
		);

		$member = $is_admin ? '1 = 1' : $wpdb->prepare(
			'EXISTS ( SELECT 1 FROM %i gm WHERE gm.group_id = f.entity_id AND gm.member_id = %d AND gm.status = %s )',
			$wpdb->prefix . 'compro_group_members',
			$viewer,
			'active'
		);

		// "My Groups" lists only groups the viewer belongs to, site admins included.
		$joined = $wpdb->prepare(
			'EXISTS ( SELECT 1 FROM %i gm WHERE gm.group_id = f.entity_id AND gm.member_id = %d AND gm.status = %s )',
			$wpdb->prefix . 'compro_group_members',
			$viewer,
			'active'
		);

		$group = "{$member} AND " . self::group_folder_visible_sql( 'f.', 0, $viewer );
		if ( 'group' === $args['type'] ) {
			$types = "f.entity_type = 'group' AND {$joined} AND {$group}";
		} elseif ( ! $args['groups_on'] ) {
			// With the Groups module off, the directory lists members' folders only.
			$types = "f.entity_type = 'user' AND {$own}";
		} else {
			$types = "( ( f.entity_type = 'user' AND {$own} ) OR ( f.entity_type = 'group' AND {$group} ) )";
		}

		// Like BuddyBoss, the directory shows top-level folders; a search finds folders at any level.
		$level = '' === $args['search']
			? 'f.parent_id = 0'
			: $wpdb->prepare( 'f.name LIKE %s', '%' . $wpdb->esc_like( $args['search'] ) . '%' );

		return "WHERE f.kind = 'file' AND {$level} AND {$types}";
	}

	/**
	 * Normalize Documents directory folder arguments.
	 *
	 * @param array $args Raw arguments.
	 * @return array
	 */
	private static function normalize_directory_args( array $args ): array {
		return array(
			'type'     => 'group' === ( $args['type'] ?? '' ) ? 'group' : 'any',
			'search'   => trim( (string) ( $args['search'] ?? '' ) ),
			'orderby'  => 'date' === ( $args['orderby'] ?? '' ) ? 'date' : 'title',
			'order'    => 'DESC' === strtoupper( (string) ( $args['order'] ?? '' ) ) ? 'DESC' : 'ASC',
			'per_page' => min( 101, max( 1, absint( $args['per_page'] ?? 24 ) ) ),
			// Cursor: the last folder of the previous page (0 = start); replaces page when set.
			'last_item_id' => absint( $args['last_item_id'] ?? 0 ),
			'viewer'   => isset( $args['viewer'] ) ? absint( $args['viewer'] ) : get_current_user_id(),
			// Part of the cache key so turning the Groups module off shows at once.
			'groups_on' => Settings\Modules::is_enabled( 'groups' ),
		);
	}

	/**
	 * One page of folders for the Documents directory: every member's and group's
	 * top-level file folders the viewer may open.
	 *
	 * @param array $args type (any|group), search, orderby (title|date), order, last_item_id, per_page.
	 * @return object[] Folder rows.
	 */
	public static function query_directory_folders( array $args ): array {
		global $wpdb;

		self::get_instance()->ensure_ready();

		$f         = self::normalize_directory_args( $args );
		$cache_key = compro_cache_key( 'Media_Folders::query_directory_folders', array( $f ) );
		$rows      = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );

		if ( ! $found ) {
			$order  = 'date' === $f['orderby'] ? "f.updated_at {$f['order']}, f.id {$f['order']}" : "f.name {$f['order']}, f.id {$f['order']}";
			$where  = self::directory_folders_where( $f );

			if ( $f['last_item_id'] ) {
				$column = 'date' === $f['orderby'] ? 'updated_at' : 'name';
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $column is whitelisted (updated_at or name).
				$where .= self::cursor_sql( "f.{$column}", $wpdb->prepare( "SELECT c.{$column} FROM %i c WHERE c.id = %d", self::folders_table(), $f['last_item_id'] ), 'f.id', $f['last_item_id'], $f['order'] );
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table; WHERE tail is prepared, ORDER BY is whitelisted.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT f.* FROM %i f ' . $where . " ORDER BY {$order} LIMIT %d",
					self::folders_table(),
					$f['per_page']
				)
			);
			// phpcs:enable
			wp_cache_set( $cache_key, compro_cache_copy( $rows ), COMPRO_CACHE_GROUP );
		}

		return (array) $rows;
	}

	/**
	 * Number of folders matching a Documents directory listing.
	 *
	 * @param array $args Same as query_directory_folders(); last_item_id and per_page are ignored.
	 * @return int
	 */
	public static function count_directory_folders( array $args ): int {
		global $wpdb;

		self::get_instance()->ensure_ready();

		$f = self::normalize_directory_args( $args );
		unset( $f['per_page'], $f['last_item_id'], $f['orderby'], $f['order'] );

		$cache_key = compro_cache_key( 'Media_Folders::count_directory_folders', array( $f ) );
		$total     = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );

		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table; WHERE tail is prepared.
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i f ' . self::directory_folders_where( $f ), self::folders_table() ) );
			wp_cache_set( $cache_key, $total, COMPRO_CACHE_GROUP );
		}

		return (int) $total;
	}

	/**
	 * Folder rows shaped like the folders endpoint returns them (counts included).
	 *
	 * @param object[] $folders Folder rows.
	 * @return array[]
	 */
	public static function prepare_folder_rows( array $folders ): array {
		return self::get_instance()->prepare_folders_for_response( $folders );
	}

	/**
	 * Privacy levels a folder of an entity type can take.
	 *
	 * @param string $type user or group.
	 * @return string[] Default first.
	 */
	public static function privacy_levels_for( string $type ): array {
		return 'user' === $type ? self::PRIVACY_LEVELS : self::GROUP_PRIVACY_LEVELS;
	}

	/**
	 * A folder's privacy, with group folders made before group privacy reading as every member.
	 *
	 * @param object $folder Folder row.
	 * @return string
	 */
	public static function folder_privacy( $folder ): string {
		$levels = self::privacy_levels_for( (string) $folder->entity_type );

		return in_array( $folder->privacy, $levels, true ) ? $folder->privacy : $levels[0];
	}

	/**
	 * Whether a user may see a group post (and its files) under its group privacy.
	 * Group membership is checked separately.
	 *
	 * @param int $post_id Group post ID.
	 * @param int $viewer  User ID.
	 * @return bool
	 */
	public static function can_view_group_post( int $post_id, int $viewer ): bool {
		$privacy = (string) get_post_meta( $post_id, self::GROUP_VISIBILITY_META, true );
		if ( ! in_array( $privacy, array( 'mods', 'only_me' ), true ) || ( 'mods' === $privacy && $viewer && user_can( $viewer, 'manage_options' ) ) ) {
			return true;
		}
		if ( (int) get_post_field( 'post_author', $post_id ) === $viewer ) {
			return true;
		}

		return 'mods' === $privacy && self::is_group_staff( (int) get_post_meta( $post_id, '_compro_entity_id', true ), $viewer );
	}

	/**
	 * SQL condition: the group post's privacy lets the viewer in.
	 *
	 * @param string $post_col   Column holding the post ID.
	 * @param string $author_col Column holding the post author.
	 * @param string $group_col  SQL expression for the group ID.
	 * @param int    $viewer     User ID.
	 * @return string Fully prepared condition.
	 */
	public static function group_post_visible_sql( string $post_col, string $author_col, string $group_col, int $viewer ): string {
		global $wpdb;

		// Site admins see every group post except someone else's Only Me.
		if ( $viewer && user_can( $viewer, 'manage_options' ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Column names come from callers in this plugin.
			$sql = $wpdb->prepare(
				"( {$author_col} = %d OR NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} gv WHERE gv.post_id = {$post_col} AND gv.meta_key = %s AND gv.meta_value = 'only_me' ) )",
				$viewer,
				self::GROUP_VISIBILITY_META
			);
			// phpcs:enable
			return $sql;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Column names come from callers in this plugin.
		return $wpdb->prepare(
			"( {$author_col} = %d OR NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} gv WHERE gv.post_id = {$post_col} AND gv.meta_key = %s
				AND ( gv.meta_value = 'only_me' OR ( gv.meta_value = 'mods' AND NOT EXISTS (
					SELECT 1 FROM %i gs WHERE gs.group_id = {$group_col} AND gs.member_id = %d AND gs.status = 'active' AND gs.role IN ( 'admin', 'moderator' ) ) ) ) ) )",
			$viewer,
			self::GROUP_VISIBILITY_META,
			$wpdb->prefix . 'compro_group_members',
			$viewer
		);
		// phpcs:enable
	}

	/**
	 * SQL condition: the group folder's privacy lets the viewer in.
	 *
	 * @param string $alias    Table alias with its dot ('' for none).
	 * @param int    $group_id Group ID, or 0 to use the folder's own entity_id.
	 * @param int    $viewer   User ID.
	 * @return string Fully prepared condition.
	 */
	public static function group_folder_visible_sql( string $alias, int $group_id, int $viewer ): string {
		global $wpdb;

		// Site admins see every group folder except someone else's Only Me.
		if ( $viewer && user_can( $viewer, 'manage_options' ) ) {
			return $wpdb->prepare( "( {$alias}privacy <> 'only_me' OR {$alias}created_by = %d )", $viewer ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Alias comes from this class.
		}

		$group = $group_id ? (string) $group_id : "{$alias}entity_id";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Alias and group column come from this class.
		return $wpdb->prepare(
			"( {$alias}privacy NOT IN ( 'mods', 'only_me' ) OR {$alias}created_by = %d
				OR ( {$alias}privacy = 'mods' AND EXISTS ( SELECT 1 FROM %i gs WHERE gs.group_id = {$group} AND gs.member_id = %d AND gs.status = 'active' AND gs.role IN ( 'admin', 'moderator' ) ) ) )",
			$viewer,
			$wpdb->prefix . 'compro_group_members',
			$viewer
		);
		// phpcs:enable
	}

	/**
	 * A folder and every folder below it.
	 *
	 * @param int $folder_id Folder ID.
	 * @return int[] The folder first, then its subfolders level by level.
	 */
	public static function subtree_ids( int $folder_id ): array {
		global $wpdb;

		$ids   = array( $folder_id );
		$level = array( $folder_id );

		for ( $depth = 0; $level && $depth <= self::MAX_DEPTH; $depth++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Must read fresh; IN list placeholders built inline.
			$level = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE parent_id IN ( ' . implode( ', ', array_fill( 0, count( $level ), '%d' ) ) . ' )', array_merge( array( self::folders_table() ), $level ) ) ) );
			$ids   = array_merge( $ids, $level );
		}

		return $ids;
	}

	/**
	 * Number of files filed in a set of folders.
	 *
	 * @param int[] $folder_ids Folder IDs.
	 * @return int
	 */
	private static function count_tree_items( array $folder_ids ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Shown right before a delete; must read fresh.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE folder_id IN ( ' . implode( ', ', array_fill( 0, count( $folder_ids ), '%d' ) ) . ' )', array_merge( array( self::items_table() ), $folder_ids ) ) );
	}

	/**
	 * Drop a deleted member's own folders and index rows.
	 *
	 * @param int $user_id Deleted user ID.
	 * @return void
	 */
	public function on_deleted_user( $user_id ): void {
		global $wpdb;

		if ( self::DB_VERSION !== get_option( self::DB_OPTION ) ) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom tables; no WP API available.
		$wpdb->delete( self::folders_table(), array( 'entity_id' => absint( $user_id ), 'entity_type' => 'user' ), array( '%d', '%s' ) );
		$wpdb->delete( self::items_table(), array( 'entity_id' => absint( $user_id ), 'entity_type' => 'user' ), array( '%d', '%s' ) );
		// phpcs:enable

		self::bust_cache();
	}

	/**
	 * WHERE tail for last_item_id pagination: rows after the cursor row in the listing's sort.
	 *
	 * @param string $column       Sort column (whitelisted SQL).
	 * @param string $cursor_value Prepared subquery giving the cursor row's sort value.
	 * @param string $id_column    Tie-break ID column (whitelisted SQL).
	 * @param int    $last_item_id Cursor row ID.
	 * @param string $order        ASC or DESC.
	 * @return string
	 */
	private static function cursor_sql( string $column, string $cursor_value, string $id_column, int $last_item_id, string $order ): string {
		global $wpdb;

		$op = 'ASC' === $order ? '>' : '<';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Columns and operator are whitelisted; the subquery is prepared.
		return $wpdb->prepare( " AND ( {$column} {$op} ( {$cursor_value} ) OR ( {$column} = ( {$cursor_value} ) AND {$id_column} {$op} %d ) )", $last_item_id );
	}
}
