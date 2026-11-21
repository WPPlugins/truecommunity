<?php
/**
 * Course content trait: sections, lessons, lesson sorting and personal lesson notes.
 *
 * Composed into the {@see \Compro\Classes\Courses} class via `use`.
 *
 * @package Compro
 */

namespace Compro\Classes\Courses;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Trait Course_Content.
 */
trait Course_Content {

	/**
	 * Permission check for creating a lesson under a section.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function create_lesson_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_cannot_create',
				__( 'You must be logged in to add a lesson.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$section_id = absint( $request['section_id'] );
		$section    = get_post( $section_id );

		if ( ! $section || 'compro-section' !== $section->post_type ) {
			return new \WP_Error(
				'invalid_section',
				__( 'Invalid section ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$course_id = (int) $section->post_parent;
		if ( ! $course_id || ! $this->current_user_can_manage_lessons( $course_id ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to add lessons to this section.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		// A course_id in the route must be the section's own course.
		if ( ! empty( $request['course_id'] ) && absint( $request['course_id'] ) !== $course_id ) {
			return new \WP_Error(
				'invalid_section',
				__( 'Invalid section ID.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		return true;
	}

	/**
	 * REST handler: create a lesson (compro-lesson CPT) under a section.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_lesson( $request ) {
		$section_id = absint( $request['section_id'] );
		$title      = isset( $request['lessonTitle'] ) ? sanitize_text_field( $request['lessonTitle'] ) : '';

		if ( empty( $title ) ) {
			return new \WP_Error(
				'validation_error',
				__( 'Lesson title is required.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$section = get_post( $section_id );
		if ( ! $section || 'compro-section' !== $section->post_type ) {
			return new \WP_Error(
				'invalid_section',
				__( 'Invalid section ID. Lesson cannot be created without a valid section.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$post_data = array(
			'post_title'     => $title,
			'post_type'      => 'compro-lesson',
			'post_status'    => 'publish',
			'post_parent'    => $section_id,
			'post_author'    => get_current_user_id(),
			'comment_status' => 'open',
		);

		$lesson_id = wp_insert_post( $post_data, true );
		if ( is_wp_error( $lesson_id ) ) {
			return $lesson_id;
		}

		$course_id = (int) $section->post_parent;
		update_post_meta( $lesson_id, 'compro_lesson_course_id', $course_id );

		$lesson = get_post( $lesson_id );

		return rest_ensure_response( array(
			'id'         => $lesson->ID,
			'title'      => compro_plain_title( $lesson->ID ),
			'section_id' => $section_id,
			'course_id'  => $course_id,
			'status'     => $lesson->post_status,
			'date'       => $lesson->post_date,
		) );
	}

	/**
	 * REST handler: get all sections for a course, each with its child lessons (id + title only).
	 *
	 * Pass with_lessons=0 for a sections-only outline: the lesson rows are left
	 * empty and only lesson_count is returned, so the section list can render
	 * (collapsed) without paying for the lesson, completion and lesson-quiz
	 * queries. The lessons of a section are fetched separately when it opens.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_course_sections( $request ) {
		$course_id    = absint( $request['course_id'] );
		$with_lessons = null === $request['with_lessons'] ? true : rest_sanitize_boolean( $request['with_lessons'] );
		$per_page     = null === $request['per_page'] ? -1 : (int) $request['per_page'];
		$last_item_id = absint( $request['last_item_id'] );
		// The lesson sidebar opens on whatever lesson is being read; its section
		// may sit many pages in. Pass the lesson id and the first page stretches
		// to include it, so the outline never opens without the active lesson.
		$focus_lesson_id = absint( $request['focus_lesson_id'] );

		$course = get_post( $course_id );
		if ( ! $course || 'compro-courses' !== $course->post_type ) {
			return new \WP_Error(
				'invalid_course',
				__( 'Invalid course ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Shared lean query args: skip pagination count and term/meta cache priming
		// (we only need ID + title), but keep results object-cache friendly.
		$base_args = array(
			'post_status'            => 'publish',
			'posts_per_page'         => -1,
			'orderby'                => 'menu_order',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
		);

		// Query 1: the course's section IDs in outline order. Sections are ordered
		// by menu_order, not by ID, so the cursor cannot be a WHERE on ID: the
		// ordered ID list is read first (ids only, one query) and the requested
		// page is sliced out of it.
		$all_section_ids = get_posts( array_merge( $base_args, array(
			'post_type'   => 'compro-section',
			'post_parent' => $course_id,
			'fields'      => 'ids',
		) ) );

		$total_sections = count( $all_section_ids );

		if ( 0 === $total_sections ) {
			return rest_ensure_response( array(
				'items' => array(),
				'meta'  => array(
					'total'    => 0,
					'has_more' => false,
				),
			) );
		}

		// per_page = -1 keeps the whole outline in one response (the lesson
		// sidebar and the quiz section picker need every section).
		$paginate = $per_page > 0;
		$offset   = 0;

		if ( $paginate && $last_item_id > 0 ) {
			$cursor_index = array_search( $last_item_id, array_map( 'intval', $all_section_ids ), true );
			$offset       = false === $cursor_index ? 0 : $cursor_index + 1;
		}

		$page_length = $per_page;

		// First page with a focus lesson: stretch the slice to the page that
		// holds its section, so the sidebar can open it without the client
		// walking the outline page by page.
		if ( $paginate && 0 === $last_item_id && $focus_lesson_id > 0 ) {
			$sequence     = $this->get_progression_sequence( $course_id );
			$focus_section = (int) ( $sequence['section_of'][ $focus_lesson_id ] ?? 0 );
			$focus_index   = $focus_section ? array_search( $focus_section, array_map( 'intval', $all_section_ids ), true ) : false;

			if ( false !== $focus_index ) {
				// Round up to whole pages so the cursor stays page-aligned.
				$pages_needed = (int) floor( $focus_index / $per_page ) + 1;
				$page_length  = $pages_needed * $per_page;
			}
		}

		$page_section_ids = $paginate
			? array_slice( $all_section_ids, $offset, $page_length )
			: $all_section_ids;

		$has_more = $paginate && ( $offset + count( $page_section_ids ) ) < $total_sections;

		if ( empty( $page_section_ids ) ) {
			return rest_ensure_response( array(
				'items' => array(),
				'meta'  => array(
					'total'    => $total_sections,
					'has_more' => false,
				),
			) );
		}

		// Query 2: the rows for this page only, kept in the sliced order.
		$section_posts = get_posts( array_merge( $base_args, array(
			'post_type' => 'compro-section',
			'post__in'  => $page_section_ids,
			'orderby'   => 'post__in',
		) ) );

		// Managers see draft quizzes too; students only see published ones.
		$quiz_statuses = $this->current_user_can_manage_lessons( $course_id ) ? array( 'publish', 'draft' ) : array( 'publish' );

		$lessons_by_section      = array();
		$counts_by_section       = array();
		$quiz_counts_by_section  = array();
		$extra_counts_by_section = array();

		if ( $with_lessons ) {
			// Query 2: all lessons of this course via the course meta saved at create time.
			// No IN clause and no dependency on the section IDs from query 1.
			$lesson_posts = get_posts( array_merge( $base_args, array(
				'post_type'  => 'compro-lesson',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Lookup by indexed meta key is required here.
				'meta_key'   => 'compro_lesson_course_id',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Lookup by indexed meta key is required here.
				'meta_value' => $course_id,
			) ) );

			// Completed lesson IDs for the current user (single meta read for the whole course).
			$completed_ids = $this->get_completed_lesson_ids( $course_id, get_current_user_id() );

			// Quizzes placed after a lesson (trigger_type = after_lesson), grouped by lesson.
			$quizzes_by_lesson = $this->get_placed_quizzes_map( $course_id, 'after_lesson', 'compro_quiz_trigger_lessons', $quiz_statuses );

			/**
			 * Ordered child steps an add-on nests under a lesson (e.g. topics),
			 * shown in the outline and walked by the lesson navigation.
			 *
			 * Return a map of lesson id => list of { id, title, type, completed },
			 * already ordered and carrying the current user's completion state.
			 *
			 * @param array $child_steps Lesson id => list of step entries.
			 * @param array $lesson_ids  Lesson post IDs.
			 * @param int   $course_id   Course post ID.
			 */
			$child_steps_by_lesson = $this->attach_topic_quizzes(
				(array) apply_filters(
					'compro_lesson_child_steps',
					array(),
					array_map( 'intval', wp_list_pluck( $lesson_posts, 'ID' ) ),
					$course_id
				),
				$course_id,
				$quiz_statuses
			);

			// Group lessons by their parent section in PHP (no extra queries).
			foreach ( $lesson_posts as $lesson ) {
				$lesson_id = (int) $lesson->ID;
				$lessons_by_section[ (int) $lesson->post_parent ][] = array(
					'id'        => $lesson_id,
					'title'     => $lesson->post_title,
					'completed' => in_array( $lesson_id, $completed_ids, true ),
					'steps'     => isset( $child_steps_by_lesson[ $lesson_id ] ) ? array_values( (array) $child_steps_by_lesson[ $lesson_id ] ) : array(),
					'quizzes'   => isset( $quizzes_by_lesson[ $lesson_id ] ) ? $quizzes_by_lesson[ $lesson_id ] : array(),
				);
			}
		} else {
			// Sections-only outline. It labels each row with what it contains, so
			// collect ids (not rows) and count them; ids are also what the quiz
			// and add-on counts need to attribute children to a section.
			$lesson_ids_by_section = $this->get_lesson_ids_by_section( $course_id );

			foreach ( $lesson_ids_by_section as $section_id => $ids ) {
				$counts_by_section[ $section_id ] = count( $ids );
			}

			$quiz_counts_by_section = $this->get_quiz_counts_by_section( $course_id, $lesson_ids_by_section, $quiz_statuses, (int) end( $all_section_ids ) );

			/**
			 * Extra child totals an add-on wants shown under a section title.
			 *
			 * Return a map of section id => list of { key, count, label }; the
			 * label is the add-on's own wording, already pluralised. Counting for
			 * every section at once keeps this to one query per add-on.
			 *
			 * @param array $extra_counts          Section id => list of count entries.
			 * @param array $lesson_ids_by_section Section id => lesson IDs.
			 * @param int   $course_id             Course post ID.
			 */
			$extra_counts_by_section = (array) apply_filters(
				'compro_section_extra_counts',
				array(),
				$lesson_ids_by_section,
				$course_id
			);
		}

		// Quizzes placed after a section, grouped by section; course quizzes close the last one.
		$quizzes_by_section = $this->get_section_quizzes_map( $course_id, (int) end( $all_section_ids ), $quiz_statuses );

		// Locking is a property of the whole ordered course, so the rows carry
		// the server's answer rather than the client recomputing it from the
		// page it happens to hold.
		$sequence = $this->get_progression_sequence( $course_id );

		$data = array();
		foreach ( $section_posts as $section ) {
			$section_id = (int) $section->ID;
			$lessons    = isset( $lessons_by_section[ $section_id ] ) ? $lessons_by_section[ $section_id ] : array();
			$lessons    = $this->apply_locked_flags( $lessons, $sequence );
			$data[]     = array(
				'id'           => $section_id,
				'title'        => $section->post_title,
				'lessons'      => $lessons,
				'lesson_count' => $with_lessons
					? count( $lessons )
					: ( isset( $counts_by_section[ $section_id ] ) ? $counts_by_section[ $section_id ] : 0 ),
				'quiz_count'   => isset( $quiz_counts_by_section[ $section_id ] ) ? $quiz_counts_by_section[ $section_id ] : 0,
				'extra_counts' => isset( $extra_counts_by_section[ $section_id ] ) ? array_values( (array) $extra_counts_by_section[ $section_id ] ) : array(),
				'quizzes'      => $this->apply_locked_flags(
					isset( $quizzes_by_section[ $section_id ] ) ? $quizzes_by_section[ $section_id ] : array(),
					$sequence,
					'quiz'
				),
			);
		}

		/**
		 * Let add-ons annotate the outline before it is returned (e.g. Community
		 * Pro Plus marks a lesson as a sample lesson, open to non-enrolled users).
		 *
		 * @param array $data      Section rows, each with its lesson rows.
		 * @param int   $course_id Course post ID.
		 */
		$data = (array) apply_filters( 'compro_course_content_response', $data, $course_id );

		$meta = array(
			'total'    => $total_sections,
			'has_more' => $has_more,
			// Course-wide progress: the sidebar shows totals for the whole
			// course, which a page of the outline cannot add up on its own.
			'progress' => $sequence['totals'],
		);

		// Cursor for the next page: the last section of this one.
		if ( $has_more ) {
			$meta['last_item_id'] = (int) end( $page_section_ids );
		}

		return rest_ensure_response( array(
			'items' => $data,
			'meta'  => $meta,
		) );
	}

	/**
	 * REST handler: create a lesson, shaped for the per-section lessons store.
	 *
	 * Same work as {@see create_lesson()}, but the new lesson is returned under
	 * an `item` key with the fields the outline renders, which is what the
	 * store's createItem action reads.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_section_lesson( $request ) {
		$response = $this->create_lesson( $request );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$lesson = $response->get_data();

		return rest_ensure_response( array(
			'item' => array(
				'id'           => (int) $lesson['id'],
				'title'        => $lesson['title'],
				'date'         => $lesson['date'],
				'completed'    => false,
				'quizzes'      => array(),
				'extra_counts' => array(),
			),
		) );
	}

	/**
	 * REST handler: get a collection of lessons for a single section, in menu order.
	 *
	 * The Lessons tab loads sections first and calls this when one is expanded.
	 * Cursor pagination follows the courses collection: pass per_page and the
	 * last_item_id returned with the previous page. per_page = -1 (the default)
	 * returns the whole section in one response.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_section_lessons( $request ) {
		$default_per_page = defined( 'COMPRO_LESSONS_PER_PAGE' ) ? \COMPRO_LESSONS_PER_PAGE : -1;
		$course_id        = absint( $request['course_id'] );
		$section_id       = absint( $request['section_id'] );
		$per_page         = isset( $request['per_page'] ) ? (int) $request['per_page'] : $default_per_page;
		$last_item_id     = isset( $request['last_item_id'] ) && ! empty( $request['last_item_id'] ) ? absint( $request['last_item_id'] ) : 0;

		$section = get_post( $section_id );
		if ( ! $section || 'compro-section' !== $section->post_type || (int) $section->post_parent !== $course_id ) {
			return new \WP_Error(
				'invalid_section',
				__( 'Invalid section ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$query_args = array(
			'section_id'   => $section_id,
			'last_item_id' => $last_item_id,
		);

		$query        = $this->build_lessons_query( $per_page, $query_args );
		$lesson_posts = $query->posts;

		if ( empty( $lesson_posts ) ) {
			return rest_ensure_response( array(
				'items' => array(),
				'meta'  => array(
					'total'    => $this->get_lessons_total( $query_args ),
					'has_more' => false,
				),
			) );
		}

		$completed_ids = $this->get_completed_lesson_ids( $course_id, get_current_user_id() );

		// Managers see draft quizzes too; students only see published ones.
		$quiz_statuses     = $this->current_user_can_manage_lessons( $course_id ) ? array( 'publish', 'draft' ) : array( 'publish' );
		$quizzes_by_lesson = $this->get_placed_quizzes_map( $course_id, 'after_lesson', 'compro_quiz_trigger_lessons', $quiz_statuses );

		/**
		 * Extra child totals an add-on wants shown under a lesson title.
		 *
		 * Mirrors `compro_section_extra_counts`: a map of lesson id => list of
		 * { key, count, label }, with the add-on supplying its own pluralised
		 * label, counted for every lesson at once to keep this to one query.
		 *
		 * @param array $extra_counts Lesson id => list of count entries.
		 * @param array $lesson_ids   Lesson post IDs in this section.
		 * @param int   $course_id    Course post ID.
		 */
		$extra_counts_by_lesson = (array) apply_filters(
			'compro_lesson_extra_counts',
			array(),
			wp_list_pluck( $lesson_posts, 'ID' ),
			$course_id
		);

		/** This filter is documented in inc/classes/courses/class-course-content.php */
		$steps_by_lesson = $this->attach_topic_quizzes(
			(array) apply_filters(
				'compro_lesson_child_steps',
				array(),
				array_map( 'intval', wp_list_pluck( $lesson_posts, 'ID' ) ),
				$course_id
			),
			$course_id,
			$quiz_statuses
		);

		$context = array(
			'completed_ids'          => $completed_ids,
			'quizzes_by_lesson'      => $quizzes_by_lesson,
			'extra_counts_by_lesson' => $extra_counts_by_lesson,
			'steps_by_lesson'        => $steps_by_lesson,
		);

		$items = array();
		foreach ( $lesson_posts as $lesson ) {
			$items[] = $this->prepare_lesson_for_response( $lesson, $context );
		}

		// The sidebar renders these rows directly, so they carry the course-wide
		// lock state the client can no longer derive from a paginated outline.
		$items = $this->apply_locked_flags( $items, $this->get_progression_sequence( $course_id ) );

		/**
		 * Let add-ons annotate the lesson rows of a section (e.g. TrueCommunity
		 * Plus marks a lesson as a sample lesson, open to non-enrolled users).
		 *
		 * @param array $items     Lesson rows.
		 * @param int   $course_id Course post ID.
		 */
		$items = (array) apply_filters( 'compro_section_lessons_response', $items, $course_id );

		$meta_data = $this->get_lessons_metadata( $last_item_id, $per_page, $query_args );

		$meta = array(
			'total'    => isset( $meta_data['total_items'] ) ? $meta_data['total_items'] : 0,
			'has_more' => isset( $meta_data['has_more'] ) ? $meta_data['has_more'] : false,
		);
		if ( isset( $meta_data['last_item_id'] ) && ! empty( $meta_data['last_item_id'] ) && $meta['has_more'] ) {
			$meta['last_item_id'] = $meta_data['last_item_id'];
		}

		$total = $meta['total'];

		$response_data = array(
			'items' => $items,
			'meta'  => $meta,
		);

		$response = rest_ensure_response( $response_data );
		$response->header( 'X-WP-Total', $total );
		$response->header( 'X-WP-TotalPages', $per_page > 0 ? (int) ceil( $total / $per_page ) : 1 );

		return $response;
	}

	/**
	 * Get total count of lessons in a section.
	 *
	 * @param array $args Optional. Arguments array with key: 'section_id'.
	 * @return int Total count of lessons.
	 */
	private function get_lessons_total( array $args = array() ): int {
		$query = $this->build_lessons_query( 1, array( 'section_id' => isset( $args['section_id'] ) ? $args['section_id'] : 0 ) );
		return (int) $query->found_posts;
	}

	/**
	 * Get metadata for a section's lessons (can be used without an API request).
	 *
	 * @param int   $last_item_id Optional. Last lesson ID to calculate has_more.
	 * @param int   $per_page     Optional. Number of lessons per page (-1 for all).
	 * @param array $args         Optional. Arguments array with key: 'section_id'.
	 * @return array Array with 'total_items', 'has_more', 'last_item_id' on success.
	 */
	public function get_lessons_metadata( int $last_item_id = 0, int $per_page = -1, array $args = array() ): array {
		$meta_args = array( 'section_id' => isset( $args['section_id'] ) ? absint( $args['section_id'] ) : 0 );

		$total = $this->get_lessons_total( $meta_args );

		$has_more             = false;
		$current_page_last_id = null;

		// per_page = -1 returns the whole section, so there is never a next page.
		if ( $per_page < 1 ) {
			return array(
				'total_items' => $total,
				'has_more'    => false,
			);
		}

		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			$query_args  = array_merge( $meta_args, array( 'last_item_id' => $last_item_id ) );
			$check_query = $this->build_lessons_query( $per_page + 1, $query_args );
			$has_more    = count( $check_query->posts ) > $per_page;

			if ( $has_more && ! empty( $check_query->posts ) && count( $check_query->posts ) > $per_page ) {
				$current_page_last_id = isset( $check_query->posts[ $per_page - 1 ]->ID )
					? (int) $check_query->posts[ $per_page - 1 ]->ID
					: null;
			}
		} else {
			$has_more = $total > $per_page;

			if ( $has_more ) {
				$check_query = $this->build_lessons_query( $per_page, $meta_args );
				if ( ! empty( $check_query->posts ) ) {
					$last_item            = end( $check_query->posts );
					$current_page_last_id = $last_item ? (int) $last_item->ID : null;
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
	 * Filter posts WHERE clause for cursor-based lesson pagination.
	 *
	 * Lessons are ordered by menu_order, not by date, so the cursor is the
	 * position of the previous page's last lesson, with the ID breaking ties
	 * between lessons that share a menu_order.
	 *
	 * @param string    $where The WHERE clause of the query.
	 * @param \WP_Query $query The query object.
	 * @return string Modified WHERE clause.
	 */
	public function filter_lessons_by_last_id( $where, $query ) {
		if ( isset( $query->query_vars['last_item_id'] ) && $query->query_vars['last_item_id'] > 0 ) {
			global $wpdb;
			$last_item_id = absint( $query->query_vars['last_item_id'] );
			$last_order   = (int) get_post_field( 'menu_order', $last_item_id );

			$where .= $wpdb->prepare(
				" AND ( {$wpdb->posts}.menu_order > %d OR ( {$wpdb->posts}.menu_order = %d AND {$wpdb->posts}.ID > %d ) )",
				$last_order,
				$last_order,
				$last_item_id
			);
		}
		remove_filter( 'posts_where', array( $this, 'filter_lessons_by_last_id' ), 10 );
		return $where;
	}

	/**
	 * Build the query for a section's lessons, with optional cursor pagination.
	 *
	 * Shared by the collection handler and by {@see get_lessons_metadata()}, so
	 * both always page over exactly the same set of lessons.
	 *
	 * @param int   $per_page Number of lessons per page (-1 for all).
	 * @param array $args     Optional query args: section_id, last_item_id.
	 * @return \WP_Query Query object.
	 */
	private function build_lessons_query( int $per_page, array $args = array() ): \WP_Query {
		$section_id   = isset( $args['section_id'] ) ? absint( $args['section_id'] ) : 0;
		$last_item_id = isset( $args['last_item_id'] ) ? absint( $args['last_item_id'] ) : 0;

		$query_args = array(
			'post_type'              => 'compro-lesson',
			'post_parent'            => $section_id,
			'post_status'            => 'publish',
			'posts_per_page'         => $per_page,
			'orderby'                => array(
				'menu_order' => 'ASC',
				'ID'         => 'ASC',
			),
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
		);

		if ( $last_item_id > 0 ) {
			$query_args['last_item_id'] = $last_item_id;
			add_filter( 'posts_where', array( $this, 'filter_lessons_by_last_id' ), 10, 2 );
		}

		$query = new \WP_Query( $query_args );

		if ( $last_item_id > 0 ) {
			remove_filter( 'posts_where', array( $this, 'filter_lessons_by_last_id' ), 10 );
		}

		return $query;
	}

	/**
	 * A course's published lesson IDs, grouped by their section, in one query.
	 *
	 * The sections-only outline needs to describe what each section holds
	 * without loading the lesson rows, so this reads IDs only.
	 *
	 * @param int $course_id Course post ID.
	 * @return array Section id => list of lesson IDs.
	 */
	private function get_lesson_ids_by_section( int $course_id ): array {
		$query = new \WP_Query( array(
			'post_type'              => 'compro-lesson',
			'post_status'            => 'publish',
			'posts_per_page'         => -1,
			'fields'                 => 'id=>parent',
			'orderby'                => 'menu_order',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Lessons link to their course only through this meta.
			'meta_query'             => array(
				array(
					'key'   => 'compro_lesson_course_id',
					'value' => $course_id,
				),
			),
		) );

		$ids_by_section = array();
		foreach ( $query->posts as $row ) {
			$ids_by_section[ (int) $row->post_parent ][] = (int) $row->ID;
		}

		return $ids_by_section;
	}

	/**
	 * Count the quizzes a section holds: its own, plus its lessons'.
	 *
	 * Placement lives in post meta, so this loads the course's quizzes once with
	 * their meta primed and resolves the targets in PHP — two queries, however
	 * many quizzes and sections there are.
	 *
	 * @param int   $course_id             Course post ID.
	 * @param array $lesson_ids_by_section Section id => lesson IDs.
	 * @param array $statuses              Quiz post statuses to include.
	 * @param int   $last_section_id       Last section in outline order; holds the course quizzes.
	 * @return array Section id => quiz count.
	 */
	private function get_quiz_counts_by_section( int $course_id, array $lesson_ids_by_section, array $statuses, int $last_section_id = 0 ): array {
		$quiz_posts = get_posts( array(
			'post_type'              => 'compro-quiz',
			'post_parent'            => $course_id,
			'post_status'            => $statuses,
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => true,
		) );

		if ( empty( $quiz_posts ) ) {
			return array();
		}

		// Reverse index so a quiz placed after a lesson counts for its section.
		$section_of_lesson = array();
		foreach ( $lesson_ids_by_section as $section_id => $lesson_ids ) {
			foreach ( $lesson_ids as $lesson_id ) {
				$section_of_lesson[ (int) $lesson_id ] = (int) $section_id;
			}
		}

		$counts = array();
		foreach ( $quiz_posts as $quiz_id ) {
			$trigger = get_post_meta( $quiz_id, 'compro_quiz_trigger_type', true );

			if ( 'after_course' === $trigger ) {
				if ( $last_section_id ) {
					$counts[ $last_section_id ] = ( $counts[ $last_section_id ] ?? 0 ) + 1;
				}
				continue;
			}

			if ( 'after_section' === $trigger ) {
				foreach ( (array) get_post_meta( $quiz_id, 'compro_quiz_trigger_sections', true ) as $section_id ) {
					$counts[ (int) $section_id ] = ( $counts[ (int) $section_id ] ?? 0 ) + 1;
				}
				continue;
			}

			if ( 'after_lesson' === $trigger ) {
				foreach ( (array) get_post_meta( $quiz_id, 'compro_quiz_trigger_lessons', true ) as $lesson_id ) {
					if ( ! isset( $section_of_lesson[ (int) $lesson_id ] ) ) {
						continue;
					}
					$section_id            = $section_of_lesson[ (int) $lesson_id ];
					$counts[ $section_id ] = ( $counts[ $section_id ] ?? 0 ) + 1;
				}
				continue;
			}

			// A topic quiz counts for the section of the topic's lesson.
			if ( 'after_topic' === $trigger ) {
				foreach ( array_map( 'absint', (array) get_post_meta( $quiz_id, 'compro_quiz_trigger_topics', true ) ) as $topic_id ) {
					if ( ! $this->is_published_course_step( $topic_id ) ) {
						continue;
					}
					$lesson_id = (int) get_post_field( 'post_parent', $topic_id );
					if ( ! isset( $section_of_lesson[ $lesson_id ] ) ) {
						continue;
					}
					$section_id            = $section_of_lesson[ $lesson_id ];
					$counts[ $section_id ] = ( $counts[ $section_id ] ?? 0 ) + 1;
				}
			}
		}

		return $counts;
	}

	/**
	 * Map a course's placed quizzes to their target sections or lessons.
	 *
	 * @param int    $course_id     Course post ID.
	 * @param string $trigger_type  Placement to match (after_section|after_lesson|after_topic|after_course).
	 * @param string $target_meta   Meta key holding the target id list; '' for after_course.
	 * @param array  $statuses      Quiz post statuses to include.
	 * @return array Target id => list of { id, title, submission_count, completed }.
	 */
	private function get_placed_quizzes_map( int $course_id, string $trigger_type, string $target_meta, array $statuses = array( 'publish', 'draft' ) ): array {
		global $wpdb;

		// Quiz ids the current user has already passed, so the outline can show
		// a completed state for quizzes the same way it does for lessons. A failed
		// attempt is not a finished quiz — the student still has the pass mark to
		// clear.
		$user_id            = get_current_user_id();
		$completed_quiz_ids = array();
		if ( $user_id ) {
			$cache_key = compro_cache_key( 'Course_Content::get_placed_quizzes_map:completed', array( $course_id, $user_id ), array( 'posts' ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Joins the plugin's quiz submissions table; no WP API available.
				$cached = $wpdb->get_col( $wpdb->prepare(
					"SELECT DISTINCT s.quiz_id
					FROM {$wpdb->prefix}compro_quiz_submissions AS s
					INNER JOIN {$wpdb->posts} AS q ON q.ID = s.quiz_id
					WHERE q.post_type = 'compro-quiz' AND q.post_parent = %d
					AND s.user_id = %d AND s.status = 'completed' AND s.passed = 1",
					$course_id,
					$user_id
				) );
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			/**
			 * Filters the quiz IDs a user has completed in a course.
			 *
			 * @param int[] $quiz_ids  Quizzes with a passed submission.
			 * @param int   $course_id Course post ID.
			 * @param int   $user_id   User ID.
			 */
			$completed_quiz_ids = array_map( 'intval', (array) apply_filters( 'compro_completed_quiz_ids', array_map( 'intval', (array) $cached ), $course_id, $user_id ) );
		}

		$quiz_posts = get_posts( array(
			'post_type'              => 'compro-quiz',
			'post_parent'            => $course_id,
			'post_status'            => $statuses,
			'posts_per_page'         => -1,
			'orderby'                => 'menu_order',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
		) );

		$map = array();
		foreach ( $quiz_posts as $quiz ) {
			if ( $trigger_type !== get_post_meta( $quiz->ID, 'compro_quiz_trigger_type', true ) ) {
				continue;
			}
			// A course-wide placement has no target list; key it under 0.
			$targets = '' === $target_meta ? array( 0 ) : (array) get_post_meta( $quiz->ID, $target_meta, true );
			if ( empty( $targets ) ) {
				continue;
			}
			// Completed submissions across all students (used to warn before a swap/remove).
			$cache_key = compro_cache_key( 'Course_Content::get_placed_quizzes_map:submissions', array( $quiz->ID ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_var( $wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->prefix}compro_quiz_submissions WHERE quiz_id = %d AND status = 'completed'",
					(int) $quiz->ID
				) );
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$submission_count = (int) $cached;
			foreach ( $targets as $target_id ) {
				$map[ (int) $target_id ][] = array(
					'id'               => (int) $quiz->ID,
					'title'            => $quiz->post_title,
					'submission_count' => $submission_count,
					'completed'        => in_array( (int) $quiz->ID, $completed_quiz_ids, true ),
				);
			}
		}

		return $map;
	}

	/**
	 * Permission check for creating a section under a course.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function create_section_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_cannot_create',
				__( 'You must be logged in to add a section.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$course_id = absint( $request['course_id'] );
		if ( 'compro-courses' !== get_post_type( $course_id ) ) {
			return new \WP_Error(
				'rest_course_not_found',
				__( 'Course not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}
		if ( ! $this->current_user_can_manage_lessons( $course_id ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to add sections to this course.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}

	/**
	 * REST handler: create a section (compro-section CPT) under a course.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_section( $request ) {
		$course_id = absint( $request['course_id'] );
		$title     = isset( $request['sectionTitle'] ) ? sanitize_text_field( $request['sectionTitle'] ) : '';

		if ( empty( $title ) ) {
			return new \WP_Error(
				'validation_error',
				__( 'Section title is required.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$course = get_post( $course_id );
		if ( ! $course || 'compro-courses' !== $course->post_type ) {
			return new \WP_Error(
				'invalid_course',
				__( 'Invalid course ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$post_data = array(
			'post_title'   => $title,
			'post_type'    => 'compro-section',
			'post_status'  => 'publish',
			'post_parent'  => $course_id,
			'post_author'  => get_current_user_id(),
		);

		$section_id = wp_insert_post( $post_data, true );
		if ( is_wp_error( $section_id ) ) {
			return $section_id;
		}

		$section = get_post( $section_id );

		// Returned under `item`, and with the fields the outline renders, because
		// the sections store's createItem action reads that shape.
		return rest_ensure_response( array(
			'item' => array(
				'id'           => (int) $section->ID,
				'title'        => compro_plain_title( $section->ID ),
				'course_id'    => $course_id,
				'status'       => $section->post_status,
				'date'         => $section->post_date,
				'lessons'      => array(),
				'lesson_count' => 0,
				'quizzes'      => array(),
			),
		) );
	}

	/**
	 * Permission check for updating/deleting a section: must be admin of its parent course.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function modify_section_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_cannot_edit',
				__( 'You must be logged in to modify a section.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$section_id = absint( $request['section_id'] );
		$section    = get_post( $section_id );

		if ( ! $section || 'compro-section' !== $section->post_type ) {
			return new \WP_Error(
				'invalid_section',
				__( 'Invalid section ID.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$course_id = (int) $section->post_parent;
		if ( ! $course_id || ! $this->current_user_can_manage_lessons( $course_id ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to modify this section.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		// The route course_id must be the section's own course.
		if ( absint( $request['course_id'] ) !== $course_id ) {
			return new \WP_Error(
				'invalid_section',
				__( 'Invalid section ID.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		return true;
	}

	/**
	 * REST handler: update a section title.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_section( $request ) {
		$section_id = absint( $request['section_id'] );
		$title      = isset( $request['sectionTitle'] ) ? sanitize_text_field( $request['sectionTitle'] ) : '';
		if ( '' === $title && isset( $request['title'] ) ) {
			$title = sanitize_text_field( $request['title'] );
		}

		if ( '' === $title ) {
			return new \WP_Error(
				'validation_error',
				__( 'Section title is required.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$result = wp_update_post(
			array(
				'ID'         => $section_id,
				'post_title' => $title,
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$section = get_post( $section_id );

		return rest_ensure_response( array(
			'id'        => $section->ID,
			'title'     => compro_plain_title( $section->ID ),
			'course_id' => (int) $section->post_parent,
			'status'    => $section->post_status,
		) );
	}

	/**
	 * REST handler: delete a section and all of its child lessons.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_section( $request ) {
		$section_id = absint( $request['section_id'] );
		$course_id  = (int) get_post_field( 'post_parent', $section_id );

		// Delete all child lessons of this section first.
		$lesson_ids = get_posts( array(
			'post_type'              => 'compro-lesson',
			'post_parent'            => $section_id,
			'post_status'            => 'any',
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
		) );
		foreach ( $lesson_ids as $lesson_id ) {
			$this->release_quizzes_from_lesson( $course_id, (int) $lesson_id );
			wp_delete_post( $lesson_id, true );
		}

		// Same for a quiz placed after the section itself.
		$this->release_quizzes_from_section( $course_id, $section_id );

		$deleted = wp_delete_post( $section_id, true );
		if ( ! $deleted ) {
			return new \WP_Error(
				'delete_failed',
				__( 'Failed to delete the section.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		return rest_ensure_response( array(
			'id'             => $section_id,
			'course_id'      => $course_id,
			'deleted'        => true,
			'deleted_lessons' => array_map( 'absint', (array) $lesson_ids ),
		) );
	}

	/**
	 * Permission check for updating/deleting a lesson: must be admin of its section's parent course.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function modify_lesson_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_cannot_edit',
				__( 'You must be logged in to modify a lesson.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$lesson_id = absint( $request['lesson_id'] );
		$lesson    = get_post( $lesson_id );

		if ( ! $lesson || 'compro-lesson' !== $lesson->post_type ) {
			return new \WP_Error(
				'invalid_lesson',
				__( 'Invalid lesson ID.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$section   = get_post( (int) $lesson->post_parent );
		$course_id = ( $section && 'compro-section' === $section->post_type ) ? (int) $section->post_parent : 0;
		if ( ! $course_id || ! $this->current_user_can_manage_lessons( $course_id ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to modify this lesson.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		// A course_id / section_id in the route must be the lesson's own course and section.
		if ( ( ! empty( $request['course_id'] ) && absint( $request['course_id'] ) !== $course_id )
			|| ( ! empty( $request['section_id'] ) && absint( $request['section_id'] ) !== (int) $lesson->post_parent ) ) {
			return new \WP_Error(
				'invalid_lesson',
				__( 'Invalid lesson ID.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		return true;
	}

	/**
	 * REST handler: update a lesson title.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_lesson( $request ) {
		$lesson_id = absint( $request['lesson_id'] );
		$title     = isset( $request['lessonTitle'] ) ? sanitize_text_field( $request['lessonTitle'] ) : '';
		if ( '' === $title && isset( $request['title'] ) ) {
			$title = sanitize_text_field( $request['title'] );
		}

		if ( '' === $title ) {
			return new \WP_Error(
				'validation_error',
				__( 'Lesson title is required.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$result = wp_update_post(
			array(
				'ID'         => $lesson_id,
				'post_title' => $title,
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$lesson = get_post( $lesson_id );

		return rest_ensure_response( array(
			'id'         => $lesson->ID,
			'title'      => compro_plain_title( $lesson->ID ),
			'section_id' => (int) $lesson->post_parent,
			'status'     => $lesson->post_status,
		) );
	}

	/**
	 * REST handler: delete a lesson.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_lesson( $request ) {
		$lesson_id  = absint( $request['lesson_id'] );
		$section_id = (int) get_post_field( 'post_parent', $lesson_id );
		// Two of the delete routes carry no course_id, so fall back to the meta
		// the lesson was created with.
		$course_id = absint( $request['course_id'] );
		if ( ! $course_id ) {
			$course_id = absint( get_post_meta( $lesson_id, 'compro_lesson_course_id', true ) );
		}
		if ( ! $course_id && $section_id ) {
			$course_id = (int) get_post_field( 'post_parent', $section_id );
		}

		// The quiz itself is kept (its submissions are), but it must not be left
		// pointing at a lesson that no longer exists: placed after a deleted
		// lesson it shows nowhere, and the attach picker — which only offers
		// unplaced quizzes — can never bring it back.
		$this->release_quizzes_from_lesson( $course_id, $lesson_id );

		$deleted = wp_delete_post( $lesson_id, true );
		if ( ! $deleted ) {
			return new \WP_Error(
				'delete_failed',
				__( 'Failed to delete the lesson.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		return rest_ensure_response( array(
			'id'         => $lesson_id,
			'section_id' => $section_id,
			'deleted'    => true,
		) );
	}

	/**
	 * Unplace every quiz that sits after a lesson which is about to go.
	 *
	 * The quiz post and its submissions are left alone; only its placement is
	 * reset, so it returns to the pool of unplaced quizzes and can be attached
	 * somewhere else.
	 *
	 * @param int $course_id Course post ID.
	 * @param int $lesson_id Lesson post ID being deleted.
	 * @return void
	 */
	private function release_quizzes_from_lesson( int $course_id, int $lesson_id ): void {
		$this->release_placed_quizzes( $course_id, $lesson_id, 'after_lesson', 'compro_quiz_trigger_lessons' );
	}

	/**
	 * Unplace every quiz that sits after a section which is about to go.
	 *
	 * @param int $course_id  Course post ID.
	 * @param int $section_id Section post ID being deleted.
	 * @return void
	 */
	private function release_quizzes_from_section( int $course_id, int $section_id ): void {
		$this->release_placed_quizzes( $course_id, $section_id, 'after_section', 'compro_quiz_trigger_sections' );
	}

	/**
	 * Drop a target from every quiz placed after it, resetting the placement to
	 * "none" once the quiz has no targets left.
	 *
	 * @param int    $course_id    Course post ID.
	 * @param int    $target_id    Lesson, section or topic post ID being deleted.
	 * @param string $trigger_type Placement to match (after_lesson|after_section|after_topic).
	 * @param string $target_meta  Meta key holding the target id list.
	 * @return void
	 */
	private function release_placed_quizzes( int $course_id, int $target_id, string $trigger_type, string $target_meta ): void {
		if ( ! $course_id || ! $target_id ) {
			return;
		}

		$quiz_ids = get_posts( array(
			'post_type'              => 'compro-quiz',
			'post_parent'            => $course_id,
			'post_status'            => array( 'publish', 'draft' ),
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
		) );

		foreach ( $quiz_ids as $quiz_id ) {
			if ( $trigger_type !== get_post_meta( $quiz_id, 'compro_quiz_trigger_type', true ) ) {
				continue;
			}

			$targets = array_map( 'absint', (array) get_post_meta( $quiz_id, $target_meta, true ) );
			if ( ! in_array( $target_id, $targets, true ) ) {
				continue;
			}

			$remaining = array_values( array_diff( $targets, array( $target_id ) ) );
			update_post_meta( $quiz_id, $target_meta, $remaining );

			if ( empty( $remaining ) ) {
				update_post_meta( $quiz_id, 'compro_quiz_trigger_type', 'none' );
			}
		}
	}

	/**
	 * Whether a lesson belongs to a course.
	 *
	 * Reads the course meta written at create time, falling back to walking the
	 * lesson's section up to its course for rows saved before that meta existed.
	 *
	 * @param \WP_Post $lesson    Lesson post.
	 * @param int      $course_id Course post ID.
	 * @return bool
	 */
	private function lesson_belongs_to_course( \WP_Post $lesson, int $course_id ): bool {
		$meta_course_id = absint( get_post_meta( $lesson->ID, 'compro_lesson_course_id', true ) );
		if ( $meta_course_id ) {
			return $meta_course_id === $course_id;
		}

		$section = $lesson->post_parent ? get_post( (int) $lesson->post_parent ) : null;

		return $section && 'compro-section' === $section->post_type && (int) $section->post_parent === $course_id;
	}

	/**
	 * Permission check for viewing a single lesson.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function get_lesson_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to view this lesson.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$lesson = get_post( absint( $request['lesson_id'] ) );
		if ( ! $lesson || 'compro-lesson' !== $lesson->post_type ) {
			return new \WP_Error(
				'not_found',
				__( 'Lesson not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$section   = get_post( (int) $lesson->post_parent );
		$course_id = ( $section && 'compro-section' === $section->post_type ) ? (int) $section->post_parent : 0;

		return $this->current_user_can_view_step( (int) $lesson->ID, $course_id );
	}

	/**
	 * REST handler: get a single lesson by ID.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_lesson( $request ) {
		$lesson_id = absint( $request['lesson_id'] );
		$lesson    = get_post( $lesson_id );

		if ( ! $lesson || 'compro-lesson' !== $lesson->post_type ) {
			return new \WP_Error(
				'not_found',
				__( 'Lesson not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$section       = get_post( (int) $lesson->post_parent );
		$course_id     = ( $section && 'compro-section' === $section->post_type ) ? (int) $section->post_parent : 0;
		$section_title = ( $section && 'compro-section' === $section->post_type ) ? compro_plain_title( $section->ID ) : '';

		$can_complete = $course_id && $this->user_can_record_progress( $course_id, get_current_user_id() );

		// Ensure comments are open on the lesson so the comments tab works
		// for lessons created before commenting was enabled.
		if ( 'open' !== $lesson->comment_status ) {
			wp_update_post( array(
				'ID'             => $lesson->ID,
				'comment_status' => 'open',
			) );
			$lesson->comment_status = 'open';
		}

		$data = array(
			'id'             => $lesson->ID,
			'title'          => compro_plain_title( $lesson->ID ),
			'content'        => apply_filters( 'the_content', $lesson->post_content ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
			'section_id'     => (int) $lesson->post_parent,
			'section_title'  => $section_title,
			'course_id'      => $course_id,
			'status'         => $lesson->post_status,
			'comment_status' => $lesson->comment_status,
			'date'           => $lesson->post_date,
			'is_completed'   => $this->is_lesson_completed( (int) $lesson->ID, $course_id, get_current_user_id() ),
			// A sample lesson is readable without enrolling, but recording
			// progress on it is not: the client hides its Mark Complete button.
			'current_user_can_complete' => $can_complete,
		);

		// Everything the lesson page used to derive from the whole outline: its
		// own topics and quizzes, where it sits, what it unlocks and what comes
		// next. The outline is paginated now, so the server answers instead.
		if ( $course_id ) {
			$quiz_statuses     = $this->current_user_can_manage_lessons( $course_id ) ? array( 'publish', 'draft' ) : array( 'publish' );
			$quizzes_by_lesson = $this->get_placed_quizzes_map( $course_id, 'after_lesson', 'compro_quiz_trigger_lessons', $quiz_statuses );

			/** This filter is documented in inc/classes/courses/class-course-content.php */
			$steps_by_lesson = $this->attach_topic_quizzes(
				(array) apply_filters( 'compro_lesson_child_steps', array(), array( (int) $lesson->ID ), $course_id ),
				$course_id,
				$quiz_statuses
			);

			$sequence  = $this->get_progression_sequence( $course_id );
			$adjacent  = $this->get_adjacent_steps( $course_id, 'lesson:' . (int) $lesson->ID );
			$position  = $this->get_lesson_position( $course_id, (int) $lesson->ID );

			$rows = $this->apply_locked_flags(
				array(
					array(
						'id'      => (int) $lesson->ID,
						'steps'   => array_values( (array) ( $steps_by_lesson[ (int) $lesson->ID ] ?? array() ) ),
						'quizzes' => array_values( (array) ( $quizzes_by_lesson[ (int) $lesson->ID ] ?? array() ) ),
					),
				),
				$sequence
			);

			$data['topics']          = $rows[0]['steps'];
			$data['quizzes']         = $rows[0]['quizzes'];
			$data['locked']          = ! empty( $rows[0]['locked'] );
			$data['prev_step']       = $adjacent['prev'];
			$data['next_step']       = $adjacent['next'];
			$data['lesson_number']   = $position['number'];
			$data['total_lessons']   = $position['total'];
			$data['course_progress'] = $sequence['totals'];

			// Quizzes placed after this lesson's topics.
			$topic_quizzes = array();
			foreach ( $data['topics'] as $topic ) {
				$topic_quizzes = array_merge( $topic_quizzes, (array) ( $topic['quizzes'] ?? array() ) );
			}

			// Blocked by an earlier step (not just its own topics / quizzes), as the sidebar reads it: learners get no body yet.
			$own_steps_all_locked = ! array_filter( array_merge( $data['topics'], $topic_quizzes, $data['quizzes'] ), static function ( $step ) {
				return empty( $step['locked'] );
			} );
			if ( $data['locked'] && $own_steps_all_locked && $can_complete
				&& ! $this->current_user_can_manage_lessons( $course_id ) && ! current_user_can( 'manage_options' ) ) {
				$data['content'] = '';
			}

			// A quiz placed after the whole section opens on the section's last
			// lesson, so it is a step of this page without belonging to the
			// lesson. Listed apart from `quizzes` so the "quizzes in this lesson"
			// block keeps showing only the lesson's own.
			$own_quiz_ids     = array_map( 'intval', wp_list_pluck( $data['quizzes'], 'id' ) );
			$section_quizzes  = array();
			foreach ( $sequence['nav'] as $step ) {
				if ( 'quiz' !== $step['type'] || (int) $step['lesson_id'] !== (int) $lesson->ID || ! empty( $step['topic_id'] ) ) {
					continue;
				}
				if ( in_array( (int) $step['id'], $own_quiz_ids, true ) ) {
					continue;
				}
				$section_quizzes[] = array(
					'id'        => (int) $step['id'],
					'title'     => compro_plain_title( $step['id'] ),
					'completed' => (bool) $step['completed'],
					'locked'    => ! empty( $sequence['locked'][ $step['key'] ] ),
				);
			}
			$data['section_quizzes'] = $section_quizzes;

			// A topic or quiz that opens on this page gets its prev / next
			// resolved here too — the client never walks the course.
			$step_nav = array( 'lesson:' . (int) $lesson->ID => $adjacent );
			foreach ( $data['topics'] as $topic ) {
				$step_nav[ 'topic:' . (int) $topic['id'] ] = $this->get_adjacent_steps( $course_id, 'topic:' . (int) $topic['id'] );
			}
			foreach ( array_merge( $topic_quizzes, $data['quizzes'], $section_quizzes ) as $quiz ) {
				$step_nav[ 'quiz:' . (int) $quiz['id'] ] = $this->get_adjacent_steps( $course_id, 'quiz:' . (int) $quiz['id'] );
			}
			$data['step_nav'] = $step_nav;

			// The nearest thing standing between the student and finishing this
			// lesson, so the client can word the hint without the gate list.
			$blocking = null;
			foreach ( $sequence['gate'] as $unit ) {
				if ( empty( $unit['completed'] ) ) {
					$blocking = $unit;
					break;
				}
			}
			$data['blocking_unit'] = $blocking
				? array(
					'key'       => $blocking['key'],
					'type'      => $blocking['type'],
					'id'        => $blocking['id'],
					'lesson_id' => $blocking['lesson_id'],
				)
				: null;
		}

		/**
		 * Let add-ons attach extra data to the single-lesson REST response
		 * (e.g. TrueCommunity Plus adds its lesson-progression settings and the
		 * current user's assignment / video state). Mirrors
		 * `compro_course_response_data` for lessons.
		 *
		 * @param array    $data   Lesson response data.
		 * @param \WP_Post $lesson Lesson post.
		 */
		$data = (array) apply_filters( 'compro_lesson_response_data', $data, $lesson );

		return rest_ensure_response( $data );
	}

	/**
	 * Whether a user may record progress in a course: a course manager, or an
	 * active member. Reading a sample lesson does not qualify.
	 *
	 * @param int $course_id Course post ID.
	 * @param int $user_id   User ID.
	 * @return bool
	 */
	private function user_can_record_progress( int $course_id, int $user_id ): bool {
		return compro_user_can_record_course_progress( $course_id, $user_id );
	}

	/**
	 * REST handler: save section sort order (menu_order) for a course.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function sort_sections( $request ) {
		$course_id = absint( $request['course_id'] );
		$order     = array_map( 'absint', (array) $request['order'] );

		// Build a lookup of valid section IDs belonging to this course.
		$valid_ids = get_posts( array(
			'post_type'              => 'compro-section',
			'post_parent'            => $course_id,
			'post_status'            => 'publish',
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
		) );
		$valid_ids = array_map( 'absint', (array) $valid_ids );

		foreach ( $order as $position => $section_id ) {
			if ( ! $section_id || ! in_array( $section_id, $valid_ids, true ) ) {
				continue;
			}
			wp_update_post( array(
				'ID'         => $section_id,
				'menu_order' => $position,
			) );
		}

		return rest_ensure_response( array( 'sorted' => true ) );
	}

	/**
	 * REST handler: save lesson sort order (menu_order) and section assignment (post_parent).
	 *
	 * Accepts { sections: [ { id: section_id, lessons: [ lesson_id, ... ] }, ... ] }.
	 * Updates menu_order for each lesson (0-based position within its section).
	 * Updates post_parent when a lesson has moved to a different section (cross-section drag).
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function sort_lessons( $request ) {
		$course_id     = absint( $request['course_id'] );
		$sections_data = (array) $request['sections'];

		// Build lookup of valid section IDs for this course.
		$valid_section_ids = array_map( 'absint', (array) get_posts( array(
			'post_type'              => 'compro-section',
			'post_parent'            => $course_id,
			'post_status'            => 'publish',
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
		) ) );

		foreach ( $sections_data as $section_entry ) {
			$section_entry = (array) $section_entry;
			$section_id    = absint( $section_entry['id'] ?? 0 );
			$lesson_ids    = array_map( 'absint', (array) ( $section_entry['lessons'] ?? array() ) );

			if ( ! $section_id || ! in_array( $section_id, $valid_section_ids, true ) ) {
				continue;
			}

			foreach ( $lesson_ids as $position => $lesson_id ) {
				if ( ! $lesson_id ) {
					continue;
				}
				$lesson = get_post( $lesson_id );
				if ( ! $lesson || 'compro-lesson' !== $lesson->post_type ) {
					continue;
				}

				// A sort request may only rearrange this course's own lessons.
				// Without this a manager of one course could re-parent another
				// course's lesson into a section of theirs.
				if ( ! $this->lesson_belongs_to_course( $lesson, $course_id ) ) {
					continue;
				}

				$update = array(
					'ID'         => $lesson_id,
					'menu_order' => $position,
				);

				// Update section assignment when the lesson was moved cross-section.
				if ( (int) $lesson->post_parent !== $section_id ) {
					$update['post_parent'] = $section_id;
				}

				wp_update_post( $update );
			}
		}

		return rest_ensure_response( array( 'sorted' => true ) );
	}

	/**
	 * Check if the current user can manage sections and lessons for a course.
	 * Course admins and instructors are allowed; other roles are not.
	 *
	 * Public so add-on plugins can reuse the same rule through the
	 * compro_user_can_manage_lessons() helper instead of duplicating it.
	 *
	 * @param int $course_id Course post ID.
	 * @return bool
	 */
	public function current_user_can_manage_lessons( int $course_id ): bool {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		return $this->current_user_is_course_admin( $course_id )
			|| $this->is_user_course_instructor( $course_id, $user_id );
	}

	/**
	 * Build the user meta key under which a lesson's personal note is stored.
	 *
	 * @param int $lesson_id Lesson post ID.
	 * @return string
	 */
	private function get_lesson_note_meta_key( int $lesson_id ): string {
		return 'compro_lesson_note_' . $lesson_id;
	}

	/**
	 * Permission check for reading/writing a personal lesson note.
	 *
	 * A note is private to the requesting user, so we only require that the user
	 * is logged in and able to access the lesson itself (same enrollment rules
	 * enforced by get_lesson()).
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function lesson_note_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to manage notes.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$lesson_id = absint( $request['lesson_id'] );
		$lesson    = get_post( $lesson_id );

		if ( ! $lesson || 'compro-lesson' !== $lesson->post_type ) {
			return new \WP_Error(
				'not_found',
				__( 'Lesson not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// Enforce the same enrollment gate as get_lesson().
		$section   = get_post( (int) $lesson->post_parent );
		$course_id = ( $section && 'compro-section' === $section->post_type ) ? (int) $section->post_parent : 0;

		// Same course/publish/block gate as viewing the lesson.
		$step_access = $this->current_user_can_view_step( (int) $lesson->ID, $course_id );
		if ( is_wp_error( $step_access ) ) {
			return $step_access;
		}
		if ( ! $course_id ) {
			$course_id = absint( get_post_meta( $lesson->ID, 'compro_lesson_course_id', true ) );
		}

		if ( $course_id && ! current_user_can( 'manage_options' ) ) {
			$user_id = get_current_user_id();
			global $wpdb;
			$cache_key = compro_cache_key( 'Course_Content::lesson_note_permissions_check', array( $course_id, $user_id ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT status FROM {$wpdb->prefix}compro_course_members WHERE course_id = %d AND member_id = %d LIMIT 1",
						$course_id,
						$user_id
					)
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$member_row = $cached;
			if ( ! ( $member_row && 'active' === $member_row->status ) ) {
				return new \WP_Error(
					'not_enrolled',
					__( 'You must be enrolled in this course to use notes.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
		}

		return true;
	}

	/**
	 * REST handler: get the current user's personal note for a lesson.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function get_lesson_note( $request ) {
		$lesson_id = absint( $request['lesson_id'] );
		$user_id   = get_current_user_id();
		$stored    = get_user_meta( $user_id, $this->get_lesson_note_meta_key( $lesson_id ), true );

		$content    = is_array( $stored ) && isset( $stored['content'] ) ? (string) $stored['content'] : '';
		$updated_at = is_array( $stored ) && isset( $stored['updated_at'] ) ? (string) $stored['updated_at'] : '';

		return rest_ensure_response( array(
			'lesson_id'  => $lesson_id,
			'content'    => $content,
			'updated_at' => $updated_at,
		) );
	}

	/**
	 * REST handler: create or update the current user's personal note for a lesson.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function save_lesson_note( $request ) {
		$lesson_id = absint( $request['lesson_id'] );
		$user_id   = get_current_user_id();
		$content   = isset( $request['content'] ) ? wp_kses_post( $request['content'] ) : '';
		$meta_key  = $this->get_lesson_note_meta_key( $lesson_id );

		// An empty note is treated as a delete to avoid orphan meta rows.
		if ( '' === trim( wp_strip_all_tags( $content ) ) ) {
			delete_user_meta( $user_id, $meta_key );

			return rest_ensure_response( array(
				'lesson_id'  => $lesson_id,
				'content'    => '',
				'updated_at' => '',
			) );
		}

		$updated_at = current_time( 'mysql' );

		update_user_meta(
			$user_id,
			$meta_key,
			array(
				'content'    => $content,
				'updated_at' => $updated_at,
			)
		);

		return rest_ensure_response( array(
			'lesson_id'  => $lesson_id,
			'content'    => $content,
			'updated_at' => $updated_at,
		) );
	}

	/**
	 * Build the user meta key under which a course's completed lesson IDs are stored.
	 *
	 * One meta row per course holds the full set of completed lesson IDs, so the
	 * course outline can be resolved with a single read.
	 *
	 * @param int $course_id Course post ID.
	 * @return string
	 */
	private function get_lesson_completion_meta_key( int $course_id ): string {
		return 'compro_course_completed_lessons_' . $course_id;
	}

	/**
	 * Get the list of lesson IDs the given user has marked complete in a course.
	 *
	 * @param int $course_id Course post ID.
	 * @param int $user_id   User ID.
	 * @return int[]
	 */
	private function get_completed_lesson_ids( int $course_id, int $user_id ): array {
		if ( ! $course_id || ! $user_id ) {
			return array();
		}
		$stored = get_user_meta( $user_id, $this->get_lesson_completion_meta_key( $course_id ), true );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		return array_values( array_unique( array_map( 'absint', $stored ) ) );
	}

	/**
	 * Whether a single lesson is completed by the given user.
	 *
	 * @param int $lesson_id Lesson post ID.
	 * @param int $course_id Course post ID.
	 * @param int $user_id   User ID.
	 * @return bool
	 */
	private function is_lesson_completed( int $lesson_id, int $course_id, int $user_id ): bool {
		return in_array( $lesson_id, $this->get_completed_lesson_ids( $course_id, $user_id ), true );
	}

	/**
	 * Permission check for marking a lesson complete / incomplete.
	 *
	 * Same enrollment gate as get_lesson(): must be logged in and either an
	 * active course member or a site admin.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function lesson_completion_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to update lesson progress.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$lesson_id = absint( $request['lesson_id'] );
		$lesson    = get_post( $lesson_id );

		if ( ! $lesson || 'compro-lesson' !== $lesson->post_type ) {
			return new \WP_Error(
				'not_found',
				__( 'Lesson not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$section   = get_post( (int) $lesson->post_parent );
		$course_id = ( $section && 'compro-section' === $section->post_type ) ? (int) $section->post_parent : 0;

		// Same course/publish/block gate as viewing the lesson.
		$step_access = $this->current_user_can_view_step( (int) $lesson->ID, $course_id );
		if ( is_wp_error( $step_access ) ) {
			return $step_access;
		}
		if ( ! $course_id ) {
			$course_id = absint( get_post_meta( $lesson->ID, 'compro_lesson_course_id', true ) );
		}

		if ( $course_id && ! current_user_can( 'manage_options' ) ) {
			$user_id    = get_current_user_id();
			global $wpdb;
			$cache_key = compro_cache_key( 'Course_Content::lesson_completion_permissions_check', array( $course_id, $user_id ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT status FROM {$wpdb->prefix}compro_course_members WHERE course_id = %d AND member_id = %d LIMIT 1",
						$course_id,
						$user_id
					)
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$member_row = $cached;
			if ( ! ( $member_row && 'active' === $member_row->status ) ) {
				return new \WP_Error(
					'not_enrolled',
					__( 'You must be enrolled in this course to track progress.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
		}

		return true;
	}

	/**
	 * REST handler: mark the current user's lesson as complete or incomplete.
	 *
	 * Accepts { completed: bool }. Returns the updated completion state plus the
	 * course's completed / total counts so the client can update progress UI.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function set_lesson_completion( $request ) {
		$lesson_id = absint( $request['lesson_id'] );
		$lesson    = get_post( $lesson_id );
		$section   = $lesson ? get_post( (int) $lesson->post_parent ) : null;
		$course_id = ( $section && 'compro-section' === $section->post_type ) ? (int) $section->post_parent : 0;

		if ( ! $course_id ) {
			return new \WP_Error(
				'invalid_lesson',
				__( 'This lesson is not attached to a course.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$user_id   = get_current_user_id();
		$completed = (bool) $request['completed'];

		// Completion is one-way: once a lesson is done it cannot be un-completed.
		if ( ! $completed ) {
			return new \WP_Error(
				'lesson_completion_locked',
				__( 'A completed lesson cannot be marked incomplete.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$ids = $this->complete_lesson_for_user( $lesson_id, $course_id, $user_id );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}

		// Total published lessons for this course (via the meta saved at create time).
		$total = count( get_posts( array(
			'post_type'              => 'compro-lesson',
			'post_status'            => 'publish',
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Lookup by indexed meta key is required here.
			'meta_key'               => 'compro_lesson_course_id',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Lookup by indexed meta key is required here.
			'meta_value'             => $course_id,
		) ) );

		return rest_ensure_response( array(
			'lesson_id'       => $lesson_id,
			'course_id'       => $course_id,
			'is_completed'    => $completed,
			'completed_count' => count( $ids ),
			'total_count'     => $total,
		) );
	}

	/**
	 * Prepare a lesson item for response.
	 *
	 * @param \WP_Post $lesson  Lesson post.
	 * @param array    $context Optional. Pre-fetched maps shared by a batch of lessons:
	 *                          'completed_ids' (int[]), 'quizzes_by_lesson' (array),
	 *                          'extra_counts_by_lesson' (array).
	 * @return array
	 */
	public function prepare_lesson_for_response( $lesson, array $context = array() ): array {
		$lesson_id = (int) $lesson->ID;

		$completed_ids          = isset( $context['completed_ids'] ) ? (array) $context['completed_ids'] : array();
		$quizzes_by_lesson      = isset( $context['quizzes_by_lesson'] ) ? (array) $context['quizzes_by_lesson'] : array();
		$extra_counts_by_lesson = isset( $context['extra_counts_by_lesson'] ) ? (array) $context['extra_counts_by_lesson'] : array();
		$steps_by_lesson        = isset( $context['steps_by_lesson'] ) ? (array) $context['steps_by_lesson'] : array();

		return array(
			'id'           => $lesson_id,
			'title'        => $lesson->post_title,
			'date'         => $lesson->post_date,
			'completed'    => in_array( $lesson_id, $completed_ids, true ),
			'steps'        => isset( $steps_by_lesson[ $lesson_id ] ) ? array_values( (array) $steps_by_lesson[ $lesson_id ] ) : array(),
			'quizzes'      => isset( $quizzes_by_lesson[ $lesson_id ] ) ? $quizzes_by_lesson[ $lesson_id ] : array(),
			'extra_counts' => isset( $extra_counts_by_lesson[ $lesson_id ] ) ? array_values( (array) $extra_counts_by_lesson[ $lesson_id ] ) : array(),
		);
	}

	/**
	 * REST handler: search a course's content by type.
	 *
	 * The Lessons tab searches the outline: one request returns the matches for
	 * every type the user ticked (sections, lessons, and whatever an add-on
	 * contributes), each row carrying enough context to be rendered and linked.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function search_course_content( $request ) {
		$course_id = absint( $request['course_id'] );
		$search    = trim( (string) $request['search'] );
		$types     = array_filter( array_map( 'sanitize_key', explode( ',', (string) $request['types'] ) ) );
		$fields    = array_filter( array_map( 'sanitize_key', explode( ',', (string) $request['fields'] ) ) );

		if ( empty( $fields ) ) {
			$fields = array( 'title' );
		}

		$course = get_post( $course_id );
		if ( ! $course || 'compro-courses' !== $course->post_type ) {
			return new \WP_Error(
				'invalid_course',
				__( 'Invalid course ID.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		if ( '' === $search || empty( $types ) ) {
			return rest_ensure_response( array( 'items' => array() ) );
		}

		$base_args = array(
			'post_status'            => 'publish',
			'posts_per_page'         => 50,
			'orderby'                => 'menu_order',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
		);

		// Section titles for the rows that name their parent section.
		$section_titles = array();
		foreach ( get_posts( array(
			'post_type'              => 'compro-section',
			'post_parent'            => $course_id,
			'post_status'            => 'publish',
			'posts_per_page'         => -1,
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
		) ) as $section ) {
			$section_titles[ (int) $section->ID ] = $section->post_title;
		}

		$items = array();

		if ( in_array( 'sections', $types, true ) ) {
			$section_ids = $this->get_ids_by_search( 'compro-section', $search, $fields );
			$sections    = empty( $section_ids ) ? array() : get_posts( array_merge( $base_args, array(
				'post_type'   => 'compro-section',
				'post_parent' => $course_id,
				'post__in'    => $section_ids,
			) ) );

			foreach ( $sections as $section ) {
				$items[] = array(
					'id'            => (int) $section->ID,
					'type'          => 'section',
					'title'         => $section->post_title,
					'section_id'    => (int) $section->ID,
					'section_title' => $section->post_title,
					'lesson_id'     => 0,
					'lesson_title'  => '',
				);
			}
		}

		if ( in_array( 'lessons', $types, true ) ) {
			$lesson_ids = $this->get_ids_by_search( 'compro-lesson', $search, $fields );
			$lessons    = empty( $lesson_ids ) ? array() : get_posts( array_merge( $base_args, array(
				'post_type'  => 'compro-lesson',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Lookup by indexed meta key is required here.
				'meta_key'   => 'compro_lesson_course_id',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Lookup by indexed meta key is required here.
				'meta_value' => $course_id,
				'post__in'   => $lesson_ids,
			) ) );

			foreach ( $lessons as $lesson ) {
				$section_id = (int) $lesson->post_parent;
				$items[]    = array(
					'id'            => (int) $lesson->ID,
					'type'          => 'lesson',
					'title'         => $lesson->post_title,
					'section_id'    => $section_id,
					'section_title' => isset( $section_titles[ $section_id ] ) ? $section_titles[ $section_id ] : '',
					'lesson_id'     => (int) $lesson->ID,
					'lesson_title'  => $lesson->post_title,
				);
			}
		}

		/**
		 * Matches an add-on contributes for its own content type (e.g. Community
		 * Pro Plus's topics), appended to the rows above.
		 *
		 * Return rows shaped like the built-in ones: id, type, title, section_id,
		 * section_title, lesson_id and lesson_title — the ancestor titles are what
		 * the filtered outline renders the match under.
		 *
		 * @param array  $items     Result rows collected so far.
		 * @param string $search    Search term.
		 * @param array  $types     Content types the user ticked.
		 * @param int    $course_id Course post ID.
		 * @param array  $fields    Post fields to match in: title and/or content.
		 */
		$items = (array) apply_filters( 'compro_course_content_search_results', $items, $search, $types, $course_id, $fields );

		return rest_ensure_response( array( 'items' => array_values( $items ) ) );
	}

	/**
	 * Published post IDs of a type matching the term in the requested fields.
	 *
	 * WP_Query's `s` always searches the body too, so the field choice made on
	 * the Lessons tab (title and/or content) is applied here instead.
	 *
	 * @param string $post_type Post type to search.
	 * @param string $search    Search term.
	 * @param array  $fields    Fields to match in: title and/or content.
	 * @return int[]
	 */
	private function get_ids_by_search( string $post_type, string $search, array $fields ): array {
		global $wpdb;

		$like       = '%' . $wpdb->esc_like( $search ) . '%';
		$in_title   = in_array( 'title', $fields, true ) ? 1 : 0;
		$in_content = in_array( 'content', $fields, true ) ? 1 : 0;

		if ( ! $in_title && ! $in_content ) {
			return array();
		}

		$cache_key = compro_cache_key( 'Course_Content::get_ids_by_search', array( $post_type, $in_title, $like, $in_content ), array( 'posts' ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Exact-phrase search per column; WP search splits terms and treats a leading '-' as exclusion.
			$cached = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM %i
					WHERE post_type = %s AND post_status = 'publish'
						AND ( ( %d = 1 AND post_title LIKE %s ) OR ( %d = 1 AND post_content LIKE %s ) )",
					$wpdb->posts,
					$post_type,
					$in_title,
					$like,
					$in_content,
					$like
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$ids = $cached;

		return array_map( 'absint', (array) $ids );
	}

	/**
	 * Per-request cache of built progression sequences, keyed course + user.
	 *
	 * @var array
	 */
	private $progression_cache = array();

	/**
	 * Build the course's whole progression sequence, IDs only.
	 *
	 * The outline is paginated, so the client can no longer derive locking,
	 * prev / next navigation or the progress totals from what it happens to
	 * have loaded — all three need the full ordered course. This builds it in
	 * a fixed handful of ID-level queries, whatever the course's size.
	 *
	 * Two orders come out of the same pass:
	 * - `nav`  reading order: lesson, its topics (each followed by its quizzes),
	 *   its quizzes, then section quizzes.
	 * - `gate` unlock order: a lesson's topics and then its quizzes come BEFORE
	 *   the lesson itself, because finishing the lesson requires them (as in
	 *   LearnDash); a topic's quizzes come before the topic the same way. A unit
	 *   is unlocked once everything before it is complete.
	 *
	 * @param int $course_id Course post ID.
	 * @return array {
	 *     @type array $nav          Ordered navigation steps.
	 *     @type array $gate         Ordered gating units.
	 *     @type array $locked       Unit key => bool.
	 *     @type array $nav_index    Unit key => index in `nav`.
	 *     @type array $section_of   Lesson id => section id.
	 *     @type array $section_ids  Ordered section IDs.
	 *     @type array $totals       Progress totals.
	 * }
	 */
	public function get_progression_sequence( int $course_id ): array {
		$cache_key = $course_id . ':' . get_current_user_id();
		if ( isset( $this->progression_cache[ $cache_key ] ) ) {
			return $this->progression_cache[ $cache_key ];
		}

		$section_ids = get_posts( array(
			'post_type'              => 'compro-section',
			'post_parent'            => $course_id,
			'post_status'            => 'publish',
			'posts_per_page'         => -1,
			'orderby'                => 'menu_order',
			'order'                  => 'ASC',
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
		) );
		$section_ids = array_map( 'intval', (array) $section_ids );

		$lesson_ids_by_section = $this->get_lesson_ids_by_section( $course_id );
		$all_lesson_ids        = array();
		foreach ( $section_ids as $section_id ) {
			foreach ( ( $lesson_ids_by_section[ $section_id ] ?? array() ) as $lesson_id ) {
				$all_lesson_ids[] = (int) $lesson_id;
			}
		}

		$completed_lessons = $this->get_completed_lesson_ids( $course_id, get_current_user_id() );
		$quiz_statuses     = $this->current_user_can_manage_lessons( $course_id ) ? array( 'publish', 'draft' ) : array( 'publish' );
		$quizzes_by_lesson = $this->get_placed_quizzes_map( $course_id, 'after_lesson', 'compro_quiz_trigger_lessons', $quiz_statuses );
		$quizzes_by_section = $this->get_section_quizzes_map( $course_id, (int) end( $section_ids ), $quiz_statuses );

		/** This filter is documented in inc/classes/courses/class-course-content.php */
		$steps_by_lesson = $this->attach_topic_quizzes(
			(array) apply_filters( 'compro_lesson_child_steps', array(), $all_lesson_ids, $course_id ),
			$course_id,
			$quiz_statuses
		);

		$nav        = array();
		$gate       = array();
		$section_of = array();
		$seen_quiz  = array();

		$totals = array(
			'lessons' => array( 'total' => 0, 'completed' => 0 ),
			'topics'  => array( 'total' => 0, 'completed' => 0 ),
			'quizzes' => array( 'total' => 0, 'completed' => 0 ),
		);

		foreach ( $section_ids as $section_id ) {
			$lesson_ids   = array_map( 'intval', (array) ( $lesson_ids_by_section[ $section_id ] ?? array() ) );
			$last_lesson  = $lesson_ids ? end( $lesson_ids ) : null;

			foreach ( $lesson_ids as $lesson_id ) {
				$section_of[ $lesson_id ] = $section_id;

				$lesson_done = in_array( $lesson_id, $completed_lessons, true );
				$topics      = array_values( (array) ( $steps_by_lesson[ $lesson_id ] ?? array() ) );
				$quizzes     = array_values( (array) ( $quizzes_by_lesson[ $lesson_id ] ?? array() ) );

				$totals['lessons']['total']++;
				if ( $lesson_done ) {
					$totals['lessons']['completed']++;
				}

				$nav[] = array(
					'key'        => 'lesson:' . $lesson_id,
					'type'       => 'lesson',
					'id'         => $lesson_id,
					'lesson_id'  => $lesson_id,
					'section_id' => $section_id,
					'completed'  => $lesson_done,
				);

				foreach ( $topics as $topic ) {
					$topic_id  = (int) $topic['id'];
					$topic_done = ! empty( $topic['completed'] );

					$totals['topics']['total']++;
					if ( $topic_done ) {
						$totals['topics']['completed']++;
					}

					$topic_entry = array(
						'key'        => 'topic:' . $topic_id,
						'type'       => 'topic',
						'id'         => $topic_id,
						'lesson_id'  => $lesson_id,
						'section_id' => $section_id,
						'completed'  => $topic_done,
					);
					$nav[] = $topic_entry;

					// A topic's quizzes are read after it but gate it, as a lesson's do.
					foreach ( (array) ( $topic['quizzes'] ?? array() ) as $quiz ) {
						$entry = array(
							'key'        => 'quiz:' . (int) $quiz['id'],
							'type'       => 'quiz',
							'id'         => (int) $quiz['id'],
							'lesson_id'  => $lesson_id,
							'topic_id'   => $topic_id,
							'section_id' => $section_id,
							'completed'  => ! empty( $quiz['completed'] ),
						);
						$nav[]  = $entry;
						$gate[] = $entry;

						if ( ! isset( $seen_quiz[ $entry['id'] ] ) ) {
							$seen_quiz[ $entry['id'] ] = true;
							$totals['quizzes']['total']++;
							if ( $entry['completed'] ) {
								$totals['quizzes']['completed']++;
							}
						}
					}

					$gate[] = $topic_entry;
				}

				foreach ( $quizzes as $quiz ) {
					$entry = array(
						'key'        => 'quiz:' . (int) $quiz['id'],
						'type'       => 'quiz',
						'id'         => (int) $quiz['id'],
						'lesson_id'  => $lesson_id,
						'section_id' => $section_id,
						'completed'  => ! empty( $quiz['completed'] ),
					);
					$nav[]  = $entry;
					$gate[] = $entry;

					// The same quiz may be placed after several lessons; count once.
					if ( ! isset( $seen_quiz[ $entry['id'] ] ) ) {
						$seen_quiz[ $entry['id'] ] = true;
						$totals['quizzes']['total']++;
						if ( $entry['completed'] ) {
							$totals['quizzes']['completed']++;
						}
					}
				}

				// The lesson itself unlocks only after its topics and quizzes (LearnDash order).
				$gate[] = array(
					'key'        => 'lesson:' . $lesson_id,
					'type'       => 'lesson',
					'id'         => $lesson_id,
					'lesson_id'  => $lesson_id,
					'section_id' => $section_id,
					'completed'  => $lesson_done,
				);
			}

			foreach ( array_values( (array) ( $quizzes_by_section[ $section_id ] ?? array() ) ) as $quiz ) {
				$entry = array(
					'key'        => 'quiz:' . (int) $quiz['id'],
					'type'       => 'quiz',
					'id'         => (int) $quiz['id'],
					'lesson_id'  => $last_lesson,
					'section_id' => $section_id,
					'completed'  => ! empty( $quiz['completed'] ),
				);
				$nav[]  = $entry;
				$gate[] = $entry;

				if ( ! isset( $seen_quiz[ $entry['id'] ] ) ) {
					$seen_quiz[ $entry['id'] ] = true;
					$totals['quizzes']['total']++;
					if ( $entry['completed'] ) {
						$totals['quizzes']['completed']++;
					}
				}
			}
		}

		// A unit is actionable once everything before it is done, so the first
		// not-yet-complete unit and everything before it is unlocked.
		$first_incomplete = -1;
		foreach ( $gate as $index => $unit ) {
			if ( empty( $unit['completed'] ) ) {
				$first_incomplete = $index;
				break;
			}
		}

		// A free-form course has no order to enforce, so nothing is ever locked.
		$free_form = $this->is_free_form_progression( $course_id );

		$locked = array();
		foreach ( $gate as $index => $unit ) {
			// An already completed unit is never locked: a lesson finished before
			// its own topics were added still has to stay open to the learner.
			$locked[ $unit['key'] ] = ! $free_form
				&& empty( $unit['completed'] )
				&& ( -1 !== $first_incomplete && $index > $first_incomplete );
		}

		$nav_index = array();
		foreach ( $nav as $index => $step ) {
			if ( ! isset( $nav_index[ $step['key'] ] ) ) {
				$nav_index[ $step['key'] ] = $index;
			}
		}

		$total_steps     = $totals['lessons']['total'] + $totals['topics']['total'] + $totals['quizzes']['total'];
		$completed_steps = $totals['lessons']['completed'] + $totals['topics']['completed'] + $totals['quizzes']['completed'];

		$totals['steps']   = array( 'total' => $total_steps, 'completed' => $completed_steps );
		$totals['percent'] = $total_steps ? (int) round( ( $completed_steps / $total_steps ) * 100 ) : 0;
		// Rounding must not show 100% while a step is still open.
		if ( $completed_steps < $total_steps ) {
			$totals['percent'] = min( 99, $totals['percent'] );
		}

		$sequence = array(
			'nav'         => $nav,
			'gate'        => $gate,
			'locked'      => $locked,
			'nav_index'   => $nav_index,
			'section_of'  => $section_of,
			'section_ids' => $section_ids,
			'totals'      => $totals,
		);

		$this->progression_cache[ $cache_key ] = $sequence;

		return $sequence;
	}

	/**
	 * Stamp `locked` onto outline rows from a built sequence.
	 *
	 * Lesson rows carry their own topics and quizzes, so those are stamped too;
	 * pass a type to flag a flat list of one kind (e.g. a section's quizzes).
	 *
	 * @param array  $rows     Outline rows.
	 * @param array  $sequence Sequence from {@see get_progression_sequence()}.
	 * @param string $type     Unit type of the rows: lesson|topic|quiz.
	 * @return array
	 */
	private function apply_locked_flags( array $rows, array $sequence, string $type = 'lesson' ): array {
		$locked = $sequence['locked'] ?? array();

		foreach ( $rows as $index => $row ) {
			$key                     = $type . ':' . (int) $row['id'];
			$rows[ $index ]['locked'] = ! empty( $locked[ $key ] );

			if ( 'topic' === $type && ! empty( $row['quizzes'] ) ) {
				$rows[ $index ]['quizzes'] = $this->apply_locked_flags( (array) $row['quizzes'], $sequence, 'quiz' );
			}

			if ( 'lesson' !== $type ) {
				continue;
			}

			if ( ! empty( $row['steps'] ) ) {
				$rows[ $index ]['steps'] = $this->apply_locked_flags( (array) $row['steps'], $sequence, 'topic' );
			}
			if ( ! empty( $row['quizzes'] ) ) {
				$rows[ $index ]['quizzes'] = $this->apply_locked_flags( (array) $row['quizzes'], $sequence, 'quiz' );
			}
		}

		return $rows;
	}

	/**
	 * Whether a progression unit is locked for the current user.
	 *
	 * @param int    $course_id Course post ID.
	 * @param string $key       Unit key, e.g. "lesson:12" / "topic:7" / "quiz:3".
	 * @return bool
	 */
	public function is_unit_locked( int $course_id, string $key ): bool {
		$sequence = $this->get_progression_sequence( $course_id );

		return ! empty( $sequence['locked'][ $key ] );
	}

	/**
	 * The step before and after a unit in reading order, shaped for the client's
	 * prev / next buttons. Returns null for either end of the course.
	 *
	 * @param int    $course_id Course post ID.
	 * @param string $key       Unit key of the step currently open.
	 * @return array { @type array|null $prev, @type array|null $next }
	 */
	public function get_adjacent_steps( int $course_id, string $key ): array {
		$sequence = $this->get_progression_sequence( $course_id );
		$index    = $sequence['nav_index'][ $key ] ?? null;

		if ( null === $index ) {
			return array( 'prev' => null, 'next' => null );
		}

		$shape = function ( $step ) use ( $sequence ) {
			if ( ! $step ) {
				return null;
			}

			return array(
				'type'      => $step['type'],
				'id'        => $step['id'],
				'title'     => compro_plain_title( $step['id'] ),
				'lesson_id' => $step['lesson_id'],
				'completed' => (bool) $step['completed'],
				'locked'    => ! empty( $sequence['locked'][ $step['key'] ] ),
			);
		};

		return array(
			'prev' => $shape( $index > 0 ? $sequence['nav'][ $index - 1 ] : null ),
			'next' => $shape( isset( $sequence['nav'][ $index + 1 ] ) ? $sequence['nav'][ $index + 1 ] : null ),
		);
	}

	/**
	 * Where a lesson sits among the course's lessons, for the "Lesson X of Y"
	 * counter the paginated outline can no longer count itself.
	 *
	 * @param int $course_id Course post ID.
	 * @param int $lesson_id Lesson post ID.
	 * @return array { @type int $number 1-based position (0 when unknown), @type int $total }
	 */
	public function get_lesson_position( int $course_id, int $lesson_id ): array {
		$sequence = $this->get_progression_sequence( $course_id );

		$number = 0;
		$seen   = 0;
		foreach ( $sequence['nav'] as $step ) {
			if ( 'lesson' !== $step['type'] ) {
				continue;
			}
			$seen++;
			if ( (int) $step['id'] === $lesson_id ) {
				$number = $seen;
			}
		}

		return array(
			'number' => $number,
			'total'  => (int) $sequence['totals']['lessons']['total'],
		);
	}

	// PROGRESSION_* constants live on the using class: traits cannot hold constants before PHP 8.2.

	/**
	 * How a course is progressed through. Linear unless a course opts out, so a
	 * course keeps its steps in order until someone says otherwise.
	 *
	 * @param int $course_id Course post ID.
	 * @return string One of linear|free_form.
	 */
	public function get_progression_type( int $course_id ): string {
		$stored = get_post_meta( $course_id, self::PROGRESSION_META, true );

		return self::PROGRESSION_FREE_FORM === $stored ? self::PROGRESSION_FREE_FORM : self::PROGRESSION_LINEAR;
	}

	/**
	 * Whether a course lets members open its steps in any order.
	 *
	 * Add-ons enforcing their own order (e.g. topics inside a lesson) must check
	 * this too, so one setting answers the question everywhere.
	 *
	 * @param int $course_id Course post ID.
	 * @return bool
	 */
	public function is_free_form_progression( int $course_id ): bool {
		return self::PROGRESSION_FREE_FORM === $this->get_progression_type( $course_id );
	}

	/**
	 * Store how a course is progressed through.
	 *
	 * @param int    $course_id Course post ID.
	 * @param string $type      linear|free_form; anything else falls back to linear.
	 * @return string The stored value.
	 */
	public function save_progression_type( int $course_id, string $type ): string {
		$type = self::PROGRESSION_FREE_FORM === $type ? self::PROGRESSION_FREE_FORM : self::PROGRESSION_LINEAR;

		update_post_meta( $course_id, self::PROGRESSION_META, $type );
		unset( $this->progression_cache[ $course_id . ':' . get_current_user_id() ] );

		return $type;
	}

	/**
	 * Whether the current user may view a course step (lesson or add-on child step).
	 *
	 * @param int $step_id   Step post ID.
	 * @param int $course_id Course the step belongs to; 0 when unresolved.
	 * @return true|\WP_Error
	 */
	public function current_user_can_view_step( int $step_id, int $course_id ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		// Orphaned steps (section removed) fall back to the course stored at create time; still unknown means no access.
		if ( ! $course_id ) {
			$course_id = absint( get_post_meta( $step_id, 'compro_lesson_course_id', true ) );
		}
		$course = $course_id ? get_post( $course_id ) : null;
		if ( ! $course || 'compro-courses' !== $course->post_type ) {
			return new \WP_Error(
				'not_found',
				__( 'Lesson not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// Course managers preview everything; everyone else only sees published courses.
		if ( $this->current_user_is_course_manager( $course_id ) ) {
			return true;
		}
		if ( 'publish' !== $course->post_status ) {
			return new \WP_Error(
				'not_found',
				__( 'Lesson not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$user_id = get_current_user_id();

		/**
		 * Let add-ons enforce time-based course access before the enrolment
		 * check (e.g. TrueCommunity Plus expires access after an access period,
		 * or blocks a course outside its start/end availability window). Return
		 * a WP_Error to deny; the add-on may also flip the member status.
		 *
		 * @param null|\WP_Error $error     Null to allow; WP_Error to block.
		 * @param int            $course_id Course post ID.
		 * @param int            $user_id   Current user ID.
		 */
		$access_error = apply_filters( 'compro_course_content_access', null, $course_id, $user_id );
		if ( is_wp_error( $access_error ) ) {
			return $access_error;
		}

		global $wpdb;
		$cache_key = compro_cache_key( 'Course_Content::get_lesson', array( $course_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT status, role FROM {$wpdb->prefix}compro_course_members WHERE course_id = %d AND member_id = %d LIMIT 1",
					$course_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$member_row       = $cached;
		$is_active_member = $member_row && 'active' === $member_row->status;

		// Blocked members lose every lesson, sample lessons included.
		if ( $member_row && 'blocked' === $member_row->status ) {
			return new \WP_Error(
				'rest_course_blocked',
				__( 'You have been blocked from this course.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		/**
		 * Let add-ons open a single lesson to everyone regardless of enrolment
		 * (e.g. TrueCommunity Plus marks a lesson as a sample lesson).
		 *
		 * @param bool $requires_enrolment Whether enrolment is required to view.
		 * @param int  $lesson_id          Lesson post ID.
		 * @param int  $course_id          Course post ID.
		 * @param int  $user_id            Current user ID.
		 */
		$requires_enrolment = (bool) apply_filters( 'compro_lesson_requires_enrolment', true, $step_id, $course_id, $user_id );

		if ( $requires_enrolment && ! $is_active_member ) {
			return new \WP_Error(
				'not_enrolled',
				__( 'You must be enrolled in this course to view this lesson.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Mark a lesson complete for a user once its progression allows it.
	 *
	 * Shared by the Mark Complete endpoint and the quiz-pass auto-complete, so
	 * both run the same lock check, add-on veto and completion hook.
	 *
	 * @param int $lesson_id Lesson post ID.
	 * @param int $course_id Course the lesson belongs to.
	 * @param int $user_id   User completing it (the current user).
	 * @return int[]|\WP_Error The user's completed lesson IDs, or why it was blocked.
	 */
	private function complete_lesson_for_user( int $lesson_id, int $course_id, int $user_id ) {
		$ids          = $this->get_completed_lesson_ids( $course_id, $user_id );
		$already_done = in_array( $lesson_id, $ids, true );

		// Sequential progression, enforced here and not only in the UI: the
		// lesson unlocks once the earlier steps, this lesson's topics and its
		// quizzes are done. Managers are gated too.
		if ( ! $already_done && $this->is_unit_locked( $course_id, 'lesson:' . $lesson_id ) ) {
			return new \WP_Error(
				'lesson_locked',
				__( 'Complete the previous lessons, topics and quizzes before finishing this one.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		// Free-form courses lock nothing, but a lesson still waits on its own
		// quizzes, as its topics do (LearnDash child-step rule).
		if ( ! $already_done ) {
			$quiz_statuses = $this->current_user_can_manage_lessons( $course_id ) ? array( 'publish', 'draft' ) : array( 'publish' );
			$own_quizzes   = $this->get_placed_quizzes_map( $course_id, 'after_lesson', 'compro_quiz_trigger_lessons', $quiz_statuses )[ $lesson_id ] ?? array();
			foreach ( (array) $own_quizzes as $quiz ) {
				if ( empty( $quiz['completed'] ) ) {
					return new \WP_Error(
						'quizzes_incomplete',
						__( 'Pass the quiz in this lesson before marking it complete.', 'truecommunity' ),
						array( 'status' => 400 )
					);
				}
			}
		}

		if ( ! $already_done ) {
			/**
			 * Let add-ons veto marking a lesson complete (sequential drip, required
			 * sub-items, etc.). Return a WP_Error to block; return null to allow.
			 * Skipped for an already-completed lesson, which is a harmless no-op.
			 *
			 * @param null|\WP_Error $veto      Null to allow, WP_Error to block.
			 * @param int            $lesson_id Lesson being completed.
			 * @param int            $course_id Course the lesson belongs to.
			 * @param int            $user_id   User marking it complete.
			 */
			$veto = apply_filters( 'compro_pre_set_lesson_completion', null, $lesson_id, $course_id, $user_id );
			if ( is_wp_error( $veto ) ) {
				return $veto;
			}

			$ids[] = $lesson_id;
			update_user_meta( $user_id, $this->get_lesson_completion_meta_key( $course_id ), $ids );
			unset( $this->progression_cache[ $course_id . ':' . $user_id ] );
		}

		/**
		 * Fires once a lesson is marked complete for a user.
		 *
		 * @param int $lesson_id Lesson that was completed.
		 * @param int $course_id Course the lesson belongs to.
		 * @param int $user_id   User who completed it.
		 */
		do_action( 'compro_lesson_completed', $lesson_id, $course_id, $user_id );

		return $ids;
	}

	/**
	 * Complete the lessons a passed quiz is placed after, as LearnDash does.
	 *
	 * A lesson waits on its topics and quizzes, so passing its last quiz is
	 * what finishes it. Lessons still blocked (an earlier step, or an add-on
	 * veto such as an unwatched video) are left for Mark Complete.
	 *
	 * @param int   $quiz_id Quiz that was submitted.
	 * @param int   $user_id User who submitted it.
	 * @param array $result  Score, pass state and attempt.
	 * @return void
	 */
	public function complete_lessons_after_quiz( $quiz_id, $user_id, $result ): void {
		$quiz_id = (int) $quiz_id;
		$user_id = (int) $user_id;

		if ( empty( $result['passed'] ) || ! $user_id ) {
			return;
		}

		if ( 'after_lesson' !== get_post_meta( $quiz_id, 'compro_quiz_trigger_type', true ) ) {
			return;
		}

		// A manager grading an essay completes the student's lessons too (LearnDash
		// parity); the sequence is built for the current user, so run as the student.
		$acting_user_id = get_current_user_id();
		if ( $acting_user_id === $user_id ) {
			$this->complete_quiz_lessons_for_user( $quiz_id, $user_id );
			return;
		}

		wp_set_current_user( $user_id );
		try {
			$this->complete_quiz_lessons_for_user( $quiz_id, $user_id );
		} finally {
			wp_set_current_user( $acting_user_id );
		}
	}

	/**
	 * Complete the unblocked lessons a passed quiz is placed after.
	 *
	 * @param int $quiz_id Passed quiz.
	 * @param int $user_id User who passed it (the current user).
	 * @return void
	 */
	private function complete_quiz_lessons_for_user( int $quiz_id, int $user_id ): void {
		$course_id = (int) get_post_field( 'post_parent', $quiz_id );
		if ( ! $course_id || ! compro_user_can_record_course_progress( $course_id, $user_id ) ) {
			return;
		}

		// The pass was just stored, so the cached sequence predates it.
		unset( $this->progression_cache[ $course_id . ':' . $user_id ] );

		foreach ( array_map( 'absint', (array) get_post_meta( $quiz_id, 'compro_quiz_trigger_lessons', true ) ) as $lesson_id ) {
			$lesson  = $lesson_id ? get_post( $lesson_id ) : null;
			$section = $lesson ? get_post( (int) $lesson->post_parent ) : null;
			if ( ! $lesson || 'compro-lesson' !== $lesson->post_type || ! $section || (int) $section->post_parent !== $course_id ) {
				continue;
			}

			if ( $this->is_lesson_completed( $lesson_id, $course_id, $user_id ) ) {
				continue;
			}

			$this->complete_lesson_for_user( $lesson_id, $course_id, $user_id );
		}
	}

	/**
	 * Nest each topic's placed quizzes under its child-step row.
	 *
	 * @param array $steps_by_lesson Lesson id => child step rows.
	 * @param int   $course_id       Course post ID.
	 * @param array $statuses        Quiz post statuses to include.
	 * @return array
	 */
	private function attach_topic_quizzes( array $steps_by_lesson, int $course_id, array $statuses ): array {
		if ( empty( $steps_by_lesson ) ) {
			return $steps_by_lesson;
		}

		$quizzes_by_topic = $this->get_placed_quizzes_map( $course_id, 'after_topic', 'compro_quiz_trigger_topics', $statuses );

		foreach ( $steps_by_lesson as $lesson_id => $steps ) {
			foreach ( (array) $steps as $index => $step ) {
				if ( 'topic' !== ( $step['type'] ?? 'topic' ) ) {
					continue;
				}
				$steps_by_lesson[ $lesson_id ][ $index ]['quizzes'] = $quizzes_by_topic[ (int) $step['id'] ] ?? array();
			}
		}

		return $steps_by_lesson;
	}

	/**
	 * Whether a post is a published course step of a type an active add-on provides.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function is_published_course_step( $post_id ): bool {
		$post = $post_id ? get_post( (int) $post_id ) : null;

		/** This filter is documented in inc/classes/class-post-access.php */
		$step_post_types = (array) apply_filters( 'compro_course_step_post_types', array( 'compro-lesson' ) );

		return $post && 'publish' === $post->post_status && in_array( $post->post_type, $step_post_types, true );
	}

	/**
	 * Quizzes placed after a topic, with the current user's pass and lock state.
	 *
	 * @param int $course_id Course post ID.
	 * @param int $topic_id  Topic post ID.
	 * @return array List of { id, title, submission_count, completed, locked }.
	 */
	public function get_topic_quizzes( int $course_id, int $topic_id ): array {
		$statuses = $this->current_user_can_manage_lessons( $course_id ) ? array( 'publish', 'draft' ) : array( 'publish' );
		$quizzes  = $this->get_placed_quizzes_map( $course_id, 'after_topic', 'compro_quiz_trigger_topics', $statuses )[ $topic_id ] ?? array();

		return $this->apply_locked_flags( (array) $quizzes, $this->get_progression_sequence( $course_id ), 'quiz' );
	}

	/**
	 * Unplace every quiz that sits after a topic which is about to go. Called by
	 * the add-on that owns topics.
	 *
	 * @param int $course_id Course post ID.
	 * @param int $topic_id  Topic post ID being deleted.
	 * @return void
	 */
	public function release_quizzes_from_topic( int $course_id, int $topic_id ): void {
		$this->release_placed_quizzes( $course_id, $topic_id, 'after_topic', 'compro_quiz_trigger_topics' );
	}

	/**
	 * Drop a user's cached progression sequence, e.g. after an add-on records
	 * progress the sequence was built without.
	 *
	 * @param int $course_id Course post ID.
	 * @param int $user_id   User ID.
	 * @return void
	 */
	public function flush_progression_cache( int $course_id, int $user_id ): void {
		unset( $this->progression_cache[ $course_id . ':' . $user_id ] );
	}

	/**
	 * Complete a lesson once its last child step is done, as LearnDash does.
	 *
	 * Called by the add-on that owns topics. A lesson still waiting on its own
	 * quiz, an earlier step or an add-on veto is left for Mark Complete.
	 *
	 * @param int $lesson_id Lesson post ID.
	 * @param int $course_id Course the lesson belongs to.
	 * @param int $user_id   User who finished the step (the current user).
	 * @return bool Whether the lesson is complete now.
	 */
	public function maybe_complete_lesson( int $lesson_id, int $course_id, int $user_id ): bool {
		if ( $this->is_lesson_completed( $lesson_id, $course_id, $user_id ) ) {
			return true;
		}

		if ( ! compro_user_can_record_course_progress( $course_id, $user_id ) ) {
			return false;
		}

		$this->flush_progression_cache( $course_id, $user_id );

		return ! is_wp_error( $this->complete_lesson_for_user( $lesson_id, $course_id, $user_id ) );
	}

	/**
	 * Section quizzes keyed by section, with "after the course" quizzes closing
	 * the last section so they stay at the end however the outline grows.
	 *
	 * @param int   $course_id       Course post ID.
	 * @param int   $last_section_id Last section in outline order (0 when none).
	 * @param array $statuses        Quiz post statuses to include.
	 * @return array Section id => list of quiz rows.
	 */
	private function get_section_quizzes_map( int $course_id, int $last_section_id, array $statuses ): array {
		$map = $this->get_placed_quizzes_map( $course_id, 'after_section', 'compro_quiz_trigger_sections', $statuses );

		$course_quizzes = $this->get_placed_quizzes_map( $course_id, 'after_course', '', $statuses )[0] ?? array();
		if ( $last_section_id && $course_quizzes ) {
			foreach ( $course_quizzes as $index => $quiz ) {
				$course_quizzes[ $index ]['course_quiz'] = true;
			}
			$map[ $last_section_id ] = array_merge( $map[ $last_section_id ] ?? array(), $course_quizzes );
		}

		return $map;
	}
}
