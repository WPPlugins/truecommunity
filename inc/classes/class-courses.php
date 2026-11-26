<?php
/**
 * Courses handler.
 *
 * Handles course create REST API and meta data in compro_course_enrollment,
 * compro_course_members, compro_course_groups, compro_course_lessons.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use WP_REST_Controller;
use WP_REST_Server;
use WP_REST_Request;
use Compro\Classes\Courses\Course_Members;
use Compro\Classes\Courses\Course_Content;
use Compro\Classes\Courses\Course_Enrollment;
use Compro\Classes\Courses\Course_Notifications;
use Compro\Classes\Courses\Course_Activity;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Courses.
 */
class Courses extends WP_REST_Controller {

	use Singleton;
	use Course_Members;
	use Course_Content;
	use Course_Enrollment;
	use Course_Notifications;

	/**
	 * Course meta holding how a member moves through the course.
	 *
	 * @var string
	 */
	const PROGRESSION_META = 'compro_course_progression';

	/**
	 * Linear: every step unlocks the next one, in order.
	 *
	 * @var string
	 */
	const PROGRESSION_LINEAR = 'linear';

	/**
	 * Free form: nothing is locked, a member picks any step at any time.
	 *
	 * @var string
	 */
	const PROGRESSION_FREE_FORM = 'free_form';

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	protected $namespace = \COMPRO_REST_NAMESPACE;

	/**
	 * REST base.
	 *
	 * @var string
	 */
	protected $rest_base = 'courses';

	/**
	 * Valid enrollment type values.
	 *
	 * @var array
	 */
	private static $valid_enrollment_type_values = array( 'open', 'private', 'locked' );

	/**
	 * Initialize class and setup hooks.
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
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		// Auto-enroll a user into linked courses when they become an active group member.
		add_action( 'compro_group_member_added', array( $this, 'auto_enroll_group_member_into_courses' ), 10, 3 );
		// Leaving, removal or block from a linked group takes back the group-given seat (LearnDash parity).
		add_action( 'compro_group_member_added', array( $this, 'revoke_group_course_access' ), 10, 3 );
		add_action( 'compro_group_member_removed', array( $this, 'revoke_group_course_access' ), 10, 2 );
		add_action( 'compro_user_unenrolled', array( $this, 'forget_group_course_source' ), 10, 2 );
		add_action( 'delete_user', array( $this, 'delete_user_course_data' ), 10, 2 );
		add_action( 'before_delete_post', array( $this, 'delete_course_data' ) );
		// Passing a lesson's quiz finishes the lesson (LearnDash order).
		add_action( 'compro_quiz_submitted', array( $this, 'complete_lessons_after_quiz' ), 10, 3 );
	}

	/**
	 * Register REST routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => $this->get_create_item_args(),
				),
			)
		);

		// Lessons of one section: the Lessons tab reads and writes this list
		// through a per-section store, so list / create / update / delete all
		// hang off the same course-scoped path.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<course_id>\d+)/sections/(?P<section_id>\d+)/lessons',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_section_lessons' ),
					'permission_callback' => array( $this, 'course_outline_permissions_check' ),
					'args'                => array(
						'course_id'    => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'section_id'   => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'per_page'     => array(
							'type'    => 'integer',
							'default' => -1,
						),
						'last_item_id' => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_section_lesson' ),
					'permission_callback' => array( $this, 'create_lesson_permissions_check' ),
					'args'                => array(
						'course_id'   => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'section_id'  => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'lessonTitle' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<course_id>\d+)/sections/(?P<section_id>\d+)/lessons/(?P<lesson_id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_lesson' ),
					'permission_callback' => array( $this, 'modify_lesson_permissions_check' ),
					'args'                => array(
						'lesson_id'   => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'lessonTitle' => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'title'       => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_lesson' ),
					'permission_callback' => array( $this, 'modify_lesson_permissions_check' ),
					'args'                => array(
						'course_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'lesson_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/sections/(?P<section_id>\d+)/lessons',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_lesson' ),
				'permission_callback' => array( $this, 'create_lesson_permissions_check' ),
				'args'                => array(
					'section_id'  => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'lessonTitle' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<course_id>\d+)/sections',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_course_sections' ),
					'permission_callback' => array( $this, 'course_outline_permissions_check' ),
					'args'                => array(
						'course_id'    => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'with_lessons' => array(
							'type'    => 'boolean',
							'default' => true,
						),
						'per_page'     => array(
							'type'    => 'integer',
							'default' => -1,
						),
						'last_item_id' => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						// Stretches the first page to the section holding this lesson.
						'focus_lesson_id' => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_section' ),
					'permission_callback' => array( $this, 'create_section_permissions_check' ),
					'args'                => array(
						'course_id'    => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'sectionTitle' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		// Search a course's sections, lessons and add-on content types.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<course_id>\d+)/content-search',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'search_course_content' ),
				'permission_callback' => array( $this, 'course_content_search_permissions_check' ),
				'args'                => array(
					'course_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'search'    => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'types'     => array(
						'type'              => 'string',
						'default'           => 'sections,lessons',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'fields'    => array(
						'type'              => 'string',
						'default'           => 'title',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		// Update / delete a single section.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<course_id>\d+)/sections/(?P<section_id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_section' ),
					'permission_callback' => array( $this, 'modify_section_permissions_check' ),
					'args'                => array(
						'section_id'   => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'sectionTitle' => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'title'        => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_section' ),
					'permission_callback' => array( $this, 'modify_section_permissions_check' ),
					'args'                => array(
						'section_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// Sort sections for a course.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<course_id>\d+)/sections/sort',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'sort_sections' ),
				'permission_callback' => array( $this, 'create_section_permissions_check' ),
				'args'                => array(
					'course_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'order'     => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array( 'type' => 'integer' ),
					),
				),
			)
		);

		// Sort lessons across all sections of a course.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<course_id>\d+)/lessons/sort',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'sort_lessons' ),
				'permission_callback' => array( $this, 'create_section_permissions_check' ),
				'args'                => array(
					'course_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'sections'  => array(
						'type'     => 'array',
						'required' => true,
					),
				),
			)
		);

		// Get a single lesson by ID.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/lessons/(?P<lesson_id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_lesson' ),
				'permission_callback' => array( $this, 'get_lesson_permissions_check' ),
				'args'                => array(
					'lesson_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		// Update / delete a single lesson.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/sections/(?P<section_id>\d+)/lessons/(?P<lesson_id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_lesson' ),
					'permission_callback' => array( $this, 'modify_lesson_permissions_check' ),
					'args'                => array(
						'lesson_id'   => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'lessonTitle' => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'title'       => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_lesson' ),
					'permission_callback' => array( $this, 'modify_lesson_permissions_check' ),
					'args'                => array(
						'course_id' => array(
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
						'lesson_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// Course members list: GET /courses/{course_id}/members
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<course_id>[\d]+)/members',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_course_members' ),
					'permission_callback' => array( $this, 'course_member_permissions_check' ),
					'args'                => array(
						'course_id'    => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'per_page'     => array(
							'type'              => 'integer',
							'default'           => 20,
							'minimum'           => 1,
							'maximum'           => 100,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'absint',
						),
						'last_item_id' => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'search'       => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'status'       => array(
							'type'              => 'string',
							'enum'              => array( 'active', 'blocked', 'invited', 'pending', 'expired', 'any' ),
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'role'         => array(
							'type'              => 'string',
							'enum'              => array( '', 'admin', 'instructor', 'student' ),
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		// Single course member: PATCH /courses/{course_id}/members/{member_id} and DELETE.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<course_id>[\d]+)/members/(?P<member_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_course_member' ),
					'permission_callback' => array( $this, 'update_course_member_permissions_check' ),
					'args'                => array(
						'course_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'member_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'status'    => array(
							'type'              => 'string',
							'required'          => false,
							'enum'              => array( 'blocked', 'accept_request' ),
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'role'      => array(
							'type'              => 'string',
							'required'          => false,
							'enum'              => array( 'admin', 'instructor', 'student' ),
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_course_member' ),
					'permission_callback' => array( $this, 'delete_course_member_permissions_check' ),
					'args'                => array(
						'course_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'member_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// Search users for invite: GET /courses/{course_id}/invite-users-search
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<course_id>[\d]+)/invite-users-search',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'course_invite_users_search' ),
					'permission_callback' => array( $this, 'course_admin_or_instructor_permissions_check' ),
					'args'                => array(
						'course_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'search'    => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'per_page'  => array(
							'type'              => 'integer',
							'default'           => 20,
							'minimum'           => 1,
							'maximum'           => 50,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// Self-enroll: POST /courses/{course_id}/enroll
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<course_id>[\d]+)/enroll',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'enroll_self' ),
					'permission_callback' => array( $this, 'enroll_self_permissions_check' ),
					'args'                => array(
						'course_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// Search groups to link for auto-enroll: GET /courses/{course_id}/invite-groups-search
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<course_id>[\d]+)/invite-groups-search',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'course_invite_groups_search' ),
					'permission_callback' => array( $this, 'course_admin_or_instructor_permissions_check' ),
					'args'                => array(
						'course_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'search'    => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'per_page'  => array(
							'type'              => 'integer',
							'default'           => 20,
							'minimum'           => 1,
							'maximum'           => 50,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// Enroll all members of selected groups: POST /courses/{course_id}/enroll-groups
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<course_id>[\d]+)/enroll-groups',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'enroll_course_groups' ),
					'permission_callback' => array( $this, 'enroll_course_groups_permissions_check' ),
					'args'                => array(
						'course_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'group_ids' => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array(
								'type' => 'integer',
							),
						),
						'role'      => array(
							'type'              => 'string',
							'enum'              => array( 'admin', 'instructor', 'student' ),
							'default'           => 'student',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		// Update course cover image: PUT /courses/{course_id}/cover. Admin or instructor only.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<course_id>[\d]+)/cover',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_course_cover' ),
					'permission_callback' => array( $this, 'update_course_cover_permissions_check' ),
					'args'                => array(
						'course_id'      => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'cover_image_id' => array(
							'description'       => __( 'Attachment ID for the cover image. Send 0 to remove.', 'truecommunity' ),
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// Send course invitation: POST /courses/{course_id}/invite
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<course_id>[\d]+)/invite',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'send_course_invite' ),
					'permission_callback' => array( $this, 'course_invite_permissions_check' ),
					'args'                => array(
						'course_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'user_ids'  => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array(
								'type' => 'integer',
							),
						),
						'role'      => array(
							'type'              => 'string',
							'required'          => true,
							'enum'              => array( 'admin', 'instructor', 'student' ),
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		// GET /courses/{course_id} — single course for the mobile app.
		// Update a single course: POST/PUT/PATCH /courses/{course_id}
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<course_id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_single_course' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'course_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $this->get_update_item_args(),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
					'args'                => array(
						'course_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// Personal note for a lesson (private, stored per user in user meta).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/lessons/(?P<lesson_id>\d+)/note',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_lesson_note' ),
					'permission_callback' => array( $this, 'lesson_note_permissions_check' ),
					'args'                => array(
						'lesson_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'save_lesson_note' ),
					'permission_callback' => array( $this, 'lesson_note_permissions_check' ),
					'args'                => array(
						'lesson_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'content'   => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'wp_kses_post',
						),
					),
				),
			)
		);

		// Mark a lesson complete / incomplete for the current user.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/lessons/(?P<lesson_id>\d+)/complete',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'set_lesson_completion' ),
					'permission_callback' => array( $this, 'lesson_completion_permissions_check' ),
					'args'                => array(
						'lesson_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'completed' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * Arguments for create item request.
	 *
	 * @return array
	 */
	public function get_create_item_args(): array {
		return array(
			'courseTitle'       => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'shortDescription'   => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'courseDetails'      => array(
				'type'              => 'string',
				'sanitize_callback' => 'wp_kses_post',
			),
			'status'             => array(
				'type'              => 'string',
				'default'           => 'draft',
				'enum'              => array( 'draft', 'public', 'publish' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'enrollmentType'     => array(
				'type'              => 'string',
				'default'           => 'open',
				'enum'              => array( 'open', 'private', 'locked' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'accessType'         => array(
				'type'              => 'string',
				'default'           => 'instant',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'addUsersMode'       => array(
				'type'              => 'string',
				'default'           => 'group_users',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'selectedGroups'     => array(
				'type'    => 'array',
				'default' => array(),
			),
			'groupMemberRole'    => array(
				'type'              => 'string',
				'default'           => 'all',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'thumbnail'          => array(
				'type'    => 'integer',
				'default' => 0,
			),
			'courseSlug'         => array(
				'type'              => 'string',
				'default'           => '',
				// Not sanitize_title(): REST passes the request as its $fallback_title.
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}

	/**
	 * Get the query params for collections.
	 *
	 * @return array Collection parameters.
	 */
	public function get_collection_params() {
		$default_per_page = defined( 'COMPRO_COURSES_PER_PAGE' ) ? \COMPRO_COURSES_PER_PAGE : 20;
		return array(
			'page'         => array(
				'description'       => __( 'Current page of the collection.', 'truecommunity' ),
				'type'              => 'integer',
				'default'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'per_page'     => array(
				'description'       => __( 'Maximum number of items to be returned in result set.', 'truecommunity' ),
				'type'              => 'integer',
				'default'           => $default_per_page,
				'minimum'           => 1,
				'maximum'           => 100,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'last_item_id' => array(
				'description'       => __( 'Last post ID for cursor-based pagination.', 'truecommunity' ),
				'type'              => 'integer',
				'default'           => 0,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'author'       => array(
				'description'       => __( 'Filter by author (username).', 'truecommunity' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'search'       => array(
				'description'       => __( 'Search courses by title/content.', 'truecommunity' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'context'      => array(
				'description'       => __( 'Filter by current user context: all, created-courses, enrolled-courses.', 'truecommunity' ),
				'type'              => 'string',
				'enum'              => array( 'all', 'created-courses', 'enrolled-courses' ),
				'default'           => 'all',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'group_id'     => array(
				'description'       => __( 'Only courses linked to this group.', 'truecommunity' ),
				'type'              => 'integer',
				'default'           => 0,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'with_resume'  => array(
				'description'       => __( 'Attach the next unfinished lesson, topic or quiz for the current user.', 'truecommunity' ),
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
			'slug'         => array(
				'description'       => __( 'Get a single course by slug (post_name).', 'truecommunity' ),
				'type'              => 'string',
				// Not sanitize_title(): REST passes the request as its $fallback_title.
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * Check if a given request has access to get items.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has read access, WP_Error object otherwise.
	 */
	public function get_items_permissions_check( $request ) {
		$logged_in = compro_rest_logged_in_check();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		// A group's course list is for the group's members.
		if ( ! empty( $request['group_id'] ) && ! compro_has_user_group_access_permission( (int) $request['group_id'], get_current_user_id() ) ) {
			return new \WP_Error(
				'rest_group_blocked',
				__( 'You do not have access permission to this group.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		if ( empty( $request['slug'] ) ) {
			return $logged_in;
		}

		// A slug lookup is a single-course read: apply the same visibility as the course outline.
		$ids = get_posts(
			array(
				'post_type'      => 'compro-courses',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'name'           => sanitize_title( (string) $request['slug'] ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		if ( empty( $ids ) ) {
			return true;
		}

		$allowed = $this->current_user_can_view_course( (int) $ids[0] );
		if ( is_wp_error( $allowed ) && 'rest_course_blocked' !== $allowed->get_error_code() ) {
			// Hidden (draft or locked) courses read as not found, like the groups by-slug route.
			return new \WP_Error(
				'rest_course_not_found',
				__( 'Course not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		return $allowed;
	}

	/**
	 * Permission check for a course outline (sections, section lessons).
	 * Same visibility as the courses collection: drafts for managers, locked courses for members/invitees.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|\WP_Error
	 */
	public function course_outline_permissions_check( $request ) {
		$logged_in = compro_rest_logged_in_check();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}
		return $this->current_user_can_view_course( (int) $request['course_id'] );
	}

	/**
	 * Permission check for searching a course's content: course managers and active members only.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|\WP_Error
	 */
	public function course_content_search_permissions_check( $request ) {
		$logged_in = compro_rest_logged_in_check();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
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
		if ( $this->current_user_is_course_manager( $course_id ) || $this->is_active_course_member( $course_id, get_current_user_id() ) ) {
			return true;
		}
		return new \WP_Error(
			'rest_forbidden',
			__( 'Only course members can search this course.', 'truecommunity' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Whether the current user manages a course: site admin, creator, course admin or instructor.
	 *
	 * @param int $course_id Course post ID.
	 * @return bool
	 */
	protected function current_user_is_course_manager( int $course_id ): bool {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		if ( current_user_can( 'manage_options' ) || (int) get_post_field( 'post_author', $course_id ) === $user_id ) {
			return true;
		}
		return $this->is_user_course_admin( $course_id, $user_id ) || $this->is_user_course_instructor( $course_id, $user_id );
	}

	/**
	 * Whether the current user may see a course, mirroring build_query(): drafts, blocked and locked rules.
	 *
	 * @param int $course_id Course post ID.
	 * @return true|\WP_Error
	 */
	public function current_user_can_view_course( int $course_id ) {
		$post = get_post( $course_id );
		if ( ! $post || 'compro-courses' !== $post->post_type ) {
			return new \WP_Error(
				'rest_course_not_found',
				__( 'Course not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}
		if ( $this->current_user_is_course_manager( $course_id ) ) {
			return true;
		}
		if ( 'publish' !== $post->post_status ) {
			return new \WP_Error(
				'rest_course_not_found',
				__( 'Course not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}
		if ( $this->is_current_user_blocked_from_course( $course_id ) ) {
			return new \WP_Error(
				'rest_course_blocked',
				__( 'You have been blocked from this course.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}
		if ( 'locked' === $this->get_course_enrollment_type( $course_id ) ) {
			$row = $this->get_course_member_row( $course_id, get_current_user_id() );
			if ( ! $row || ! in_array( $row->status, array( 'active', 'invited' ), true ) ) {
				return new \WP_Error(
					'rest_forbidden',
					__( 'This course is only visible to its members.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
		}
		return true;
	}

	/**
	 * Get a course's enrollment type (open, private, locked).
	 *
	 * @param int $course_id Course post ID.
	 * @return string
	 */
	protected function get_course_enrollment_type( int $course_id ): string {
		global $wpdb;
		$cache_key = compro_cache_key( 'Courses::get_course_enrollment_type', array( $course_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT enrollment_type FROM %i WHERE course_id = %d LIMIT 1',
					$wpdb->prefix . 'compro_course_enrollment',
					$course_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return in_array( $cached, self::$valid_enrollment_type_values, true ) ? $cached : 'open';
	}

	/**
	 * Get a collection of courses.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	/**
	 * GET /courses/{course_id} — single course for the mobile app.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_single_course( $request ): \WP_REST_Response|\WP_Error {
		$course_id = (int) $request->get_param( 'course_id' );

		if ( get_current_user_id() && $this->is_current_user_blocked_from_course( $course_id ) ) {
			return new \WP_Error(
				'rest_course_blocked',
				__( 'You have been blocked from this course.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		$post = get_post( $course_id );

		if ( ! $post || 'compro-courses' !== $post->post_type || 'publish' !== $post->post_status ) {
			return new \WP_Error(
				'rest_course_not_found',
				__( 'Course not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$item = $this->prepare_course_for_response( $post );

		return rest_ensure_response( $item );
	}

	public function get_items( $request ) {
		$default_per_page = defined( 'COMPRO_COURSES_PER_PAGE' ) ? \COMPRO_COURSES_PER_PAGE : 20;
		$slug             = isset( $request['slug'] ) ? sanitize_title( $request['slug'] ) : '';
		$per_page         = ! empty( $slug ) ? 1 : ( isset( $request['per_page'] ) ? absint( $request['per_page'] ) : $default_per_page );
		$last_item_id     = isset( $request['last_item_id'] ) && ! empty( $request['last_item_id'] ) ? absint( $request['last_item_id'] ) : 0;
		$author           = isset( $request['author'] ) ? sanitize_text_field( $request['author'] ) : '';
		$context          = isset( $request['context'] ) ? sanitize_text_field( $request['context'] ) : 'all';
		$search           = isset( $request['search'] ) ? sanitize_text_field( $request['search'] ) : '';
		$with_resume      = ! empty( $request['with_resume'] );

		$query_args = array(
			'last_item_id' => $last_item_id,
			'author'       => $author,
		);

		if ( ! empty( $slug ) ) {
			$query_args['name'] = $slug;
		}

		if ( ! empty( $search ) ) {
			$query_args['s'] = $search;
		}

		if ( ! empty( $request['group_id'] ) ) {
			$group_course_ids        = Groups::get_instance()->get_group_course_ids( (int) $request['group_id'] );
			$query_args['post__in'] = $group_course_ids ? $group_course_ids : array( 0 );
		}

		if ( 'created-courses' === $context ) {
			$user = wp_get_current_user();
			if ( $user->ID ) {
				$query_args['author'] = $user->user_login;
			}
			$query_args['section'] = 'created-courses';
		} elseif ( 'enrolled-courses' === $context ) {
			$query_args['section'] = 'enrolled-courses';
		} else {
			$query_args['section'] = 'all';
		}

		$query = $this->build_query( $per_page, $query_args );

		$posts    = $query->posts;
		$has_more = count( $posts ) > $per_page;

		if ( $has_more ) {
			$posts = array_slice( $posts, 0, $per_page );
		}

		$current_user_id = get_current_user_id();
		$data = array();
		foreach ( $posts as $post ) {
			// For slug-based single fetch, return 403 if the user is blocked from this course.
			if ( ! empty( $slug ) && $current_user_id && $this->is_current_user_blocked_from_course( (int) $post->ID ) ) {
				return new \WP_Error(
					'rest_course_blocked',
					__( 'You have been blocked from this course.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
			$item = $this->prepare_course_for_response( $post );

			if ( $with_resume ) {
				$item['resume'] = $this->get_course_resume_target( (int) $post->ID, $item );
			}

			$data[] = $this->prepare_response_for_collection( $item );
		}

		if ( ! empty( $slug ) ) {
			// A slug lookup is a single-item fetch, so the collection metadata does not apply.
			$meta = array(
				'total'    => count( $data ),
				'has_more' => false,
			);
		} else {
			$meta_data = $this->get_metadata( $last_item_id, $per_page, $query_args );

			$meta = array(
				'total'    => isset( $meta_data['total_items'] ) ? $meta_data['total_items'] : 0,
				'has_more' => isset( $meta_data['has_more'] ) ? $meta_data['has_more'] : false,
			);
			if ( isset( $meta_data['last_item_id'] ) && ! empty( $meta_data['last_item_id'] ) && $meta['has_more'] ) {
				$meta['last_item_id'] = $meta_data['last_item_id'];
			}
		}

		$total = $meta['total'];

		$response_data = array(
			'items' => $data,
			'meta'  => $meta,
		);

		$response = rest_ensure_response( $response_data );
		$response->header( 'X-WP-Total', $total );
		$response->header( 'X-WP-TotalPages', (int) ceil( $total / $per_page ) );

		return $response;
	}

	/**
	 * Get total count of courses (respects author and post__in filter).
	 *
	 * @param array $args Optional. Arguments array with keys: 'author', 'post__in'.
	 * @return int Total count of courses.
	 */
	private function get_total( array $args = array() ): int {
		$query = $this->build_query( 1, $args );
		return (int) $query->found_posts;
	}

	/**
	 * Get metadata for courses (can be used without API request).
	 *
	 * @param int   $last_item_id Optional. Last post ID to calculate has_more.
	 * @param int   $per_page     Optional. Number of posts per page.
	 * @param array $args         Optional. Arguments array with keys: 'author', 'post__in'.
	 * @return array Array with 'total_items', 'has_more', 'last_item_id' on success.
	 */
	public function get_metadata( int $last_item_id = 0, int $per_page = 20, array $args = array() ): array {
		$author   = isset( $args['author'] ) ? $args['author'] : '';
		$post_in  = isset( $args['post__in'] ) && is_array( $args['post__in'] ) ? $args['post__in'] : null;
		$meta_args = array( 'author' => $author );

		if ( null !== $post_in ) {
			$meta_args['post__in'] = $post_in;
		}

		if ( ! empty( $args['s'] ) ) {
			$meta_args['s'] = $args['s'];
		}

		if ( ! empty( $args['section'] ) ) {
			$meta_args['section'] = $args['section'];
		}

		$total = $this->get_total( $meta_args );

		$has_more             = false;
		$current_page_last_id = null;

		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			$query_args   = array_merge( $meta_args, array( 'last_item_id' => $last_item_id ) );
			$check_query  = $this->build_query( $per_page + 1, $query_args );
			$has_more     = count( $check_query->posts ) > $per_page;

			if ( $has_more && ! empty( $check_query->posts ) && count( $check_query->posts ) > $per_page ) {
				$current_page_last_id = isset( $check_query->posts[ $per_page - 1 ]->ID )
					? (int) $check_query->posts[ $per_page - 1 ]->ID
					: null;
			}
		} else {
			$has_more = $total > $per_page;

			if ( $has_more ) {
				$check_query = $this->build_query( $per_page, $meta_args );
				if ( ! empty( $check_query->posts ) ) {
					$last_item           = end( $check_query->posts );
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
	 * Filter posts WHERE clause for cursor-based pagination (ID < last_item_id).
	 *
	 * @param string    $where The WHERE clause of the query.
	 * @param \WP_Query $query The query object.
	 * @return string Modified WHERE clause.
	 */
	public function filter_posts_by_last_id( $where, $query ) {
		if ( isset( $query->query_vars['last_item_id'] ) && $query->query_vars['last_item_id'] > 0 ) {
			global $wpdb;
			$where .= $wpdb->prepare( " AND {$wpdb->posts}.ID < %d", $query->query_vars['last_item_id'] );
		}
		remove_filter( 'posts_where', array( $this, 'filter_posts_by_last_id' ), 10 );
		return $where;
	}

	/**
	 * Build query for courses with optional cursor pagination and author filter.
	 *
	 * @param int   $per_page Number of posts per page.
	 * @param array $args     Optional query args: last_item_id, author, post__in, section.
	 * @return \WP_Query Query object.
	 */
	private function build_query( int $per_page, array $args = array() ): \WP_Query {
		$last_item_id    = isset( $args['last_item_id'] ) ? absint( $args['last_item_id'] ) : 0;
		$author          = isset( $args['author'] ) ? sanitize_text_field( $args['author'] ) : '';
		$section         = isset( $args['section'] ) ? sanitize_text_field( $args['section'] ) : 'all';
		$current_user_id = get_current_user_id();

		if ( ! $current_user_id ) {
			$post_statuses   = array( 'publish' );
			$restrict_drafts = false;
		} elseif ( current_user_can( 'manage_options' ) ) {
			$post_statuses   = array( 'publish', 'draft' );
			$restrict_drafts = false;
		} else {
			$post_statuses   = array( 'publish' );
			$restrict_drafts = true;
		}

		$query_args = array(
			'post_type'      => 'compro-courses',
			'post_status'    => $post_statuses,
			'posts_per_page' => $per_page,
			// ID tiebreak keeps same-second posts in a stable order for the ID cursor.
			'orderby'        => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'section'        => $section,
		);

		if ( ! empty( $args['name'] ) ) {
			$query_args['name'] = $args['name'];
			$section = 'all';
		}

		if ( ! empty( $args['s'] ) ) {
			$query_args['s'] = $args['s'];
		}

		if ( isset( $args['post__in'] ) && is_array( $args['post__in'] ) ) {
			$query_args['post__in'] = array_map( 'absint', $args['post__in'] );
		}

		if ( ! empty( $author ) ) {
			$author_id = function_exists( 'compro_get_author_to_user_id' ) ? compro_get_author_to_user_id( $author ) : 0;
			if ( $author_id ) {
				$query_args['author'] = $author_id;
			}
		}

		if ( $last_item_id > 0 ) {
			$query_args['last_item_id'] = $last_item_id;
			add_filter( 'posts_where', array( $this, 'filter_posts_by_last_id' ), 10, 2 );
		}

		if ( 'enrolled-courses' === $section ) {
			add_filter( 'posts_join', array( $this, 'filter_posts_join_for_enrolled' ), 10, 2 );
		}

		if ( $restrict_drafts ) {
			add_filter( 'posts_where', array( $this, 'filter_draft_for_course_admin' ), 10, 2 );
		}

		// Exclude courses where the current user is blocked (non-slug queries only).
		$exclude_blocked = $current_user_id && empty( $args['name'] );
		if ( $exclude_blocked ) {
			add_filter( 'posts_join', array( $this, 'filter_posts_join_for_blocked' ), 10, 2 );
			add_filter( 'posts_where', array( $this, 'filter_posts_where_exclude_blocked' ), 10, 2 );
		}

		// Exclude locked courses for non-members (always for list queries, never for slug-based single fetch).
		$exclude_locked = empty( $args['name'] );
		if ( $exclude_locked ) {
			add_filter( 'posts_join', array( $this, 'filter_posts_join_for_locked_courses' ), 12, 2 );
			add_filter( 'posts_where', array( $this, 'filter_posts_where_for_locked_courses' ), 12, 2 );
		}

		$query = new \WP_Query( $query_args );

		if ( 'enrolled-courses' === $section ) {
			remove_filter( 'posts_join', array( $this, 'filter_posts_join_for_enrolled' ), 10 );
		}
		if ( $last_item_id > 0 ) {
			remove_filter( 'posts_where', array( $this, 'filter_posts_by_last_id' ), 10 );
		}
		if ( $restrict_drafts ) {
			remove_filter( 'posts_where', array( $this, 'filter_draft_for_course_admin' ), 10 );
		}
		if ( $exclude_blocked ) {
			remove_filter( 'posts_join', array( $this, 'filter_posts_join_for_blocked' ), 10 );
			remove_filter( 'posts_where', array( $this, 'filter_posts_where_exclude_blocked' ), 10 );
		}
		if ( $exclude_locked ) {
			remove_filter( 'posts_join', array( $this, 'filter_posts_join_for_locked_courses' ), 12 );
			remove_filter( 'posts_where', array( $this, 'filter_posts_where_for_locked_courses' ), 12 );
		}

		return $query;
	}

	/**
	 * Filter posts JOIN for enrolled-courses section (join compro_course_members).
	 *
	 * @param string    $join  The JOIN clause.
	 * @param \WP_Query $query The query object.
	 * @return string Modified JOIN clause.
	 */
	public function filter_posts_join_for_enrolled( $join, $query ) {
		if ( isset( $query->query_vars['post_type'] ) && 'compro-courses' === $query->query_vars['post_type'] ) {
			global $wpdb;
			$members_table = $wpdb->prefix . 'compro_course_members';
			$user_id       = get_current_user_id();

			$join .= $wpdb->prepare(
				" INNER JOIN %i AS compro_cm ON compro_cm.course_id = {$wpdb->posts}.ID AND compro_cm.member_id = %d AND compro_cm.status = %s ",
				$members_table,
				$user_id,
				'active'
			);
		}
		return $join;
	}

	/**
	 * Restrict draft course visibility: only show drafts where current user is a course admin member.
	 *
	 * @param string    $where The WHERE clause.
	 * @param \WP_Query $query The query object.
	 * @return string Modified WHERE clause.
	 */
	public function filter_draft_for_course_admin( $where, $query ) {
		global $wpdb;
		$user_id       = get_current_user_id();
		$members_table = $wpdb->prefix . 'compro_course_members';

		$where .= $wpdb->prepare(
			" AND ( {$wpdb->posts}.post_status = 'publish' OR ( {$wpdb->posts}.post_status = 'draft' AND EXISTS ( SELECT 1 FROM %i WHERE course_id = {$wpdb->posts}.ID AND member_id = %d AND role = 'admin' AND status = 'active' ) ) ) ",
			$members_table,
			$user_id
		);

		return $where;
	}

	/**
	 * Permission check for creating a course.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_cannot_create',
				__( 'You must be logged in to create a course.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$thumbnail = absint( $request['thumbnail'] );
		if ( $thumbnail && ! compro_current_user_can_use_image( $thumbnail ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You cannot use this image.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		// Group members may only be pulled from groups the creator is allowed to read.
		$group_ids = is_array( $request['selectedGroups'] ) ? array_filter( array_map( 'absint', $request['selectedGroups'] ) ) : array();
		foreach ( $group_ids as $group_id ) {
			if ( ! $this->current_user_can_pull_group_members( $group_id ) ) {
				return new \WP_Error(
					'rest_forbidden',
					__( 'You cannot add members from one or more of the selected groups.', 'truecommunity' ),
					array( 'status' => 403 )
				);
			}
		}

		return true;
	}

	/**
	 * REST handler: create course. Calls create_course then add_course_meta_data, returns item + meta.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		$course_id = $this->create_course( $request );
		if ( is_wp_error( $course_id ) ) {
			return $course_id;
		}

		$post = get_post( $course_id );
		if ( ! $post || 'compro-courses' !== $post->post_type ) {
			return new \WP_Error(
				'rest_course_not_found',
				__( 'Course not found after creation.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		$item = $this->prepare_course_for_response( $post );

		$meta = array(
			'total'         => 1,
			'has_more'      => false,
			'last_item_id'  => 0,
		);

		return rest_ensure_response( array(
			'item' => $item,
			'meta' => $meta,
		) );
	}

	/**
	 * Create course post (compro-courses). Separate from API handler.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return int|\WP_Error Post ID on success.
	 */
	public function create_course( $request ) {
		$title     = isset( $request['courseTitle'] ) ? sanitize_text_field( $request['courseTitle'] ) : '';
		$excerpt   = isset( $request['shortDescription'] ) ? sanitize_text_field( $request['shortDescription'] ) : '';
		$content   = isset( $request['courseDetails'] ) ? wp_kses_post( $request['courseDetails'] ) : '';
		$status    = isset( $request['status'] ) ? sanitize_text_field( $request['status'] ) : 'draft';
		$thumbnail = isset( $request['thumbnail'] ) ? $request['thumbnail'] : null;

		if ( empty( $title ) ) {
			return new \WP_Error(
				'validation_error',
				__( 'Course title is required.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$current_user_id = get_current_user_id();
		if ( ! $current_user_id ) {
			return new \WP_Error(
				'auth_required',
				__( 'You must be logged in to create a course.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$raw_slug = isset( $request['courseSlug'] ) ? trim( (string) $request['courseSlug'] ) : '';
		$slug     = sanitize_title( $raw_slug !== '' ? $raw_slug : $title );

		if ( empty( $slug ) ) {
			return new \WP_Error(
				'validation_error',
				__( 'Course slug could not be generated. Please provide a valid slug.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		$existing = get_posts( array(
			'name'           => $slug,
			'post_type'      => 'compro-courses',
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
		) );
		if ( ! empty( $existing ) ) {
			return new \WP_Error(
				'slug_taken',
				__( 'This course slug is already in use. Please choose a different slug.', 'truecommunity' ),
				array( 'status' => 409 )
			);
		}

		$post_status = ( 'public' === $status || 'publish' === $status ) ? 'publish' : 'draft';

		$post_data = array(
			'post_title'   => $title,
			'post_name'    => $slug,
			'post_excerpt' => $excerpt,
			'post_content' => $content,
			'post_type'    => 'compro-courses',
			'post_status'  => $post_status,
			'post_author'  => $current_user_id,
		);

		$post_id = wp_insert_post( $post_data, true );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		if ( ! empty( $thumbnail ) ) {
			set_post_thumbnail( $post_id, absint( $thumbnail ) );
		}

		$this->add_course_meta_data( $post_id, $request );

		return $post_id;
	}

	/**
	 * Add meta data to the four course tables after course is created.
	 *
	 * @param int              $course_id Created course (post) ID.
	 * @param WP_REST_Request $request   Request object with enrollmentType, groups, users, accessType.
	 * @return void
	 */
	public function add_course_meta_data( int $course_id, $request ): void {
		global $wpdb;

		$enrollment_type = isset( $request['enrollmentType'] ) ? sanitize_text_field( $request['enrollmentType'] ) : 'open';
		$access_type     = isset( $request['accessType'] ) ? sanitize_text_field( $request['accessType'] ) : 'instant';
		$add_mode        = isset( $request['addUsersMode'] ) ? sanitize_text_field( $request['addUsersMode'] ) : 'group_users';
		$group_ids       = isset( $request['selectedGroups'] ) && is_array( $request['selectedGroups'] ) ? array_map( 'absint', $request['selectedGroups'] ) : array();
		$group_role      = isset( $request['groupMemberRole'] ) ? sanitize_text_field( $request['groupMemberRole'] ) : 'all';

		$enrollment_type = in_array( $enrollment_type, self::$valid_enrollment_type_values, true ) ? $enrollment_type : 'open';

		// 1. compro_course_enrollment
		$enrollment_table = $wpdb->prefix . 'compro_course_enrollment';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->insert(
			$enrollment_table,
			array(
				'course_id'       => $course_id,
				'enrollment_type' => $enrollment_type,
			),
			array( '%d', '%s' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		// 2. compro_course_groups (course-group relations with enrolled_type)
		$groups_table = $wpdb->prefix . 'compro_course_groups';
		foreach ( $group_ids as $group_id ) {
			if ( $group_id > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$wpdb->insert(
					$groups_table,
					array(
						'course_id'     => $course_id,
						'group_id'      => $group_id,
						'enrolled_type' => $access_type,
					),
					array( '%d', '%d', '%s' )
				);
				wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
			}
		}

		// 3. compro_course_members: add creator as admin, then group users or direct users
		$members_table = $wpdb->prefix . 'compro_course_members';
		$current_user_id = get_current_user_id();

		// Creator as admin
		if ( $current_user_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->insert(
				$members_table,
				array(
					'course_id' => $course_id,
					'member_id' => $current_user_id,
					'status'    => 'active',
					'role'      => 'admin',
				),
				array( '%d', '%d', '%s', '%s' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		}

		if ( 'group_users' === $add_mode && ! empty( $group_ids ) ) {
			$member_ids = $this->get_group_member_ids( $group_ids, $group_role, $current_user_id );
			foreach ( $member_ids as $member_id ) {
				if ( $member_id === $current_user_id ) {
					continue;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$wpdb->insert(
					$members_table,
					array(
						'course_id' => $course_id,
						'member_id' => $member_id,
						'status'    => 'active',
						'role'      => '',
					),
					array( '%d', '%d', '%s', '%s' )
				);
				wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
				$this->maybe_notify_course_enrolled( $course_id, $member_id, $current_user_id );
			}
		}
		// Individual users join through POST /courses/{id}/invite, which needs their acceptance.

		// 4. compro_course_lessons: no lessons at create time; leave empty (optional inserts can be added later)
		// Table exists for future lesson-course relations.
	}

	/**
	 * Get group IDs linked to a course (compro_course_groups).
	 *
	 * @param int $course_id Course post ID.
	 * @return array List of group IDs.
	 */
	protected function get_course_group_ids( int $course_id ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'compro_course_groups';
		$cache_key = compro_cache_key( 'Courses::get_course_group_ids', array( $course_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_col( $wpdb->prepare(
				"SELECT group_id FROM %i WHERE course_id = %d",
				$table,
				$course_id
			) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$ids = $cached;
		return array_map( 'absint', (array) $ids );
	}

	/**
	 * Get total sections (top-level lessons, lesson_parent_id = 0) for a course.
	 *
	 * @param int $course_id Course post ID.
	 * @return int
	 */
	private function get_course_total_sections( int $course_id ): int {
		$query = new \WP_Query( array(
			'post_type'              => 'compro-section',
			'post_parent'            => $course_id,
			'post_status'            => 'publish',
			'posts_per_page'         => 1,
			'fields'                 => 'ids',
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		) );

		return (int) $query->found_posts;
	}

	/**
	 * Get total lessons for a course (all lessons in course groups).
	 *
	 * @param int $course_id Course post ID.
	 * @return int
	 */
	private function get_course_total_lessons( int $course_id ): int {
		$query = new \WP_Query( array(
			'post_type'              => 'compro-lesson',
			'post_status'            => 'publish',
			'posts_per_page'         => 1,
			'fields'                 => 'ids',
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

		return (int) $query->found_posts;
	}

	/**
	 * Check if current user is course admin (compro_course_members with role = 'admin').
	 *
	 * @param int $course_id Course post ID.
	 * @return bool
	 */
	protected function current_user_is_course_admin( int $course_id ): bool {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		// Site administrators manage every course.
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'compro_course_members';
		$cache_key = compro_cache_key( 'Courses::current_user_is_course_admin', array( $course_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE course_id = %d AND member_id = %d AND status = 'active' AND role = 'admin'",
					$table,
					$course_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$count = (int) $cached;
		return $count > 0;
	}

	/**
	 * Check if a user is a course instructor.
	 *
	 * @param int $course_id Course (post) ID.
	 * @param int $user_id   User ID.
	 * @return bool True if user has instructor role.
	 */
	protected function is_user_course_instructor( int $course_id, int $user_id ): bool {
		if ( ! $user_id ) {
			return false;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'compro_course_members';
		$cache_key = compro_cache_key( 'Courses::is_user_course_instructor', array( $course_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT role FROM %i WHERE course_id = %d AND member_id = %d AND status = 'active' LIMIT 1",
					$table,
					$course_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$role = $cached;
		return 'instructor' === $role;
	}

	/**
	 * Check if a user is a course admin by user_id.
	 *
	 * @param int $course_id Course (post) ID.
	 * @param int $user_id   User ID.
	 * @return bool
	 */
	protected function is_user_course_admin( int $course_id, int $user_id ): bool {
		if ( ! $user_id ) {
			return false;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'compro_course_members';
		$cache_key = compro_cache_key( 'Courses::is_user_course_admin', array( $course_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT role FROM %i WHERE course_id = %d AND member_id = %d AND status = 'active' LIMIT 1",
					$table,
					$course_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$role = $cached;
		return 'admin' === $role;
	}

	/**
	 * Get total active members for a course (compro_course_members).
	 *
	 * @param int $course_id Course post ID.
	 * @return int
	 */
	private function get_course_total_members( int $course_id ): int {
		global $wpdb;
		$table = $wpdb->prefix . 'compro_course_members';
		$cache_key = compro_cache_key( 'Courses::get_course_total_members', array( $course_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE course_id = %d AND status = 'active'",
				$table,
				$course_id
			) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return (int) $cached;
	}

	/**
	 * The next unfinished unit of a course for the current user.
	 *
	 * Walks the same progression sequence the lesson screen uses, so "resume"
	 * lands exactly where the learner stopped. Returns null for anyone who is
	 * not an active member and for a course that is already finished.
	 *
	 * @param int   $course_id Course post ID.
	 * @param array $course    Prepared course response.
	 * @return array|null
	 */
	private function get_course_resume_target( int $course_id, array $course ): ?array {
		$is_member = 'active' === ( $course['current_user_enrollment_status'] ?? '' );

		if ( ! $is_member || (int) ( $course['progress_percent'] ?? 0 ) >= 100 ) {
			return null;
		}

		// Course_Content is a trait on this class, so the sequence walk is local.
		$sequence = $this->get_progression_sequence( $course_id );

		foreach ( (array) ( $sequence['nav'] ?? array() ) as $unit ) {
			if ( ! empty( $unit['completed'] ) ) {
				continue;
			}

			return array(
				'type'       => (string) ( $unit['type'] ?? '' ),
				'id'         => (int) ( $unit['id'] ?? 0 ),
				'lesson_id'  => (int) ( $unit['lesson_id'] ?? 0 ),
				'section_id' => (int) ( $unit['section_id'] ?? 0 ),
			);
		}

		return null;
	}

	/**
	 * Get course progress percentage for current user (0–100). Placeholder until progress table exists.
	 *
	 * @param int $course_id Course post ID.
	 * @return int
	 */
	private function get_course_progress_percent( int $course_id ): int {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return 0;
		}

		// Lessons, topics and quizzes all count, the same totals the lesson sidebar shows.
		$sequence = $this->get_progression_sequence( $course_id );
		$percent  = (int) ( $sequence['totals']['percent'] ?? 0 );

		return (int) apply_filters( 'compro_course_progress_percent', $percent, $course_id, $user_id );
	}

	/**
	 * Number of lessons the current user has completed in a course.
	 *
	 * Intersects the stored completed IDs with the course's existing published
	 * lessons so deleted lessons never inflate the count.
	 *
	 * @param int $course_id Course post ID.
	 * @return int
	 */
	private function get_course_completed_lessons_count( int $course_id ): int {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return 0;
		}

		$lesson_ids = get_posts( array(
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
		) );
		if ( empty( $lesson_ids ) ) {
			return 0;
		}

		$completed_ids = $this->get_completed_lesson_ids( $course_id, $user_id );
		return count( array_intersect( array_map( 'absint', $lesson_ids ), $completed_ids ) );
	}

	/**
	 * Total published quizzes for a course (compro-quiz posts parented to the course).
	 *
	 * @param int $course_id Course post ID.
	 * @return int
	 */
	private function get_course_total_quizzes( int $course_id ): int {
		return count( $this->get_placed_quiz_ids( $course_id ) );
	}

	/**
	 * Published quiz IDs a student can actually open in a course, i.e. attached
	 * to a lesson or a section that exists in the outline. A quiz nobody can
	 * reach can never be completed, so counting it would leave the course stuck
	 * below 100% forever — it must not count toward progress.
	 *
	 * "After the course" quizzes close the last section, so they count once the
	 * course has a section.
	 *
	 * Public so add-ons answering the same question (e.g. whether a member has
	 * finished a course) share this one rule instead of counting every quiz.
	 *
	 * @param int $course_id Course post ID.
	 * @return int[]
	 */
	public function get_placed_quiz_ids( int $course_id ): array {
		global $wpdb;
		// Pass the $context the hook is documented with, so a callback declaring it is not called with too few arguments.
		$excluded = array_filter( array_map( 'absint', (array) apply_filters( 'compro_exclude_quiz_ids', array(), $course_id, '' ) ) );
		$cache_key = compro_cache_key( 'Courses::get_placed_quiz_ids', array( $course_id, $excluded ), array( 'posts' ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Needs raw IDs across all publish quizzes; WP_Query would load full posts.
			$cached = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM %i WHERE post_type = 'compro-quiz' AND post_parent = %d AND post_status = 'publish' AND NOT FIND_IN_SET( ID, %s )",
					$wpdb->posts,
					$course_id,
					implode( ',', $excluded )
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$quiz_ids = $cached;

		$target_meta = array(
			'after_lesson'  => 'compro_quiz_trigger_lessons',
			'after_section' => 'compro_quiz_trigger_sections',
			'after_topic'   => 'compro_quiz_trigger_topics',
		);

		$has_section = null;

		$placed = array();
		foreach ( array_map( 'absint', (array) $quiz_ids ) as $quiz_id ) {
			$trigger = get_post_meta( $quiz_id, 'compro_quiz_trigger_type', true );

			if ( 'after_course' === $trigger ) {
				if ( null === $has_section ) {
					$has_section = (bool) get_posts( array(
						'post_type'      => 'compro-section',
						'post_parent'    => $course_id,
						'post_status'    => 'publish',
						'posts_per_page' => 1,
						'fields'         => 'ids',
						'no_found_rows'  => true,
					) );
				}
				if ( $has_section ) {
					$placed[] = $quiz_id;
				}
				continue;
			}

			if ( ! isset( $target_meta[ $trigger ] ) ) {
				continue;
			}
			$targets = array_filter( array_map( 'absint', (array) get_post_meta( $quiz_id, $target_meta[ $trigger ], true ) ) );
			// A topic quiz is only reachable while the add-on providing topics is active.
			if ( 'after_topic' === $trigger ) {
				$targets = array_filter( $targets, array( $this, 'is_published_course_step' ) );
			}
			if ( $targets ) {
				$placed[] = $quiz_id;
			}
		}

		/**
		 * Filter the quizzes counted as reachable in a course.
		 *
		 * @param int[] $placed    Reachable quiz IDs.
		 * @param int   $course_id Course post ID.
		 */
		return (array) apply_filters( 'compro_placed_quiz_ids', $placed, $course_id );
	}

	/**
	 * Number of quizzes the current user has completed in a course.
	 *
	 * A quiz counts as completed once the user has at least one submission they
	 * passed — a failed attempt leaves the quiz, and so the course, unfinished.
	 * Joins against existing published quizzes so removed quizzes never inflate
	 * the count.
	 *
	 * @param int $course_id Course post ID.
	 * @return int
	 */
	private function get_course_completed_quizzes_count( int $course_id ): int {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return 0;
		}
		$placed = $this->get_placed_quiz_ids( $course_id );
		if ( empty( $placed ) ) {
			return 0;
		}
		global $wpdb;
		$placed = array_map( 'absint', $placed );
		$cache_key = compro_cache_key( 'Courses::get_course_completed_quiz_ids', array( $user_id, $placed ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT s.quiz_id
					FROM %i AS s
					WHERE s.user_id = %d AND s.status = 'completed' AND s.passed = 1 AND s.quiz_id IN (" . implode( ',', array_fill( 0, count( $placed ), '%d' ) ) . ')',
					array_merge( array( $wpdb->prefix . 'compro_quiz_submissions', $user_id ), $placed )
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}

		/** This filter is documented in inc/classes/courses/class-course-content.php */
		$completed = (array) apply_filters( 'compro_completed_quiz_ids', array_map( 'intval', (array) $cached ), $course_id, $user_id );

		return count( array_intersect( $placed, array_map( 'intval', $completed ) ) );
	}

	/**
	 * Prepare course item for response.
	 *
	 * @param \WP_Post $post Course post.
	 * @return array
	 */
	public function prepare_course_for_response( $post ): array {
		$thumbnail_id = get_post_thumbnail_id( $post->ID );
		$thumb_url    = '';
		if ( $thumbnail_id ) {
			// Use full (original) size for thumbnail.
			$thumb_url = get_the_post_thumbnail_url( $post->ID, 'full' );
			// Ensure absolute URL for REST consumers.
			if ( $thumb_url && strpos( $thumb_url, 'http' ) !== 0 ) {
				$thumb_url = home_url( $thumb_url );
			}
		}

		$course_id       = (int) $post->ID;
		$current_user_id = get_current_user_id();

		global $wpdb;
		$cache_key = compro_cache_key( 'Courses::prepare_course_for_response', array( $course_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT enrollment_type FROM {$wpdb->prefix}compro_course_enrollment WHERE course_id = %d LIMIT 1",
					$course_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$enrollment_row = $cached;
		$enrollment_type = $enrollment_row ? $enrollment_row->enrollment_type : 'open';

		$enrollment_status = null;
		$is_blocked        = false;
		if ( $current_user_id ) {
			$cache_key = compro_cache_key( 'Courses::prepare_course_for_response:2', array( $course_id, $current_user_id ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT status FROM {$wpdb->prefix}compro_course_members WHERE course_id = %d AND member_id = %d LIMIT 1",
						$course_id,
						$current_user_id
					)
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$enrollment_status = $cached;
			$is_blocked = 'blocked' === $enrollment_status;
		}

		$data = array(
			'id'                           => $post->ID,
			'title'                        => compro_plain_title( $post->ID ),
			'slug'                         => $post->post_name,
			'content'                      => $post->post_content,
			'content_rendered'             => apply_filters( 'the_content', $post->post_content ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
			'excerpt'                      => $post->post_excerpt,
			'short_description'            => $post->post_excerpt,
			'date'                         => $post->post_date,
			'date_gmt'                     => $post->post_date_gmt,
			'modified'                     => $post->post_modified,
			'modified_gmt'                 => $post->post_modified_gmt,
			'status'                       => $post->post_status,
			'type'                         => $post->post_type,
			'link'                         => get_permalink( $post->ID ),
			'thumbnail'                    => $thumb_url ? array( 'id' => $thumbnail_id, 'url' => $thumb_url ) : null,
			'total_sections'               => $this->get_course_total_sections( $course_id ),
			'total_lessons'                => $this->get_course_total_lessons( $course_id ),
			'total_quizzes'                => $this->get_course_total_quizzes( $course_id ),
			'total_members'                => $this->get_course_total_members( $course_id ),
			'progress_percent'             => $this->get_course_progress_percent( $course_id ),
			'completed_lessons'            => $this->get_course_completed_lessons_count( $course_id ),
			'completed_quizzes'            => $this->get_course_completed_quizzes_count( $course_id ),
			'creator_id'                   => (int) $post->post_author,
			'progression'                  => $this->get_progression_type( $course_id ),
			'enrollment_type'              => $enrollment_type,
			'current_user_enrollment_status' => $is_blocked ? 'blocked' : $enrollment_status,
			'current_user_is_blocked'      => $is_blocked,
			'current_user_is_site_member'  => compro_is_site_member( get_current_user_id() ),
			'current_user_is_course_admin' => $this->current_user_is_course_admin( $course_id ),
			'current_user_is_instructor'   => $this->is_user_course_instructor( $course_id, get_current_user_id() ),
			'current_user_can_update_cover' => $this->current_user_is_course_admin( $course_id ) || $this->is_user_course_instructor( $course_id, get_current_user_id() ),
		);

		/**
		 * Filters the course REST response, letting add-ons attach extra fields
		 * (e.g. TrueCommunity Plus adds whether the course has a challenge exam).
		 *
		 * @param array    $data Course response data.
		 * @param \WP_Post $post Course post.
		 */
		return apply_filters( 'compro_course_response_data', $data, $post );
	}

	/**
	 * Check if the current user is blocked from a course.
	 *
	 * @param int $course_id Course post ID.
	 * @return bool
	 */
	private function is_current_user_blocked_from_course( int $course_id ): bool {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		global $wpdb;
		$cache_key = compro_cache_key( 'Courses::is_current_user_blocked_from_course', array( $course_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT status FROM {$wpdb->prefix}compro_course_members WHERE course_id = %d AND member_id = %d LIMIT 1",
					$course_id,
					$user_id
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$status = $cached;
		return 'blocked' === $status;
	}

	/**
	 * Filter posts JOIN to LEFT JOIN course members for block detection.
	 *
	 * @param string    $join  JOIN clause.
	 * @param \WP_Query $query Query object.
	 * @return string
	 */
	public function filter_posts_join_for_blocked( $join, $query ) {
		if ( isset( $query->query_vars['post_type'] ) && 'compro-courses' === $query->query_vars['post_type'] ) {
			global $wpdb;
			$members_table   = $wpdb->prefix . 'compro_course_members';
			$current_user_id = get_current_user_id();
			$join .= $wpdb->prepare(
				" LEFT JOIN %i AS compro_cm_block ON compro_cm_block.course_id = {$wpdb->posts}.ID AND compro_cm_block.member_id = %d",
				$members_table,
				$current_user_id
			);
		}
		return $join;
	}

	/**
	 * Filter posts WHERE to exclude courses where the current user is blocked.
	 *
	 * @param string    $where WHERE clause.
	 * @param \WP_Query $query Query object.
	 * @return string
	 */
	public function filter_posts_where_exclude_blocked( $where, $query ) {
		if ( isset( $query->query_vars['post_type'] ) && 'compro-courses' === $query->query_vars['post_type'] ) {
			$where .= " AND ( compro_cm_block.status IS NULL OR compro_cm_block.status != 'blocked' )";
		}
		return $where;
	}

	/**
	 * Arguments for update item request. All fields optional except course_id.
	 *
	 * @return array
	 */
	public function get_update_item_args(): array {
		return array(
			'course_id'        => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
			'courseTitle'      => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'courseSlug'       => array(
				'type'              => 'string',
				// Not sanitize_title(): REST passes the request as its $fallback_title.
				'sanitize_callback' => 'sanitize_text_field',
			),
			'shortDescription' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'courseDetails'    => array(
				'type'              => 'string',
				'sanitize_callback' => 'wp_kses_post',
			),
			'status'           => array(
				'type'              => 'string',
				'enum'              => array( 'draft', 'public', 'publish' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'enrollmentType'   => array(
				'type'              => 'string',
				'enum'              => array( 'open', 'private', 'locked' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'thumbnail'        => array(
				'type' => 'integer',
			),
		);
	}

	/**
	 * Permission check for updating a course. Site admins and course admins only.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to edit a course.', 'truecommunity' ),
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
		if ( ! current_user_can( 'manage_options' ) && ! $this->is_user_course_admin( $course_id, $user_id ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Only course admins can edit this course.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}
		return $this->check_course_image_permission( $course_id, absint( $request['thumbnail'] ) );
	}

	/**
	 * Permission check for PUT /courses/{course_id}/cover: course admin or instructor, with a usable image.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function update_course_cover_permissions_check( $request ) {
		$allowed = $this->course_admin_or_instructor_permissions_check( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		return $this->check_course_image_permission( (int) $request['course_id'], absint( $request['cover_image_id'] ) );
	}

	/**
	 * A course image must be an image the user uploaded or can edit; keeping the current one is always fine.
	 *
	 * @param int $course_id     Course post ID.
	 * @param int $attachment_id Requested attachment ID (0 removes the image).
	 * @return true|\WP_Error
	 */
	protected function check_course_image_permission( int $course_id, int $attachment_id ) {
		if ( ! $attachment_id || (int) get_post_thumbnail_id( $course_id ) === $attachment_id || compro_current_user_can_use_image( $attachment_id ) ) {
			return true;
		}
		return new \WP_Error(
			'rest_forbidden',
			__( 'You cannot use this image.', 'truecommunity' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * REST handler: update a single course. Updates post fields, thumbnail and enrollment type.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$course_id = (int) $request['course_id'];
		$post      = get_post( $course_id );
		if ( ! $post || 'compro-courses' !== $post->post_type ) {
			return new \WP_Error(
				'rest_course_not_found',
				__( 'Course not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$post_data = array( 'ID' => $course_id );

		if ( isset( $request['courseTitle'] ) ) {
			$title = sanitize_text_field( $request['courseTitle'] );
			if ( empty( $title ) ) {
				return new \WP_Error(
					'validation_error',
					__( 'Course title is required.', 'truecommunity' ),
					array( 'status' => 400 )
				);
			}
			$post_data['post_title'] = $title;
		}

		if ( isset( $request['shortDescription'] ) ) {
			$post_data['post_excerpt'] = sanitize_text_field( $request['shortDescription'] );
		}

		if ( isset( $request['courseDetails'] ) ) {
			$post_data['post_content'] = wp_kses_post( $request['courseDetails'] );
		}

		if ( isset( $request['status'] ) ) {
			$status                   = sanitize_text_field( $request['status'] );
			$post_data['post_status'] = ( 'public' === $status || 'publish' === $status ) ? 'publish' : 'draft';
		}

		if ( isset( $request['courseSlug'] ) ) {
			$raw_slug   = trim( (string) $request['courseSlug'] );
			$slug_basis = '' !== $raw_slug ? $raw_slug : ( isset( $post_data['post_title'] ) ? $post_data['post_title'] : $post->post_title );
			$slug       = sanitize_title( $slug_basis );

			if ( empty( $slug ) ) {
				return new \WP_Error(
					'validation_error',
					__( 'Course slug could not be generated. Please provide a valid slug.', 'truecommunity' ),
					array( 'status' => 400 )
				);
			}

			if ( $slug !== $post->post_name ) {
				// Fetch two so the current course can be dropped in PHP.
				$existing = get_posts( array(
					'name'           => $slug,
					'post_type'      => 'compro-courses',
					'post_status'    => 'any',
					'posts_per_page' => 2,
					'fields'         => 'ids',
				) );
				$existing = array_diff( array_map( 'absint', $existing ), array( $course_id ) );
				if ( ! empty( $existing ) ) {
					return new \WP_Error(
						'slug_taken',
						__( 'This course slug is already in use. Please choose a different slug.', 'truecommunity' ),
						array( 'status' => 409 )
					);
				}
				$post_data['post_name'] = $slug;
			}
		}

		$result = wp_update_post( $post_data, true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( isset( $request['thumbnail'] ) ) {
			$thumbnail = absint( $request['thumbnail'] );
			if ( $thumbnail > 0 ) {
				set_post_thumbnail( $course_id, $thumbnail );
			} else {
				delete_post_thumbnail( $course_id );
			}
		}

		if ( isset( $request['enrollmentType'] ) ) {
			$enrollment_type = sanitize_text_field( $request['enrollmentType'] );
			$enrollment_type = in_array( $enrollment_type, self::$valid_enrollment_type_values, true ) ? $enrollment_type : 'open';

			global $wpdb;
			$enrollment_table = $wpdb->prefix . 'compro_course_enrollment';
			$cache_key = compro_cache_key( 'Courses::update_item', array( $course_id ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_var(
					$wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE course_id = %d", $enrollment_table, $course_id )
				);
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$exists = (int) $cached;
			if ( $exists ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$wpdb->update(
					$enrollment_table,
					array( 'enrollment_type' => $enrollment_type ),
					array( 'course_id' => $course_id ),
					array( '%s' ),
					array( '%d' )
				);
				wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$wpdb->insert(
					$enrollment_table,
					array(
						'course_id'       => $course_id,
						'enrollment_type' => $enrollment_type,
					),
					array( '%d', '%s' )
				);
				wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
			}
		}

		$updated_post = get_post( $course_id );
		$item         = $this->prepare_course_for_response( $updated_post );

		return rest_ensure_response( array( 'item' => $item ) );
	}

	/**
	 * Filter posts JOIN for locked course exclusion.
	 * Joins the enrollment table and the current user's membership row.
	 *
	 * @param string    $join  JOIN clause.
	 * @param \WP_Query $query Query object.
	 * @return string
	 */
	public function filter_posts_join_for_locked_courses( $join, $query ) {
		if ( ! isset( $query->query_vars['post_type'] ) || 'compro-courses' !== $query->query_vars['post_type'] ) {
			return $join;
		}
		global $wpdb;
		$enrollment_table = $wpdb->prefix . 'compro_course_enrollment';
		$members_table    = $wpdb->prefix . 'compro_course_members';
		$current_user_id  = (int) get_current_user_id();

		$join .= " LEFT JOIN {$enrollment_table} AS cce_lock ON cce_lock.course_id = {$wpdb->posts}.ID";
		$join .= $wpdb->prepare(
			" LEFT JOIN %i AS ccm_lock ON ccm_lock.course_id = {$wpdb->posts}.ID AND ccm_lock.member_id = %d",
			$members_table,
			$current_user_id
		);
		return $join;
	}

	/**
	 * Filter posts WHERE to exclude locked courses for non-members.
	 * Locked courses are visible only to: the creator, active members, and invited users.
	 *
	 * @param string    $where WHERE clause.
	 * @param \WP_Query $query Query object.
	 * @return string
	 */
	public function filter_posts_where_for_locked_courses( $where, $query ) {
		if ( ! isset( $query->query_vars['post_type'] ) || 'compro-courses' !== $query->query_vars['post_type'] ) {
			return $where;
		}
		global $wpdb;
		$current_user_id = (int) get_current_user_id();

		$where .= $wpdb->prepare(
			" AND ( cce_lock.enrollment_type IS NULL OR cce_lock.enrollment_type != 'locked' OR {$wpdb->posts}.post_author = %d OR ccm_lock.status = 'active' OR ccm_lock.status = 'invited' )",
			$current_user_id
		);
		return $where;
	}

	/**
	 * Handle PUT /courses/{course_id}/cover — set or remove the course cover image.
	 * The cover is stored as the course post's featured image.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_course_cover( $request ) {
		$course_id      = (int) $request['course_id'];
		$cover_image_id = isset( $request['cover_image_id'] ) ? absint( $request['cover_image_id'] ) : 0;

		$post = get_post( $course_id );
		if ( ! $post || 'compro-courses' !== $post->post_type ) {
			return new \WP_Error(
				'rest_course_not_found',
				__( 'Course not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		if ( $cover_image_id ) {
			set_post_thumbnail( $course_id, $cover_image_id );
		} else {
			delete_post_thumbnail( $course_id );
		}

		$response = $this->prepare_course_for_response( get_post( $course_id ) );
		return rest_ensure_response( $response );
	}

	/**
	 * Permission check for DELETE /courses/{course_id}. Site admins and course admins only.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_cannot_delete',
				__( 'Sorry, you are not allowed to delete courses.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$course_id = absint( $request['course_id'] );
		$post      = $course_id ? get_post( $course_id ) : null;
		if ( ! $post || 'compro-courses' !== $post->post_type ) {
			return new \WP_Error(
				'rest_course_not_found',
				__( 'Course not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		if ( ! current_user_can( 'manage_options' ) && ! $this->is_user_course_admin( $course_id, get_current_user_id() ) ) {
			return new \WP_Error(
				'rest_cannot_delete',
				__( 'Only course admins can delete this course.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Handle DELETE /courses/{course_id}. Course content and data are removed by delete_course_data().
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ) {
		$course_id = absint( $request['course_id'] );
		$post      = get_post( $course_id );
		if ( ! $post || 'compro-courses' !== $post->post_type ) {
			return new \WP_Error(
				'rest_course_not_found',
				__( 'Course not found.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		$previous = $this->prepare_course_for_response( $post );

		if ( ! wp_delete_post( $course_id, true ) ) {
			return new \WP_Error(
				'rest_cannot_delete',
				__( 'The course cannot be deleted.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		$count_query = new \WP_Query(
			array(
				'post_type'      => 'compro-courses',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);

		return rest_ensure_response(
			array(
				'deleted'     => true,
				'previous'    => $previous,
				'message'     => __( 'Course deleted successfully.', 'truecommunity' ),
				'post_id'     => $course_id,
				'total_items' => (int) $count_query->found_posts,
			)
		);
	}

	/**
	 * Delete a course's sections, lessons, quizzes and table rows when the course post is deleted.
	 *
	 * @param int $post_id Post ID being deleted.
	 * @return void
	 */
	public function delete_course_data( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post || 'compro-courses' !== $post->post_type ) {
			return;
		}

		$child_args = array(
			'post_status'            => 'any',
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
		);

		$section_ids = get_posts( array_merge( $child_args, array( 'post_type' => 'compro-section', 'post_parent' => $post_id ) ) );
		foreach ( $section_ids as $section_id ) {
			$lesson_ids = get_posts( array_merge( $child_args, array( 'post_type' => 'compro-lesson', 'post_parent' => $section_id ) ) );
			foreach ( $lesson_ids as $lesson_id ) {
				delete_metadata( 'user', 0, 'compro_lesson_note_' . $lesson_id, '', true );
				wp_delete_post( $lesson_id, true );
			}
			wp_delete_post( $section_id, true );
		}

		// Quiz rows (questions, submissions, answers) are cleaned by the quiz delete hook.
		$quiz_ids = get_posts( array_merge( $child_args, array( 'post_type' => 'compro-quiz', 'post_parent' => $post_id ) ) );
		foreach ( $quiz_ids as $quiz_id ) {
			wp_delete_post( $quiz_id, true );
		}

		delete_metadata( 'user', 0, 'compro_course_completed_lessons_' . $post_id, '', true );

		global $wpdb;
		$tables = array(
			$wpdb->prefix . 'compro_course_members',
			$wpdb->prefix . 'compro_course_enrollment',
			$wpdb->prefix . 'compro_course_groups',
			$wpdb->prefix . 'compro_course_enroll_groups',
			Course_Activity::table(),
		);
		foreach ( $tables as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->delete( $table, array( 'course_id' => $post_id ), array( '%d' ) );
		}
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

}
