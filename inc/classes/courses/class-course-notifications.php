<?php
/**
 * Course notifications trait: in-app notifications for course membership events.
 *
 * Composed into the {@see \Compro\Classes\Courses} class via `use`.
 *
 * @package Compro
 */

namespace Compro\Classes\Courses;

use Compro\Classes\Notifications;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Trait Course_Notifications.
 */
trait Course_Notifications {

	/**
	 * Notify a user that they have been invited to join a course.
	 *
	 * @param int $course_id  ID of the course.
	 * @param int $user_id    ID of the invited user (recipient).
	 * @param int $inviter_id ID of the user who sent the invitation.
	 */
	private function maybe_notify_course_invite( int $course_id, int $user_id, int $inviter_id ): void {
		if ( ! $user_id || ! $inviter_id || $inviter_id === $user_id ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $inviter_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $inviter_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$course_name        = compro_plain_title( $course_id );
		$course_slug        = get_post_field( 'post_name', $course_id );
		$course_url         = $community_base_url . '/courses/' . $course_slug;

		Notifications::add( array(
			'recipient_user_id' => $user_id,
			'actor_user_id'     => $inviter_id,
			'type'              => 'course_invite',
			'entity_type'       => 'course',
			'entity_id'         => $course_id,
			/* translators: {{actor}} and {{entity}} are link tokens replaced at render time */
			'title'             => __( '{{actor}} invited you to join the course {{entity}}', 'truecommunity' ),
			'meta_data'         => array(
				'actor'  => array( 'label' => $actor_name, 'url' => $actor_url ),
				'entity' => array( 'label' => $course_name ?: __( 'a course', 'truecommunity' ), 'url' => $course_url ),
			),
		) );
	}

	/**
	 * Notify a course admin that a user has requested to join the course.
	 *
	 * @param int $course_id ID of the course.
	 * @param int $admin_id  ID of the course admin (recipient).
	 * @param int $user_id   ID of the user who requested to join.
	 */
	private function maybe_notify_course_join_request( int $course_id, int $admin_id, int $user_id ): void {
		if ( ! $admin_id || ! $user_id || $admin_id === $user_id ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $user_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $user_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$course_name        = compro_plain_title( $course_id );
		$course_slug        = get_post_field( 'post_name', $course_id );
		$course_url         = $community_base_url . '/courses/' . $course_slug;

		Notifications::add( array(
			'recipient_user_id' => $admin_id,
			'actor_user_id'     => $user_id,
			'type'              => 'course_join_request',
			'entity_type'       => 'course',
			'entity_id'         => $course_id,
			/* translators: {{actor}} and {{entity}} are link tokens replaced at render time */
			'title'             => __( '{{actor}} requested to join your course {{entity}}', 'truecommunity' ),
			'meta_data'         => array(
				'actor'  => array( 'label' => $actor_name, 'url' => $actor_url ),
				'entity' => array( 'label' => $course_name ?: __( 'a course', 'truecommunity' ), 'url' => $course_url ),
			),
		) );
	}

	/**
	 * Notify a member that their join request has been accepted.
	 *
	 * @param int $course_id ID of the course.
	 * @param int $member_id ID of the member whose request was accepted (recipient).
	 * @param int $actor_id  ID of the admin/instructor who accepted the request.
	 */
	private function maybe_notify_course_join_accepted( int $course_id, int $member_id, int $actor_id ): void {
		if ( ! $member_id || ! $actor_id || $member_id === $actor_id ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $actor_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $actor_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$course_name        = compro_plain_title( $course_id );
		$course_slug        = get_post_field( 'post_name', $course_id );
		$course_url         = $community_base_url . '/courses/' . $course_slug;

		Notifications::add( array(
			'recipient_user_id' => $member_id,
			'actor_user_id'     => $actor_id,
			'type'              => 'course_join_accepted',
			'entity_type'       => 'course',
			'entity_id'         => $course_id,
			/* translators: {{entity}} is a link token replaced at render time */
			'title'             => __( 'Your request to join {{entity}} has been accepted', 'truecommunity' ),
			'meta_data'         => array(
				'actor'  => array( 'label' => $actor_name, 'url' => $actor_url ),
				'entity' => array( 'label' => $course_name ?: __( 'the course', 'truecommunity' ), 'url' => $course_url ),
			),
		) );
	}

	/**
	 * Notify a member that their role in the course has been changed.
	 *
	 * @param int    $course_id ID of the course.
	 * @param int    $member_id ID of the member whose role changed (recipient).
	 * @param int    $actor_id  ID of the admin/instructor who changed the role.
	 * @param string $new_role  The new role assigned: 'admin', 'instructor', or 'student'.
	 */
	private function maybe_notify_course_role_change( int $course_id, int $member_id, int $actor_id, string $new_role ): void {
		if ( ! $member_id || ! $actor_id || $member_id === $actor_id ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $actor_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $actor_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$course_name        = compro_plain_title( $course_id );
		$course_slug        = get_post_field( 'post_name', $course_id );
		$course_url         = $community_base_url . '/courses/' . $course_slug;

		switch ( $new_role ) {
			case 'admin':
				/* translators: {{actor}} and {{entity}} are link tokens replaced at render time */
				$title = __( '{{actor}} made you an admin of {{entity}}', 'truecommunity' );
				break;
			case 'instructor':
				/* translators: {{actor}} and {{entity}} are link tokens replaced at render time */
				$title = __( '{{actor}} made you an instructor of {{entity}}', 'truecommunity' );
				break;
			default:
				/* translators: {{actor}} and {{entity}} are link tokens replaced at render time */
				$title = __( '{{actor}} changed your role to student in {{entity}}', 'truecommunity' );
				break;
		}

		Notifications::add( array(
			'recipient_user_id' => $member_id,
			'actor_user_id'     => $actor_id,
			'type'              => 'course_role_change',
			'entity_type'       => 'course',
			'entity_id'         => $course_id,
			'title'             => $title,
			'meta_data'         => array(
				'actor'    => array( 'label' => $actor_name, 'url' => $actor_url ),
				'entity'   => array( 'label' => $course_name ?: __( 'the course', 'truecommunity' ), 'url' => $course_url ),
				'new_role' => $new_role,
			),
		) );
	}

	/**
	 * Notify a course admin that a user has joined the course (open self-join).
	 *
	 * @param int $course_id ID of the course.
	 * @param int $admin_id  ID of the course admin (recipient).
	 * @param int $user_id   ID of the user who joined.
	 */
	private function maybe_notify_course_join( int $course_id, int $admin_id, int $user_id ): void {
		if ( ! $admin_id || ! $user_id || $admin_id === $user_id ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$actor_name         = get_the_author_meta( 'display_name', $user_id );
		$actor_username     = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $user_id );
		$actor_url          = $community_base_url . '/u/' . $actor_username;
		$course_name        = compro_plain_title( $course_id );
		$course_slug        = get_post_field( 'post_name', $course_id );
		$course_url         = $community_base_url . '/courses/' . $course_slug;

		Notifications::add( array(
			'recipient_user_id' => $admin_id,
			'actor_user_id'     => $user_id,
			'type'              => 'course_join',
			'entity_type'       => 'course',
			'entity_id'         => $course_id,
			/* translators: {{actor}} and {{entity}} are link tokens replaced at render time */
			'title'             => __( '{{actor}} joined your course {{entity}}', 'truecommunity' ),
			'meta_data'         => array(
				'actor'  => array( 'label' => $actor_name, 'url' => $actor_url ),
				'entity' => array( 'label' => $course_name ?: __( 'a course', 'truecommunity' ), 'url' => $course_url ),
			),
		) );
	}

	/**
	 * Notify a user that they have been directly enrolled into a course by someone else.
	 *
	 * @param int $course_id ID of the course.
	 * @param int $member_id ID of the enrolled user (recipient).
	 * @param int $actor_id  ID of the admin/creator who enrolled them, or 0 for system auto-enroll.
	 */
	private function maybe_notify_course_enrolled( int $course_id, int $member_id, int $actor_id = 0 ): void {
		if ( ! $member_id ) {
			return;
		}

		$community_base_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG;
		$course_name        = compro_plain_title( $course_id );
		$course_slug        = get_post_field( 'post_name', $course_id );
		$course_url         = $community_base_url . '/courses/' . $course_slug;

		// When a real user (admin/instructor) performed the enrollment, show who did it
		// with a link to their profile. For system auto-enroll ($actor_id = 0) keep the
		// generic message with no actor.
		if ( $actor_id > 0 ) {
			$actor_name     = get_the_author_meta( 'display_name', $actor_id );
			$actor_username = \Compro\Classes\User_Profile::get_instance()->user_id_to_username( $actor_id );
			$actor_url      = $community_base_url . '/u/' . $actor_username;

			Notifications::add( array(
				'recipient_user_id' => $member_id,
				'actor_user_id'     => $actor_id,
				'type'              => 'course_enrolled',
				'entity_type'       => 'course',
				'entity_id'         => $course_id,
				/* translators: {{actor}} and {{entity}} are link tokens replaced at render time */
				'title'             => __( '{{actor}} enrolled you in the course {{entity}}', 'truecommunity' ),
				'meta_data'         => array(
					'actor'  => array( 'label' => $actor_name, 'url' => $actor_url ),
					'entity' => array( 'label' => $course_name ?: __( 'a course', 'truecommunity' ), 'url' => $course_url ),
				),
			) );
			return;
		}

		Notifications::add( array(
			'recipient_user_id' => $member_id,
			'actor_user_id'     => $actor_id,
			'type'              => 'course_enrolled',
			'entity_type'       => 'course',
			'entity_id'         => $course_id,
			/* translators: {{entity}} is a link token replaced at render time */
			'title'             => __( 'You have been enrolled in the course {{entity}}', 'truecommunity' ),
			'meta_data'         => array(
				'entity' => array( 'label' => $course_name ?: __( 'a course', 'truecommunity' ), 'url' => $course_url ),
			),
		) );
	}

	/**
	 * Notify course admins after a user self-enrolls: a join request for pending status,
	 * or a join notice for an active open-course join.
	 *
	 * @param int    $course_id       ID of the course.
	 * @param int    $user_id         ID of the user who self-enrolled.
	 * @param string $status          Resulting membership status: 'pending' or 'active'.
	 * @param string $enrollment_type Course enrollment type: 'open', 'private', or 'locked'.
	 */
	private function maybe_notify_course_self_enroll( int $course_id, int $user_id, string $status, string $enrollment_type ): void {
		if ( 'pending' === $status ) {
			foreach ( $this->get_course_admin_ids( $course_id ) as $admin_id ) {
				$this->maybe_notify_course_join_request( $course_id, $admin_id, $user_id );
			}
		} elseif ( 'active' === $status && 'open' === $enrollment_type ) {
			foreach ( $this->get_course_admin_ids( $course_id ) as $admin_id ) {
				$this->maybe_notify_course_join( $course_id, $admin_id, $user_id );
			}
		}
	}
}
