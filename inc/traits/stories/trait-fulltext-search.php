<?php
/**
 * Full-text search index trait.
 *
 * One shared table (compro_search_index) holds a plain-text copy of every
 * searchable object. Each row is keyed by object_type + object_id, so stories,
 * their comments and later groups, courses or lessons can all live in it.
 *
 * The using class describes its data through search_index_slug(),
 * search_index_sources() and search_index_fields(); the trait handles the
 * table, keeping rows in sync, backfilling old data and building the SQL.
 *
 * @package Compro
 */

namespace Compro\Traits\Stories;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Trait Fulltext_Search.
 */
trait Fulltext_Search {

	/**
	 * Unique slug of the using class, used in cron hook and option names.
	 *
	 * @return string
	 */
	abstract protected function search_index_slug(): string;

	/**
	 * Objects to index, keyed by object_type.
	 *
	 * Each source is either array( 'kind' => 'post', 'post_types' => array( ... ) )
	 * or array( 'kind' => 'comment', 'parent' => '<post source object_type>' ).
	 *
	 * @return array<string, array>
	 */
	abstract protected function search_index_sources(): array;

	/**
	 * Searchable fields, keyed by the name callers pass in.
	 *
	 * Each field is array( 'object_type' => ..., 'column' => ..., 'match' => 'object_id'|'parent_id' ),
	 * where 'match' is the index column that holds the ID of the result object.
	 *
	 * @return array<string, array>
	 */
	abstract protected function search_index_fields(): array;

	/**
	 * Schema version of the shared index table.
	 *
	 * @return string
	 */
	protected static function search_index_db_version(): string {
		return '1';
	}

	/**
	 * Shared index table name.
	 *
	 * @return string
	 */
	protected static function search_index_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'compro_search_index';
	}

	/**
	 * Column definitions of the shared table, so new search features can reuse it.
	 *
	 * @return array<string, string>
	 */
	protected static function search_index_columns(): array {
		return array(
			'id'          => 'bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT',
			'object_type' => 'varchar(40) NOT NULL',
			'object_id'   => 'bigint(20) UNSIGNED NOT NULL',
			'parent_id'   => 'bigint(20) UNSIGNED NOT NULL DEFAULT 0',
			'author_id'   => 'bigint(20) UNSIGNED NOT NULL DEFAULT 0',
			'title'       => 'text NULL',
			'content'     => 'longtext NULL',
			'updated_at'  => 'datetime NOT NULL',
		);
	}

	/**
	 * Columns that get their own FULLTEXT index.
	 *
	 * @return string[]
	 */
	protected static function search_index_text_columns(): array {
		return array( 'title', 'content' );
	}

	/**
	 * Register sync, install and backfill hooks. Call from the using class.
	 *
	 * @return void
	 */
	protected function setup_search_index_hooks(): void {
		add_action( 'init', array( $this, 'maybe_install_search_index' ), 5 );
		add_action( 'init', array( $this, 'schedule_search_index_backfill' ), 20 );
		add_action( $this->search_index_cron_hook(), array( $this, 'run_search_index_backfill' ) );
		// Fallback for sites where DISABLE_WP_CRON is true and no server cron is configured.
		add_action( 'shutdown', array( $this, 'maybe_run_search_index_backfill_fallback' ) );

		add_action( 'wp_after_insert_post', array( $this, 'search_index_sync_post' ), 10, 2 );
		add_action( 'deleted_post', array( $this, 'search_index_delete_post' ), 10, 2 );

		foreach ( array( 'wp_insert_comment', 'edit_comment', 'wp_set_comment_status', 'deleted_comment', 'trashed_comment', 'spammed_comment' ) as $hook ) {
			add_action( $hook, array( $this, 'search_index_sync_comment' ), 10, 1 );
		}
	}

	/**
	 * Create the shared table on first run or after a schema bump; also covers sites updated without reactivation.
	 *
	 * @return void
	 */
	public function maybe_install_search_index(): void {
		if ( self::search_index_db_version() === get_option( 'compro_search_index_db_version' ) ) {
			return;
		}

		// After a failed attempt (e.g. no CREATE privilege) wait an hour instead of retrying on every request.
		if ( get_transient( 'compro_search_index_install_failed' ) ) {
			return;
		}

		$this->install_search_index();
	}

	/**
	 * Create the table with the preferred FULLTEXT parser, falling back to the word parser, then to no FULLTEXT.
	 *
	 * The default word parser matches whole words and word prefixes and stays fast
	 * on large tables. The ngram parser also matches inside words, but its two-letter
	 * tokens are so common in English that searches slow to tens of seconds at
	 * 500k rows, so it is only used when a site asks for it (e.g. for CJK text).
	 *
	 * @return void
	 */
	protected function install_search_index(): void {
		global $wpdb;

		$table   = self::search_index_table();
		$columns = array();

		foreach ( self::search_index_columns() as $name => $definition ) {
			$columns[] = "`{$name}` {$definition}";
		}

		$keys = array(
			'PRIMARY KEY (`id`)',
			'UNIQUE KEY `object` (`object_type`, `object_id`)',
			'KEY `parent` (`object_type`, `parent_id`)',
		);

		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check.
		$mode   = $exists ? $this->detect_search_index_mode() : '';

		if ( ! $exists ) {
			$charset_collate = $wpdb->get_charset_collate();
			$previous        = $wpdb->suppress_errors( true );

			// Stopwords are fixed when the index is built; ngram tokens that contain one (e.g. "a") would never match.
			$stopword = $wpdb->get_var( 'SELECT @@SESSION.innodb_ft_enable_stopword' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Session setting.
			$wpdb->query( 'SET SESSION innodb_ft_enable_stopword = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Session setting for the index build.

			/**
			 * Filter the FULLTEXT parser used when the search index table is created.
			 *
			 * @param string $parser 'word' (default) or 'ngram'.
			 */
			$preferred = 'ngram' === apply_filters( 'compro_search_index_parser', 'word' ) ? 'ngram' : 'word';

			foreach ( array_unique( array( $preferred, 'word', 'none' ) ) as $candidate ) {
				$fulltext = array();
				if ( 'none' !== $candidate ) {
					foreach ( self::search_index_text_columns() as $column ) {
						$fulltext[] = "FULLTEXT KEY `ft_{$column}` (`{$column}`)" . ( 'ngram' === $candidate ? ' WITH PARSER ngram' : '' );
					}
				}

				$sql = "CREATE TABLE IF NOT EXISTS `{$table}` ( " . implode( ', ', array_merge( $columns, $keys, $fulltext ) ) . " ) ENGINE=InnoDB {$charset_collate}";

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin table; dbDelta cannot express WITH PARSER.
				if ( false !== $wpdb->query( $sql ) ) {
					$mode = $candidate;
					break;
				}
			}

			if ( null !== $stopword ) {
				$wpdb->query( $wpdb->prepare( 'SET SESSION innodb_ft_enable_stopword = %d', (int) $stopword ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Restore session setting.
			}
			$wpdb->suppress_errors( $previous );

			if ( '' === $mode ) {
				// Table could not be created; search keeps the LIKE query and the install is retried later.
				set_transient( 'compro_search_index_install_failed', 1, HOUR_IN_SECONDS );
				return;
			}

			// A new table starts empty, so every source must be backfilled again.
			foreach ( array_keys( $this->search_index_sources() ) as $object_type ) {
				delete_option( $this->search_index_progress_option( $object_type ) );
			}
		}

		// Shortest token the server indexes; shorter words fall back to LIKE.
		if ( 'ngram' === $mode ) {
			$token_size = (int) $wpdb->get_var( 'SELECT @@ngram_token_size' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Server setting.
		} else {
			$token_size = (int) $wpdb->get_var( 'SELECT @@innodb_ft_min_token_size' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Server setting.
		}

		// Autoloaded: these small options are read on every request.
		update_option( 'compro_search_index_mode', $mode, true );
		update_option( 'compro_search_index_token_size', $token_size > 0 ? $token_size : 3, true );
		update_option( 'compro_search_index_db_version', self::search_index_db_version(), true );
		delete_transient( 'compro_search_index_install_failed' );
	}

	/**
	 * Read the FULLTEXT parser of an existing table.
	 *
	 * @return string 'ngram', 'word' or 'none'.
	 */
	protected function detect_search_index_mode(): string {
		global $wpdb;

		$table = self::search_index_table();
		$row   = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Read-only schema check on the plugin table.
		$sql   = is_array( $row ) && isset( $row[1] ) ? (string) $row[1] : '';

		if ( false === stripos( $sql, 'FULLTEXT' ) ) {
			return 'none';
		}

		return false !== stripos( $sql, 'ngram' ) ? 'ngram' : 'word';
	}

	/**
	 * Cron hook name for this class's backfill.
	 *
	 * @return string
	 */
	protected function search_index_cron_hook(): string {
		return 'compro_search_index_backfill_' . $this->search_index_slug();
	}

	/**
	 * Option that stores the backfill cursor (last ID or 'done') of a source.
	 *
	 * @param string $object_type Source object type.
	 * @return string
	 */
	protected function search_index_progress_option( string $object_type ): string {
		return 'compro_search_index_progress_' . sanitize_key( $object_type );
	}

	/**
	 * Whether the index may answer searches for the given object types.
	 *
	 * Until the backfill has finished, callers keep using their old query.
	 *
	 * @param string[] $object_types Object types the search reads.
	 * @return bool
	 */
	public function search_index_is_ready( array $object_types ): bool {
		/**
		 * Filter whether the full-text search index is used.
		 *
		 * @param bool     $enabled      Whether the index is used.
		 * @param string[] $object_types Object types the search reads.
		 */
		if ( ! apply_filters( 'compro_search_index_enabled', true, $object_types ) ) {
			return false;
		}

		if ( self::search_index_db_version() !== get_option( 'compro_search_index_db_version' ) ) {
			return false;
		}

		foreach ( $object_types as $object_type ) {
			if ( 'done' !== get_option( $this->search_index_progress_option( $object_type ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Post source config for a post type, if this class indexes it.
	 *
	 * @param string $post_type Post type.
	 * @return string|null Object type, or null.
	 */
	protected function search_index_post_source( string $post_type ): ?string {
		foreach ( $this->search_index_sources() as $object_type => $source ) {
			if ( 'post' === $source['kind'] && in_array( $post_type, (array) $source['post_types'], true ) ) {
				return $object_type;
			}
		}

		return null;
	}

	/**
	 * Comment source object type for comments on a post type, if this class indexes them.
	 *
	 * @param string $post_type Post type of the commented post.
	 * @return string|null Object type, or null.
	 */
	protected function search_index_comment_source( string $post_type ): ?string {
		$sources = $this->search_index_sources();

		foreach ( $sources as $object_type => $source ) {
			if ( 'comment' !== $source['kind'] || empty( $sources[ $source['parent'] ] ) ) {
				continue;
			}

			if ( in_array( $post_type, (array) $sources[ $source['parent'] ]['post_types'], true ) ) {
				return $object_type;
			}
		}

		return null;
	}

	/**
	 * Turn stored HTML into searchable plain text.
	 *
	 * @param string $html Stored content.
	 * @return string
	 */
	protected function search_index_plain_text( string $html ): string {
		// Space before each tag, so words in adjacent blocks do not run together.
		$text = wp_strip_all_tags( str_replace( '<', ' <', compro_strip_mention_emails( $html ) ) );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Insert or update one index row.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param array  $document    Row data: parent_id, author_id, title, content.
	 * @param object $source      Original post or comment, passed to the filter.
	 * @return void
	 */
	protected function search_index_upsert( string $object_type, int $object_id, array $document, $source ): void {
		global $wpdb;

		/**
		 * Filter the document stored in the search index.
		 *
		 * @param array  $document    Row data: parent_id, author_id, title, content.
		 * @param string $object_type Object type.
		 * @param object $source      Original post or comment.
		 */
		$document = (array) apply_filters( 'compro_search_index_document', $document, $object_type, $source );

		$table = self::search_index_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; no WP API available.
		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i ( object_type, object_id, parent_id, author_id, title, content, updated_at ) VALUES ( %s, %d, %d, %d, %s, %s, %s )
				ON DUPLICATE KEY UPDATE parent_id = VALUES( parent_id ), author_id = VALUES( author_id ), title = VALUES( title ), content = VALUES( content ), updated_at = VALUES( updated_at )',
				$table,
				$object_type,
				$object_id,
				isset( $document['parent_id'] ) ? (int) $document['parent_id'] : 0,
				isset( $document['author_id'] ) ? (int) $document['author_id'] : 0,
				isset( $document['title'] ) ? (string) $document['title'] : '',
				isset( $document['content'] ) ? (string) $document['content'] : '',
				current_time( 'mysql', true )
			)
		);

		// Table removed outside the plugin: forget the install so it is rebuilt and searches fall back to LIKE meanwhile.
		if ( false === $written && false !== stripos( (string) $wpdb->last_error, "doesn't exist" ) ) {
			delete_option( 'compro_search_index_db_version' );
		}
	}

	/**
	 * Remove index rows.
	 *
	 * @param string $object_type Object type.
	 * @param int    $id          Object ID, or parent ID when $by_parent is true.
	 * @param bool   $by_parent   Match on parent_id instead of object_id.
	 * @return void
	 */
	protected function search_index_remove( string $object_type, int $id, bool $by_parent = false ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; no WP API available.
		$wpdb->delete(
			self::search_index_table(),
			array(
				'object_type'                            => $object_type,
				( $by_parent ? 'parent_id' : 'object_id' ) => $id,
			),
			array( '%s', '%d' )
		);
	}

	/**
	 * Index a post; only published posts are searchable.
	 *
	 * @param \WP_Post $post        Post object.
	 * @param string   $object_type Object type.
	 * @return void
	 */
	protected function search_index_write_post( \WP_Post $post, string $object_type ): void {
		if ( 'publish' !== $post->post_status ) {
			$this->search_index_remove( $object_type, (int) $post->ID );
			return;
		}

		$this->search_index_upsert(
			$object_type,
			(int) $post->ID,
			array(
				'parent_id' => (int) $post->post_parent,
				'author_id' => (int) $post->post_author,
				'title'     => $this->search_index_plain_text( (string) $post->post_title ),
				'content'   => $this->search_index_plain_text( (string) $post->post_content ),
			),
			$post
		);
	}

	/**
	 * Index a comment; only approved comments are searchable.
	 *
	 * @param \WP_Comment $comment     Comment object.
	 * @param string      $object_type Object type.
	 * @return void
	 */
	protected function search_index_write_comment( \WP_Comment $comment, string $object_type ): void {
		if ( '1' !== (string) $comment->comment_approved ) {
			$this->search_index_remove( $object_type, (int) $comment->comment_ID );
			return;
		}

		$this->search_index_upsert(
			$object_type,
			(int) $comment->comment_ID,
			array(
				'parent_id' => (int) $comment->comment_post_ID,
				'author_id' => (int) $comment->user_id,
				'title'     => '',
				'content'   => $this->search_index_plain_text( (string) $comment->comment_content ),
			),
			$comment
		);
	}

	/**
	 * Keep a post row in sync after it is saved.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 * @return void
	 */
	public function search_index_sync_post( $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post ) ) {
			return;
		}

		$object_type = $this->search_index_post_source( $post->post_type );
		if ( null === $object_type || ! $this->search_index_table_ready() ) {
			return;
		}

		$this->search_index_write_post( $post, $object_type );
	}

	/**
	 * Drop a deleted post's row and its comment rows.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Deleted post (passed since WordPress 5.5).
	 * @return void
	 */
	public function search_index_delete_post( $post_id, $post = null ): void {
		if ( ! $this->search_index_table_ready() ) {
			return;
		}

		$post_object_type    = $post instanceof \WP_Post ? $this->search_index_post_source( $post->post_type ) : null;
		$comment_object_type = $post instanceof \WP_Post ? $this->search_index_comment_source( $post->post_type ) : null;

		// Other post types (orders, pages, ...) have no rows here, so skip the queries.
		if ( $post instanceof \WP_Post && null === $post_object_type && null === $comment_object_type ) {
			return;
		}

		foreach ( $this->search_index_sources() as $object_type => $source ) {
			if ( 'post' === $source['kind'] ) {
				$this->search_index_remove( $object_type, (int) $post_id );
			} else {
				$this->search_index_remove( $object_type, (int) $post_id, true );
			}
		}
	}

	/**
	 * Keep a comment row in sync after any comment change.
	 *
	 * @param int $comment_id Comment ID.
	 * @return void
	 */
	public function search_index_sync_comment( $comment_id ): void {
		if ( ! $this->search_index_table_ready() ) {
			return;
		}

		$comment_id = (int) ( $comment_id instanceof \WP_Comment ? $comment_id->comment_ID : $comment_id );
		$comment    = get_comment( $comment_id );

		if ( ! $comment ) {
			// Already deleted: drop the row from every comment source of this class.
			foreach ( $this->search_index_sources() as $object_type => $source ) {
				if ( 'comment' === $source['kind'] ) {
					$this->search_index_remove( $object_type, $comment_id );
				}
			}
			return;
		}

		$post        = get_post( (int) $comment->comment_post_ID );
		$object_type = $post ? $this->search_index_comment_source( $post->post_type ) : null;

		if ( null !== $object_type ) {
			$this->search_index_write_comment( $comment, $object_type );
		}
	}

	/**
	 * Whether the table exists at the current schema version.
	 *
	 * @return bool
	 */
	protected function search_index_table_ready(): bool {
		return self::search_index_db_version() === get_option( 'compro_search_index_db_version' );
	}

	/**
	 * Schedule the backfill until every source is done.
	 *
	 * @return void
	 */
	public function schedule_search_index_backfill(): void {
		$hook = $this->search_index_cron_hook();

		if ( ! $this->search_index_table_ready() || $this->search_index_backfill_done() ) {
			wp_clear_scheduled_hook( $hook );
			return;
		}

		if ( ! wp_next_scheduled( $hook ) ) {
			// Reuses the plugin's 15-minute schedule registered by the Cron class.
			wp_schedule_event( time(), 'compro_every_fifteen_minutes', $hook );
		}
	}

	/**
	 * Unschedule the backfill. Call on deactivation.
	 *
	 * @return void
	 */
	public function unschedule_search_index_backfill(): void {
		wp_clear_scheduled_hook( $this->search_index_cron_hook() );
	}

	/**
	 * Whether every source of this class is fully backfilled.
	 *
	 * @return bool
	 */
	protected function search_index_backfill_done(): bool {
		foreach ( array_keys( $this->search_index_sources() ) as $object_type ) {
			if ( 'done' !== get_option( $this->search_index_progress_option( $object_type ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Fallback runner when WP-Cron is disabled; runs at most about once a minute.
	 *
	 * @return void
	 */
	public function maybe_run_search_index_backfill_fallback(): void {
		if ( ! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON ) {
			return;
		}

		if ( wp_doing_cron() || wp_doing_ajax() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		if ( ! $this->search_index_table_ready() || $this->search_index_backfill_done() ) {
			return;
		}

		$lock = 'compro_search_index_lock_' . $this->search_index_slug();
		if ( get_transient( $lock ) ) {
			return;
		}
		set_transient( $lock, 1, 60 );

		// Runs inside a visitor's request, so keep each slice short.
		$this->run_search_index_backfill( 5 );
	}

	/**
	 * Cron callback: index old posts and comments in ID order, resuming from the saved cursor.
	 *
	 * @param int $time_limit Seconds to run before saving progress.
	 * @return void
	 */
	public function run_search_index_backfill( $time_limit = 20 ): void {
		global $wpdb;

		if ( ! $this->search_index_table_ready() ) {
			return;
		}

		$sources    = $this->search_index_sources();
		$start      = time();
		$batch_size = 200;
		$time_limit = max( 1, (int) $time_limit );

		foreach ( $sources as $object_type => $source ) {
			$option = $this->search_index_progress_option( $object_type );

			while ( 'done' !== get_option( $option ) ) {
				if ( ( time() - $start ) >= $time_limit ) {
					return;
				}

				$last_id    = (int) get_option( $option, 0 );
				$post_types = 'post' === $source['kind'] ? (array) $source['post_types'] : (array) $sources[ $source['parent'] ]['post_types'];

				if ( 'post' === $source['kind'] ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Keyset batch; placeholders built above.
					$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ( " . implode( ', ', array_fill( 0, count( $post_types ), '%s' ) ) . " ) AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d", array_merge( $post_types, array( $last_id, $batch_size ) ) ) );

					_prime_post_caches( array_map( 'intval', $ids ), false, false );
					foreach ( $ids as $id ) {
						$post = get_post( (int) $id );
						if ( $post ) {
							$this->search_index_write_post( $post, $object_type );
						}
					}
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Keyset batch; placeholders built above.
					$ids = $wpdb->get_col( $wpdb->prepare( "SELECT c.comment_ID FROM {$wpdb->comments} c INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE p.post_type IN ( " . implode( ', ', array_fill( 0, count( $post_types ), '%s' ) ) . " ) AND c.comment_approved = '1' AND c.comment_ID > %d ORDER BY c.comment_ID ASC LIMIT %d", array_merge( $post_types, array( $last_id, $batch_size ) ) ) );

					foreach ( $ids as $id ) {
						$comment = get_comment( (int) $id );
						if ( $comment ) {
							$this->search_index_write_comment( $comment, $object_type );
						}
					}
				}

				if ( count( $ids ) < $batch_size ) {
					update_option( $option, 'done', true );
				} else {
					update_option( $option, (int) end( $ids ), true );
				}

				// Drop the batch from the in-memory cache so a long run does not exhaust memory.
				if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
					wp_cache_flush_runtime();
				}
			}
		}

		$this->schedule_search_index_backfill();
	}

	/**
	 * Build a WHERE condition that matches every search word in at least one field.
	 *
	 * @param string   $search    Search query.
	 * @param string[] $fields    Field names from search_index_fields() to search in.
	 * @param string   $id_column Fully qualified column of the result ID, e.g. "wp_posts.ID".
	 * @return string|null SQL condition, or null when the index cannot answer (caller keeps its old query).
	 */
	public function search_index_where_sql( string $search, array $fields, string $id_column ): ?string {
		global $wpdb;

		$definitions = array_intersect_key( $this->search_index_fields(), array_flip( $fields ) );
		if ( empty( $definitions ) ) {
			return null;
		}

		$object_types = array_unique( wp_list_pluck( $definitions, 'object_type' ) );
		if ( ! $this->search_index_is_ready( $object_types ) ) {
			return null;
		}

		$words = $this->search_index_terms( $search );
		if ( empty( $words ) ) {
			return null;
		}

		$table      = self::search_index_table();
		$mode       = (string) get_option( 'compro_search_index_mode' );
		$token_size = max( 1, (int) get_option( 'compro_search_index_token_size', 3 ) );
		$columns    = self::search_index_columns();
		$conditions = array();

		foreach ( $words as $word ) {
			// MATCH drops punctuation ("100%" would match "1001"), so only plain letters, digits and marks
			// at least one token long use it; anything else uses LIKE on the index table.
			$match_word      = 'none' !== $mode && mb_strlen( $word ) >= $token_size && preg_match( '/^[\p{L}\p{N}\p{M}]+$/u', $word );
			$against         = 'ngram' === $mode ? '"' . $word . '"' : $word . '*';
			$word_conditions = array();

			foreach ( $definitions as $definition ) {
				$column = $definition['column'];
				$match  = 'parent_id' === $definition['match'] ? 'parent_id' : 'object_id';

				if ( ! isset( $columns[ $column ] ) ) {
					continue;
				}

				$text_sql = $match_word
					? $wpdb->prepare( "MATCH( `{$column}` ) AGAINST( %s IN BOOLEAN MODE )", $against ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Column comes from the schema whitelist.
					: $wpdb->prepare( "`{$column}` LIKE %s", '%' . $wpdb->esc_like( $word ) . '%' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Column comes from the schema whitelist.

				$word_conditions[] = $wpdb->prepare(
					"{$id_column} IN ( SELECT `{$match}` FROM %i WHERE object_type = %s AND {$text_sql} )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Identifiers are whitelisted; text SQL is prepared above.
					$table,
					$definition['object_type']
				);
			}

			if ( empty( $word_conditions ) ) {
				return null;
			}

			$conditions[] = '( ' . implode( ' OR ', $word_conditions ) . ' )';
		}

		return implode( ' AND ', $conditions );
	}

	/**
	 * Shortest search word, in characters, that is searched; shorter words are ignored.
	 *
	 * @return int
	 */
	public function search_index_min_length(): int {
		/**
		 * Filter the minimum search word length.
		 *
		 * @param int $length Minimum characters per word.
		 */
		return max( 1, (int) apply_filters( 'compro_search_min_length', 3 ) );
	}

	/**
	 * Split a search query into the words that are long enough to search.
	 *
	 * @param string $search Search query.
	 * @return string[]
	 */
	public function search_index_terms( string $search ): array {
		$min = $this->search_index_min_length();

		return array_values(
			array_filter(
				preg_split( '/\s+/u', trim( $search ), -1, PREG_SPLIT_NO_EMPTY ),
				function ( $word ) use ( $min ) {
					return mb_strlen( $word ) >= $min;
				}
			)
		);
	}

	/**
	 * Error for a search query that has no word long enough to search.
	 *
	 * @param string $search Search query.
	 * @return \WP_Error|null WP_Error when the query is too short, null otherwise.
	 */
	public function search_index_validate_query( string $search ): ?\WP_Error {
		if ( '' === trim( $search ) || ! empty( $this->search_index_terms( $search ) ) ) {
			return null;
		}

		$min = $this->search_index_min_length();

		return new \WP_Error(
			'rest_search_too_short',
			/* translators: %d: minimum number of characters. */
			sprintf( _n( 'Please enter at least %d character to search.', 'Please enter at least %d characters to search.', $min, 'truecommunity' ), $min ),
			array(
				'status'     => 400,
				'min_length' => $min,
			)
		);
	}
}
