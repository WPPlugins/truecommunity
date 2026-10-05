<?php
/**
 * Entity Stories post type handler.
 *
 * @package Compro
 */

namespace Compro\Classes\Post_Types;

use Compro\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Entity_Stories.
 * Handles Entity Stories (compro_group_stories) custom post type registration.
 */
class Entity_Stories {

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
		add_action( 'init', array( $this, 'register_entity_stories_post_type' ) );
	}

	/**
	 * Register 'compro_group_stories' custom post type.
	 *
	 * @return void
	 */
	public function register_entity_stories_post_type(): void {
		$labels = array(
			'name'                  => _x( 'Entity Stories', 'Post Type General Name', 'truecommunity' ),
			'singular_name'         => _x( 'Entity Story', 'Post Type Singular Name', 'truecommunity' ),
			'menu_name'             => __( 'Entity Stories', 'truecommunity' ),
			'name_admin_bar'        => __( 'Entity Stories', 'truecommunity' ),
			'archives'              => __( 'Entity Stories Archives', 'truecommunity' ),
			'attributes'            => __( 'Entity Stories Attributes', 'truecommunity' ),
			'parent_item_colon'     => __( 'Parent Entity Story:', 'truecommunity' ),
			'all_items'             => __( 'All Entity Stories', 'truecommunity' ),
			'add_new_item'          => __( 'Add New Entity Story', 'truecommunity' ),
			'add_new'               => __( 'Add New', 'truecommunity' ),
			'new_item'              => __( 'New Entity Story', 'truecommunity' ),
			'edit_item'             => __( 'Edit Entity Story', 'truecommunity' ),
			'update_item'           => __( 'Update Entity Story', 'truecommunity' ),
			'view_item'             => __( 'View Entity Story', 'truecommunity' ),
			'view_items'            => __( 'View Entity Stories', 'truecommunity' ),
			'search_items'          => __( 'Search Entity Stories', 'truecommunity' ),
			'not_found'             => __( 'Not found', 'truecommunity' ),
			'not_found_in_trash'    => __( 'Not found in Trash', 'truecommunity' ),
			'featured_image'        => __( 'Featured Image', 'truecommunity' ),
			'set_featured_image'    => __( 'Set featured image', 'truecommunity' ),
			'remove_featured_image' => __( 'Remove featured image', 'truecommunity' ),
			'use_featured_image'    => __( 'Use as featured image', 'truecommunity' ),
			'insert_into_item'      => __( 'Insert into Entity Story', 'truecommunity' ),
			'uploaded_to_this_item' => __( 'Uploaded to this Entity Story', 'truecommunity' ),
			'items_list'            => __( 'Entity Stories list', 'truecommunity' ),
			'items_list_navigation' => __( 'Entity Stories list navigation', 'truecommunity' ),
			'filter_items_list'     => __( 'Filter Entity Stories list', 'truecommunity' ),
		);

		$args = array(
			'label'                 => __( 'Entity Stories', 'truecommunity' ),
			'description'           => __( 'Entity Stories post type', 'truecommunity' ),
			'labels'                => $labels,
			'supports'              => array( 'title', 'editor', 'comments' ),
			'taxonomies'            => array(),
			'hierarchical'          => false,
			'public'                => true,
			'show_ui'               => true,
			'show_in_menu'          => false,
			'menu_position'         => 7,
			'menu_icon'             => 'dashicons-book-alt',
			'show_in_admin_bar'     => true,
			'show_in_nav_menus'     => true,
			'can_export'            => true,
			'has_archive'           => true,
			'exclude_from_search'   => false,
			'publicly_queryable'    => true,
			'capability_type'       => 'post',
			'show_in_rest'          => false,
		);

		register_post_type( 'compro_group_stories', $args );
	}
}
