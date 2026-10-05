<?php
/**
 * Compro Lessons post type handler.
 *
 * @package Compro
 */

namespace Compro\Classes\Post_Types;

use Compro\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Compro_Lessons.
 * Handles compro-lessons custom post type registration.
 */
class Compro_Lessons {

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
		add_action( 'init', array( $this, 'register_compro_lessons_post_type' ) );
	}

	/**
	 * Register 'compro-lessons' custom post type.
	 *
	 * @return void
	 */
	public function register_compro_lessons_post_type(): void {
		$labels = array(
			'name'                  => _x( 'Lessons', 'Post Type General Name', 'truecommunity' ),
			'singular_name'         => _x( 'Lesson', 'Post Type Singular Name', 'truecommunity' ),
			'menu_name'             => __( 'Lessons', 'truecommunity' ),
			'name_admin_bar'        => __( 'Lesson', 'truecommunity' ),
			'archives'              => __( 'Lesson Archives', 'truecommunity' ),
			'attributes'            => __( 'Lesson Attributes', 'truecommunity' ),
			'parent_item_colon'     => __( 'Parent Lesson:', 'truecommunity' ),
			'all_items'             => __( 'All Lessons', 'truecommunity' ),
			'add_new_item'          => __( 'Add New Lesson', 'truecommunity' ),
			'add_new'               => __( 'Add New', 'truecommunity' ),
			'new_item'              => __( 'New Lesson', 'truecommunity' ),
			'edit_item'             => __( 'Edit Lesson', 'truecommunity' ),
			'update_item'           => __( 'Update Lesson', 'truecommunity' ),
			'view_item'             => __( 'View Lesson', 'truecommunity' ),
			'view_items'            => __( 'View Lessons', 'truecommunity' ),
			'search_items'          => __( 'Search Lessons', 'truecommunity' ),
			'not_found'             => __( 'Not found', 'truecommunity' ),
			'not_found_in_trash'    => __( 'Not found in Trash', 'truecommunity' ),
			'featured_image'        => __( 'Featured Image', 'truecommunity' ),
			'set_featured_image'    => __( 'Set featured image', 'truecommunity' ),
			'remove_featured_image' => __( 'Remove featured image', 'truecommunity' ),
			'use_featured_image'    => __( 'Use as featured image', 'truecommunity' ),
			'insert_into_item'      => __( 'Insert into Lesson', 'truecommunity' ),
			'uploaded_to_this_item' => __( 'Uploaded to this Lesson', 'truecommunity' ),
			'items_list'            => __( 'Lessons list', 'truecommunity' ),
			'items_list_navigation' => __( 'Lessons list navigation', 'truecommunity' ),
			'filter_items_list'     => __( 'Filter Lessons list', 'truecommunity' ),
		);

		$args = array(
			'label'                 => __( 'Lessons', 'truecommunity' ),
			'description'           => __( 'Compro Lessons post type', 'truecommunity' ),
			'labels'                => $labels,
			'supports'              => array( 'title', 'editor', 'thumbnail', 'comments' ),
			'taxonomies'            => array(),
			'hierarchical'          => false,
			'public'                => true,
			'show_ui'               => true,
			'show_in_menu'          => false,
			'menu_position'         => 8,
			'menu_icon'             => 'dashicons-book-alt',
			'show_in_admin_bar'     => true,
			'show_in_nav_menus'     => true,
			'can_export'            => true,
			'has_archive'           => true,
			'exclude_from_search'   => false,
			'publicly_queryable'    => true,
			'capability_type'       => 'post',
			'show_in_rest'          => true,
		);

		register_post_type( 'compro-lessons', $args );
	}
}
