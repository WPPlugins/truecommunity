<?php
/**
 * Compro Courses post type handler.
 *
 * @package Compro
 */

namespace Compro\Classes\Post_Types;

use Compro\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Compro_Courses.
 * Handles compro-courses custom post type registration.
 */
class Compro_Courses {

	use Singleton;

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register WordPress hooks for post type.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'init', array( $this, 'register_compro_courses_post_type' ) );
		add_action( 'init', array( $this, 'register_compro_section_post_type' ) );
		add_action( 'init', array( $this, 'register_compro_lesson_post_type' ) );
		add_action( 'init', array( $this, 'register_compro_quiz_post_type' ) );
	}

	/**
	 * Register 'compro-courses' custom post type.
	 *
	 * @return void
	 */
	public function register_compro_courses_post_type(): void {
		$labels = array(
			'name'                  => _x( 'Courses', 'Post Type General Name', 'truecommunity' ),
			'singular_name'         => _x( 'Course', 'Post Type Singular Name', 'truecommunity' ),
			'menu_name'             => __( 'Courses', 'truecommunity' ),
			'name_admin_bar'        => __( 'Course', 'truecommunity' ),
			'archives'              => __( 'Course Archives', 'truecommunity' ),
			'attributes'            => __( 'Course Attributes', 'truecommunity' ),
			'parent_item_colon'     => __( 'Parent Course:', 'truecommunity' ),
			'all_items'             => __( 'All Courses', 'truecommunity' ),
			'add_new_item'          => __( 'Add New Course', 'truecommunity' ),
			'add_new'               => __( 'Add New', 'truecommunity' ),
			'new_item'              => __( 'New Course', 'truecommunity' ),
			'edit_item'             => __( 'Edit Course', 'truecommunity' ),
			'update_item'           => __( 'Update Course', 'truecommunity' ),
			'view_item'             => __( 'View Course', 'truecommunity' ),
			'view_items'            => __( 'View Courses', 'truecommunity' ),
			'search_items'          => __( 'Search Courses', 'truecommunity' ),
			'not_found'             => __( 'Not found', 'truecommunity' ),
			'not_found_in_trash'    => __( 'Not found in Trash', 'truecommunity' ),
			'featured_image'        => __( 'Featured Image', 'truecommunity' ),
			'set_featured_image'    => __( 'Set featured image', 'truecommunity' ),
			'remove_featured_image' => __( 'Remove featured image', 'truecommunity' ),
			'use_featured_image'    => __( 'Use as featured image', 'truecommunity' ),
			'insert_into_item'      => __( 'Insert into Course', 'truecommunity' ),
			'uploaded_to_this_item' => __( 'Uploaded to this Course', 'truecommunity' ),
			'items_list'            => __( 'Courses list', 'truecommunity' ),
			'items_list_navigation' => __( 'Courses list navigation', 'truecommunity' ),
			'filter_items_list'     => __( 'Filter Courses list', 'truecommunity' ),
		);

		$args = array(
			'label'                 => __( 'Courses', 'truecommunity' ),
			'description'           => __( 'Compro Courses post type', 'truecommunity' ),
			'labels'                => $labels,
			'supports'              => array( 'title', 'editor', 'thumbnail', 'comments' ),
			'taxonomies'            => array(),
			'hierarchical'          => false,
			'public'                => true,
			'show_ui'               => true,
			'show_in_menu'          => false,
			'menu_position'         => 7,
			'menu_icon'             => 'dashicons-welcome-learn-more',
			'show_in_admin_bar'     => true,
			'show_in_nav_menus'     => true,
			'can_export'            => true,
			'has_archive'           => true,
			'exclude_from_search'   => false,
			'publicly_queryable'    => true,
			'capability_type'       => 'post',
			'show_in_rest'          => true,
		);

		register_post_type( 'compro-courses', $args );
	}

	/**
	 * Register 'compro-section' custom post type (hidden from admin UI).
	 *
	 * @return void
	 */
	public function register_compro_section_post_type(): void {
		$args = array(
			'label'               => __( 'Section', 'truecommunity' ),
			'supports'            => array( 'title', 'editor' ),
			'hierarchical'        => false,
			'public'              => false,
			'show_ui'             => false,
			'show_in_menu'        => false,
			'show_in_admin_bar'   => false,
			'show_in_nav_menus'   => false,
			'can_export'          => true,
			'has_archive'         => false,
			'exclude_from_search' => true,
			'publicly_queryable'  => false,
			'capability_type'     => 'post',
			'show_in_rest'        => true,
		);

		register_post_type( 'compro-section', $args );
	}

	/**
	 * Register 'compro-lesson' custom post type (hidden from admin UI).
	 *
	 * @return void
	 */
	public function register_compro_lesson_post_type(): void {
		$args = array(
			'label'               => __( 'Lesson', 'truecommunity' ),
			'supports'            => array( 'title', 'editor', 'thumbnail' ),
			'hierarchical'        => false,
			'public'              => false,
			'show_ui'             => false,
			'show_in_menu'        => false,
			'show_in_admin_bar'   => false,
			'show_in_nav_menus'   => false,
			'can_export'          => true,
			'has_archive'         => false,
			'exclude_from_search' => true,
			'publicly_queryable'  => false,
			'capability_type'     => 'post',
			'show_in_rest'        => true,
		);

		register_post_type( 'compro-lesson', $args );
	}

	/**
	 * Register 'compro-quiz' custom post type (hidden from admin UI).
	 *
	 * A quiz's post_parent is the course (compro-courses) it belongs to. The
	 * post_content holds the quiz description (edited via the Gutenberg block
	 * editor). Questions, options, submissions and answers live in dedicated
	 * compro_quiz_* tables.
	 *
	 * @return void
	 */
	public function register_compro_quiz_post_type(): void {
		$args = array(
			'label'               => __( 'Quiz', 'truecommunity' ),
			'supports'            => array( 'title', 'editor', 'thumbnail' ),
			'hierarchical'        => false,
			'public'              => false,
			'show_ui'             => false,
			'show_in_menu'        => false,
			'show_in_admin_bar'   => false,
			'show_in_nav_menus'   => false,
			'can_export'          => true,
			'has_archive'         => false,
			'exclude_from_search' => true,
			'publicly_queryable'  => false,
			'capability_type'     => 'post',
			'show_in_rest'        => true,
		);

		register_post_type( 'compro-quiz', $args );
	}
}
