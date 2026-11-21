<?php
/**
 * Private storage for files sent in messages.
 *
 * Message files live in uploads/compro-messages/<random token>/, a path nobody
 * can guess and that never leaves the server. They are only handed out through ?compro_message_file=<attachment>&message=<message>, which checks
 * that the viewer takes part in that conversation (or uploaded the file), and
 * they are left out of the media library, /wp/v2/media and attachment pages.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Message_Files.
 */
class Message_Files {

	use Singleton;

	/**
	 * Attachment meta marking a private message file.
	 *
	 * @var string
	 */
	const META = '_compro_message_file';

	/**
	 * Folder under uploads holding message files.
	 *
	 * @var string
	 */
	const DIR = 'compro-messages';

	/**
	 * Query argument of the file address.
	 *
	 * @var string
	 */
	const QUERY_ARG = 'compro_message_file';

	/**
	 * Option holding the progress of moving older message files.
	 *
	 * @var string
	 */
	const BACKFILL_OPTION = 'compro_message_files_backfill';

	/**
	 * Cron hook that moves older message files.
	 *
	 * @var string
	 */
	const BACKFILL_HOOK = 'compro_message_files_backfill';

	/**
	 * Messages handled per backfill run.
	 *
	 * @var int
	 */
	const BACKFILL_BATCH = 50;

	/**
	 * Initialize class.
	 *
	 * @return void
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'init', array( $this, 'maybe_serve_file' ), 20 );
		add_action( 'init', array( $this, 'schedule_backfill' ) );
		add_action( self::BACKFILL_HOOK, array( $this, 'run_backfill' ) );
		add_action( 'template_redirect', array( $this, 'block_attachment_page' ), 0 );
		add_filter( 'ajax_query_attachments_args', array( $this, 'exclude_from_query' ) );
		add_filter( 'rest_attachment_query', array( $this, 'exclude_from_query' ) );
		add_filter( 'rest_request_before_callbacks', array( $this, 'hide_rest_item' ), 10, 3 );
	}

	/**
	 * Whether an attachment is a private message file.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function is_protected( int $attachment_id ): bool {
		return $attachment_id > 0 && (bool) get_post_meta( $attachment_id, self::META, true );
	}

	/**
	 * Move an attachment (with its image sizes) into private storage.
	 *
	 * @param int $attachment_id Attachment ID on the current site.
	 * @return bool True when the file is private afterwards.
	 */
	public function protect( int $attachment_id ): bool {
		if ( $this->is_protected( $attachment_id ) ) {
			return true;
		}

		$file    = (string) get_attached_file( $attachment_id );
		$uploads = wp_upload_dir();
		if ( '' === $file || ! file_exists( $file ) || ! empty( $uploads['error'] ) ) {
			return false;
		}

		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! WP_Filesystem() || ! $wp_filesystem ) {
			return false;
		}

		$base     = trailingslashit( $uploads['basedir'] ) . self::DIR;
		$relative = self::DIR . '/' . bin2hex( random_bytes( 16 ) );
		$target   = trailingslashit( $uploads['basedir'] ) . $relative;
		if ( ! wp_mkdir_p( $target ) ) {
			return false;
		}
		$this->guard_dir( $base );

		$meta  = wp_get_attachment_metadata( $attachment_id );
		$names = array( wp_basename( $file ) );
		if ( is_array( $meta ) ) {
			foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$names[] = wp_basename( $size['file'] );
				}
			}
			if ( ! empty( $meta['original_image'] ) ) {
				$names[] = wp_basename( $meta['original_image'] );
			}
		}

		$source = dirname( $file );
		foreach ( array_unique( $names ) as $name ) {
			if ( file_exists( $source . '/' . $name ) && ! $wp_filesystem->move( $source . '/' . $name, $target . '/' . $name, true ) ) {
				return false;
			}
		}

		update_attached_file( $attachment_id, $target . '/' . wp_basename( $file ) );
		if ( is_array( $meta ) && isset( $meta['file'] ) ) {
			$meta['file'] = $relative . '/' . wp_basename( $file );
			wp_update_attachment_metadata( $attachment_id, $meta );
		}
		update_post_meta( $attachment_id, self::META, 1 );
		clean_post_cache( $attachment_id );

		return true;
	}

	/**
	 * Address that serves a private message file after checking access.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $message_id    Message holding the file; 0 while the uploader is still writing it.
	 * @param int $blog_id       Site the attachment belongs to; 0 for the current site.
	 * @return string
	 */
	public function file_url( int $attachment_id, int $message_id = 0, int $blog_id = 0 ): string {
		$args = array( self::QUERY_ARG => $attachment_id );
		if ( $message_id ) {
			$args['message'] = $message_id;
		}

		return add_query_arg( $args, get_home_url( $blog_id ? $blog_id : null, '/' ) );
	}

	/**
	 * Address to show for one stored message attachment.
	 *
	 * Private files get the checked address; anything else keeps its stored URL.
	 *
	 * @param array $attachment Stored attachment ({ url, id, blog? }).
	 * @param int   $message_id Message ID.
	 * @return string
	 */
	public function display_url( array $attachment, int $message_id ): string {
		$url     = isset( $attachment['url'] ) ? (string) $attachment['url'] : '';
		$id      = isset( $attachment['id'] ) ? (int) $attachment['id'] : 0;
		$blog_id = isset( $attachment['blog'] ) ? (int) $attachment['blog'] : 0;
		if ( ! $id ) {
			return $url;
		}

		$switched = is_multisite() && $blog_id && get_current_blog_id() !== $blog_id;
		if ( $switched ) {
			switch_to_blog( $blog_id );
		}

		// Without a site ID the ID only counts when it still points at the stored file on this site.
		$owned = $blog_id || ( '' !== $url && (string) wp_get_attachment_url( $id ) === $url );
		if ( $owned && $this->is_protected( $id ) ) {
			$url = $this->file_url( $id, $message_id, $blog_id );
		}

		if ( $switched ) {
			restore_current_blog();
		}

		return $url;
	}

	/**
	 * Serve a private message file to someone allowed to see it.
	 *
	 * @return void
	 */
	public function maybe_serve_file(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only file request; access is checked below.
		if ( ! isset( $_GET[ self::QUERY_ARG ] ) ) {
			return;
		}

		$attachment_id = absint( $_GET[ self::QUERY_ARG ] );
		$message_id    = isset( $_GET['message'] ) ? absint( $_GET['message'] ) : 0;
		$size          = isset( $_GET['size'] ) ? sanitize_key( wp_unslash( $_GET['size'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! is_user_logged_in() || ! $this->is_protected( $attachment_id ) || ! $this->can_view( $attachment_id, $message_id, get_current_user_id() ) ) {
			$this->not_found();
		}

		$file = (string) get_attached_file( $attachment_id );
		if ( $size && wp_attachment_is_image( $attachment_id ) ) {
			$image   = image_get_intermediate_size( $attachment_id, $size );
			$uploads = wp_upload_dir();
			if ( $image && ! empty( $image['path'] ) ) {
				$file = trailingslashit( $uploads['basedir'] ) . $image['path'];
			}
		}

		if ( '' === $file || ! is_readable( $file ) ) {
			$this->not_found();
		}

		$this->send_file( $file, (string) get_post_mime_type( $attachment_id ) );
	}

	/**
	 * Whether a user may open a private message file.
	 *
	 * The uploader always may (the file is not sent yet while they write);
	 * anyone else needs to take part in the conversation of a message that holds it.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $message_id    Message ID.
	 * @param int $user_id       User ID.
	 * @return bool
	 */
	public function can_view( int $attachment_id, int $message_id, int $user_id ): bool {
		if ( ! $user_id ) {
			return false;
		}

		if ( (int) get_post_field( 'post_author', $attachment_id ) === $user_id ) {
			return true;
		}

		if ( ! $message_id ) {
			return false;
		}

		global $wpdb;

		$cache_key = compro_cache_key( 'Message_Files::can_view', array( $message_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT m.meta_data FROM %i m INNER JOIN %i p ON p.thread_id = m.thread_id AND p.user_id = %d WHERE m.id = %d AND m.is_deleted = 0',
					$wpdb->base_prefix . 'compro_messages',
					$wpdb->base_prefix . 'compro_message_participants',
					$user_id,
					$message_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}

		$meta = $cached ? json_decode( (string) $cached, true ) : null;
		foreach ( (array) ( $meta['attachments'] ?? array() ) as $attachment ) {
			$blog_id = isset( $attachment['blog'] ) ? (int) $attachment['blog'] : get_current_blog_id();
			if ( isset( $attachment['id'] ) && (int) $attachment['id'] === $attachment_id && get_current_blog_id() === $blog_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Keep private message files out of attachment queries (media library, /wp/v2/media).
	 *
	 * @param array $args Query arguments.
	 * @return array
	 */
	public function exclude_from_query( $args ) {
		$args = (array) $args;

		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Only private message files carry this meta.
		$args['meta_query']   = isset( $args['meta_query'] ) ? (array) $args['meta_query'] : array();
		$args['meta_query'][] = array(
			'key'     => self::META,
			'compare' => 'NOT EXISTS',
		);

		return $args;
	}

	/**
	 * Answer /wp/v2/media/<id> for a private message file as if it did not exist.
	 *
	 * Runs before the handler, so other plugins' attachment response filters never see an error.
	 *
	 * @param \WP_REST_Response|\WP_Error|mixed $response Result so far.
	 * @param array                            $handler  Route handler.
	 * @param \WP_REST_Request                 $request  Request.
	 * @return \WP_REST_Response|\WP_Error|mixed
	 */
	public function hide_rest_item( $response, $handler, $request ) {
		if ( $request instanceof \WP_REST_Request && preg_match( '#^/wp/v2/media/(\d+)#', $request->get_route(), $match ) ) {
			$id = (int) $match[1];
			if ( $this->is_protected( $id ) && ! current_user_can( 'edit_post', $id ) ) {
				return new \WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.', 'truecommunity' ), array( 'status' => 404 ) );
			}
		}

		return $response;
	}

	/**
	 * Attachment pages of private message files are not found.
	 *
	 * @return void
	 */
	public function block_attachment_page(): void {
		if ( is_attachment() && $this->is_protected( (int) get_queried_object_id() ) ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
		}
	}

	/**
	 * Queue the one-time move of message files sent before they were kept private.
	 *
	 * @return void
	 */
	public function schedule_backfill(): void {
		$state = (array) get_option( self::BACKFILL_OPTION, array() );
		if ( ! empty( $state['done'] ) || wp_next_scheduled( self::BACKFILL_HOOK ) ) {
			return;
		}

		wp_schedule_single_event( time(), self::BACKFILL_HOOK );
	}

	/**
	 * Move one batch of older message files on this site into private storage.
	 *
	 * Messages are network-wide, so each site only takes the files that belong
	 * to it. A file also used outside messages (a post, comment, featured image
	 * or attached to a post) stays where it is.
	 *
	 * @return void
	 */
	public function run_backfill(): void {
		global $wpdb;

		$state  = wp_parse_args(
			(array) get_option( self::BACKFILL_OPTION, array() ),
			array(
				'cursor' => 0,
				'done'   => false,
			)
		);
		$table  = $wpdb->base_prefix . 'compro_messages';
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check.
		if ( $state['done'] || ! $exists ) {
			update_option(
				self::BACKFILL_OPTION,
				array(
					'cursor' => 0,
					'done'   => true,
				),
				false
			);
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time batched upgrade over a plugin table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, meta_data FROM %i WHERE id > %d AND meta_data LIKE %s ORDER BY id ASC LIMIT %d',
				$table,
				(int) $state['cursor'],
				'%' . $wpdb->esc_like( '"attachments"' ) . '%',
				self::BACKFILL_BATCH
			)
		);

		foreach ( $rows as $row ) {
			$meta    = json_decode( (string) $row->meta_data, true );
			$changed = false;
			foreach ( (array) ( $meta['attachments'] ?? array() ) as $i => $attachment ) {
				$id  = isset( $attachment['id'] ) ? (int) $attachment['id'] : 0;
				$url = isset( $attachment['url'] ) ? (string) $attachment['url'] : '';
				if ( ! $id || isset( $attachment['blog'] ) || '' === $url || (string) wp_get_attachment_url( $id ) !== $url ) {
					continue;
				}

				if ( ! $this->used_outside_messages( $id, $url ) ) {
					$this->protect( $id );
				}
				$meta['attachments'][ $i ]['blog'] = get_current_blog_id();
				$meta['attachments'][ $i ]['url']  = (string) wp_get_attachment_url( $id );
				$changed                           = true;
			}

			if ( $changed ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$wpdb->update( $table, array( 'meta_data' => wp_json_encode( $meta ) ), array( 'id' => (int) $row->id ) );
			}
			$state['cursor'] = (int) $row->id;
		}

		$state['done'] = count( $rows ) < self::BACKFILL_BATCH;
		update_option( self::BACKFILL_OPTION, $state, false );
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( ! $state['done'] ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::BACKFILL_HOOK );
		}
	}

	/**
	 * Whether an attachment is used anywhere besides messages.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $url           File URL.
	 * @return bool
	 */
	private function used_outside_messages( int $attachment_id, string $url ): bool {
		global $wpdb;

		if ( (int) get_post_field( 'post_parent', $attachment_id ) > 0 ) {
			return true;
		}

		$serialized = array( '%' . $wpdb->esc_like( 'i:' . $attachment_id . ';' ) . '%', '%' . $wpdb->esc_like( '"' . $attachment_id . '"' ) . '%' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time upgrade lookups.
		$in_posts = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->postmeta} WHERE ( meta_key = '_thumbnail_id' AND meta_value = %s ) OR ( meta_key IN ( '_compro_post_images', '_compro_post_video_ids' ) AND ( meta_value LIKE %s OR meta_value LIKE %s ) ) LIMIT 1",
				(string) $attachment_id,
				$serialized[0],
				$serialized[1]
			)
		);
		$in_comments = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->commentmeta} WHERE meta_key = 'file_ids' AND ( meta_value LIKE %s OR meta_value LIKE %s ) LIMIT 1",
				$serialized[0],
				$serialized[1]
			)
		);
		$in_content = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_content LIKE %s LIMIT 1",
				'%' . $wpdb->esc_like( $url ) . '%'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return (bool) ( $in_posts || $in_comments || $in_content );
	}

	/**
	 * Keep the private folder from being listed; its random sub-folder names do the rest.
	 *
	 * @param string $dir Folder path.
	 * @return void
	 */
	private function guard_dir( string $dir ): void {
		global $wp_filesystem;

		if ( ! file_exists( $dir . '/index.php' ) ) {
			$wp_filesystem->put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n", FS_CHMOD_FILE );
		}
	}

	/**
	 * Stream a file to the browser and stop.
	 *
	 * Images, PDFs and videos open in the browser; anything else downloads.
	 * A single byte range is honoured so videos can stream and seek.
	 *
	 * @param string $file Absolute path.
	 * @param string $mime MIME type.
	 * @return void
	 */
	private function send_file( string $file, string $mime ): void {
		$inline = in_array( $mime, array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf', 'video/mp4', 'video/webm', 'video/ogg', 'video/quicktime' ), true );
		$name   = wp_basename( $file );
		$size   = (int) filesize( $file );
		$start  = 0;
		$end    = $size - 1;

		while ( ob_get_level() ) {
			ob_end_clean();
		}

		$range   = isset( $_SERVER['HTTP_RANGE'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) ) : '';
		$partial = (bool) preg_match( '/^bytes=(\d*)-(\d*)$/', $range, $match ) && ( '' !== $match[1] || '' !== $match[2] );
		if ( $partial ) {
			if ( '' === $match[1] ) {
				$start = max( 0, $size - (int) $match[2] );
			} else {
				$start = (int) $match[1];
				$end   = '' === $match[2] ? $end : min( (int) $match[2], $end );
			}

			if ( $start > $end ) {
				status_header( 416 );
				header( 'Content-Range: bytes */' . $size );
				exit;
			}
		}

		status_header( $partial ? 206 : 200 );
		header( 'Content-Type: ' . ( $mime ? $mime : 'application/octet-stream' ) );
		header( 'Content-Length: ' . (string) ( $end - $start + 1 ) );
		header( 'Accept-Ranges: bytes' );
		if ( $partial ) {
			header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $size );
		}
		header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . str_replace( '"', '', $name ) . '"; filename*=UTF-8\'\'' . rawurlencode( $name ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: private, max-age=86400' );
		header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', (int) filemtime( $file ) ) . ' GMT' );

		if ( ! $partial ) {
			readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams a private file after the access check.
			exit;
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streams the requested byte range of a private file.
		$handle = fopen( $file, 'rb' );
		if ( $handle ) {
			fseek( $handle, $start );
			$left = $end - $start + 1;
			while ( $left > 0 && ! feof( $handle ) ) {
				$chunk = fread( $handle, min( 8192, $left ) );
				if ( false === $chunk || '' === $chunk ) {
					break;
				}
				echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw file bytes.
				$left -= strlen( $chunk );
				flush();
			}
			fclose( $handle );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Answer a file request that is missing or not allowed with a plain 404.
	 *
	 * @return void
	 */
	private function not_found(): void {
		status_header( 404 );
		nocache_headers();
		exit;
	}
}
