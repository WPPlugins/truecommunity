<?php
/**
 * Quiz handler.
 *
 * Adds a quiz feature on top of the Courses system. A quiz is a compro-quiz
 * post whose post_parent is the course it belongs to. The post_content holds
 * the quiz description (edited through the Gutenberg block editor, like a
 * lesson). Questions, options, submissions and answers live in dedicated
 * compro_quiz_* tables.
 *
 * Supports seven auto-graded question types: single, multiple, truefalse,
 * short, fillblank, sorting and matching. Quizzes have an optional passing
 * score and an attempt limit, track elapsed time, and expose an answer review
 * (with per-question explanation) after submission.
 *
 * Extends Courses to reuse its role/membership helpers.
 *
 * @package Compro
 */

namespace Compro\Classes\Courses;

use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Quiz.
 */
class Quiz extends \Compro\Classes\Courses {

	/**
	 * Singleton instance.
	 *
	 * Quiz cannot re-use the Singleton trait because the parent Courses already
	 * provides a final get_instance() through it. Redeclaring the static
	 * instance here gives Quiz its own storage slot, so the inherited
	 * get_instance() (which uses late static binding) returns a Quiz, not the
	 * shared Courses instance.
	 *
	 * @var static|null
	 */
	protected static $instance = null;

	/**
	 * Valid question types.
	 *
	 * @var array
	 */
	private static $question_types = array( 'single', 'multiple', 'truefalse', 'short', 'fillblank', 'sorting', 'matching' );

	/**
	 * Option holding the questions table schema version for this site.
	 *
	 * @var string
	 */
	const QUESTIONS_DB_OPTION = 'compro_quiz_questions_db';

	/**
	 * Current questions table schema version.
	 *
	 * @var string
	 */
	const QUESTIONS_DB_VERSION = '2';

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
		add_action( 'admin_init', array( $this, 'maybe_upgrade_questions_table' ) );
		add_action( 'before_delete_post', array( $this, 'delete_quiz_data' ) );
	}

	/**
	 * Register REST routes for quizzes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$base = '/' . $this->rest_base;

		// List quizzes for a course / create a quiz.
		register_rest_route(
			$this->namespace,
			$base . '/(?P<course_id>\d+)/quizzes',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_quizzes' ),
					'permission_callback' => array( $this, 'quiz_view_by_course_permissions_check' ),
					'args'                => array(
						'course_id'    => array( 'type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint' ),
						'search'       => array( 'type' => 'string', 'required' => false, 'sanitize_callback' => 'sanitize_text_field' ),
						'per_page'     => array( 'type' => 'integer', 'required' => false, 'sanitize_callback' => 'absint' ),
						'last_item_id' => array( 'type' => 'integer', 'required' => false, 'sanitize_callback' => 'absint' ),
						'context'      => array( 'type' => 'string', 'required' => false, 'validate_callback' => 'rest_validate_request_arg', 'sanitize_callback' => 'sanitize_key' ),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_quiz' ),
					'permission_callback' => array( $this, 'course_admin_or_instructor_permissions_check' ),
					'args'                => array_merge(
						array(
							'course_id' => array( 'type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint' ),
							'title'     => array( 'type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
						),
						$this->get_quiz_settings_args()
					),
				),
			)
		);

		// Single quiz: get / update / delete.
		register_rest_route(
			$this->namespace,
			$base . '/(?P<course_id>\d+)/quizzes/(?P<quiz_id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_quiz' ),
					'permission_callback' => array( $this, 'quiz_view_permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_quiz' ),
					'permission_callback' => array( $this, 'quiz_manage_permissions_check' ),
					'args'                => array_merge(
						array(
							'title' => array( 'type' => 'string', 'validate_callback' => 'rest_validate_request_arg', 'sanitize_callback' => 'sanitize_text_field' ),
						),
						$this->get_quiz_settings_args()
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_quiz' ),
					'permission_callback' => array( $this, 'quiz_manage_permissions_check' ),
				),
			)
		);

		// Questions list / create.
		register_rest_route(
			$this->namespace,
			$base . '/quizzes/(?P<quiz_id>\d+)/questions',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_questions' ),
					'permission_callback' => array( $this, 'quiz_view_permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_question' ),
					'permission_callback' => array( $this, 'quiz_manage_permissions_check' ),
					'args'                => $this->get_question_args( true ),
				),
			)
		);

		// Single question: update / delete.
		register_rest_route(
			$this->namespace,
			$base . '/quizzes/(?P<quiz_id>\d+)/questions/(?P<question_id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_question' ),
					'permission_callback' => array( $this, 'quiz_manage_permissions_check' ),
					'args'                => $this->get_question_args( false ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_question' ),
					'permission_callback' => array( $this, 'quiz_manage_permissions_check' ),
				),
			)
		);

		// Sort questions.
		register_rest_route(
			$this->namespace,
			$base . '/quizzes/(?P<quiz_id>\d+)/questions/sort',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'sort_questions' ),
				'permission_callback' => array( $this, 'quiz_manage_permissions_check' ),
				'args'                => array(
					'order' => array( 'type' => 'array', 'required' => true, 'items' => array( 'type' => 'integer' ) ),
				),
			)
		);

		// Start an attempt.
		register_rest_route(
			$this->namespace,
			$base . '/quizzes/(?P<quiz_id>\d+)/start',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'start_quiz' ),
				'permission_callback' => array( $this, 'quiz_attempt_permissions_check' ),
			)
		);

		// Submit an attempt.
		register_rest_route(
			$this->namespace,
			$base . '/quizzes/(?P<quiz_id>\d+)/submit',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'submit_quiz' ),
				'permission_callback' => array( $this, 'quiz_attempt_permissions_check' ),
				'args'                => array(
					'submission_id' => array( 'type' => 'integer', 'sanitize_callback' => 'absint' ),
					'answers'       => array( 'type' => 'array' ),
				),
			)
		);

		// Results (admin/instructor): all submissions.
		register_rest_route(
			$this->namespace,
			$base . '/quizzes/(?P<quiz_id>\d+)/results',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_results' ),
				'permission_callback' => array( $this, 'quiz_manage_permissions_check' ),
				'args'                => array(
					// No absint: a negative per_page must fall back to the default, not flip sign.
					'per_page'     => array( 'type' => 'integer' ),
					'last_item_id' => array( 'type' => 'integer', 'validate_callback' => 'rest_validate_request_arg', 'sanitize_callback' => 'absint' ),
					'search'       => array( 'type' => 'string', 'validate_callback' => 'rest_validate_request_arg', 'sanitize_callback' => 'sanitize_text_field' ),
				),
			)
		);

		// My result (member): own attempts + latest review.
		register_rest_route(
			$this->namespace,
			$base . '/quizzes/(?P<quiz_id>\d+)/my-result',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_my_result' ),
				'permission_callback' => array( $this, 'quiz_take_permissions_check' ),
			)
		);
	}

	/**
	 * Request args for the quiz settings read by save_quiz_settings() and update_quiz().
	 *
	 * @return array
	 */
	private function get_quiz_settings_args(): array {
		return array(
			'status'           => array(
				'type'              => 'string',
				'enum'              => array( 'draft', 'publish', 'public' ),
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'pass_score'       => array(
				'type'              => 'integer',
				'minimum'           => 0,
				'maximum'           => 100,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'absint',
			),
			'max_attempts'     => array(
				'type'              => 'integer',
				'minimum'           => 0,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'absint',
			),
			'trigger_type'     => array(
				'type'              => 'string',
				'enum'              => array( 'none', 'after_lesson', 'after_section', 'after_course', 'after_topic' ),
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'trigger_lessons'  => array(
				'type'  => 'array',
				'items' => array( 'type' => 'integer' ),
			),
			'trigger_sections' => array(
				'type'  => 'array',
				'items' => array( 'type' => 'integer' ),
			),
			'trigger_topics'   => array(
				'type'  => 'array',
				'items' => array( 'type' => 'integer' ),
			),
		);
	}

	/**
	 * Request args for creating / updating a question.
	 *
	 * @param bool $is_create Whether the type and text are required.
	 * @return array
	 */
	private function get_question_args( bool $is_create ): array {
		return array(
			'question_type' => array(
				'type'              => 'string',
				'required'          => $is_create,
				'enum'              => $this->get_question_types(),
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'question_text' => array(
				'type'              => 'string',
				'required'          => $is_create,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'wp_kses_post',
			),
			'explanation'   => array(
				'type'              => 'string',
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'wp_kses_post',
			),
			'incorrect_explanation' => array(
				'type'              => 'string',
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'wp_kses_post',
			),
			'points'        => array(
				'type'              => 'integer',
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'absint',
			),
			'options'       => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
		);
	}

	/* --------------------------------------------------------------------- *
	 * Permission callbacks
	 * --------------------------------------------------------------------- */

	/**
	 * View quizzes of a course: must be an active member or a manager.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function quiz_view_by_course_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return $this->quiz_auth_error();
		}
		$course_id = absint( $request['course_id'] );
		$post      = get_post( $course_id );
		if ( ! $post || 'compro-courses' !== $post->post_type ) {
			return new \WP_Error( 'rest_course_not_found', __( 'Course not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}
		if ( $this->current_user_can_manage_quiz( $course_id ) || $this->is_active_course_member( $course_id, get_current_user_id() ) ) {
			return true;
		}
		return $this->quiz_forbidden_error();
	}

	/**
	 * View a single quiz (or its questions): active member or manager.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function quiz_view_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return $this->quiz_auth_error();
		}
		$quiz = $this->get_quiz_in_route_course( $request );
		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}
		$course_id = (int) $quiz->post_parent;
		if ( $this->current_user_can_manage_quiz( $course_id ) ) {
			return true;
		}
		// Draft quizzes are visible to course managers only.
		if ( 'publish' !== $quiz->post_status ) {
			return $this->quiz_not_found_error();
		}
		if ( $this->is_active_course_member( $course_id, get_current_user_id() ) ) {
			return true;
		}

		/**
		 * Let add-ons open a quiz for reading without enrolment (e.g. Community
		 * Pro Plus opens the quizzes of a sample lesson). Taking the quiz stays
		 * gated by {@see quiz_take_permissions_check}.
		 *
		 * @param bool $allowed   Whether reading is allowed.
		 * @param int  $quiz_id   Quiz post ID.
		 * @param int  $course_id Course post ID.
		 * @param int  $user_id   Current user ID.
		 */
		if ( (bool) apply_filters( 'compro_quiz_view_without_enrolment', false, (int) $quiz->ID, $course_id, get_current_user_id() ) ) {
			return true;
		}

		return $this->quiz_forbidden_error();
	}

	/**
	 * Manage a quiz (create/update/delete questions, view results): course
	 * admin or instructor.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function quiz_manage_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return $this->quiz_auth_error();
		}
		$quiz = $this->get_quiz_in_route_course( $request );
		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}
		if ( $this->current_user_can_manage_quiz( (int) $quiz->post_parent ) ) {
			return true;
		}
		return $this->quiz_forbidden_error();
	}

	/**
	 * Resolve the route quiz; when the route also names a course, the quiz must belong to it.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_Post|\WP_Error
	 */
	private function get_quiz_in_route_course( $request ) {
		$quiz = $this->get_quiz_post( absint( $request['quiz_id'] ) );
		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}
		$url_params = $request->get_url_params();
		if ( ! empty( $url_params['course_id'] ) && absint( $url_params['course_id'] ) !== (int) $quiz->post_parent ) {
			return $this->quiz_not_found_error();
		}
		return $quiz;
	}

	/**
	 * Take a quiz: must be an active course member (managers can preview too).
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function quiz_take_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return $this->quiz_auth_error();
		}
		$quiz = $this->get_quiz_post( absint( $request['quiz_id'] ) );
		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}
		$course_id = (int) $quiz->post_parent;
		if ( $this->current_user_can_manage_quiz( $course_id ) ) {
			return true;
		}
		// Draft quizzes can only be previewed by course managers.
		if ( 'publish' !== $quiz->post_status ) {
			return $this->quiz_not_found_error();
		}
		if ( $this->is_active_course_member( $course_id, get_current_user_id() ) ) {
			return true;
		}
		return new \WP_Error( 'not_enrolled', __( 'You must be enrolled in this course to take this quiz.', 'truecommunity' ), array( 'status' => 403 ) );
	}

	/**
	 * Start or submit an attempt: take access plus sequential progression (managers are gated too).
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function quiz_attempt_permissions_check( $request ) {
		$allowed = $this->quiz_take_permissions_check( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$quiz_id = absint( $request['quiz_id'] );
		if ( $this->is_unit_locked( (int) get_post_field( 'post_parent', $quiz_id ), 'quiz:' . $quiz_id ) ) {
			return new \WP_Error(
				'quiz_locked',
				__( 'Complete the previous lessons, topics and quizzes before taking this quiz.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/* --------------------------------------------------------------------- *
	 * Quiz CRUD
	 * --------------------------------------------------------------------- */

	/**
	 * Get quizzes for a course.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function get_quizzes( $request ) {
		$course_id  = absint( $request['course_id'] );
		$is_manager = $this->current_user_can_manage_quiz( $course_id );

		// Without per_page the whole list is returned, so the reporting/dropdown
		// callers keep their current behaviour.
		$per_page     = isset( $request['per_page'] ) ? absint( $request['per_page'] ) : 0;
		$per_page     = $per_page > 0 ? min( $per_page, 100 ) : -1;
		$last_item_id = isset( $request['last_item_id'] ) && ! empty( $request['last_item_id'] ) ? absint( $request['last_item_id'] ) : 0;

		// Let add-ons hide quizzes from the normal management list — e.g. Community
		// Pro Plus keeps a challenge exam out of it, surfacing it in its own tab.
		// The $context lets a reporting view (e.g. results) opt back in.
		$context  = isset( $request['context'] ) ? sanitize_key( $request['context'] ) : '';
		$excluded = array_map( 'absint', (array) apply_filters( 'compro_exclude_quiz_ids', array(), $course_id, $context ) );

		$query_args = array(
			'course_id'    => $course_id,
			'post_status'  => $is_manager ? array( 'publish', 'draft' ) : array( 'publish' ),
			'exclude_ids'  => $excluded,
			'search'       => isset( $request['search'] ) ? sanitize_text_field( $request['search'] ) : '',
			'last_item_id' => $last_item_id,
		);

		$query        = $this->build_quizzes_query( $per_page, $query_args );
		$quiz_posts   = $query->posts;

		if ( empty( $quiz_posts ) ) {
			return rest_ensure_response( array(
				'items' => array(),
				'meta'  => array(
					'total'    => $this->get_quizzes_total( $query_args ),
					'has_more' => false,
				),
			) );
		}

		$items = array();
		foreach ( $quiz_posts as $quiz ) {
			$items[] = $this->prepare_quiz_for_response( $quiz, $is_manager );
		}

		$meta_data = $this->get_quizzes_metadata( $last_item_id, $per_page, $query_args );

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
	 * Create a quiz under a course.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_quiz( $request ) {
		$course_id = absint( $request['course_id'] );
		$title     = sanitize_text_field( $request['title'] ?? '' );

		if ( '' === $title ) {
			return new \WP_Error( 'validation_error', __( 'Quiz title is required.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		$quiz_id = wp_insert_post( array(
			'post_title'  => $title,
			'post_type'   => 'compro-quiz',
			'post_status' => 'draft',
			'post_parent' => $course_id,
			'post_author' => get_current_user_id(),
		), true );

		if ( is_wp_error( $quiz_id ) ) {
			return $quiz_id;
		}

		$this->save_quiz_settings( $quiz_id, $request );

		return rest_ensure_response( $this->prepare_quiz_for_response( get_post( $quiz_id ), true ) );
	}

	/**
	 * Get a single quiz.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_quiz( $request ) {
		$quiz = $this->get_quiz_post( absint( $request['quiz_id'] ) );
		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}
		$is_manager = $this->current_user_can_manage_quiz( (int) $quiz->post_parent );
		$data       = $this->prepare_quiz_for_response( $quiz, $is_manager );
		$data['description'] = apply_filters( 'the_content', $quiz->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		return rest_ensure_response( $data );
	}

	/**
	 * Update a quiz (title and settings).
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_quiz( $request ) {
		$quiz = $this->get_quiz_post( absint( $request['quiz_id'] ) );
		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}

		$update = array( 'ID' => $quiz->ID );

		if ( isset( $request['title'] ) ) {
			$title = sanitize_text_field( $request['title'] );
			if ( '' === $title ) {
				return new \WP_Error( 'validation_error', __( 'Quiz title is required.', 'truecommunity' ), array( 'status' => 400 ) );
			}
			$update['post_title'] = $title;
		}

		if ( isset( $request['status'] ) ) {
			$status = sanitize_text_field( $request['status'] );
			$update['post_status'] = in_array( $status, array( 'publish', 'public' ), true ) ? 'publish' : 'draft';
		}

		$result = wp_update_post( $update, true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$this->save_quiz_settings( $quiz->ID, $request );

		return rest_ensure_response( $this->prepare_quiz_for_response( get_post( $quiz->ID ), true ) );
	}

	/**
	 * Delete a quiz and all its questions, options, submissions and answers.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_quiz( $request ) {
		$quiz = $this->get_quiz_post( absint( $request['quiz_id'] ) );
		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}
		$quiz_id = (int) $quiz->ID;

		// Questions, options, submissions and answers are removed by delete_quiz_data().
		wp_delete_post( $quiz_id, true );

		return rest_ensure_response( array( 'id' => $quiz_id, 'deleted' => true ) );
	}

	/* --------------------------------------------------------------------- *
	 * Questions CRUD
	 * --------------------------------------------------------------------- */

	/**
	 * Get questions for a quiz.
	 *
	 * Managers receive full data (correct answers + explanations). Members
	 * receive a take-safe shape with no answer keys; choice/sorting/matching
	 * options are shuffled.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_questions( $request ) {
		$quiz = $this->get_quiz_post( absint( $request['quiz_id'] ) );
		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}
		$reveal = $this->current_user_can_manage_quiz( (int) $quiz->post_parent );
		return rest_ensure_response( $this->get_quiz_questions( (int) $quiz->ID, $reveal ) );
	}

	/**
	 * Create a question.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_question( $request ) {
		$quiz = $this->get_quiz_post( absint( $request['quiz_id'] ) );
		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}

		$type = sanitize_text_field( $request['question_type'] ?? '' );
		if ( ! in_array( $type, $this->get_question_types(), true ) ) {
			return new \WP_Error( 'validation_error', __( 'Invalid question type.', 'truecommunity' ), array( 'status' => 400 ) );
		}
		$text = wp_kses_post( $request['question_text'] ?? '' );
		if ( '' === trim( wp_strip_all_tags( $text ) ) ) {
			return new \WP_Error( 'validation_error', __( 'Question text is required.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		global $wpdb;
		$cache_key = compro_cache_key( 'Quiz::create_question', array( $quiz->ID ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MAX(menu_order),-1)+1 FROM {$wpdb->prefix}compro_quiz_questions WHERE quiz_id = %d", (int) $quiz->ID ) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$next_order = (int) $cached;

		$this->maybe_upgrade_questions_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->insert(
			$wpdb->prefix . 'compro_quiz_questions',
			array(
				'quiz_id'               => (int) $quiz->ID,
				'question_type'         => $type,
				'question_text'         => $text,
				'explanation'           => wp_kses_post( $request['explanation'] ?? '' ),
				'incorrect_explanation' => wp_kses_post( $request['incorrect_explanation'] ?? '' ),
				'points'                => max( 1, absint( $request['points'] ?? 1 ) ),
				'menu_order'            => $next_order,
				'status'                => 'active',
			),
			array( '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%s' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		$question_id = (int) $wpdb->insert_id;

		$this->save_question_options( $question_id, $type, (array) ( $request['options'] ?? array() ) );

		/** This action is documented in update_question(). */
		do_action( 'compro_quiz_question_saved', $question_id, (int) $quiz->ID, $request );

		return rest_ensure_response( $this->get_single_question( $question_id, true ) );
	}

	/**
	 * Update a question.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_question( $request ) {
		$quiz = $this->get_quiz_post( absint( $request['quiz_id'] ) );
		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}
		$question_id = absint( $request['question_id'] );
		$question    = $this->get_question_row( $question_id, (int) $quiz->ID );
		if ( ! $question ) {
			return new \WP_Error( 'not_found', __( 'Question not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}

		global $wpdb;
		$data    = array();
		$formats = array();

		if ( isset( $request['question_type'] ) ) {
			$type = sanitize_text_field( $request['question_type'] );
			if ( ! in_array( $type, $this->get_question_types(), true ) ) {
				return new \WP_Error( 'validation_error', __( 'Invalid question type.', 'truecommunity' ), array( 'status' => 400 ) );
			}
			$data['question_type'] = $type;
			$formats[]             = '%s';
		}
		if ( isset( $request['question_text'] ) ) {
			$data['question_text'] = wp_kses_post( $request['question_text'] );
			$formats[]             = '%s';
		}
		if ( isset( $request['explanation'] ) ) {
			$data['explanation'] = wp_kses_post( $request['explanation'] );
			$formats[]           = '%s';
		}
		if ( isset( $request['incorrect_explanation'] ) ) {
			$this->maybe_upgrade_questions_table();
			$data['incorrect_explanation'] = wp_kses_post( $request['incorrect_explanation'] );
			$formats[]                     = '%s';
		}
		if ( isset( $request['points'] ) ) {
			$data['points'] = max( 1, absint( $request['points'] ) );
			$formats[]      = '%d';
		}

		if ( ! empty( $data ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->update( $wpdb->prefix . 'compro_quiz_questions', $data, array( 'id' => $question_id ), $formats, array( '%d' ) );
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		}

		if ( isset( $request['options'] ) ) {
			$type = $data['question_type'] ?? $question->question_type;
			$this->save_question_options( $question_id, $type, (array) $request['options'] );
		}

		/**
		 * Fires after a question is created or updated, so add-ons can store
		 * their own per-question fields sent along with the request.
		 *
		 * @param int              $question_id Question ID.
		 * @param int              $quiz_id     Quiz the question belongs to.
		 * @param \WP_REST_Request $request     The save request.
		 */
		do_action( 'compro_quiz_question_saved', $question_id, (int) $quiz->ID, $request );

		return rest_ensure_response( $this->get_single_question( $question_id, true ) );
	}

	/**
	 * Delete a question and its options.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_question( $request ) {
		$quiz = $this->get_quiz_post( absint( $request['quiz_id'] ) );
		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}
		$question_id = absint( $request['question_id'] );
		$question    = $this->get_question_row( $question_id, (int) $quiz->ID );
		if ( ! $question ) {
			return new \WP_Error( 'not_found', __( 'Question not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete( $wpdb->prefix . 'compro_quiz_options', array( 'question_id' => $question_id ), array( '%d' ) );
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete( $wpdb->prefix . 'compro_quiz_questions', array( 'id' => $question_id ), array( '%d' ) );
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		return rest_ensure_response( array( 'id' => $question_id, 'deleted' => true ) );
	}

	/**
	 * Sort questions within a quiz.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function sort_questions( $request ) {
		$quiz = $this->get_quiz_post( absint( $request['quiz_id'] ) );
		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}
		$order = array_map( 'absint', (array) $request['order'] );
		global $wpdb;
		foreach ( $order as $position => $question_id ) {
			if ( ! $question_id ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->update(
				$wpdb->prefix . 'compro_quiz_questions',
				array( 'menu_order' => $position ),
				array( 'id' => $question_id, 'quiz_id' => (int) $quiz->ID ),
				array( '%d' ),
				array( '%d', '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		}
		return rest_ensure_response( array( 'sorted' => true ) );
	}

	/* --------------------------------------------------------------------- *
	 * Taking & grading
	 * --------------------------------------------------------------------- */

	/**
	 * Start (or resume) an attempt.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function start_quiz( $request ) {
		$quiz = $this->get_quiz_post( absint( $request['quiz_id'] ) );
		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}
		$quiz_id = (int) $quiz->ID;
		$user_id = get_current_user_id();

		// Sequential progression is enforced in quiz_attempt_permissions_check().
		global $wpdb;
		$cache_key = compro_cache_key( 'Quiz::start_quiz', array( $quiz_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}compro_quiz_submissions WHERE quiz_id = %d AND user_id = %d AND status = 'completed'",
				$quiz_id,
				$user_id
			) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$completed = (int) $cached;

		$max_attempts = $this->get_quiz_max_attempts( $quiz_id, $user_id );
		if ( $max_attempts > 0 && $completed >= $max_attempts ) {
			return new \WP_Error( 'no_attempts_left', __( 'You have used all your attempts for this quiz.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		// Reuse an existing in-progress attempt if present.
		$cache_key = compro_cache_key( 'Quiz::start_quiz:2', array( $quiz_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row( $wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}compro_quiz_submissions WHERE quiz_id = %d AND user_id = %d AND status = 'in_progress' ORDER BY id DESC LIMIT 1",
				$quiz_id,
				$user_id
			) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$existing = $cached;

		if ( $existing ) {
			$submission_id = (int) $existing->id;
			$attempt       = (int) $existing->attempt;
			$started_at    = $existing->started_at;
		} else {
			$attempt    = $completed + 1;
			$started_at = current_time( 'mysql' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->insert(
				$wpdb->prefix . 'compro_quiz_submissions',
				array(
					'quiz_id'    => $quiz_id,
					'user_id'    => $user_id,
					'attempt'    => $attempt,
					'status'     => 'in_progress',
					'started_at' => $started_at,
				),
				array( '%d', '%d', '%d', '%s', '%s' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
			$submission_id = (int) $wpdb->insert_id;
		}

		$response = array(
			'submission_id' => $submission_id,
			'attempt'       => $attempt,
			'started_at'    => $started_at,
			'attempts_left' => $max_attempts > 0 ? max( 0, $max_attempts - $completed ) : 0,
			'unlimited'     => 0 === $max_attempts,
			'questions'     => $this->get_attempt_questions( $quiz_id, $submission_id, false ),
		);

		/**
		 * Filters the start (or resume) response of a quiz attempt.
		 *
		 * @param array $response      Start response.
		 * @param int   $quiz_id       Quiz ID.
		 * @param int   $submission_id The in-progress submission.
		 * @param int   $user_id       Student.
		 */
		return rest_ensure_response( apply_filters( 'compro_quiz_start_response', $response, $quiz_id, $submission_id, $user_id ) );
	}

	/**
	 * Submit an attempt: grade, score, pass/fail, store, and return review.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function submit_quiz( $request ) {
		$quiz = $this->get_quiz_post( absint( $request['quiz_id'] ) );
		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}
		$quiz_id = (int) $quiz->ID;
		$user_id = get_current_user_id();

		global $wpdb;
		$submission_id = absint( $request['submission_id'] ?? 0 );
		$submission    = null;
		if ( $submission_id ) {
			$cache_key = compro_cache_key( 'Quiz::submit_quiz', array( $submission_id, $quiz_id, $user_id ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_row( $wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}compro_quiz_submissions WHERE id = %d AND quiz_id = %d AND user_id = %d",
					$submission_id,
					$quiz_id,
					$user_id
				) );
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$submission = $cached;
		}

		if ( ! $submission || 'completed' === $submission->status ) {
			// No valid in-progress attempt: re-check attempts and create one.
			$cache_key = compro_cache_key( 'Quiz::submit_quiz:2', array( $quiz_id, $user_id ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}compro_quiz_submissions WHERE quiz_id = %d AND user_id = %d AND status = 'completed'", $quiz_id, $user_id ) );
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$completed = (int) $cached;
			$max_attempts = $this->get_quiz_max_attempts( $quiz_id, $user_id );
			if ( $max_attempts > 0 && $completed >= $max_attempts ) {
				return new \WP_Error( 'no_attempts_left', __( 'You have used all your attempts for this quiz.', 'truecommunity' ), array( 'status' => 403 ) );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->insert(
				$wpdb->prefix . 'compro_quiz_submissions',
				array( 'quiz_id' => $quiz_id, 'user_id' => $user_id, 'attempt' => $completed + 1, 'status' => 'in_progress', 'started_at' => current_time( 'mysql' ) ),
				array( '%d', '%d', '%d', '%s', '%s' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
			$submission_id = (int) $wpdb->insert_id;
			$cache_key = compro_cache_key( 'Quiz::submit_quiz:3', array( $submission_id ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}compro_quiz_submissions WHERE id = %d", $submission_id ) );
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$submission = $cached;
		}

		$answers_input = $this->index_answers_by_question( (array) ( $request['answers'] ?? array() ) );
		$questions     = $this->get_attempt_questions( $quiz_id, (int) $submission->id, true );

		/**
		 * Filters the submitted answers before grading (e.g. to drop answers
		 * sent after a time limit ran out).
		 *
		 * @param array  $answers_input Answers indexed by question ID.
		 * @param int    $quiz_id       Quiz ID.
		 * @param object $submission    The in-progress submission row.
		 */
		$answers_input = (array) apply_filters( 'compro_quiz_submitted_answers', $answers_input, $quiz_id, $submission );

		$score     = 0;
		$max_score = 0;
		$review    = array();

		foreach ( $questions as $question ) {
			$qid          = (int) $question['id'];
			$points       = (int) $question['points'];
			$max_score   += $points;
			$user_answer  = $answers_input[ $qid ] ?? array();
			$graded       = $this->grade_question( $question, $user_answer );

			/**
			 * Filters one graded answer. Add-on question types grade themselves
			 * here; `points_awarded` may override the all-or-nothing default.
			 *
			 * @param array  $graded      { is_correct, selected_options, answer_text, display, points_awarded? }
			 * @param array  $question    Manager-shaped question.
			 * @param array  $user_answer The student's answer.
			 * @param object $submission  The submission row.
			 */
			$graded       = (array) apply_filters( 'compro_quiz_graded_answer', $graded, $question, $user_answer, $submission );
			$awarded      = isset( $graded['points_awarded'] ) ? max( 0, (int) $graded['points_awarded'] ) : ( ! empty( $graded['is_correct'] ) ? $points : 0 );
			$score       += $awarded;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->insert(
				$wpdb->prefix . 'compro_quiz_answers',
				array(
					'submission_id'    => (int) $submission->id,
					'question_id'      => $qid,
					'answer_text'      => $graded['answer_text'],
					'selected_options' => $graded['selected_options'],
					'is_correct'       => $graded['is_correct'] ? 1 : 0,
					'points_awarded'   => $awarded,
				),
				array( '%d', '%d', '%s', '%s', '%d', '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

			$review[] = array(
				'question_id'    => $qid,
				'question_type'  => $question['question_type'],
				'question_text'  => $question['question_text'],
				'points'         => $points,
				'points_awarded' => $awarded,
				'is_correct'     => (bool) $graded['is_correct'],
				'explanation'    => $this->get_review_explanation( $question, (bool) $graded['is_correct'] ),
				'correct'        => $question['correct'] ?? null,
				'your_answer'    => $graded['display'],
			);
		}

		$pass_score = (int) get_post_meta( $quiz_id, 'compro_quiz_pass_score', true );
		$percentage = $max_score > 0 ? ( $score / $max_score ) * 100 : 0;

		/**
		 * Filters whether a graded attempt passed (e.g. held back while answers
		 * wait for manual grading).
		 *
		 * @param bool   $passed     Percentage reached the pass mark.
		 * @param int    $quiz_id    Quiz ID.
		 * @param object $submission The submission row.
		 * @param array  $review     Per-question review.
		 */
		$passed     = (bool) apply_filters( 'compro_quiz_submission_passed', $percentage >= $pass_score, $quiz_id, $submission, $review );

		$time_taken = 0;
		if ( ! empty( $submission->started_at ) ) {
			$time_taken = max( 0, strtotime( current_time( 'mysql' ) ) - strtotime( $submission->started_at ) );
		}

		/**
		 * Filters the stored time taken of an attempt (e.g. capped at a time limit).
		 *
		 * @param int    $time_taken Elapsed seconds since the attempt started.
		 * @param int    $quiz_id    Quiz ID.
		 * @param object $submission The submission row.
		 */
		$time_taken = max( 0, (int) apply_filters( 'compro_quiz_time_taken', $time_taken, $quiz_id, $submission ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->update(
			$wpdb->prefix . 'compro_quiz_submissions',
			array(
				'score'        => $score,
				'max_score'    => $max_score,
				'passed'       => $passed ? 1 : 0,
				'status'       => 'completed',
				'time_taken'   => $time_taken,
				'completed_at' => current_time( 'mysql' ),
			),
			array( 'id' => (int) $submission->id ),
			array( '%d', '%d', '%d', '%s', '%d', '%s' ),
			array( '%d' )
		);
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		$cache_key = compro_cache_key( 'Quiz::submit_quiz:4', array( $quiz_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}compro_quiz_submissions WHERE quiz_id = %d AND user_id = %d AND status = 'completed'", $quiz_id, $user_id ) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$completed_count = (int) $cached;
		$max_attempts    = $this->get_quiz_max_attempts( $quiz_id, $user_id );

		/**
		 * Fires after a quiz attempt is graded and stored.
		 *
		 * @param int   $quiz_id Quiz that was submitted.
		 * @param int   $user_id User who submitted it.
		 * @param array $result  Score, max score, percentage, pass state and attempt number.
		 */
		do_action(
			'compro_quiz_submitted',
			$quiz_id,
			$user_id,
			array(
				'submission_id' => (int) $submission->id,
				'course_id'     => (int) get_post_field( 'post_parent', $quiz_id ),
				'score'         => $score,
				'max_score'     => $max_score,
				'percentage'    => round( $percentage, 2 ),
				'passed'        => (bool) $passed,
				'attempt'       => (int) $submission->attempt,
			)
		);

		$response = array(
			'submission_id' => (int) $submission->id,
			'score'         => $score,
			'max_score'     => $max_score,
			'percentage'    => round( $percentage, 2 ),
			'pass_score'    => $pass_score,
			'passed'        => $passed,
			'time_taken'    => $time_taken,
			'attempt'       => (int) $submission->attempt,
			'attempts_left' => $max_attempts > 0 ? max( 0, $max_attempts - $completed_count ) : 0,
			'unlimited'     => 0 === $max_attempts,
			'review'        => $review,
		);

		/**
		 * Filters the submit response of a graded attempt.
		 *
		 * @param array $response      Submit response.
		 * @param int   $quiz_id       Quiz ID.
		 * @param int   $submission_id Submission ID.
		 * @param int   $user_id       Student.
		 */
		return rest_ensure_response( apply_filters( 'compro_quiz_submit_response', $response, $quiz_id, (int) $submission->id, $user_id ) );
	}

	/**
	 * Get submissions for a quiz (managers), paginated and searchable by member.
	 *
	 * Cursor pagination on the submission id (DESC), matching the members list
	 * pattern; `search` matches the member's login/nicename/email/display name.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_results( $request ) {
		$quiz = $this->get_quiz_post( absint( $request['quiz_id'] ) );
		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}

		// (int), not absint(): a negative per_page must fall back to the default, not flip sign.
		$per_page     = isset( $request['per_page'] ) ? (int) $request['per_page'] : 20;
		$per_page     = $per_page > 0 ? min( $per_page, 100 ) : 20;
		$last_item_id = isset( $request['last_item_id'] ) && ! empty( $request['last_item_id'] ) ? absint( $request['last_item_id'] ) : 0;

		$query_args = array(
			'quiz_id'      => (int) $quiz->ID,
			'search'       => isset( $request['search'] ) ? sanitize_text_field( $request['search'] ) : '',
			'last_item_id' => $last_item_id,
		);

		$rows = $this->build_results_query( $per_page, $query_args );

		if ( empty( $rows ) ) {
			$stats = $this->get_results_stats( $query_args );

			return rest_ensure_response( array(
				'items' => array(),
				'meta'  => array(
					'total'         => $stats['total'],
					'total_items'   => $stats['total'],
					'average_score' => $stats['average_score'],
					'pass_count'    => $stats['pass_count'],
					'has_more'      => false,
				),
			) );
		}

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = $this->prepare_result_for_response( $row );
		}

		$meta_data = $this->get_results_metadata( $last_item_id, $per_page, $query_args );

		$total = isset( $meta_data['total_items'] ) ? $meta_data['total_items'] : 0;

		$meta = array(
			'total'         => $total,
			'total_items'   => $total,
			'average_score' => isset( $meta_data['average_score'] ) ? $meta_data['average_score'] : 0,
			'pass_count'    => isset( $meta_data['pass_count'] ) ? $meta_data['pass_count'] : 0,
			'has_more'      => isset( $meta_data['has_more'] ) ? $meta_data['has_more'] : false,
		);
		if ( isset( $meta_data['last_item_id'] ) && ! empty( $meta_data['last_item_id'] ) && $meta['has_more'] ) {
			$meta['last_item_id'] = $meta_data['last_item_id'];
		}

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
	 * Get the current user's own attempts and latest review.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_my_result( $request ) {
		$quiz = $this->get_quiz_post( absint( $request['quiz_id'] ) );
		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}
		$quiz_id = (int) $quiz->ID;
		$user_id = get_current_user_id();

		global $wpdb;
		$cache_key = compro_cache_key( 'Quiz::get_my_result', array( $quiz_id, $user_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}compro_quiz_submissions WHERE quiz_id = %d AND user_id = %d AND status = 'completed' ORDER BY id DESC",
				$quiz_id,
				$user_id
			) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$rows = compro_cache_copy( $cached );

		$attempts = array();
		foreach ( $rows as $row ) {
			$attempts[] = array(
				'submission_id' => (int) $row->id,
				'attempt'       => (int) $row->attempt,
				'score'         => (int) $row->score,
				'max_score'     => (int) $row->max_score,
				'percentage'    => $row->max_score > 0 ? round( ( $row->score / $row->max_score ) * 100, 2 ) : 0,
				'passed'        => (bool) $row->passed,
				'time_taken'    => (int) $row->time_taken,
				'completed_at'  => $row->completed_at,
			);
		}

		$max_attempts = $this->get_quiz_max_attempts( $quiz_id, $user_id );
		$latest       = $rows[0] ?? null;

		return rest_ensure_response( array(
			'attempts'      => $attempts,
			'attempts_used' => count( $attempts ),
			'attempts_left' => $max_attempts > 0 ? max( 0, $max_attempts - count( $attempts ) ) : 0,
			'unlimited'     => 0 === $max_attempts,
			'review'        => $latest ? $this->build_review( (int) $latest->id, $quiz_id ) : array(),
			// Latest attempt shaped like the submit response, so an open result screen can refresh after grading.
			'latest'        => $latest ? $this->build_result_response( $latest, $quiz_id, $user_id, $max_attempts, count( $attempts ) ) : null,
		) );
	}

	/* --------------------------------------------------------------------- *
	 * Helpers
	 * --------------------------------------------------------------------- */

	/**
	 * Resolve a quiz post, validating its type.
	 *
	 * @param int $quiz_id Quiz post ID.
	 * @return \WP_Post|\WP_Error
	 */
	private function get_quiz_post( int $quiz_id ) {
		$quiz = $quiz_id ? get_post( $quiz_id ) : null;
		if ( ! $quiz || 'compro-quiz' !== $quiz->post_type ) {
			return new \WP_Error( 'rest_quiz_not_found', __( 'Quiz not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}
		return $quiz;
	}

	/**
	 * Whether the current user can manage quizzes for a course.
	 *
	 * @param int $course_id Course post ID.
	 * @return bool
	 */
	private function current_user_can_manage_quiz( int $course_id ): bool {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		$user_id = get_current_user_id();
		return $this->current_user_is_course_admin( $course_id ) || $this->is_user_course_instructor( $course_id, $user_id );
	}

	/**
	 * Whether a user is an active member of a course.
	 *
	 * @param int $course_id Course post ID.
	 * @param int $user_id   User ID.
	 * @return bool
	 */
	private function is_active_course_member( int $course_id, int $user_id ): bool {
		if ( ! $course_id || ! $user_id ) {
			return false;
		}
		global $wpdb;
		$cache_key = compro_cache_key( 'Quiz::is_active_course_member', array( $course_id, $user_id ) );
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
	 * Effective attempt limit for a quiz and user (0 = unlimited).
	 *
	 * Reads the quiz's configured limit, then lets add-ons override it per user
	 * — e.g. TrueCommunity Plus caps a challenge exam at a single attempt.
	 *
	 * @param int $quiz_id Quiz post ID.
	 * @param int $user_id User ID.
	 * @return int
	 */
	private function get_quiz_max_attempts( int $quiz_id, int $user_id ): int {
		$max_attempts = (int) get_post_meta( $quiz_id, 'compro_quiz_max_attempts', true );

		/**
		 * Filters a quiz's effective attempt limit for a user.
		 *
		 * @param int $max_attempts Configured attempt limit (0 = unlimited).
		 * @param int $quiz_id      Quiz post ID.
		 * @param int $user_id      User ID.
		 */
		return (int) apply_filters( 'compro_quiz_max_attempts', $max_attempts, $quiz_id, $user_id );
	}

	/**
	 * Persist quiz settings (pass score, max attempts) from a request.
	 *
	 * @param int              $quiz_id Quiz post ID.
	 * @param \WP_REST_Request $request Request object.
	 * @return void
	 */
	private function save_quiz_settings( int $quiz_id, $request ): void {
		if ( isset( $request['pass_score'] ) ) {
			update_post_meta( $quiz_id, 'compro_quiz_pass_score', min( 100, max( 0, absint( $request['pass_score'] ) ) ) );
		}
		if ( isset( $request['max_attempts'] ) ) {
			update_post_meta( $quiz_id, 'compro_quiz_max_attempts', max( 0, absint( $request['max_attempts'] ) ) );
		}
		if ( isset( $request['trigger_type'] ) ) {
			$trigger_type = sanitize_text_field( $request['trigger_type'] );
			if ( ! in_array( $trigger_type, array( 'none', 'after_lesson', 'after_section', 'after_course', 'after_topic' ), true ) ) {
				$trigger_type = 'none';
			}
			update_post_meta( $quiz_id, 'compro_quiz_trigger_type', $trigger_type );

			// Store only the placement list that matches the chosen trigger, clearing the others.
			// A quiz lives in exactly one place, so keep at most a single lesson / section.
			$lessons  = ( 'after_lesson' === $trigger_type ) ? array_values( array_unique( array_map( 'absint', (array) ( $request['trigger_lessons'] ?? array() ) ) ) ) : array();
			$sections = ( 'after_section' === $trigger_type ) ? array_values( array_unique( array_map( 'absint', (array) ( $request['trigger_sections'] ?? array() ) ) ) ) : array();
			$topics   = ( 'after_topic' === $trigger_type ) ? array_values( array_unique( array_map( 'absint', (array) ( $request['trigger_topics'] ?? array() ) ) ) ) : array();
			$lessons  = array_slice( $lessons, 0, 1 );
			$sections = array_slice( $sections, 0, 1 );
			$topics   = array_slice( $topics, 0, 1 );
			update_post_meta( $quiz_id, 'compro_quiz_trigger_lessons', $lessons );
			update_post_meta( $quiz_id, 'compro_quiz_trigger_sections', $sections );
			update_post_meta( $quiz_id, 'compro_quiz_trigger_topics', $topics );
		}
	}

	/**
	 * Resolve a quiz's trigger type, defaulting to "none" (not placed).
	 *
	 * @param int $quiz_id Quiz post ID.
	 * @return string One of none, after_lesson, after_section, after_course, after_topic.
	 */
	private function get_quiz_trigger_type( int $quiz_id ): string {
		$type = get_post_meta( $quiz_id, 'compro_quiz_trigger_type', true );
		return in_array( $type, array( 'none', 'after_lesson', 'after_section', 'after_course', 'after_topic' ), true ) ? $type : 'none';
	}

	/**
	 * Build the response shape for a quiz.
	 *
	 * @param \WP_Post $quiz       Quiz post.
	 * @param bool     $is_manager Whether the viewer manages the course.
	 * @return array
	 */
	private function prepare_quiz_for_response( \WP_Post $quiz, bool $is_manager = false ): array {
		$quiz_id = (int) $quiz->ID;
		global $wpdb;
		$cache_key = compro_cache_key( 'Quiz::prepare_quiz_for_response', array( $quiz_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}compro_quiz_questions WHERE quiz_id = %d AND status = 'active'", $quiz_id ) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$question_count = (int) $cached;

		$data = array(
			'id'             => $quiz_id,
			'title'          => compro_plain_title( $quiz_id ),
			'course_id'      => (int) $quiz->post_parent,
			'status'         => $quiz->post_status,
			'pass_score'     => (int) get_post_meta( $quiz_id, 'compro_quiz_pass_score', true ),
			'max_attempts'   => (int) get_post_meta( $quiz_id, 'compro_quiz_max_attempts', true ),
			'trigger_type'   => $this->get_quiz_trigger_type( $quiz_id ),
			'trigger_lessons' => array_map( 'absint', (array) get_post_meta( $quiz_id, 'compro_quiz_trigger_lessons', true ) ),
			'trigger_sections' => array_map( 'absint', (array) get_post_meta( $quiz_id, 'compro_quiz_trigger_sections', true ) ),
			'trigger_topics' => array_values( array_filter( array_map( 'absint', (array) get_post_meta( $quiz_id, 'compro_quiz_trigger_topics', true ) ) ) ),
			'question_count' => $question_count,
			'can_manage'     => $is_manager,
			'can_take'       => $is_manager || $this->is_active_course_member( (int) $quiz->post_parent, get_current_user_id() ),
			'date'           => $quiz->post_date,
		);

		// Member-specific attempt info.
		$user_id = get_current_user_id();
		if ( $user_id ) {
			$cache_key = compro_cache_key( 'Quiz::prepare_quiz_for_response:2', array( $quiz_id, $user_id ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}compro_quiz_submissions WHERE quiz_id = %d AND user_id = %d AND status = 'completed'", $quiz_id, $user_id ) );
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$completed = (int) $cached;
			$cache_key = compro_cache_key( 'Quiz::prepare_quiz_for_response:3', array( $quiz_id, $user_id ) );
			$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
				$cached = $wpdb->get_row( $wpdb->prepare( "SELECT score, max_score, passed FROM {$wpdb->prefix}compro_quiz_submissions WHERE quiz_id = %d AND user_id = %d AND status = 'completed' ORDER BY (CASE WHEN max_score > 0 THEN score/max_score ELSE 0 END) DESC LIMIT 1", $quiz_id, $user_id ) );
				wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
			}
			$best = $cached;
			$data['attempts_used'] = $completed;
			$data['best_passed']   = $best ? (bool) $best->passed : false;
			$data['best_percentage'] = ( $best && $best->max_score > 0 ) ? round( ( $best->score / $best->max_score ) * 100, 2 ) : null;
		}

		/**
		 * Filters a quiz's REST response.
		 *
		 * @param array    $data       Quiz data.
		 * @param \WP_Post $quiz       Quiz post.
		 * @param bool     $is_manager Whether the viewer manages the course.
		 */
		return (array) apply_filters( 'compro_quiz_response_data', $data, $quiz, $is_manager );
	}

	/**
	 * Load all questions for a quiz, shaped for managers (reveal) or members.
	 *
	 * @param int  $quiz_id Quiz post ID.
	 * @param bool $reveal  Whether to include correct-answer data.
	 * @return array
	 */
	private function get_quiz_questions( int $quiz_id, bool $reveal ): array {
		global $wpdb;
		$cache_key = compro_cache_key( 'Quiz::get_quiz_questions', array( $quiz_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}compro_quiz_questions WHERE quiz_id = %d AND status = 'active' ORDER BY menu_order ASC, id ASC",
				$quiz_id
			) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$rows = compro_cache_copy( $cached );
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = $this->shape_question( $row, $reveal );
		}
		return $out;
	}

	/**
	 * Get a single question shaped for a manager.
	 *
	 * @param int  $question_id Question ID.
	 * @param bool $reveal      Whether to include correct-answer data.
	 * @return array|null
	 */
	private function get_single_question( int $question_id, bool $reveal ) {
		global $wpdb;
		$cache_key = compro_cache_key( 'Quiz::get_single_question', array( $question_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}compro_quiz_questions WHERE id = %d", $question_id ) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$row = $cached;
		return $row ? $this->shape_question( $row, $reveal ) : null;
	}

	/**
	 * Get a raw question row scoped to a quiz.
	 *
	 * @param int $question_id Question ID.
	 * @param int $quiz_id     Quiz ID.
	 * @return object|null
	 */
	private function get_question_row( int $question_id, int $quiz_id ) {
		global $wpdb;
		$cache_key = compro_cache_key( 'Quiz::get_question_row', array( $question_id, $quiz_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}compro_quiz_questions WHERE id = %d AND quiz_id = %d", $question_id, $quiz_id ) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return $cached;
	}

	/**
	 * Shape a question row + its options into a response array.
	 *
	 * When $reveal is false the output is take-safe: no is_correct flags, no
	 * match_text, no explanation; choice/sorting/matching options are shuffled.
	 *
	 * @param object $row    Question row.
	 * @param bool   $reveal Whether to include correct-answer data.
	 * @return array
	 */
	private function shape_question( $row, bool $reveal ): array {
		global $wpdb;
		$question_id = (int) $row->id;
		$type        = $row->question_type;
		$cache_key = compro_cache_key( 'Quiz::shape_question', array( $question_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}compro_quiz_options WHERE question_id = %d ORDER BY menu_order ASC, id ASC",
				$question_id
			) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$options = compro_cache_copy( $cached );

		$data = array(
			'id'            => $question_id,
			'quiz_id'       => (int) $row->quiz_id,
			'question_type' => $type,
			'question_text' => $row->question_text,
			'points'        => (int) $row->points,
			'menu_order'    => (int) $row->menu_order,
		);

		if ( $reveal ) {
			$data['explanation']           = (string) $row->explanation;
			$data['incorrect_explanation'] = (string) ( $row->incorrect_explanation ?? '' );

			switch ( $type ) {
				case 'single':
				case 'multiple':
				case 'truefalse':
					$data['options'] = array_map( static function ( $o ) {
						return array( 'id' => (int) $o->id, 'text' => $o->option_text, 'is_correct' => (bool) $o->is_correct );
					}, $options );
					$data['correct'] = array_values( array_map( 'intval', wp_list_pluck( array_filter( $options, static function ( $o ) { return (int) $o->is_correct; } ), 'id' ) ) );
					break;
				case 'short':
					$data['options'] = array_map( static function ( $o ) { return array( 'id' => (int) $o->id, 'text' => $o->option_text ); }, $options );
					$data['correct'] = wp_list_pluck( $options, 'option_text' );
					break;
				case 'fillblank':
					$data['options'] = array_map( static function ( $o ) { return array( 'id' => (int) $o->id, 'index' => (int) $o->menu_order, 'text' => $o->option_text ); }, $options );
					$data['correct'] = wp_list_pluck( $options, 'option_text' );
					$data['blanks']  = count( $options );
					break;
				case 'sorting':
					$data['options'] = array_map( static function ( $o ) { return array( 'id' => (int) $o->id, 'text' => $o->option_text, 'order' => (int) $o->menu_order ); }, $options );
					$data['correct'] = array_values( array_map( 'intval', wp_list_pluck( $options, 'id' ) ) );
					break;
				case 'matching':
					$data['options'] = array_map( static function ( $o ) { return array( 'id' => (int) $o->id, 'prompt' => $o->option_text, 'match' => $o->match_text ); }, $options );
					break;
			}
			return $this->filter_shaped_question( $data, $row, $options, $reveal );
		}

		// Take-safe shapes.
		switch ( $type ) {
			case 'single':
			case 'multiple':
			case 'truefalse':
				$opts = array_map( static function ( $o ) { return array( 'id' => (int) $o->id, 'text' => $o->option_text ); }, $options );
				if ( 'truefalse' !== $type ) {
					shuffle( $opts );
				}
				$data['options'] = $opts;
				break;
			case 'short':
				// No options exposed.
				break;
			case 'fillblank':
				$data['blanks'] = count( $options );
				break;
			case 'sorting':
				$opts = array_map( static function ( $o ) { return array( 'id' => (int) $o->id, 'text' => $o->option_text ); }, $options );
				shuffle( $opts );
				$data['options'] = $opts;
				break;
			case 'matching':
				$prompts = array_map( static function ( $o ) { return array( 'id' => (int) $o->id, 'prompt' => $o->option_text ); }, $options );
				$matches = wp_list_pluck( $options, 'match_text' );
				shuffle( $matches );
				$data['prompts'] = $prompts;
				$data['matches'] = array_values( $matches );
				break;
		}

		return $this->filter_shaped_question( $data, $row, $options, $reveal );
	}

	/**
	 * Replace a question's options with a normalized input set.
	 *
	 * Input items: { text, is_correct?, match_text? }. menu_order is the array
	 * index (used as blank index and as the correct sort order).
	 *
	 * @param int    $question_id Question ID.
	 * @param string $type        Question type.
	 * @param array  $options     Normalized option input.
	 * @return void
	 */
	private function save_question_options( int $question_id, string $type, array $options ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete( $wpdb->prefix . 'compro_quiz_options', array( 'question_id' => $question_id ), array( '%d' ) );
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );

		if ( ! in_array( $type, self::$question_types, true ) ) {
			/**
			 * Store the options of an add-on question type (one added through
			 * `compro_quiz_question_types`). The old options are already removed.
			 *
			 * @param int    $question_id Question ID.
			 * @param string $type        Question type.
			 * @param array  $options     Raw option input.
			 */
			do_action( 'compro_quiz_save_question_options', $question_id, $type, $options );
			return;
		}

		$index = 0;
		foreach ( $options as $option ) {
			$option = (array) $option;
			$text   = sanitize_text_field( $option['text'] ?? ( $option['prompt'] ?? '' ) );
			if ( '' === $text && 'matching' !== $type ) {
				continue;
			}

			$match_text = null;
			if ( 'matching' === $type ) {
				$match_text = sanitize_text_field( $option['match_text'] ?? ( $option['match'] ?? '' ) );
			}

			$is_correct = 0;
			if ( in_array( $type, array( 'single', 'multiple', 'truefalse' ), true ) ) {
				$is_correct = ! empty( $option['is_correct'] ) ? 1 : 0;
			} elseif ( in_array( $type, array( 'short', 'fillblank' ), true ) ) {
				$is_correct = 1;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->insert(
				$wpdb->prefix . 'compro_quiz_options',
				array(
					'question_id' => $question_id,
					'option_text' => $text,
					'match_text'  => $match_text,
					'is_correct'  => $is_correct,
					'menu_order'  => $index,
				),
				array( '%d', '%s', '%s', '%d', '%d' )
			);
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
			++$index;
		}
	}

	/**
	 * Index a submitted answers array by question_id.
	 *
	 * @param array $answers Raw answers input.
	 * @return array
	 */
	private function index_answers_by_question( array $answers ): array {
		$out = array();
		foreach ( $answers as $answer ) {
			$answer = (array) $answer;
			$qid    = absint( $answer['question_id'] ?? 0 );
			if ( $qid ) {
				$out[ $qid ] = $answer;
			}
		}
		return $out;
	}

	/**
	 * Grade a single question against the user's answer.
	 *
	 * Returns is_correct plus the persisted answer fields and a display value
	 * for the review.
	 *
	 * @param array $question    Manager-shaped question (with correct data).
	 * @param array $user_answer The user's submitted answer for this question.
	 * @return array { is_correct, selected_options, answer_text, display }
	 */
	private function grade_question( array $question, array $user_answer ): array {
		$type             = $question['question_type'];
		$is_correct       = false;
		$selected_options = '';
		$answer_text      = '';
		$display          = '';

		switch ( $type ) {
			case 'single':
			case 'truefalse':
			case 'multiple':
				$selected = array_values( array_unique( array_map( 'absint', (array) ( $user_answer['selected'] ?? array() ) ) ) );
				sort( $selected );
				$correct = array_values( array_unique( array_map( 'absint', (array) ( $question['correct'] ?? array() ) ) ) );
				sort( $correct );
				$is_correct       = ! empty( $correct ) && $selected === $correct;
				$selected_options = implode( ',', $selected );
				$labels           = array();
				$by_id            = array();
				foreach ( (array) ( $question['options'] ?? array() ) as $o ) {
					$by_id[ (int) $o['id'] ] = $o['text'];
				}
				foreach ( $selected as $sid ) {
					if ( isset( $by_id[ $sid ] ) ) {
						$labels[] = $by_id[ $sid ];
					}
				}
				$display = implode( ', ', $labels );
				break;

			case 'short':
				$answer_text = sanitize_text_field( $user_answer['text'] ?? '' );
				$display     = $answer_text;
				$norm        = strtolower( trim( $answer_text ) );
				$accepted    = array();
				foreach ( (array) ( $question['correct'] ?? array() ) as $acc ) {
					foreach ( explode( '|', (string) $acc ) as $part ) {
						$accepted[] = strtolower( trim( $part ) );
					}
				}
				$is_correct = '' !== $norm && in_array( $norm, $accepted, true );
				break;

			case 'fillblank':
				$blanks      = array_map( 'sanitize_text_field', (array) ( $user_answer['blanks'] ?? array() ) );
				$answer_text = implode( ' | ', $blanks );
				$display     = $answer_text;
				$correct     = array_values( (array) ( $question['correct'] ?? array() ) );
				$is_correct  = ! empty( $correct );
				foreach ( $correct as $i => $accepted_raw ) {
					$accepted = array_map( static function ( $p ) { return strtolower( trim( $p ) ); }, explode( '|', (string) $accepted_raw ) );
					$given    = strtolower( trim( $blanks[ $i ] ?? '' ) );
					if ( ! in_array( $given, $accepted, true ) ) {
						$is_correct = false;
						break;
					}
				}
				break;

			case 'sorting':
				$order            = array_map( 'absint', (array) ( $user_answer['order'] ?? array() ) );
				$selected_options = implode( ',', $order );
				$correct          = array_map( 'absint', (array) ( $question['correct'] ?? array() ) );
				$is_correct       = ! empty( $correct ) && $order === $correct;
				$by_id            = array();
				foreach ( (array) ( $question['options'] ?? array() ) as $o ) {
					$by_id[ (int) $o['id'] ] = $o['text'];
				}
				$display = implode( ' → ', array_map( static function ( $id ) use ( $by_id ) { return $by_id[ $id ] ?? ''; }, $order ) );
				break;

			case 'matching':
				$pairs            = (array) ( $user_answer['pairs'] ?? array() );
				$selected_options = wp_json_encode( $pairs );
				$is_correct       = true;
				$display_parts    = array();
				$options          = (array) ( $question['options'] ?? array() );
				if ( empty( $options ) ) {
					$is_correct = false;
				}
				foreach ( $options as $o ) {
					$pid      = (int) $o['id'];
					$chosen   = strtolower( trim( (string) ( $pairs[ $pid ] ?? '' ) ) );
					$expected = strtolower( trim( (string) ( $o['match'] ?? '' ) ) );
					$display_parts[] = $o['prompt'] . ' → ' . ( $pairs[ $pid ] ?? '' );
					if ( $chosen !== $expected ) {
						$is_correct = false;
					}
				}
				$display = implode( '; ', $display_parts );
				break;
		}

		return array(
			'is_correct'       => $is_correct,
			'selected_options' => $selected_options,
			'answer_text'      => $answer_text,
			'display'          => $display,
		);
	}

	/**
	 * Build a review array for a completed submission.
	 *
	 * @param int $submission_id Submission ID.
	 * @param int $quiz_id       Quiz ID.
	 * @return array
	 */
	private function build_review( int $submission_id, int $quiz_id ): array {
		global $wpdb;
		$cache_key = compro_cache_key( 'Quiz::build_review', array( $submission_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}compro_quiz_answers WHERE submission_id = %d",
				$submission_id
			), OBJECT_K );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$answers = compro_cache_copy( $cached );

		$questions = $this->get_attempt_questions( $quiz_id, $submission_id, true );
		$review    = array();
		foreach ( $questions as $question ) {
			$qid = (int) $question['id'];
			$ans = null;
			foreach ( $answers as $a ) {
				if ( (int) $a->question_id === $qid ) {
					$ans = $a;
					break;
				}
			}
			$review[] = array(
				'question_id'    => $qid,
				'question_type'  => $question['question_type'],
				'question_text'  => $question['question_text'],
				'points'         => (int) $question['points'],
				'points_awarded' => $ans ? (int) $ans->points_awarded : 0,
				'is_correct'     => $ans ? (bool) $ans->is_correct : false,
				'explanation'    => $this->get_review_explanation( $question, $ans && (bool) $ans->is_correct ),
				'correct'        => $question['correct'] ?? null,
				'your_answer'    => $ans ? ( $ans->answer_text !== '' && null !== $ans->answer_text ? $ans->answer_text : $ans->selected_options ) : '',
			);
		}
		return $review;
	}

	/**
	 * Standard authentication error.
	 *
	 * @return \WP_Error
	 */
	private function quiz_auth_error() {
		return new \WP_Error( 'rest_forbidden', __( 'You must be logged in.', 'truecommunity' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Standard forbidden error.
	 *
	 * @return \WP_Error
	 */
	private function quiz_forbidden_error() {
		return new \WP_Error( 'rest_forbidden', __( 'You do not have permission to do this.', 'truecommunity' ), array( 'status' => 403 ) );
	}

	/**
	 * Quiz not found error (also used for drafts the user cannot see).
	 *
	 * @return \WP_Error
	 */
	private function quiz_not_found_error() {
		return new \WP_Error( 'rest_quiz_not_found', __( 'Quiz not found.', 'truecommunity' ), array( 'status' => 404 ) );
	}

	/**
	 * Filter the posts WHERE clause for the quiz list: title search and
	 * cursor-based pagination.
	 *
	 * Quizzes are ordered by menu_order, not by date, so the cursor is the
	 * position of the previous page's last quiz, with the ID breaking ties
	 * between quizzes that share a menu_order.
	 *
	 * @param string    $where The WHERE clause of the query.
	 * @param \WP_Query $query The query object.
	 * @return string Modified WHERE clause.
	 */
	public function filter_quizzes_where( $where, $query ) {
		global $wpdb;

		if ( ! empty( $query->query_vars['quiz_title_search'] ) ) {
			$like   = '%' . $wpdb->esc_like( (string) $query->query_vars['quiz_title_search'] ) . '%';
			$where .= $wpdb->prepare( " AND {$wpdb->posts}.post_title LIKE %s", $like );
		}

		if ( isset( $query->query_vars['last_item_id'] ) && $query->query_vars['last_item_id'] > 0 ) {
			$last_item_id = absint( $query->query_vars['last_item_id'] );
			$last_order   = (int) get_post_field( 'menu_order', $last_item_id );

			$where .= $wpdb->prepare(
				" AND ( {$wpdb->posts}.menu_order > %d OR ( {$wpdb->posts}.menu_order = %d AND {$wpdb->posts}.ID > %d ) )",
				$last_order,
				$last_order,
				$last_item_id
			);
		}

		return $where;
	}

	/**
	 * Build the query for a course's quizzes, with optional cursor pagination.
	 *
	 * Shared by the collection handler and by {@see get_quizzes_metadata()}, so
	 * both always page over exactly the same set of quizzes.
	 *
	 * @param int   $per_page Number of quizzes per page (-1 for all).
	 * @param array $args     Optional query args: course_id, post_status, exclude_ids, search, last_item_id.
	 * @return \WP_Query Query object.
	 */
	private function build_quizzes_query( int $per_page, array $args = array() ): \WP_Query {
		$course_id    = isset( $args['course_id'] ) ? absint( $args['course_id'] ) : 0;
		$last_item_id = isset( $args['last_item_id'] ) ? absint( $args['last_item_id'] ) : 0;
		$statuses     = ! empty( $args['post_status'] ) ? (array) $args['post_status'] : array( 'publish' );
		$excluded     = isset( $args['exclude_ids'] ) ? array_map( 'absint', (array) $args['exclude_ids'] ) : array();
		$search       = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';

		$query_args = array(
			'post_type'              => 'compro-quiz',
			'post_parent'            => $course_id,
			'post_status'            => $statuses,
			'posts_per_page'         => $per_page,
			'orderby'                => array(
				'menu_order' => 'ASC',
				'ID'         => 'ASC',
			),
			'update_post_term_cache' => false,
		);

		if ( ! empty( $excluded ) ) {
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Only add-on challenge exams (one per course); SQL keeps cursor paging and totals exact.
			$query_args['post__not_in'] = $excluded;
		}

		// Both are resolved in the WHERE clause, so counting and paging stay in SQL.
		if ( '' !== $search ) {
			$query_args['quiz_title_search'] = $search;
		}

		if ( $last_item_id > 0 ) {
			$query_args['last_item_id'] = $last_item_id;
		}

		$needs_where = ( '' !== $search || $last_item_id > 0 );

		if ( $needs_where ) {
			add_filter( 'posts_where', array( $this, 'filter_quizzes_where' ), 10, 2 );
		}

		$query = new \WP_Query( $query_args );

		if ( $needs_where ) {
			remove_filter( 'posts_where', array( $this, 'filter_quizzes_where' ), 10 );
		}

		return $query;
	}

	/**
	 * Get total count of quizzes in a course.
	 *
	 * @param array $args Optional. Query args: course_id, post_status, exclude_ids, search.
	 * @return int Total count of quizzes.
	 */
	private function get_quizzes_total( array $args = array() ): int {
		$query = $this->build_quizzes_query( 1, $this->normalize_quizzes_args( $args ) );
		return (int) $query->found_posts;
	}

	/**
	 * Normalize the shared quiz-list args, dropping the cursor so counting and
	 * paging always describe the same set of quizzes.
	 *
	 * @param array $args Query args: course_id, post_status, exclude_ids, search.
	 * @return array Normalized args.
	 */
	private function normalize_quizzes_args( array $args = array() ): array {
		return array(
			'course_id'   => isset( $args['course_id'] ) ? absint( $args['course_id'] ) : 0,
			'post_status' => ! empty( $args['post_status'] ) ? (array) $args['post_status'] : array( 'publish' ),
			'exclude_ids' => isset( $args['exclude_ids'] ) ? array_map( 'absint', (array) $args['exclude_ids'] ) : array(),
			'search'      => isset( $args['search'] ) ? (string) $args['search'] : '',
		);
	}

	/**
	 * Get metadata for a course's quizzes (can be used without an API request).
	 *
	 * @param int   $last_item_id Optional. Last quiz ID to calculate has_more.
	 * @param int   $per_page     Optional. Number of quizzes per page (-1 for all).
	 * @param array $args         Optional. Query args: course_id, post_status, exclude_ids, search.
	 * @return array Array with 'total_items', 'has_more', 'last_item_id' on success.
	 */
	public function get_quizzes_metadata( int $last_item_id = 0, int $per_page = -1, array $args = array() ): array {
		$meta_args = $this->normalize_quizzes_args( $args );

		$total = $this->get_quizzes_total( $meta_args );

		$has_more             = false;
		$current_page_last_id = null;

		// per_page = -1 returns the whole course, so there is never a next page.
		if ( $per_page < 1 ) {
			return array(
				'total_items' => $total,
				'has_more'    => false,
			);
		}

		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			$query_args  = array_merge( $meta_args, array( 'last_item_id' => $last_item_id ) );
			$check_query = $this->build_quizzes_query( $per_page + 1, $query_args );
			$has_more    = count( $check_query->posts ) > $per_page;

			if ( $has_more && ! empty( $check_query->posts ) && count( $check_query->posts ) > $per_page ) {
				$current_page_last_id = isset( $check_query->posts[ $per_page - 1 ]->ID )
					? (int) $check_query->posts[ $per_page - 1 ]->ID
					: null;
			}
		} else {
			$has_more = $total > $per_page;

			if ( $has_more ) {
				$check_query = $this->build_quizzes_query( $per_page, $meta_args );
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
	 * Normalize the shared submission-list args, dropping the cursor and
	 * resolving a member search to user ids once, so the page, the count and the
	 * aggregates all describe the same set of submissions.
	 *
	 * @param array $args Query args: quiz_id, search, user_ids.
	 * @return array Normalized args.
	 */
	private function normalize_results_args( array $args = array() ): array {
		$normalized = array(
			'quiz_id'  => isset( $args['quiz_id'] ) ? absint( $args['quiz_id'] ) : 0,
			'search'   => isset( $args['search'] ) ? trim( (string) $args['search'] ) : '',
			'user_ids' => isset( $args['user_ids'] ) ? array_map( 'absint', (array) $args['user_ids'] ) : array(),
		);

		if ( '' !== $normalized['search'] && empty( $normalized['user_ids'] ) ) {
			$user_query = new \WP_User_Query( array(
				'search'         => '*' . $normalized['search'] . '*',
				'search_columns' => compro_user_search_columns(),
				'fields'         => 'ID',
				'number'         => 0,
			) );

			$normalized['user_ids'] = array_map( 'absint', (array) $user_query->get_results() );
		}

		return $normalized;
	}

	/**
	 * Build the filter values shared by the submission page and its aggregates.
	 *
	 * Matches the static filter "quiz_id = %d AND ( %d = 0 OR FIND_IN_SET( user_id, %s ) )";
	 * a search that matched no member leaves the ID list empty, so it matches nothing.
	 *
	 * @param array $args Normalized args: quiz_id, search, user_ids.
	 * @return array Values for the filter placeholders.
	 */
	private function build_results_where( array $args = array() ): array {
		return array(
			isset( $args['quiz_id'] ) ? absint( $args['quiz_id'] ) : 0,
			empty( $args['search'] ) ? 0 : 1,
			implode( ',', array_map( 'absint', isset( $args['user_ids'] ) ? (array) $args['user_ids'] : array() ) ),
		);
	}

	/**
	 * Build the query for a quiz's completed submissions, with optional cursor
	 * pagination.
	 *
	 * Shared by the collection handler and by {@see get_results_metadata()}, so
	 * both always page over exactly the same set of submissions.
	 *
	 * @param int   $per_page Number of submissions per page (-1 for all).
	 * @param array $args     Optional query args: quiz_id, search, user_ids, last_item_id.
	 * @return array Submission rows, newest first.
	 */
	private function build_results_query( int $per_page, array $args = array() ): array {
		global $wpdb;

		$last_item_id = isset( $args['last_item_id'] ) ? absint( $args['last_item_id'] ) : 0;
		list( $quiz_id, $has_search, $user_ids ) = $this->build_results_where( $this->normalize_results_args( $args ) );

		// Submissions are ordered by id DESC, so the cursor is simply the previous page's last submission id.
		$cache_key = compro_cache_key( 'Quiz::build_results_query', array( $quiz_id, $has_search, $user_ids, $last_item_id, $per_page ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i
					WHERE quiz_id = %d AND status = 'completed' AND ( %d = 0 OR FIND_IN_SET( user_id, %s ) ) AND ( %d = 0 OR id < %d )
					ORDER BY id DESC
					LIMIT %d",
					$wpdb->prefix . 'compro_quiz_submissions',
					$quiz_id,
					$has_search,
					$user_ids,
					$last_item_id,
					$last_item_id,
					$per_page > 0 ? $per_page : PHP_INT_MAX
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		return (array) compro_cache_copy( $cached );
	}

	/**
	 * Aggregates for a quiz's completed submissions: they cover the whole
	 * filtered set, not just the current page.
	 *
	 * @param array $args Optional. Query args: quiz_id, search, user_ids.
	 * @return array Array with 'total', 'pass_count', 'average_score'.
	 */
	private function get_results_stats( array $args = array() ): array {
		global $wpdb;

		list( $quiz_id, $has_search, $user_ids ) = $this->build_results_where( $this->normalize_results_args( $args ) );

		$cache_key = compro_cache_key( 'Quiz::get_results_stats', array( $quiz_id, $has_search, $user_ids ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COUNT(*) AS total,
						SUM(CASE WHEN passed = 1 THEN 1 ELSE 0 END) AS pass_count,
						AVG(CASE WHEN max_score > 0 THEN ( score / max_score ) * 100 ELSE 0 END) AS avg_score
					FROM %i
					WHERE quiz_id = %d AND status = 'completed' AND ( %d = 0 OR FIND_IN_SET( user_id, %s ) )",
					$wpdb->prefix . 'compro_quiz_submissions',
					$quiz_id,
					$has_search,
					$user_ids
				)
			);
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$stats = $cached;

		return array(
			'total'         => $stats ? (int) $stats->total : 0,
			'pass_count'    => $stats ? (int) $stats->pass_count : 0,
			'average_score' => $stats ? round( (float) $stats->avg_score, 2 ) : 0,
		);
	}

	/**
	 * Get metadata for a quiz's submissions (can be used without an API request).
	 *
	 * @param int   $last_item_id Optional. Last submission ID to calculate has_more.
	 * @param int   $per_page     Optional. Number of submissions per page (-1 for all).
	 * @param array $args         Optional. Query args: quiz_id, search, user_ids.
	 * @return array Array with 'total_items', 'pass_count', 'average_score', 'has_more', 'last_item_id' on success.
	 */
	public function get_results_metadata( int $last_item_id = 0, int $per_page = -1, array $args = array() ): array {
		$meta_args = $this->normalize_results_args( $args );

		$stats = $this->get_results_stats( $meta_args );
		$total = $stats['total'];

		$has_more             = false;
		$current_page_last_id = null;

		$return_array = array(
			'total_items'   => $total,
			'pass_count'    => $stats['pass_count'],
			'average_score' => $stats['average_score'],
		);

		// per_page = -1 returns every submission, so there is never a next page.
		if ( $per_page < 1 ) {
			$return_array['has_more'] = false;
			return $return_array;
		}

		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			$query_args = array_merge( $meta_args, array( 'last_item_id' => $last_item_id ) );
			$check_rows = $this->build_results_query( $per_page + 1, $query_args );
			$has_more   = count( $check_rows ) > $per_page;

			if ( $has_more && ! empty( $check_rows ) && count( $check_rows ) > $per_page ) {
				$current_page_last_id = isset( $check_rows[ $per_page - 1 ]->id )
					? (int) $check_rows[ $per_page - 1 ]->id
					: null;
			}
		} else {
			$has_more = $total > $per_page;

			if ( $has_more ) {
				$check_rows = $this->build_results_query( $per_page, $meta_args );
				if ( ! empty( $check_rows ) ) {
					$last_item            = end( $check_rows );
					$current_page_last_id = $last_item ? (int) $last_item->id : null;
				}
			}
		}

		$return_array['has_more'] = $has_more;

		if ( $has_more && ! empty( $current_page_last_id ) ) {
			$return_array['last_item_id'] = $current_page_last_id;
		}

		return $return_array;
	}

	/**
	 * Shape a submission row for the results response.
	 *
	 * @param object $row Submission row from the submissions table.
	 * @return array Response row.
	 */
	private function prepare_result_for_response( $row ): array {
		$user = get_userdata( (int) $row->user_id );

		/**
		 * Filters one row of a quiz's Results table.
		 *
		 * @param array  $item Response row.
		 * @param object $row  Submission row.
		 */
		return (array) apply_filters( 'compro_quiz_result_row', array(
			'id'            => (int) $row->id,
			'submission_id' => (int) $row->id,
			'user_id'       => (int) $row->user_id,
			'user_name'     => $user ? $user->display_name : __( 'Unknown', 'truecommunity' ),
			'attempt'       => (int) $row->attempt,
			'score'         => (int) $row->score,
			'max_score'     => (int) $row->max_score,
			'percentage'    => $row->max_score > 0 ? round( ( $row->score / $row->max_score ) * 100, 2 ) : 0,
			'passed'        => (bool) $row->passed,
			'time_taken'    => (int) $row->time_taken,
			'completed_at'  => $row->completed_at,
			'date'          => $row->completed_at,
		), $row );
	}

	/**
	 * Question types a quiz accepts: the built-in ones plus add-on types.
	 *
	 * @return string[]
	 */
	public function get_question_types(): array {
		/**
		 * Filters the accepted question types. Add-on types must also handle
		 * `compro_quiz_save_question_options`, `compro_quiz_shape_question` and
		 * `compro_quiz_graded_answer`.
		 *
		 * @param string[] $types Question type slugs.
		 */
		return array_values( array_unique( array_merge( self::$question_types, (array) apply_filters( 'compro_quiz_question_types', self::$question_types ) ) ) );
	}

	/**
	 * Questions of one attempt, in the order the student saw them. Defaults to
	 * every active question; add-ons may serve a random subset.
	 *
	 * @param int  $quiz_id       Quiz post ID.
	 * @param int  $submission_id Submission ID (0 when unknown).
	 * @param bool $reveal        Whether to include correct-answer data.
	 * @return array
	 */
	public function get_attempt_questions( int $quiz_id, int $submission_id, bool $reveal ): array {
		/**
		 * Filters the questions of one quiz attempt.
		 *
		 * @param array $questions     Shaped questions.
		 * @param int   $quiz_id       Quiz ID.
		 * @param int   $submission_id Submission ID.
		 * @param bool  $reveal        Whether correct-answer data is included.
		 */
		return array_values( (array) apply_filters( 'compro_quiz_attempt_questions', $this->get_quiz_questions( $quiz_id, $reveal ), $quiz_id, $submission_id, $reveal ) );
	}

	/**
	 * Run a shaped question through the add-on filter.
	 *
	 * @param array  $data    Shaped question.
	 * @param object $row     Question row.
	 * @param array  $options Option rows.
	 * @param bool   $reveal  Whether correct-answer data is included.
	 * @return array
	 */
	private function filter_shaped_question( array $data, $row, array $options, bool $reveal ): array {
		/**
		 * Filters a shaped question (manager or take-safe shape).
		 *
		 * @param array  $data    Shaped question.
		 * @param object $row     Question row.
		 * @param array  $options Option rows.
		 * @param bool   $reveal  Whether correct-answer data is included.
		 */
		return (array) apply_filters( 'compro_quiz_shape_question', $data, $row, $options, $reveal );
	}

	/**
	 * Add the incorrect_explanation column, since plugin updates do not re-run activation.
	 *
	 * @return void
	 */
	public function maybe_upgrade_questions_table(): void {
		global $wpdb;

		if ( self::QUESTIONS_DB_VERSION === get_option( self::QUESTIONS_DB_OPTION ) ) {
			return;
		}

		$table = $wpdb->prefix . 'compro_quiz_questions';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- One-time schema upgrade of a plugin table.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'incorrect_explanation' ) ) ) {
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN incorrect_explanation text NULL AFTER explanation', $table ) );
		}
		// phpcs:enable

		update_option( self::QUESTIONS_DB_OPTION, self::QUESTIONS_DB_VERSION );
	}

	/**
	 * Review text for an answer: the wrong-answer message when one is set and the answer is wrong.
	 *
	 * @param array $question   Manager-shaped question.
	 * @param bool  $is_correct Whether the answer was correct.
	 * @return string
	 */
	public function get_review_explanation( array $question, bool $is_correct ): string {
		$incorrect = (string) ( $question['incorrect_explanation'] ?? '' );

		return ! $is_correct && '' !== trim( $incorrect ) ? $incorrect : (string) ( $question['explanation'] ?? '' );
	}

	/**
	 * Delete a quiz's questions, options, submissions and answers when the quiz post is deleted.
	 *
	 * @param int $post_id Post ID being deleted.
	 * @return void
	 */
	public function delete_quiz_data( int $post_id ): void {
		$quiz = get_post( $post_id );
		if ( ! $quiz || 'compro-quiz' !== $quiz->post_type ) {
			return;
		}
		global $wpdb;
		$quiz_id = (int) $quiz->ID;

		// Collect question ids to clean up options.
		$cache_key = compro_cache_key( 'Quiz::delete_quiz', array( $quiz_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}compro_quiz_questions WHERE quiz_id = %d", $quiz_id ) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$question_ids = $cached;
		if ( ! empty( $question_ids ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE question_id IN (' . implode( ',', array_fill( 0, count( $question_ids ), '%d' ) ) . ')', array_merge( array( $wpdb->prefix . 'compro_quiz_options' ), array_map( 'absint', $question_ids ) ) ) );
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		}

		// Collect submission ids to clean up answers.
		$cache_key = compro_cache_key( 'Quiz::delete_quiz:2', array( $quiz_id ) );
		$cached    = wp_cache_get( $cache_key, COMPRO_CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$cached = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}compro_quiz_submissions WHERE quiz_id = %d", $quiz_id ) );
			wp_cache_set( $cache_key, $cached, COMPRO_CACHE_GROUP );
		}
		$submission_ids = $cached;
		if ( ! empty( $submission_ids ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE submission_id IN (' . implode( ',', array_fill( 0, count( $submission_ids ), '%d' ) ) . ')', array_merge( array( $wpdb->prefix . 'compro_quiz_answers' ), array_map( 'absint', $submission_ids ) ) ) );
			wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete( $wpdb->prefix . 'compro_quiz_questions', array( 'quiz_id' => $quiz_id ), array( '%d' ) );
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin custom table; no WP API available.
		$wpdb->delete( $wpdb->prefix . 'compro_quiz_submissions', array( 'quiz_id' => $quiz_id ), array( '%d' ) );
		wp_cache_delete( 'last_changed', COMPRO_CACHE_CHANGED_GROUP );
	}

	/**
	 * Build the submit-response shape for a stored attempt.
	 *
	 * @param object $row          Submission row.
	 * @param int    $quiz_id      Quiz ID.
	 * @param int    $user_id      Student.
	 * @param int    $max_attempts Allowed attempts (0 = unlimited).
	 * @param int    $completed    Completed attempts so far.
	 * @return array
	 */
	private function build_result_response( $row, int $quiz_id, int $user_id, int $max_attempts, int $completed ): array {
		$response = array(
			'submission_id' => (int) $row->id,
			'score'         => (int) $row->score,
			'max_score'     => (int) $row->max_score,
			'percentage'    => $row->max_score > 0 ? round( ( $row->score / $row->max_score ) * 100, 2 ) : 0,
			'pass_score'    => (int) get_post_meta( $quiz_id, 'compro_quiz_pass_score', true ),
			'passed'        => (bool) $row->passed,
			'time_taken'    => (int) $row->time_taken,
			'attempt'       => (int) $row->attempt,
			'attempts_left' => $max_attempts > 0 ? max( 0, $max_attempts - $completed ) : 0,
			'unlimited'     => 0 === $max_attempts,
			'review'        => $this->build_review( (int) $row->id, $quiz_id ),
		);

		/** This filter is documented in inc/classes/courses/class-quiz.php (submit_quiz). */
		return (array) apply_filters( 'compro_quiz_submit_response', $response, $quiz_id, (int) $row->id, $user_id );
	}
}
