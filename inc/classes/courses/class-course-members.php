<?php
/**
 * Course members trait: membership CRUD, permissions, invites and member queries.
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
 * Trait Course_Members.
 */
trait Course_Members {

	/**
	 * Permission check: user must be logged in and is a course member.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function course_member_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to view course members.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}
		$course_id = (int) $request['course_id'];
		$post      = get_post( $course_id );
		if ( ! $post || 'compro-courses' !== $post->post_type ) {
			return new \WP_Error(
				'rest_course_not_found',
				__( 'Course not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}
		$user_id = get_current_user_id();
		$status  = isset( $request['status'] ) ? (string) $request['status'] : 'active';

		// Blocked, pending, invited and other non-active lists are for course managers only.
		if ( 'active' !== $status ) {
			if ( $this->current_user_is_course_manager( $course_id ) ) {
				return true;
			}
			return new \WP_Error(
				'rest_forbidden',
				__( 'Only course managers can view this member list.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		if ( $this->is_active_course_member( $course_id, $user_id )
			|| (int) $post->post_author === $user_id
			|| current_user_can( 'manage_options' ) ) {
			return true;
		}

		// Non-members may still read the public course team (active admins and
		// instructors), which the course overview shows to everyone.
		$role = isset( $request['role'] ) ? (string) $request['role'] : '';
		if ( 'active' === $status && in_array( $role, array( 'admin', 'instructor' ), true ) ) {
			// Only for courses the viewer can see (published, not locked away, not blocked).
			return $this->current_user_can_view_course( $course_id );
		}

		return new \WP_Error(
			'rest_forbidden',
			__( 'Only course members can view the member list.', 'truecommunity' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Check whether a user holds an active membership row on a course.
	 *
	 * @param int $course_id Course (post) ID.
	 * @param int $user_id   User ID.
	 * @return bool
	 */
	private function is_active_course_member( int $course_id, int $user_id ): bool {
		if ( ! $user_id || ! $course_id ) {
			return false;
		}
		global $wpdb;
		$table     = $wpdb->prefix . 'compro_course_members';
		$cache_key = compro_cache_key( 'Course_Members::is_active_course_member', array( $course_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE course_id = %d AND member_id = %d AND status = 'active' LIMIT 1",
					$table,
					$course_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return ! empty( $cached );
	}

	/**
	 * Permission check: user must be course admin or instructor.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function course_admin_or_instructor_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}
		$course_id = (int) $request['course_id'];
		$post      = get_post( $course_id );
		if ( ! $post || 'compro-courses' !== $post->post_type ) {
			return new \WP_Error(
				'rest_course_not_found',
				__( 'Course not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}
		$user_id = get_current_user_id();
		if ( current_user_can( 'manage_options' ) || $this->is_user_course_admin( $course_id, $user_id ) || $this->is_user_course_instructor( $course_id, $user_id ) ) {
			return true;
		}
		return new \WP_Error(
			'rest_forbidden',
			__( 'Only course admins and instructors can perform this action.', 'truecommunity' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Permission check for DELETE /courses/{course_id}/members/{member_id}.
	 * Any member can leave; admins/instructors can remove others.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function delete_course_member_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}
		$course_id = (int) $request['course_id'];
		$member_id = (int) $request['member_id'];
		$user_id   = get_current_user_id();
		if ( $member_id === $user_id ) {
			// A blocked member cannot lift their own block by leaving.
			$own_row = $this->get_course_member_row( $course_id, $user_id );
			if ( $own_row && 'blocked' === $own_row->status ) {
				return new \WP_Error(
					'rest_forbidden',
					__( 'You have been blocked from this course.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
			return true;
		}
		$allowed = $this->course_admin_or_instructor_permissions_check( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		return $this->check_course_member_target_permission( $course_id, $member_id );
	}

	/**
	 * Permission check for PATCH /courses/{course_id}/members/{member_id}.
	 * Instructors cannot grant admin or touch admins/creator; only the creator manages the creator;
	 * accept_request only applies to pending requests.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function update_course_member_permissions_check( $request ) {
		$allowed = $this->course_admin_or_instructor_permissions_check( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$course_id = (int) $request['course_id'];
		$member_id = (int) $request['member_id'];
		$role      = isset( $request['role'] ) ? (string) $request['role'] : '';
		$status    = isset( $request['status'] ) ? (string) $request['status'] : '';

		if ( $member_id === get_current_user_id() ) {
			return new \WP_Error(
				'rest_cannot_change_own_role',
				__( 'You cannot change your own membership.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		// Role changes (no status action): course admins only, on active members.
		if ( $role && ! $status ) {
			if ( ! $this->current_user_can_assign_course_admin( $course_id ) ) {
				return new \WP_Error(
					'rest_forbidden',
					__( 'Only course admins can change member roles.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
			$row = $this->get_course_member_row( $course_id, $member_id );
			if ( ! $row || 'active' !== $row->status ) {
				return new \WP_Error(
					'rest_member_not_found',
					__( 'Active member not found in this course.', 'truecommunity' ),
					array( 'status' => 404 )
				);
			}
		}

		$target_check = $this->check_course_member_target_permission( $course_id, $member_id );
		if ( is_wp_error( $target_check ) ) {
			return $target_check;
		}

		if ( 'accept_request' === $status ) {
			$row = $this->get_course_member_row( $course_id, $member_id );
			if ( ! $row || 'pending' !== $row->status ) {
				return new \WP_Error(
					'rest_forbidden',
					__( 'Only pending join requests can be accepted.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
		}

		return true;
	}

	/**
	 * Permission check for POST /courses/{course_id}/invite: inviting as admin needs a course admin.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error
	 */
	public function course_invite_permissions_check( $request ) {
		$allowed = $this->course_admin_or_instructor_permissions_check( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( 'student' !== (string) $request['role'] && ! $this->current_user_can_assign_course_admin( (int) $request['course_id'] ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Only course admins can invite admins or instructors.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}
		foreach ( array_map( 'absint', (array) $request['user_ids'] ) as $invitee_id ) {
			if ( compro_users_blocked_between( get_current_user_id(), $invitee_id ) ) {
				return new \WP_Error(
					'compro_user_blocked',
					__( 'You cannot invite one or more of these users.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
		}
		return true;
	}

	/**
	 * Whether the current user may grant the course admin role.
	 *
	 * @param int $course_id Course (post) ID.
	 * @return bool
	 */
	protected function current_user_can_assign_course_admin( int $course_id ): bool {
		return current_user_can( 'manage_options' ) || $this->is_user_course_admin( $course_id, get_current_user_id() );
	}

	/**
	 * Whether the current manager may act on another member's row (block, remove, change role).
	 *
	 * @param int $course_id Course (post) ID.
	 * @param int $member_id Target member user ID.
	 * @return true|WP_Error
	 */
	protected function check_course_member_target_permission( int $course_id, int $member_id ) {
		$user_id = get_current_user_id();

		if ( $member_id === (int) get_post_field( 'post_author', $course_id ) && $member_id !== $user_id && ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Only the course creator can change their own membership.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		// Instructors manage students only, never other instructors or admins.
		if ( ! $this->current_user_can_assign_course_admin( $course_id ) ) {
			$row = $this->get_course_member_row( $course_id, $member_id );
			if ( $row && in_array( $row->role, array( 'admin', 'instructor' ), true ) ) {
				return new \WP_Error(
					'rest_forbidden',
					__( 'Instructors can only manage students.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
		}

		return true;
	}

	/**
	 * Get a user's membership row (role, status) on a course.
	 *
	 * @param int $course_id Course (post) ID.
	 * @param int $user_id   User ID.
	 * @return object|null
	 */
	protected function get_course_member_row( int $course_id, int $user_id ) {
		if ( ! $course_id || ! $user_id ) {
			return null;
		}
		global $wpdb;
		$cache_key = compro_cache_key( 'Course_Members::get_course_member_row', array( $course_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT role, status FROM %i WHERE course_id = %d AND member_id = %d LIMIT 1',
					$wpdb->prefix . 'compro_course_members',
					$course_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return $cached ? $cached : null;
	}

	/**
	 * Build WP_User_Query for course members using filter hooks.
	 *
	 * @param int   $per_page Number of users per page.
	 * @param array $args     Keys: course_id, last_item_id, status, search, role, member_id.
	 * @return \WP_User_Query
	 */
	private function build_course_members_query( int $per_page = 20, array $args = array() ): \WP_User_Query {
		$course_id    = isset( $args['course_id'] ) ? (int) $args['course_id'] : 0;
		$last_item_id = isset( $args['last_item_id'] ) && ! empty( $args['last_item_id'] ) ? absint( $args['last_item_id'] ) : 0;
		$status       = isset( $args['status'] ) ? (string) $args['status'] : 'active';
		$search       = isset( $args['search'] ) ? $args['search'] : '';
		$member_id    = isset( $args['member_id'] ) ? absint( $args['member_id'] ) : 0;
		$role         = isset( $args['role'] ) && ! empty( $args['role'] ) ? (string) $args['role'] : '';

		// Array fields make WP_User_Query return raw rows incl. the joined columns; no cache since membership changes don't bust it.
		$query_args = array(
			'number'        => $per_page,
			'orderby'       => 'ID',
			'order'         => 'DESC',
			'fields'        => array( 'ID' ),
			'cache_results' => false,
		);

		if ( $member_id > 0 ) {
			$query_args['include'] = array( $member_id );
		}

		$query_args['compro_course_id']     = $course_id;
		$query_args['compro_course_status'] = $status;
		$query_args['compro_course_role']   = $role;
		$query_args['last_item_id']         = $last_item_id;

		if ( ! empty( $search ) ) {
			$query_args['search']         = '*' . esc_attr( $search ) . '*';
			$query_args['search_columns'] = compro_user_search_columns();
		}

		add_filter( 'pre_user_query', array( $this, 'filter_users_join_course_members' ), 10, 1 );
		add_filter( 'pre_user_query', array( $this, 'filter_users_where_course_members' ), 10, 1 );

		$user_query = new \WP_User_Query( $query_args );

		remove_filter( 'pre_user_query', array( $this, 'filter_users_join_course_members' ), 10 );
		remove_filter( 'pre_user_query', array( $this, 'filter_users_where_course_members' ), 10 );

		return $user_query;
	}

	/**
	 * WP_User_Query filter: JOIN compro_course_members table.
	 *
	 * @param \WP_User_Query $query Query object.
	 * @return \WP_User_Query
	 */
	public function filter_users_join_course_members( $query ) {
		global $wpdb;

		$course_id = isset( $query->query_vars['compro_course_id'] ) ? (int) $query->query_vars['compro_course_id'] : 0;
		$status    = isset( $query->query_vars['compro_course_status'] ) ? $query->query_vars['compro_course_status'] : 'active';
		$role      = isset( $query->query_vars['compro_course_role'] ) ? $query->query_vars['compro_course_role'] : '';

		if ( ! $course_id ) {
			return $query;
		}

		$members_table = $wpdb->prefix . 'compro_course_members';
		$allowed_roles = array( 'student', 'instructor', 'admin' );
		$filter_role   = ( ! empty( $role ) && in_array( $role, $allowed_roles, true ) ) ? $role : '';

		if ( 'any' === $status || '' === $status ) {
			if ( $filter_role ) {
				$query->query_from .= $wpdb->prepare(
					" INNER JOIN %i AS cm ON {$wpdb->users}.ID = cm.member_id AND cm.course_id = %d AND cm.role = %s",
					$members_table,
					$course_id,
					$filter_role
				);
			} else {
				$query->query_from .= $wpdb->prepare(
					" INNER JOIN %i AS cm ON {$wpdb->users}.ID = cm.member_id AND cm.course_id = %d",
					$members_table,
					$course_id
				);
			}
		} else {
			if ( $filter_role ) {
				$query->query_from .= $wpdb->prepare(
					" INNER JOIN %i AS cm ON {$wpdb->users}.ID = cm.member_id AND cm.course_id = %d AND cm.status = %s AND cm.role = %s",
					$members_table,
					$course_id,
					$status,
					$filter_role
				);
			} else {
				$query->query_from .= $wpdb->prepare(
					" INNER JOIN %i AS cm ON {$wpdb->users}.ID = cm.member_id AND cm.course_id = %d AND cm.status = %s",
					$members_table,
					$course_id,
					$status
				);
			}
		}

		$query->query_fields  = "SQL_CALC_FOUND_ROWS {$wpdb->users}.*";
		$query->query_fields .= ', cm.id AS gm_id, cm.role AS gm_role, cm.status AS gm_status, cm.created_at AS gm_created_at';

		return $query;
	}

	/**
	 * WP_User_Query filter: cursor-based WHERE clause for course members.
	 *
	 * @param \WP_User_Query $query Query object.
	 * @return \WP_User_Query
	 */
	public function filter_users_where_course_members( $query ) {
		global $wpdb;

		if ( isset( $query->query_vars['last_item_id'] ) && ! empty( $query->query_vars['last_item_id'] ) ) {
			$last_item_id = absint( $query->query_vars['last_item_id'] );
			$query->query_where .= $wpdb->prepare( " AND {$wpdb->users}.ID < %d", $last_item_id );
		}

		return $query;
	}

	/**
	 * Format a raw user query row into the member data array for courses.
	 *
	 * @param object $user User object with cm_* columns aliased as gm_*.
	 * @return array
	 */
	private function prepare_course_member_for_response( $user ): array {
		$avatar_url = get_avatar_url( $user->ID, array( 'size' => 96 ) );
		$user_url   = get_author_posts_url( $user->ID );

		return array(
			'id'           => (int) $user->ID,
			'member_id'    => (int) $user->ID,
			'name'         => $user->display_name,
			'display_name' => $user->display_name,
			'avatar'       => $avatar_url ?: '',
			'avatar_url'   => $avatar_url ?: '',
			'email'        => compro_current_user_can_see_email( (int) $user->ID ) ? $user->user_email : '',
			'url'          => $user_url ?: '',
			'date'         => $user->user_registered,
			'membership'   => isset( $user->gm_id ) && $user->gm_id ? array(
				'id'        => (int) $user->gm_id,
				'role'      => $user->gm_role,
				'status'    => $user->gm_status,
				'joined_at' => $user->gm_created_at,
			) : null,
		);
	}

	/**
	 * Normalize the shared course-member args, dropping the cursor so counting
	 * and paging always describe the same set of members.
	 *
	 * @param array $args Keys: course_id, status, search, role.
	 * @return array Normalized args.
	 */
	private function normalize_course_members_args( array $args = array() ): array {
		return array(
			'course_id' => isset( $args['course_id'] ) ? absint( $args['course_id'] ) : 0,
			'status'    => isset( $args['status'] ) ? (string) $args['status'] : 'active',
			'search'    => isset( $args['search'] ) ? $args['search'] : '',
			'role'      => isset( $args['role'] ) ? (string) $args['role'] : '',
		);
	}

	/**
	 * Get total count of course members matching filters.
	 *
	 * @param array $args Keys: course_id, status, search, role.
	 * @return int
	 */
	private function get_course_members_total( array $args = array() ): int {
		$user_query = $this->build_course_members_query( 1, $this->normalize_course_members_args( $args ) );

		return (int) $user_query->get_total();
	}

	/**
	 * Get pagination metadata for course members.
	 *
	 * @param int   $last_item_id Cursor (last user ID seen).
	 * @param int   $per_page     Items per page.
	 * @param array $args         Keys: course_id, status, search, role.
	 * @return array
	 */
	private function get_course_members_metadata( int $last_item_id = 0, int $per_page = 20, array $args = array() ): array {
		$meta_args = $this->normalize_course_members_args( $args );

		$total = $this->get_course_members_total( $meta_args );

		$has_more             = false;
		$current_page_last_id = null;

		// per_page = -1 returns every member, so there is never a next page.
		if ( $per_page < 1 ) {
			return array(
				'total_items' => $total,
				'has_more'    => false,
			);
		}

		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			$query_args  = array_merge( $meta_args, array( 'last_item_id' => $last_item_id ) );
			$check_query = $this->build_course_members_query( $per_page + 1, $query_args );
			$has_more    = count( $check_query->results ) > $per_page;

			if ( $has_more && ! empty( $check_query->results ) && count( $check_query->results ) > $per_page ) {
				$current_page_last_id = isset( $check_query->results[ $per_page - 1 ]->ID )
					? (int) $check_query->results[ $per_page - 1 ]->ID
					: null;
			}
		} else {
			$has_more = $total > $per_page;

			if ( $has_more ) {
				$check_query   = $this->build_course_members_query( $per_page, $meta_args );
				$check_results = $check_query->results;
				if ( ! empty( $check_results ) ) {
					$last_member          = end( $check_results );
					$current_page_last_id = isset( $last_member->ID ) ? (int) $last_member->ID : null;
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
	 * Get course member user data by course_id and member_id.
	 *
	 * @param int $course_id Course ID.
	 * @param int $member_id Member (user) ID.
	 * @return array|WP_Error
	 */
	private function get_course_member_user_data( int $course_id, int $member_id ) {
		$user_query = $this->build_course_members_query( 1, array(
			'course_id' => $course_id,
			'member_id' => $member_id,
			'status'    => 'any',
		) );

		$query_results = $user_query->get_results();
		if ( empty( $query_results ) ) {
			return new \WP_Error(
				'rest_member_not_found',
				__( 'This user is not a member of this course.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		return $this->prepare_course_member_for_response( $query_results[0] );
	}

	/**
	 * Upsert a course member row (insert or update).
	 *
	 * @param int    $course_id Course ID.
	 * @param int    $user_id   User ID.
	 * @param string $role      Role: admin, instructor, student.
	 * @param string $status    Status: active, invited, pending, blocked.
	 * @return bool
	 */
	private function upsert_course_member( int $course_id, int $user_id, string $role = 'student', string $status = 'active' ): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'compro_course_members';

		$cache_key = compro_cache_key( 'Course_Members::upsert_course_member', array( $course_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE course_id = %d AND member_id = %d LIMIT 1",
					$table,
					$course_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing_id = $cached;

		if ( $existing_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$result = $wpdb->update(
				$table,
				array( 'role' => $role, 'status' => $status ),
				array( 'course_id' => $course_id, 'member_id' => $user_id ),
				array( '%s', '%s' ),
				array( '%d', '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
			return false !== $result;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$result = $wpdb->insert(
			$table,
			array(
				'course_id' => $course_id,
				'member_id' => $user_id,
				'status'    => $status,
				'role'      => $role,
			),
			array( '%d', '%d', '%s', '%s' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		return false !== $result;
	}

	/**
	 * Execute a status change on a course member (block, accept_request).
	 *
	 * @param string          $status  Action: blocked, accept_request.
	 * @param WP_REST_Request $request Request with course_id, member_id.
	 * @return bool|WP_Error
	 */
	private function execute_course_member_action( string $status, $request ) {
		$course_id = (int) $request['course_id'];
		$member_id = (int) $request['member_id'];

		if ( 'blocked' === $status && $member_id === get_current_user_id() ) {
			return new \WP_Error( 'rest_cannot_block_self', __( 'You cannot block yourself.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		$db_status = 'accept_request' === $status ? 'active' : $status;

		if ( ! in_array( $db_status, array( 'blocked', 'active' ), true ) ) {
			return new \WP_Error( 'rest_invalid_status', __( 'Invalid status.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		if ( 'active' === $db_status ) {
			/**
			 * Allow add-ons to block a member being made active by a manager, the
			 * way `compro_pre_enroll_self` blocks a member joining on their own
			 * (e.g. TrueCommunity Plus enforces the course's seat limit here).
			 *
			 * @param null|\WP_Error $error     Null to allow; WP_Error to block.
			 * @param int            $course_id Course post ID.
			 * @param int            $member_id User being activated.
			 */
			$pre_activate = apply_filters( 'compro_pre_activate_member', null, $course_id, $member_id );
			if ( is_wp_error( $pre_activate ) ) {
				return $pre_activate;
			}
		}

		global $wpdb;
		$table  = $wpdb->prefix . 'compro_course_members';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$result = $wpdb->update(
			$table,
			array( 'status' => $db_status ),
			array( 'course_id' => $course_id, 'member_id' => $member_id ),
			array( '%s' ),
			array( '%d', '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( false !== $result && 'accept_request' === $status ) {
			$this->maybe_notify_course_join_accepted( $course_id, $member_id, get_current_user_id() );
		}

		return false !== $result;
	}

	/**
	 * Execute a role change on an active course member.
	 *
	 * @param string          $role    New role: admin, instructor, student.
	 * @param WP_REST_Request $request Request with course_id, member_id.
	 * @return WP_REST_Response|WP_Error
	 */
	private function execute_course_role_update( string $role, $request ) {
		$course_id = (int) $request['course_id'];
		$member_id = (int) $request['member_id'];
		$current   = get_current_user_id();

		if ( $member_id === $current ) {
			return new \WP_Error(
				'rest_cannot_change_own_role',
				__( 'You cannot change your own role.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		$post = get_post( $course_id );
		if ( $post && (int) $post->post_author === $member_id ) {
			return new \WP_Error(
				'rest_cannot_change_creator_role',
				__( 'The course creator\'s role cannot be changed.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		global $wpdb;
		$table    = $wpdb->prefix . 'compro_course_members';
		$cache_key = compro_cache_key( 'Course_Members::execute_course_role_update', array( $course_id, $member_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE course_id = %d AND member_id = %d AND status = 'active' LIMIT 1",
					$table,
					$course_id,
					$member_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing = $cached;

		if ( ! $existing ) {
			return new \WP_Error(
				'rest_member_not_found',
				__( 'Active member not found in this course.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$result = $wpdb->update(
			$table,
			array( 'role' => $role ),
			array( 'course_id' => $course_id, 'member_id' => $member_id ),
			array( '%s' ),
			array( '%d', '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( false === $result ) {
			return new \WP_Error(
				'rest_role_update_failed',
				__( 'Failed to update member role.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		$this->maybe_notify_course_role_change( $course_id, $member_id, $current, $role );

		$member_data = $this->get_course_member_user_data( $course_id, $member_id );
		return rest_ensure_response( array(
			'id'   => $member_id,
			'item' => is_wp_error( $member_data ) ? null : $member_data,
		) );
	}

	/**
	 * GET /courses/{course_id}/members – paginated course members list.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_course_members( $request ) {
		$course_id    = (int) $request['course_id'];
		$per_page     = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : 20;
		$last_item_id = isset( $request['last_item_id'] ) ? absint( $request['last_item_id'] ) : 0;
		$search       = isset( $request['search'] ) ? sanitize_text_field( $request['search'] ) : '';
		$status       = isset( $request['status'] ) ? sanitize_text_field( $request['status'] ) : 'active';
		$role         = isset( $request['role'] ) && ! empty( $request['role'] ) ? sanitize_text_field( $request['role'] ) : '';
		$user_id      = get_current_user_id();

		$query_args = array(
			'course_id'    => $course_id,
			'status'       => $status,
			'search'       => $search,
			'role'         => $role,
			'last_item_id' => $last_item_id,
		);

		$user_query    = $this->build_course_members_query( $per_page, $query_args );
		$query_results = (array) $user_query->get_results();

		$formatted_users = array();
		foreach ( $query_results as $user ) {
			$formatted_users[] = $this->prepare_course_member_for_response( $user );
		}

		if ( empty( $formatted_users ) ) {
			$meta = array(
				'total_items' => $this->get_course_members_total( $query_args ),
				'has_more'    => false,
			);
		} else {
			$meta_data = $this->get_course_members_metadata( $last_item_id, $per_page, $query_args );

			$meta = array(
				'total_items' => isset( $meta_data['total_items'] ) ? $meta_data['total_items'] : 0,
				'has_more'    => isset( $meta_data['has_more'] ) ? $meta_data['has_more'] : false,
			);
			if ( isset( $meta_data['last_item_id'] ) && ! empty( $meta_data['last_item_id'] ) && $meta['has_more'] ) {
				$meta['last_item_id'] = $meta_data['last_item_id'];
			}
		}

		$meta['totalusers']                 = $meta['total_items'];
		$meta['current_user_can_manage']    = current_user_can( 'manage_options' ) || $this->is_user_course_admin( $course_id, $user_id );
		$meta['current_user_is_instructor'] = ! $meta['current_user_can_manage'] && $this->is_user_course_instructor( $course_id, $user_id );

		if ( 0 === $last_item_id && 'active' === $status ) {
			$meta['role_counts'] = array(
				'admin'      => $this->get_course_members_total( array( 'course_id' => $course_id, 'status' => 'active', 'role' => 'admin' ) ),
				'instructor' => $this->get_course_members_total( array( 'course_id' => $course_id, 'status' => 'active', 'role' => 'instructor' ) ),
				'student'    => $this->get_course_members_total( array( 'course_id' => $course_id, 'status' => 'active', 'role' => 'student' ) ),
			);
		}

		$total = $meta['total_items'];

		$response = rest_ensure_response( array(
			'items' => $formatted_users,
			'meta'  => $meta,
		) );
		$response->header( 'X-WP-Total', $total );
		$response->header( 'X-WP-TotalPages', $per_page > 0 ? (int) ceil( $total / $per_page ) : 1 );

		return $response;
	}

	/**
	 * PATCH /courses/{course_id}/members/{member_id} – update role or status.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_course_member( $request ) {
		$status    = isset( $request['status'] ) ? sanitize_text_field( $request['status'] ) : '';
		$role      = isset( $request['role'] ) ? sanitize_text_field( $request['role'] ) : '';
		$member_id = isset( $request['member_id'] ) ? absint( $request['member_id'] ) : 0;
		$course_id = isset( $request['course_id'] ) ? absint( $request['course_id'] ) : 0;

		if ( $role && ! $status ) {
			// Guard the write even if the request never passed the route's enum.
			if ( ! in_array( $role, array( 'admin', 'instructor', 'student' ), true ) ) {
				return new \WP_Error(
					'rest_invalid_role',
					__( 'Provide a valid role (admin, instructor, student).', 'truecommunity' ),
					array( 'status' => 400 )
				);
			}
			return $this->execute_course_role_update( $role, $request );
		}

		$allowed_actions = array( 'blocked', 'accept_request' );
		if ( ! in_array( $status, $allowed_actions, true ) ) {
			return new \WP_Error(
				'rest_invalid_params',
				__( 'Provide a valid status (blocked, accept_request) or a role (admin, instructor, student).', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$result = $this->execute_course_member_action( $status, $request );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$member_data = $this->get_course_member_user_data( $course_id, $member_id );
		if ( ! is_wp_error( $member_data ) ) {
			return rest_ensure_response( array(
				'id'   => $member_id,
				'item' => $member_data,
			) );
		}

		return rest_ensure_response( array( 'id' => 0, 'item' => null ) );
	}

	/**
	 * DELETE /courses/{course_id}/members/{member_id} – remove or leave course.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_course_member( $request ) {
		$course_id = (int) $request['course_id'];
		$member_id = (int) $request['member_id'];

		global $wpdb;
		$table   = $wpdb->prefix . 'compro_course_members';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$deleted = $wpdb->delete(
			$table,
			array( 'course_id' => $course_id, 'member_id' => $member_id ),
			array( '%d', '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( false === $deleted ) {
			return new \WP_Error(
				'rest_remove_failed',
				__( 'Could not remove member.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		// Nothing matched: report it instead of answering success for a non-member.
		if ( ! $deleted ) {
			return new \WP_Error(
				'rest_member_not_found',
				__( 'This user is not a member of this course.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		/**
		 * Fires when a member leaves a course or is removed from it, the
		 * counterpart of `compro_user_enrolled`.
		 *
		 * @param int $course_id Course the membership was on.
		 * @param int $member_id Member who is no longer enrolled.
		 */
		do_action( 'compro_user_unenrolled', $course_id, $member_id );

		$total = $this->get_course_members_total( array(
			'course_id' => $course_id,
			'status'    => 'active',
		) );

		return rest_ensure_response( array(
			'id'          => $member_id,
			'total_items' => $total,
		) );
	}

	/**
	 * GET /courses/{course_id}/invite-users-search – search users to invite.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function course_invite_users_search( $request ) {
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

		global $wpdb;
		$members_table = $wpdb->prefix . 'compro_course_members';
		$cache_key = compro_cache_key( 'Course_Members::course_invite_users_search', array( $course_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT member_id FROM %i WHERE course_id = %d",
					$members_table,
					$course_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$exclude_ids = $cached;
		$member_ids = array_flip( array_map( 'absint', (array) $exclude_ids ) );
		$per_page   = max( 1, $per_page );
		$batch_size = min( $per_page + count( $member_ids ), 500 );

		// Members are skipped in PHP; a NOT IN over every member does not scale.
		$query_args = array(
			'number'      => $batch_size,
			'offset'      => 0,
			'orderby'     => array(
				'display_name' => 'ASC',
				'ID'           => 'ASC',
			),
			'count_total' => false,
		);

		if ( ! empty( $search ) ) {
			$query_args['search']         = '*' . $search . '*';
			$query_args['search_columns'] = compro_user_search_columns();
		}

		$items = array();
		do {
			$users = ( new \WP_User_Query( $query_args ) )->get_results();

			foreach ( $users as $user ) {
				if ( isset( $member_ids[ (int) $user->ID ] ) ) {
					continue;
				}

				$items[] = array(
					'id'           => (int) $user->ID,
					'value'        => (int) $user->ID,
					'label'        => $user->display_name ?: $user->user_login,
					'display_name' => $user->display_name,
					'user_email'   => compro_current_user_can_see_email( (int) $user->ID ) ? $user->user_email : '',
				);

				if ( count( $items ) >= $per_page ) {
					break 2;
				}
			}

			$query_args['offset'] += $batch_size;
		} while ( count( $users ) === $batch_size );

		return rest_ensure_response( array( 'items' => $items ) );
	}

	/**
	 * POST /courses/{course_id}/invite – send course invitation to a user.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send_course_invite( $request ) {
		$course_id = (int) $request['course_id'];
		$user_ids  = array_map( 'absint', (array) $request['user_ids'] );
		$role      = isset( $request['role'] ) ? sanitize_text_field( $request['role'] ) : 'student';

		if ( ! in_array( $role, array( 'admin', 'instructor', 'student' ), true ) ) {
			$role = 'student';
		}

		if ( empty( $user_ids ) ) {
			return new \WP_Error(
				'rest_no_users',
				__( 'No users specified.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$post = get_post( $course_id );
		if ( ! $post || 'compro-courses' !== $post->post_type ) {
			return new \WP_Error(
				'rest_course_not_found',
				__( 'Course not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		global $wpdb;
		$members_table = $wpdb->prefix . 'compro_course_members';

		$invited     = array();
		$skipped     = array();
		$failed      = array();
		$blocked     = array();
		$block_error = null;

		foreach ( $user_ids as $user_id ) {
			$invited_user = get_userdata( $user_id );
			if ( ! $invited_user || ! compro_is_site_member( $user_id ) ) {
				$skipped[] = $user_id;
				continue;
			}

			$cache_key = compro_cache_key( 'Course_Members::send_course_invite', array( $course_id, $user_id ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM %i WHERE course_id = %d AND member_id = %d LIMIT 1",
						$members_table,
						$course_id,
						$user_id
					)
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$exists = $cached;

			if ( $exists ) {
				$skipped[] = $user_id;
				continue;
			}

			/**
			 * Allow add-ons to block a user being added to a course by a manager,
			 * before the member row is written (e.g. TrueCommunity Plus refuses
			 * once the course's seat limit is reached).
			 *
			 * @param null|\WP_Error $error     Null to allow; WP_Error to block.
			 * @param int             $course_id Course post ID.
			 * @param int             $user_id   User being added.
			 * @param string          $role      Course role they would get.
			 * @param string          $status    Member status being written.
			 */
			$pre_add = apply_filters( 'compro_pre_add_member', null, $course_id, $user_id, $role, 'invited' );
			if ( is_wp_error( $pre_add ) ) {
				$blocked[]      = $user_id;
				$block_error    = $block_error ? $block_error : $pre_add;
				continue;
			}

			$added = $this->upsert_course_member( $course_id, $user_id, $role, 'invited' );
			if ( ! $added ) {
				$failed[] = $user_id;
				continue;
			}

			$this->send_course_invitation_email( $course_id, $user_id, $post, $role );
			$this->maybe_notify_course_invite( $course_id, $user_id, get_current_user_id() );
			$invited[] = $user_id;
		}

		// Nobody could be invited and something refused them: report that reason
		// rather than a generic failure, so the manager knows what to change.
		if ( empty( $invited ) && $block_error ) {
			return $block_error;
		}

		if ( empty( $invited ) && ! empty( $failed ) ) {
			return new \WP_Error(
				'rest_invite_failed',
				__( 'Could not send invitations.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		return rest_ensure_response( array(
			'success' => true,
			'message' => __( 'Invitation sent successfully.', 'truecommunity' ),
			'invited' => $invited,
			'skipped' => $skipped,
			'failed'  => $failed,
			'blocked' => $blocked,
		) );
	}

	/**
	 * Send invitation email for a course.
	 *
	 * @param int      $course_id Course (post) ID.
	 * @param int      $user_id   Invited user ID.
	 * @param \WP_Post $post      Course post object.
	 * @param string   $role      Role assigned.
	 * @return void
	 */
	private function send_course_invitation_email( int $course_id, int $user_id, $post, string $role ): void {
		// Respect the "course invite emails" toggle on the Mail settings page.
		if ( ! \Compro\Classes\Settings\Mail::is_enabled( 'course_invite_mail' ) ) {
			return;
		}

		$user         = get_userdata( $user_id );
		$course_title = compro_plain_title( $post );
		$course_link  = get_permalink( $post );
		$inviter_id   = get_current_user_id();
		$inviter      = $inviter_id ? get_userdata( $inviter_id ) : null;
		$inviter_name = $inviter ? $inviter->display_name : __( 'A course admin', 'truecommunity' );

		$subject = sprintf(
			/* translators: 1: site name, 2: course title */
			__( '[%1$s] You have been invited to join the course: %2$s', 'truecommunity' ),
			get_bloginfo( 'name' ),
			$course_title
		);

		// Branded HTML body, so the Mail settings (logo, accent colour, footer) apply here too.
		$composer = new \Compro\Classes\Email_Composer();
		$message  = $composer
			->set_preheader( $subject )
			->add_heading(
				sprintf(
					/* translators: %s: recipient display name */
					esc_html__( 'Hi %s,', 'truecommunity' ),
					esc_html( $user ? $user->display_name : '' )
				)
			)
			->add_paragraph(
				sprintf(
					/* translators: 1: inviter name, 2: course title */
					esc_html__( 'You have been invited by %1$s to join the course "%2$s".', 'truecommunity' ),
					esc_html( $inviter_name ),
					esc_html( $course_title )
				)
			)
			->add_button( __( 'View Course', 'truecommunity' ), $course_link )
			->render();

		// Queue for delivery after the response is sent so a slow SMTP call never
		// delays the invite request.
		\Compro\Classes\Deferred_Mailer::queue( $user->user_email, $subject, $message, \Compro\Classes\Email::build_headers() );
	}

	/**
	 * Get all active admin user IDs for a course.
	 *
	 * @param int $course_id Course (post) ID.
	 * @return array List of admin user IDs.
	 */
	private function get_course_admin_ids( int $course_id ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'compro_course_members';
		$cache_key = compro_cache_key( 'Course_Members::get_course_admin_ids', array( $course_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT member_id FROM %i WHERE course_id = %d AND role = 'admin' AND status = 'active'",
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
	 * Delete a user's course membership rows when the user is deleted.
	 * Without this, stale rows keep counting toward member totals.
	 *
	 * @param int      $user_id  ID of the user being deleted.
	 * @param int|null $reassign ID of the user to reassign content to (unused here).
	 * @return void
	 */
	public function delete_user_course_data( $user_id, $reassign = null ): void {
		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete( $wpdb->prefix . 'compro_course_members', array( 'member_id' => $user_id ), array( '%d' ) );
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}
}
