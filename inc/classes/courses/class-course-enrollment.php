<?php
/**
 * Course enrollment trait: self-enroll, group linking and auto-enrollment.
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
 * Trait Course_Enrollment.
 */
trait Course_Enrollment {

	/**
	 * Permission check for POST /courses/{course_id}/enroll.
	 * Course must be published; blocked users and uninvited users of locked courses are refused.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function enroll_self_permissions_check( $request ) {
		$logged_in = compro_rest_logged_in_check();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		$course_id = (int) $request['course_id'];
		$post      = get_post( $course_id );
		if ( ! $post || 'compro-courses' !== $post->post_type || 'publish' !== $post->post_status ) {
			return new \WP_Error( 'rest_course_not_found', __( 'Course not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}

		if ( ! compro_is_site_member( get_current_user_id() ) ) {
			return new \WP_Error(
				'rest_not_site_member',
				__( 'You are not a member of this site.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		$row = $this->get_course_member_row( $course_id, get_current_user_id() );

		// A blocked member cannot join again by themselves.
		if ( $row && 'blocked' === $row->status ) {
			return new \WP_Error(
				'rest_blocked_from_course',
				__( 'You have been blocked from this course.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		if ( 'locked' === $this->get_course_enrollment_type( $course_id ) && ( ! $row || 'invited' !== $row->status ) ) {
			return new \WP_Error(
				'rest_locked_course',
				__( 'This course only accepts new members by admin invitation.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Permission check for POST /courses/{course_id}/enroll-groups.
	 * Admin/instructor roles need a course admin; every group must be one the caller may pull members from.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function enroll_course_groups_permissions_check( $request ) {
		$allowed = $this->course_admin_or_instructor_permissions_check( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$course_id = (int) $request['course_id'];
		if ( 'student' !== (string) $request['role'] && ! $this->current_user_can_assign_course_admin( $course_id ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Only course admins can enroll members as admins or instructors.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		foreach ( array_filter( array_map( 'absint', (array) $request['group_ids'] ) ) as $group_id ) {
			if ( ! $this->current_user_can_pull_group_members( $group_id ) ) {
				return new \WP_Error(
					'rest_forbidden',
					__( 'You cannot enroll members from one or more of the selected groups.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
		}

		return true;
	}

	/**
	 * Whether the current user may copy a group's members into a course:
	 * a public published group, a group they admin/moderate, or a site admin.
	 *
	 * @param int $group_id Group (post) ID.
	 * @return bool
	 */
	protected function current_user_can_pull_group_members( int $group_id ): bool {
		$group = get_post( $group_id );
		if ( ! $group || 'compro_groups' !== $group->post_type ) {
			return false;
		}
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		global $wpdb;
		$user_id   = get_current_user_id();
		$cache_key = compro_cache_key( 'Course_Enrollment::current_user_can_pull_group_members', array( $group_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$privacy = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT privacy FROM %i WHERE group_id = %d ORDER BY id DESC LIMIT 1',
					$wpdb->prefix . 'compro_group_privacy',
					$group_id
				)
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$role   = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT role FROM %i WHERE group_id = %d AND member_id = %d AND status = 'active' LIMIT 1",
					$wpdb->prefix . 'compro_group_members',
					$group_id,
					$user_id
				)
			);
			$cached = array(
				'privacy' => in_array( $privacy, array( 'private', 'locked' ), true ) ? $privacy : 'public',
				'role'    => (string) $role,
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}

		if ( in_array( $cached['role'], array( 'admin', 'moderator' ), true ) ) {
			return true;
		}

		return 'publish' === $group->post_status && 'public' === $cached['privacy'];
	}

	/**
	 * Get member IDs from groups, optionally filtered by role.
	 *
	 * @param array  $group_ids  Group IDs.
	 * @param string $group_role 'all', 'member', 'moderator', 'admin'.
	 * @param int    $exclude_id User ID to exclude (e.g. creator).
	 * @return array Member user IDs.
	 */
	private function get_group_member_ids( array $group_ids, string $group_role, int $exclude_id = 0 ): array {
		global $wpdb;
		if ( empty( $group_ids ) ) {
			return array();
		}
		$group_ids = array_map( 'absint', $group_ids );
		// Unknown roles mean no role filter; an empty role string disables that condition.
		$role = in_array( $group_role, array( 'member', 'moderator', 'admin' ), true ) ? $group_role : '';

		$cache_key = compro_cache_key( 'Course_Enrollment::get_group_member_ids', array( $role, $exclude_id, $group_ids ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT gm.member_id FROM %i AS gm
					WHERE gm.status = 'active' AND ( %s = '' OR gm.role = %s ) AND ( %d = 0 OR gm.member_id != %d )
						AND gm.group_id IN (" . implode( ',', array_fill( 0, count( $group_ids ), '%d' ) ) . ')',
					array_merge( array( $wpdb->prefix . 'compro_group_members', $role, $role, $exclude_id, $exclude_id ), $group_ids )
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$col = $cached;
		return array_map( 'absint', (array) $col );
	}

	/**
	 * REST handler: self-enroll in a course.
	 * Public courses → status active; private/locked → status pending.
	 *
	 * @param WP_REST_Request $request Request object with course_id.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function enroll_self( $request ) {
		// Course existence, blocked members and locked-course invites are checked in enroll_self_permissions_check().
		$course_id = (int) $request['course_id'];

		global $wpdb;
		$user_id         = get_current_user_id();
		$enrollment_type = $this->get_course_enrollment_type( $course_id );

		/**
		 * Allow add-ons to block self-enrollment before it happens. Return a
		 * WP_Error to deny (e.g. TrueCommunity Plus enforces enrollment
		 * requirements such as prerequisite courses or course points here).
		 *
		 * @param null|\WP_Error $error     Null to allow; WP_Error to block.
		 * @param int            $course_id Course post ID.
		 * @param int            $user_id   Enrolling user ID.
		 */
		$pre_enroll = apply_filters( 'compro_pre_enroll_self', null, $course_id, $user_id );
		if ( is_wp_error( $pre_enroll ) ) {
			return $pre_enroll;
		}

		$status   = ( 'open' === $enrollment_type ) ? 'active' : 'pending';
		$cache_key = compro_cache_key( 'Course_Enrollment::enroll_self:3', array( $course_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, status FROM {$wpdb->prefix}compro_course_members WHERE course_id = %d AND member_id = %d LIMIT 1",
					$course_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing = $cached;

		if ( $existing ) {
			if ( in_array( $existing->status, array( 'active', 'pending' ), true ) ) {
				return rest_ensure_response( array( 'status' => $existing->status ) );
			}
			// Invited users bypass privacy check — admin explicitly invited them, so grant active directly.
			$was_invited  = ( 'invited' === $existing->status );
			$final_status = $was_invited ? 'active' : $status;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->update(
				$wpdb->prefix . 'compro_course_members',
				array( 'status' => $final_status, 'role' => 'student' ),
				array( 'course_id' => $course_id, 'member_id' => $user_id ),
				array( '%s', '%s' ),
				array( '%d', '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
			// Skip notifications for invited users joining — they were explicitly invited, not self-joining.
			if ( ! $was_invited ) {
				$this->maybe_notify_course_self_enroll( $course_id, $user_id, $final_status, $enrollment_type );
			}
			do_action( 'compro_user_enrolled', $course_id, $user_id, $final_status );
			return rest_ensure_response( array( 'status' => $final_status ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->insert(
				$wpdb->prefix . 'compro_course_members',
				array( 'course_id' => $course_id, 'member_id' => $user_id, 'role' => 'student', 'status' => $status ),
				array( '%d', '%d', '%s', '%s' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
			$this->maybe_notify_course_self_enroll( $course_id, $user_id, $status, $enrollment_type );
			do_action( 'compro_user_enrolled', $course_id, $user_id, $status );
		}

		return rest_ensure_response( array( 'status' => $status ) );
	}

	/**
	 * GET /courses/{course_id}/invite-groups-search – search groups to link for auto-enroll.
	 * Returns published groups the caller may enroll from (public, or ones they
	 * admin/moderate), including ones already linked to this course;
	 * re-selecting a linked group re-enrolls its current members.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function course_invite_groups_search( $request ) {
		$course_id = (int) $request['course_id'];
		$search    = isset( $request['search'] ) ? sanitize_text_field( $request['search'] ) : '';
		$per_page  = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : 20;

		$post = get_post( $course_id );
		if ( ! $post || 'compro-courses' !== $post->post_type ) {
			return new \WP_Error(
				'rest_course_not_found',
				__( 'Course not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$per_page   = max( 1, $per_page );
		$query_args = array(
			'post_type'      => 'compro_groups',
			'post_status'    => 'publish',
			'posts_per_page' => $per_page,
			'offset'         => 0,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		);

		if ( ! empty( $search ) ) {
			$query_args['s'] = $search;
		}

		// Only groups the caller may enroll from; private/locked ones are skipped in PHP.
		$items = array();
		do {
			$query = new \WP_Query( $query_args );

			foreach ( $query->posts as $group_post ) {
				if ( ! $this->current_user_can_pull_group_members( (int) $group_post->ID ) ) {
					continue;
				}

				$items[] = array(
					'id'    => (int) $group_post->ID,
					'value' => (int) $group_post->ID,
					'label' => compro_plain_title( $group_post ) ?: sprintf(
						/* translators: %d: group ID */
						__( 'Group #%d', 'truecommunity' ),
						$group_post->ID
					),
				);

				if ( count( $items ) >= $per_page ) {
					break 2;
				}
			}

			$query_args['offset'] += $per_page;
		} while ( count( $query->posts ) === $per_page );

		return rest_ensure_response( array( 'items' => $items ) );
	}

	/**
	 * POST /courses/{course_id}/enroll-groups – link groups and auto-enroll their members.
	 *
	 * Records the course-group link so members who join the group later are
	 * auto-enrolled, then enrolls all current active members of each group.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function enroll_course_groups( $request ) {
		$course_id = (int) $request['course_id'];
		$group_ids = array_values( array_filter( array_unique( array_map( 'absint', (array) $request['group_ids'] ) ) ) );
		$role      = isset( $request['role'] ) ? sanitize_text_field( $request['role'] ) : 'student';

		if ( ! in_array( $role, array( 'admin', 'instructor', 'student' ), true ) ) {
			$role = 'student';
		}

		$post = get_post( $course_id );
		if ( ! $post || 'compro-courses' !== $post->post_type ) {
			return new \WP_Error(
				'rest_course_not_found',
				__( 'Course not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		if ( empty( $group_ids ) ) {
			return new \WP_Error(
				'rest_no_groups',
				__( 'No groups specified.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$linked   = array();
		$enrolled = 0;

		foreach ( $group_ids as $group_id ) {
			$group_post = get_post( $group_id );
			if ( ! $group_post || 'compro_groups' !== $group_post->post_type ) {
				continue;
			}

			$this->link_course_enroll_group( $course_id, $group_id, 'all', $role );
			$linked[] = $group_id;

			$member_ids = $this->get_group_member_ids( array( $group_id ), 'all', 0 );
			foreach ( $member_ids as $member_id ) {
				if ( $this->enroll_member_if_absent( $course_id, $member_id, $role ) ) {
					$enrolled++;
					$this->maybe_notify_course_enrolled( $course_id, $member_id, get_current_user_id() );
				}
			}
		}

		if ( empty( $linked ) ) {
			return new \WP_Error(
				'rest_enroll_failed',
				__( 'No valid groups to enroll.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		return rest_ensure_response( array(
			'success'        => true,
			'message'        => __( 'Group members enrolled successfully.', 'truecommunity' ),
			'linked_groups'  => $linked,
			'enrolled_count' => $enrolled,
		) );
	}

	/**
	 * Auto-enroll a user into all courses linked to a group they just became active in.
	 * Hooked to compro_group_member_added.
	 *
	 * @param int    $group_id Group (post) ID.
	 * @param int    $user_id  Member user ID.
	 * @param string $status   Member status.
	 * @return void
	 */
	public function auto_enroll_group_member_into_courses( int $group_id, int $user_id, string $status ): void {
		if ( 'active' !== $status || $group_id <= 0 || $user_id <= 0 ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'compro_course_enroll_groups';
		$cache_key = compro_cache_key( 'Course_Enrollment::auto_enroll_group_member_into_courses', array( $group_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT course_id, group_role, course_role FROM %i WHERE group_id = %d",
					$table,
					$group_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$rows = compro_cache_copy( $cached );

		if ( empty( $rows ) ) {
			return;
		}

		foreach ( $rows as $row ) {
			$course_id   = (int) $row->course_id;
			$group_role  = $row->group_role ? $row->group_role : 'all';
			$course_role = $row->course_role ? $row->course_role : 'student';

			// Respect a specific group-role filter, if one was set.
			if ( 'all' !== $group_role ) {
				$cache_key = compro_cache_key( 'Course_Enrollment::auto_enroll_group_member_into_courses:2', array( $group_id, $user_id ) );
				$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
				if ( ! $found ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
					$cached = $wpdb->get_var(
						$wpdb->prepare(
							"SELECT role FROM {$wpdb->prefix}compro_group_members WHERE group_id = %d AND member_id = %d AND status = 'active' LIMIT 1",
							$group_id,
							$user_id
						)
					);
					wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
				}
				$member_role = $cached;
				if ( $member_role !== $group_role ) {
					continue;
				}
			}

			if ( $this->enroll_member_if_absent( $course_id, $user_id, $course_role ) ) {
				// System auto-enroll triggered by the user joining a linked group; no acting admin.
				$this->maybe_notify_course_enrolled( $course_id, $user_id, 0 );
			}
		}
	}

	/**
	 * Enroll a user as an active course member if not already present.
	 *
	 * @param int    $course_id Course (post) ID.
	 * @param int    $member_id User ID.
	 * @param string $role      Course role to assign.
	 * @return bool True if a new enrollment was created.
	 */
	private function enroll_member_if_absent( int $course_id, int $member_id, string $role ): bool {
		if ( $member_id <= 0 || ! compro_is_site_member( $member_id ) ) {
			return false;
		}

		global $wpdb;
		$table  = $wpdb->prefix . 'compro_course_members';
		$cache_key = compro_cache_key( 'Course_Enrollment::enroll_member_if_absent', array( $course_id, $member_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE course_id = %d AND member_id = %d LIMIT 1",
					$table,
					$course_id,
					$member_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$exists = $cached;

		if ( $exists ) {
			return false;
		}

		/** This filter is documented in inc/classes/courses/class-course-members.php */
		$pre_add = apply_filters( 'compro_pre_add_member', null, $course_id, $member_id, $role, 'active' );
		if ( is_wp_error( $pre_add ) ) {
			return false;
		}

		$added = $this->upsert_course_member( $course_id, $member_id, $role, 'active' );
		if ( $added ) {
			// Remember the seat came from a group, so leaving the group can take it back (LearnDash parity).
			update_user_meta( $member_id, 'compro_course_via_group_' . $course_id, 1 );
		}

		return $added;
	}

	/**
	 * Insert or update a course-group auto-enroll link.
	 *
	 * @param int    $course_id   Course (post) ID.
	 * @param int    $group_id    Group (post) ID.
	 * @param string $group_role  Which group members to include (all, member, moderator, admin).
	 * @param string $course_role Course role assigned to enrolled members.
	 * @return void
	 */
	private function link_course_enroll_group( int $course_id, int $group_id, string $group_role = 'all', string $course_role = 'student' ): void {
		global $wpdb;
		$table  = $wpdb->prefix . 'compro_course_enroll_groups';
		$cache_key = compro_cache_key( 'Course_Enrollment::link_course_enroll_group', array( $course_id, $group_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE course_id = %d AND group_id = %d LIMIT 1",
					$table,
					$course_id,
					$group_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$exists = $cached;

		if ( $exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->update(
				$table,
				array( 'group_role' => $group_role, 'course_role' => $course_role ),
				array( 'course_id' => $course_id, 'group_id' => $group_id ),
				array( '%s', '%s' ),
				array( '%d', '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->insert(
			$table,
			array(
				'course_id'   => $course_id,
				'group_id'    => $group_id,
				'group_role'  => $group_role,
				'course_role' => $course_role,
			),
			array( '%d', '%d', '%s', '%s' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

	/**
	 * Get group IDs linked to a course for auto-enroll (compro_course_enroll_groups).
	 *
	 * @param int $course_id Course post ID.
	 * @return array List of group IDs.
	 */
	private function get_course_enroll_group_ids( int $course_id ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'compro_course_enroll_groups';
		$cache_key = compro_cache_key( 'Course_Enrollment::get_course_enroll_group_ids', array( $course_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT group_id FROM %i WHERE course_id = %d",
					$table,
					$course_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$ids = $cached;
		return array_map( 'absint', (array) $ids );
	}

	/**
	 * Take back group-given course seats when a user stops being an active group member.
	 *
	 * Hooked to compro_group_member_removed and to compro_group_member_added with a
	 * non-active status (blocked). Like LearnDash, only access that came from a group
	 * goes, and only when no other linked group still covers the course; direct
	 * enrolment, purchases (Pro filter) and progress are kept.
	 *
	 * @param int    $group_id Group (post) ID.
	 * @param int    $user_id  User ID.
	 * @param string $status   New group status ('' when removed).
	 * @return void
	 */
	public function revoke_group_course_access( int $group_id, int $user_id, string $status = '' ): void {
		if ( 'active' === $status || $group_id <= 0 || $user_id <= 0 ) {
			return;
		}

		global $wpdb;
		$links = $wpdb->prefix . 'compro_course_enroll_groups';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; must read fresh state.
		$course_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT course_id FROM %i WHERE group_id = %d', $links, $group_id ) );

		foreach ( array_map( 'absint', (array) $course_ids ) as $course_id ) {
			if ( ! get_user_meta( $user_id, 'compro_course_via_group_' . $course_id, true ) ) {
				continue;
			}

			// Still an active member of another group linked to this course.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom tables; must read fresh state.
			$other = $wpdb->get_var( $wpdb->prepare(
				'SELECT COUNT(*) FROM %i l JOIN %i m ON m.group_id = l.group_id WHERE l.course_id = %d AND l.group_id <> %d AND m.member_id = %d AND m.status = %s',
				$links,
				$wpdb->prefix . 'compro_group_members',
				$course_id,
				$group_id,
				$user_id,
				'active'
			) );
			if ( (int) $other > 0 ) {
				continue;
			}

			/**
			 * Filters whether a group-enrolled member keeps the course after leaving the group
			 * (e.g. they also bought it).
			 *
			 * @param bool $keep      Default false.
			 * @param int  $course_id Course ID.
			 * @param int  $user_id   User ID.
			 */
			if ( apply_filters( 'compro_keep_group_course_member', false, $course_id, $user_id ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$deleted = $wpdb->delete( $wpdb->prefix . 'compro_course_members', array( 'course_id' => $course_id, 'member_id' => $user_id ), array( '%d', '%d' ) );
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
			delete_user_meta( $user_id, 'compro_course_via_group_' . $course_id );

			if ( $deleted ) {
				/** This action is documented in inc/classes/courses/class-course-members.php */
				do_action( 'compro_user_unenrolled', $course_id, $user_id );
			}
		}
	}

	/**
	 * Forget the group source once a member leaves a course by any other way.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id   User ID.
	 * @return void
	 */
	public function forget_group_course_source( $course_id, $user_id ): void {
		delete_user_meta( absint( $user_id ), 'compro_course_via_group_' . absint( $course_id ) );
	}
}
