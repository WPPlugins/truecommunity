<?php
/**
 * Helper functions
 *
 * @package Compro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Load header template
 *
 * @return void
 */
function compro_get_header() {
	$header_path = COMPRO_DIR_PATH . 'inc/classes/templates/header.php';
	if ( file_exists( $header_path ) ) {
		load_template( $header_path );
	}
}

/**
 * Load footer template
 *
 * @return void
 */
function compro_get_footer() {
	$footer_path = COMPRO_DIR_PATH . 'inc/classes/templates/footer.php';
	if ( file_exists( $footer_path ) ) {
		load_template( $footer_path );
	}
}

/**
 * Get visibility integer value from string.
 *
 * Maps visibility string values to database integer values.
 * 1 = Public, 2 = Only me, 3 = Friends
 *
 * @param string $visibility Visibility string value ('public', 'only_me', 'friends').
 * @return int Visibility integer value (default: 1 for 'public').
 */
function compro_get_visibility_value( string $visibility ): int {
	$visibility_map = array(
		'public'  => 1,
		'only_me' => 2,
		'friends' => 3,
	);

	return isset( $visibility_map[ $visibility ] ) ? $visibility_map[ $visibility ] : $visibility_map['public'];
}

/**
 * Get allowed image file extensions.
 *
 * @return array Array of allowed image file extensions.
 */
function compro_get_allowed_image_extensions(): array {
	return array( '.jpg', '.jpeg', '.png', '.gif', '.webp' );
}

/**
 * Get allowed file extensions for attachments.
 *
 * @return array Array of allowed file extensions.
 */
function compro_get_allowed_file_extensions(): array {
	return array( '.pdf', '.zip', '.doc', '.docx', '.xml', '.xlsx' );
}

/**
 * Get user_id from author name (user_name) using compro_users table.
 *
 * @param string $user_name Author/display name from compro_users table.
 * @return int|null User ID if found, null otherwise.
 */
function compro_get_author_to_user_id( string $user_name ) {
	global $wpdb;
	$table_name = $wpdb->base_prefix . 'compro_users';

	$cache_key = compro_cache_key( 'compro_get_author_to_user_id', array( $user_name ) );
	$user_id   = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
	if ( ! $found ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$user_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT user_id FROM %i WHERE user_name = %s LIMIT 1',
				$table_name,
				$user_name
			)
		);
		wp_cache_set( $cache_key, $user_id, COMPRO_CACHE_GROUP );
	}

	return null !== $user_id ? (int) $user_id : null;
}

/**
 * Check if a user is an active member of a group. Guests never have access.
 *
 * @param int $group_id Group (post) ID.
 * @param int $user_id  User ID.
 * @return bool True if the user is an active member.
 */
function compro_has_user_group_access_permission( int $group_id, int $user_id ): bool {
	if ( ! $user_id ) {
		return false;
	}
	// Site administrators can access every group.
	if ( user_can( $user_id, 'manage_options' ) ) {
		return true;
	}
	global $wpdb;
	$table  = $wpdb->prefix . 'compro_group_members';
	$cache_key = compro_cache_key( 'compro_has_user_group_access_permission', array( $group_id, $user_id ) );
	$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
	if ( ! $found ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$cached = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM %i WHERE group_id = %d AND member_id = %d AND status = 'active' LIMIT 1",
				$table,
				$group_id,
				$user_id
			)
		);
		wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
	}
	$active = $cached;
	return (bool) $active;
}

/**
 * Check if a user is explicitly blocked from a group.
 *
 * @param int $group_id Group (post) ID.
 * @param int $user_id  User ID.
 * @return bool True if user is blocked from the group.
 */
function compro_is_user_blocked_from_group( int $group_id, int $user_id ): bool {
	if ( ! $user_id ) {
		return false;
	}
	global $wpdb;
	$table  = $wpdb->prefix . 'compro_group_members';
	$cache_key = compro_cache_key( 'compro_is_user_blocked_from_group', array( $group_id, $user_id ) );
	$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
	if ( ! $found ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$cached = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT status FROM %i WHERE group_id = %d AND member_id = %d LIMIT 1",
				$table,
				$group_id,
				$user_id
			)
		);
		wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
	}
	$status = $cached;
	return 'blocked' === $status;
}


/**
 * Check whether the current user may manage the sections, lessons and lesson
 * children of a course. Course admins and instructors are allowed; other roles
 * are not.
 *
 * Add-on plugins should call this instead of re-implementing the rule, so the
 * permission logic stays in one place.
 *
 * @param int $course_id Course post ID.
 * @return bool
 */
function compro_user_can_manage_lessons( int $course_id ): bool {
	$user_id = get_current_user_id();
	$can     = \Compro\Classes\Courses::get_instance()->current_user_can_manage_lessons( $course_id );

	/**
	 * Filter whether a user can manage a course's lessons.
	 *
	 * @param bool $can       Whether the user is allowed.
	 * @param int  $course_id Course post ID.
	 * @param int  $user_id   User ID being checked.
	 */
	return (bool) apply_filters( 'compro_user_can_manage_lessons', $can, $course_id, $user_id );
}

/**
 * Whether a user may interact with a course rather than only read it: a course
 * manager, or an active member. Reading a sample lesson does not qualify, so
 * progress, notes and comments all stay closed until the user enrolls.
 *
 * @param int $course_id Course post ID.
 * @param int $user_id   User ID; defaults to the current user.
 * @return bool
 */
function compro_user_can_record_course_progress( int $course_id, int $user_id = 0 ): bool {
	$user_id = $user_id ? $user_id : get_current_user_id();

	if ( ! $course_id || ! $user_id ) {
		return false;
	}

	if ( user_can( $user_id, 'manage_options' ) || compro_user_can_manage_lessons( $course_id ) ) {
		return true;
	}

	global $wpdb;
	$cache_key = compro_cache_key( 'compro_user_can_record_course_progress', array( $course_id, $user_id ) );
	$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
	if ( ! $found ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$cached = $wpdb->get_var( $wpdb->prepare(
			"SELECT status FROM {$wpdb->prefix}compro_course_members WHERE course_id = %d AND member_id = %d LIMIT 1",
			$course_id,
			$user_id
		) );
		wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
	}
	$status = $cached;

	return 'active' === $status;
}

/**
 * Build an object-cache key for a plugin query.
 *
 * The key changes whenever any plugin table is written (every write deletes the
 * 'last_changed' marker in COMPRO_CACHE_CHANGED_GROUP) or, when listed, a core
 * cache group such as 'posts' or 'users' changes.
 *
 * @param string   $name        Query name.
 * @param array    $parts       Values that make the query unique.
 * @param string[] $core_groups Core cache groups whose data the query also reads.
 * @return string
 */
function compro_cache_key( string $name, array $parts = array(), array $core_groups = array() ): string {
	$salt = wp_cache_get_last_changed( COMPRO_CACHE_CHANGED_GROUP );
	foreach ( $core_groups as $group ) {
		$salt .= ':' . wp_cache_get_last_changed( $group );
	}

	return $name . ':' . md5( wp_json_encode( $parts ) . $salt );
}

/**
 * Copy the row objects of a cached result so callers cannot change the cached copy.
 *
 * @param mixed $value Cached query result.
 * @return mixed
 */
function compro_cache_copy( $value ) {
	if ( is_object( $value ) ) {
		return clone $value;
	}
	if ( is_array( $value ) ) {
		return array_map( 'compro_cache_copy', $value );
	}

	return $value;
}

/**
 * Whether the current user may see another user's email address.
 *
 * @param int $user_id User whose email would be shown.
 * @return bool
 */
function compro_current_user_can_see_email( int $user_id ): bool {
	return ( $user_id && get_current_user_id() === $user_id ) || current_user_can( 'list_users' );
}

/**
 * Columns a member search may match; email is searchable only by user managers.
 *
 * @return string[]
 */
function compro_user_search_columns(): array {
	$columns = array( 'user_login', 'user_nicename', 'display_name' );

	if ( current_user_can( 'list_users' ) ) {
		$columns[] = 'user_email';
	}

	return $columns;
}

/**
 * Remove the data-email attribute that older mention markup stored in content.
 *
 * @param string $html Post, comment or message HTML.
 * @return string
 */
function compro_strip_mention_emails( string $html ): string {
	if ( false === strpos( $html, 'data-email' ) ) {
		return $html;
	}

	return (string) preg_replace( '/\sdata-email=(["\'])[^"\']*\1/i', '', $html );
}

/**
 * Story post types a REST controller is allowed to create or update.
 *
 * @param string $context Controller context: 'stories' or 'entity-stories'.
 * @return array Allowed post type slugs.
 */
function compro_get_allowed_story_post_types( string $context = 'stories' ): array {
	$types = array(
		'stories'        => array( 'compro-stories' ),
		// 'compro-stories-group' is the legacy slug the app still sends for entity feeds.
		'entity-stories' => array( 'compro-group-stories', 'compro_group_stories', 'compro-stories-group' ),
	);

	$allowed = isset( $types[ $context ] ) ? $types[ $context ] : array();

	/**
	 * Filter the story post types a REST controller may write to.
	 *
	 * @param array  $allowed Allowed post type slugs.
	 * @param string $context Controller context.
	 */
	$allowed = (array) apply_filters( 'compro_allowed_story_post_types', $allowed, $context );

	return array_values( array_unique( array_map( 'sanitize_key', $allowed ) ) );
}

/**
 * Validate a requested story post type against the controller allowlist.
 *
 * @param mixed  $post_type Requested post type.
 * @param string $context   Controller context: 'stories' or 'entity-stories'.
 * @param string $default   Post type to use when none was requested.
 * @return string|WP_Error Allowed post type slug, or WP_Error when the request asked for anything else.
 */
function compro_sanitize_story_post_type( $post_type, string $context, string $default ) {
	$post_type = is_string( $post_type ) ? sanitize_key( $post_type ) : '';

	if ( '' === $post_type ) {
		return $default;
	}

	if ( ! in_array( $post_type, compro_get_allowed_story_post_types( $context ), true ) ) {
		return new WP_Error(
			'rest_invalid_post_type',
			__( 'Invalid post type.', 'truecommunity' ),
			array( 'status' => 400 )
		);
	}

	return $post_type;
}

/**
 * Clamp a requested story post type to the controller allowlist.
 *
 * Used on read paths, where an unexpected value should simply fall back to the
 * controller default instead of failing the request.
 *
 * @param mixed  $post_type Requested post type.
 * @param string $context   Controller context: 'stories' or 'entity-stories'.
 * @param string $default   Post type to use when the request asked for anything else.
 * @return string Allowed post type slug.
 */
function compro_clamp_story_post_type( $post_type, string $context, string $default ): string {
	$sanitized = compro_sanitize_story_post_type( $post_type, $context, $default );

	return is_wp_error( $sanitized ) ? $default : $sanitized;
}

/**
 * Keep only attachment IDs the current user is allowed to attach to a post.
 *
 * @param array $file_ids Requested attachment IDs.
 * @param int   $post_id  Post the files are being attached to (0 for a new post).
 * @return array Sanitized attachment IDs.
 */
function compro_sanitize_attachment_ids( array $file_ids, int $post_id = 0, array $already_attached = array() ): array {
	$current_user_id = get_current_user_id();
	$already_attached = array_map( 'absint', $already_attached );

	if ( $post_id > 0 ) {
		$existing = get_post_meta( $post_id, '_compro_post_images', true );
		if ( is_array( $existing ) ) {
			$already_attached = array_merge( $already_attached, array_map( 'absint', $existing ) );
		}
	}

	$sanitized = array();

	foreach ( $file_ids as $file_id ) {
		$file_id = absint( $file_id );

		if ( ! $file_id || in_array( $file_id, $sanitized, true ) ) {
			continue;
		}

		// Files already on the post stay, so a moderator edit does not drop them.
		if ( in_array( $file_id, $already_attached, true ) ) {
			$sanitized[] = $file_id;
			continue;
		}

		$attachment = get_post( $file_id );

		if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
			continue;
		}

		// Only the uploader (or someone who can edit the file) may attach it.
		if ( (int) $attachment->post_author !== $current_user_id && ! current_user_can( 'edit_post', $file_id ) ) {
			continue;
		}

		$sanitized[] = $file_id;
	}

	// Enforce the "Maximum Files Per Upload" setting, but never drop files already on the post.
	$limit = max( \Compro\Classes\Settings\General::get_max_files(), count( $already_attached ) );

	return count( $sanitized ) > $limit ? array_slice( $sanitized, 0, $limit ) : $sanitized;
}

/**
 * Keep only video URLs that are safe to store and embed.
 *
 * @param array $video_urls Requested video URLs.
 * @return array Sanitized video URLs.
 */
function compro_sanitize_video_urls( array $video_urls ): array {
	$sanitized = array();

	foreach ( $video_urls as $url ) {
		if ( ! is_string( $url ) ) {
			continue;
		}

		$url = esc_url_raw( trim( $url ), array( 'http', 'https' ) );

		if ( '' === $url || ! wp_http_validate_url( $url ) || in_array( $url, $sanitized, true ) ) {
			continue;
		}

		$sanitized[] = $url;
	}

	return $sanitized;
}

/**
 * Sanitize poll data submitted with a story.
 *
 * @param mixed $poll_data Raw poll data.
 * @return array|null Sanitized poll data, or null when there is no usable poll.
 */
function compro_sanitize_poll_data( $poll_data ): ?array {
	if ( empty( $poll_data ) || ! is_array( $poll_data ) ) {
		return null;
	}

	$options = array();

	if ( isset( $poll_data['options'] ) && is_array( $poll_data['options'] ) ) {
		foreach ( $poll_data['options'] as $option ) {
			if ( ! is_scalar( $option ) ) {
				continue;
			}

			$option = trim( sanitize_text_field( (string) $option ) );

			// Duplicate options make the result chart meaningless.
			if ( '' === $option || in_array( $option, $options, true ) ) {
				continue;
			}

			$options[] = $option;
		}
	}

	// A poll needs at least two distinct choices.
	if ( count( $options ) < 2 ) {
		return null;
	}

	$end_date = '';

	if ( ! empty( $poll_data['end_date'] ) && is_scalar( $poll_data['end_date'] ) ) {
		$raw_end_date = trim( sanitize_text_field( (string) $poll_data['end_date'] ) );
		$timestamp    = strtotime( $raw_end_date );

		// Unparseable dates would make the poll never expire, so drop them.
		if ( false !== $timestamp ) {
			$end_date = $raw_end_date;
		}
	}

	return array(
		'options'        => $options,
		'allow_multiple' => ! empty( $poll_data['allow_multiple'] ),
		'end_date'       => $end_date,
	);
}

/**
 * Remap stored poll votes after the option list changed.
 *
 * Votes are stored by option index, so reordering or removing an option would
 * silently move every vote. This rebuilds the tallies by option label instead.
 *
 * @param int   $post_id     Post ID.
 * @param array $old_options Option labels before the edit.
 * @param array $new_options Option labels after the edit.
 * @return void
 */
function compro_remap_poll_votes( int $post_id, array $old_options, array $new_options ): void {
	if ( $old_options === $new_options ) {
		return;
	}

	$stored = get_post_meta( $post_id, '_compro_poll_votes', true );

	if ( ! is_array( $stored ) ) {
		return;
	}

	$new_index_by_label = array_flip( $new_options );
	$counts             = array_fill( 0, count( $new_options ), 0 );
	$remapped           = array();

	foreach ( $stored as $key => $value ) {
		// Per-user selections are stored as "_user_<id>" keys; tallies are rebuilt from them.
		if ( ! is_string( $key ) || 0 !== strpos( $key, '_user_' ) || ! is_array( $value ) ) {
			continue;
		}

		$indices = array();

		foreach ( $value as $old_index ) {
			$old_index = absint( $old_index );

			if ( ! isset( $old_options[ $old_index ] ) ) {
				continue;
			}

			$label = $old_options[ $old_index ];

			if ( ! isset( $new_index_by_label[ $label ] ) ) {
				continue;
			}

			$new_index = (int) $new_index_by_label[ $label ];

			if ( ! in_array( $new_index, $indices, true ) ) {
				$indices[] = $new_index;
				++$counts[ $new_index ];
			}
		}

		$remapped[ $key ] = $indices;

		$user_id = absint( substr( $key, strlen( '_user_' ) ) );

		if ( $user_id > 0 ) {
			$user_votes = get_user_meta( $user_id, '_compro_poll_votes', true );

			if ( is_array( $user_votes ) ) {
				$user_votes[ $post_id ] = $indices;
				update_user_meta( $user_id, '_compro_poll_votes', $user_votes );
			}
		}
	}

	update_post_meta( $post_id, '_compro_poll_votes', $counts + $remapped );
}

/**
 * Whether the request actually carried a parameter, ignoring schema defaults.
 *
 * An update must not reset fields the client simply left out, and defaults
 * applied by the REST server would otherwise look like client input.
 *
 * @param WP_REST_Request $request Request object.
 * @param string          $key     Parameter name.
 * @return bool
 */
function compro_request_has_input( WP_REST_Request $request, string $key ): bool {
	$sources = array(
		$request->get_json_params(),
		$request->get_body_params(),
		$request->get_query_params(),
		$request->get_url_params(),
	);

	foreach ( $sources as $params ) {
		if ( is_array( $params ) && array_key_exists( $key, $params ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Normalize an ID list that may arrive as an array or a JSON string.
 *
 * @param mixed $value Raw value.
 * @return array Array of IDs.
 */
function compro_parse_id_list( $value ): array {
	if ( is_string( $value ) ) {
		$decoded = json_decode( $value, true );
		$value   = is_array( $decoded ) ? $decoded : array();
	}

	return is_array( $value ) ? array_map( 'absint', $value ) : array();
}

/**
 * Normalize a URL list that may arrive as an array or a JSON string.
 *
 * @param mixed $value Raw value.
 * @return array Array of URLs.
 */
function compro_parse_url_list( $value ): array {
	if ( is_string( $value ) ) {
		$decoded = json_decode( $value, true );
		$value   = is_array( $decoded ) ? $decoded : array( $value );
	}

	return is_array( $value ) ? $value : array();
}

/**
 * Normalize poll input that may arrive as an array or a JSON string.
 *
 * @param mixed $value Raw value.
 * @return array|null Poll data array, or null when there is none.
 */
function compro_parse_poll_input( $value ): ?array {
	if ( is_string( $value ) ) {
		$value = json_decode( $value, true );
	}

	return is_array( $value ) ? $value : null;
}

/**
 * Resolve a commented/reacted object to the story it should link to.
 *
 * Attachments and embedded videos carry their own comments and reactions, but
 * they have no single-post route, so notifications must point at the parent story.
 *
 * @param int $object_id Post, attachment or video embed ID.
 * @return array{id:int,title:string} Linkable post ID and its title.
 */
function compro_resolve_story_target( int $object_id ): array {
	$post = get_post( $object_id );

	if ( ! $post ) {
		return array(
			'id'    => $object_id,
			'title' => '',
		);
	}

	if ( ! in_array( $post->post_type, array( 'attachment', 'compro_video_embed' ), true ) ) {
		return array(
			'id'    => $object_id,
			'title' => compro_plain_title( $object_id ),
		);
	}

	$meta_key = 'attachment' === $post->post_type ? '_compro_post_images' : '_compro_post_video_ids';

	$parents = get_posts(
		array(
			'post_type'        => array_values( get_post_types() ),
			'post_status'      => 'any',
			'posts_per_page'   => 1,
			'fields'           => 'ids',
			'suppress_filters' => false,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Media ids live in a serialized post meta array.
			'meta_query'       => array(
				'relation' => 'OR',
				array(
					'key'     => $meta_key,
					'value'   => 'i:' . $object_id . ';',
					'compare' => 'LIKE',
				),
				array(
					'key'     => $meta_key,
					'value'   => '"' . $object_id . '"',
					'compare' => 'LIKE',
				),
			),
		)
	);

	if ( empty( $parents ) ) {
		return array(
			'id'    => $object_id,
			'title' => compro_plain_title( $object_id ),
		);
	}

	$parent_id = (int) $parents[0];

	return array(
		'id'    => $parent_id,
		'title' => compro_plain_title( $parent_id ),
	);
}

/**
 * Sanitize user-written rich text for storage.
 *
 * wp_kses_post() keeps every data-* attribute, so a mention would carry the
 * mentioned member's email address into the rendered markup. Mentions are
 * resolved from data-id, and data-email is only read as a legacy fallback, so
 * the address is dropped before the content is saved.
 *
 * @param string $content Raw content from the editor.
 * @return string Sanitized content.
 */
function compro_sanitize_rich_text( $content ): string {
	$content = wp_kses_post( (string) $content );

	if ( false === stripos( $content, 'data-email' ) ) {
		return $content;
	}

	return (string) preg_replace( '/\s+data-email\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $content );
}

/**
 * REST permission check shared by member-only read routes.
 *
 * @return bool|WP_Error True when logged in, WP_Error otherwise.
 */
function compro_rest_logged_in_check() {
	if ( is_user_logged_in() ) {
		return true;
	}

	return new WP_Error(
		'rest_forbidden',
		__( 'You must be logged in.', 'truecommunity' ),
		array( 'status' => rest_authorization_required_code() )
	);
}

/**
 * Whether the current user may use an attachment as a cover/avatar image: an image they uploaded or can edit.
 *
 * @param int $attachment_id Attachment ID.
 * @return bool
 */
function compro_current_user_can_use_image( int $attachment_id ): bool {
	if ( ! $attachment_id || ! wp_attachment_is_image( $attachment_id ) ) {
		return false;
	}

	return (int) get_post_field( 'post_author', $attachment_id ) === get_current_user_id()
		|| current_user_can( 'edit_post', $attachment_id );
}

/**
 * Whether either user has blocked the other (member-level block).
 *
 * @param int $user_a User A.
 * @param int $user_b User B.
 * @return bool
 */
function compro_users_blocked_between( int $user_a, int $user_b ): bool {
	if ( ! $user_a || ! $user_b || $user_a === $user_b ) {
		return false;
	}

	global $wpdb;
	$table     = $wpdb->prefix . 'compro_friends';
	$cache_key = compro_cache_key( 'compro_users_blocked_between', array( min( $user_a, $user_b ), max( $user_a, $user_b ) ) );
	$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
	if ( ! $found ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$cached = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM %i WHERE status = 'blocked' AND ( ( user_id = %d AND friend_user_id = %d ) OR ( user_id = %d AND friend_user_id = %d ) ) LIMIT 1",
				$table,
				$user_a,
				$user_b,
				$user_b,
				$user_a
			)
		);
		wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
	}

	return ! empty( $cached );
}

/**
 * Return the IDs whose plugin cache entry is not stored yet.
 *
 * @param string   $name  Query name passed to compro_cache_key().
 * @param int[]    $ids   Object IDs.
 * @param callable $parts Maps an ID to the key parts used by the single-item query.
 * @return int[]
 */
function compro_cache_missing_ids( string $name, array $ids, callable $parts ): array {
	$missing = array();
	foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
		if ( $id <= 0 ) {
			continue;
		}
		wp_cache_get( compro_cache_key( $name, $parts( $id ) ), COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			$missing[] = $id;
		}
	}

	return $missing;
}

/**
 * Store batch-loaded values under the same keys the single-item queries read.
 *
 * @param string   $name    Query name passed to compro_cache_key().
 * @param int[]    $ids     Object IDs to store; IDs absent from $values get $default.
 * @param array    $values  Values keyed by object ID.
 * @param callable $parts   Maps an ID to the key parts used by the single-item query.
 * @param mixed    $default Value the single-item query returns when no row matches.
 * @return void
 */
function compro_cache_prime( string $name, array $ids, array $values, callable $parts, $default = null ): void {
	foreach ( $ids as $id ) {
		$value = array_key_exists( $id, $values ) ? $values[ $id ] : $default;
		wp_cache_set( compro_cache_key( $name, $parts( $id ) ), $value, COMPRO_CACHE_GROUP );
	}
}

/**
 * Run one "latest N rows per post" query for many posts with UNION ALL.
 *
 * @param callable $build_sql Returns the prepared single-post query (selecting post_id, with LIMIT) for an ID.
 * @param int[]    $ids       Post IDs.
 * @return array Rows keyed by post ID, each a list of row objects in query order.
 */
function compro_cache_top_rows_per_post( callable $build_sql, array $ids ): array {
	global $wpdb;

	if ( empty( $ids ) ) {
		return array();
	}

	$parts = array();
	foreach ( $ids as $id ) {
		$parts[] = '(' . $build_sql( (int) $id ) . ')';
	}

	$grouped = array();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Each part is prepared by the caller; callers cache the results.
	foreach ( (array) $wpdb->get_results( implode( ' UNION ALL ', $parts ) ) as $row ) {
		$grouped[ (int) $row->post_id ][] = $row;
	}

	return $grouped;
}

/**
 * A post title as plain text for REST responses: get_the_title() returns HTML
 * ("&" becomes "&#038;"), while the app prints titles as text.
 *
 * @param int|WP_Post $post Post ID or object.
 * @return string
 */
function compro_plain_title( $post ): string {
	return html_entity_decode( (string) get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}

/**
 * Whether a user belongs to the current site. On multisite a network user is
 * logged in on every subsite, but only the site's own users are its members.
 *
 * @param int $user_id User ID.
 * @return bool
 */
function compro_is_site_member( int $user_id ): bool {
	if ( $user_id <= 0 ) {
		return false;
	}

	return ! is_multisite() || is_super_admin( $user_id ) || is_user_member_of_blog( $user_id );
}

/**
 * Group permission settings and their defaults (who may do each action).
 *
 * Values: 'members' (every active member), 'mods' (admins and moderators), 'admins'.
 * Defaults keep the behaviour groups had before these settings existed.
 *
 * @return array<string,string> Setting key => default value.
 */
function compro_group_settings_defaults(): array {
	return array(
		'post'     => 'members', // Publish posts in Discussion.
		'invite'   => 'mods',    // Invite people to the group.
		'media'    => 'members', // Add photos and videos.
		'document' => 'members', // Add files.
		'message'  => 'mods',    // Message the group's members.
	);
}

/**
 * A group's permission settings, defaults filled in.
 *
 * @param int $group_id Group (post) ID.
 * @return array<string,string>
 */
function compro_get_group_settings( int $group_id ): array {
	$defaults = compro_group_settings_defaults();
	$saved    = get_post_meta( $group_id, '_compro_group_settings', true );
	$saved    = is_array( $saved ) ? $saved : array();

	$settings = array();
	foreach ( $defaults as $key => $default ) {
		$value            = isset( $saved[ $key ] ) ? (string) $saved[ $key ] : '';
		$settings[ $key ] = in_array( $value, array( 'members', 'mods', 'admins' ), true ) ? $value : $default;
	}

	return $settings;
}

/**
 * Save a group's permission settings; unknown keys and values are dropped.
 *
 * @param int   $group_id Group (post) ID.
 * @param array $settings Setting key => value.
 * @return array<string,string> The saved settings.
 */
function compro_update_group_settings( int $group_id, array $settings ): array {
	$current = compro_get_group_settings( $group_id );
	foreach ( $current as $key => $value ) {
		if ( isset( $settings[ $key ] ) && in_array( $settings[ $key ], array( 'members', 'mods', 'admins' ), true ) ) {
			$current[ $key ] = $settings[ $key ];
		}
	}
	update_post_meta( $group_id, '_compro_group_settings', $current );

	return $current;
}

/**
 * Whether a user may do a group action under the group's permission settings.
 *
 * Site admins always may; otherwise the user must be an active member whose
 * role meets the setting (members < mods < admins).
 *
 * @param int    $group_id Group (post) ID.
 * @param int    $user_id  User ID.
 * @param string $action   Setting key: post, invite, media, document, message.
 * @return bool
 */
function compro_user_can_group_action( int $group_id, int $user_id, string $action ): bool {
	if ( ! $user_id ) {
		return false;
	}
	if ( user_can( $user_id, 'manage_options' ) ) {
		return true;
	}

	global $wpdb;
	$cache_key = compro_cache_key( 'compro_user_can_group_action', array( $group_id, $user_id ) );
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

	if ( null === $role ) {
		return false;
	}

	$settings = compro_get_group_settings( $group_id );
	$required = $settings[ $action ] ?? 'admins';

	if ( 'members' === $required ) {
		return true;
	}
	if ( 'mods' === $required ) {
		return in_array( $role, array( 'admin', 'moderator' ), true );
	}

	return 'admin' === $role;
}

/**
 * Whether a story's title is hidden on display (a title made up for an untitled imported post).
 *
 * @param int $post_id Story ID.
 * @return bool
 */
function compro_story_hides_title( int $post_id ): bool {
	return (bool) get_post_meta( $post_id, '_compro_hide_title', true );
}
