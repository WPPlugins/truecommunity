<?php
/**
 * Group Stories post type handler.
 *
 * @package Compro
 */

namespace Compro\Classes\Post_Types;

use Compro\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Group_Stories.
 * Handles Group Stories (compro-group-stories) custom post type registration.
 */
class Group_Stories {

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
		add_action( 'init', array( $this, 'register_group_stories_post_type' ) );
	}

	/**
	 * Register 'compro-group-stories' custom post type.
	 *
	 * @return void
	 */
	public function register_group_stories_post_type(): void {
		$labels = array(
			'name'                  => _x( 'Group Stories', 'Post Type General Name', 'truecommunity' ),
			'singular_name'         => _x( 'Group Story', 'Post Type Singular Name', 'truecommunity' ),
			'menu_name'             => __( 'Group Stories', 'truecommunity' ),
			'name_admin_bar'        => __( 'Group Story', 'truecommunity' ),
			'archives'              => __( 'Group Stories Archives', 'truecommunity' ),
			'attributes'            => __( 'Group Stories Attributes', 'truecommunity' ),
			'parent_item_colon'     => __( 'Parent Group Story:', 'truecommunity' ),
			'all_items'             => __( 'All Group Stories', 'truecommunity' ),
			'add_new_item'          => __( 'Add New Group Story', 'truecommunity' ),
			'add_new'               => __( 'Add New', 'truecommunity' ),
			'new_item'              => __( 'New Group Story', 'truecommunity' ),
			'edit_item'             => __( 'Edit Group Story', 'truecommunity' ),
			'update_item'           => __( 'Update Group Story', 'truecommunity' ),
			'view_item'             => __( 'View Group Story', 'truecommunity' ),
			'view_items'            => __( 'View Group Stories', 'truecommunity' ),
			'search_items'          => __( 'Search Group Stories', 'truecommunity' ),
			'not_found'             => __( 'Not found', 'truecommunity' ),
			'not_found_in_trash'    => __( 'Not found in Trash', 'truecommunity' ),
			'featured_image'        => __( 'Featured Image', 'truecommunity' ),
			'set_featured_image'    => __( 'Set featured image', 'truecommunity' ),
			'remove_featured_image' => __( 'Remove featured image', 'truecommunity' ),
			'use_featured_image'    => __( 'Use as featured image', 'truecommunity' ),
			'insert_into_item'      => __( 'Insert into Group Story', 'truecommunity' ),
			'uploaded_to_this_item' => __( 'Uploaded to this Group Story', 'truecommunity' ),
			'items_list'            => __( 'Group Stories list', 'truecommunity' ),
			'items_list_navigation' => __( 'Group Stories list navigation', 'truecommunity' ),
			'filter_items_list'     => __( 'Filter Group Stories list', 'truecommunity' ),
		);

		$args = array(
			'label'               => __( 'Group Stories', 'truecommunity' ),
			'description'         => __( 'Community Group Stories post type', 'truecommunity' ),
			'labels'              => $labels,
			'supports'            => array( 'title', 'editor', 'comments' ),
			'taxonomies'          => array(),
			'hierarchical'        => false,
			'public'              => true,
			'show_ui'             => true,
			'show_in_menu'        => false,
			'menu_position'       => 7,
			'menu_icon'           => 'dashicons-format-status',
			'show_in_admin_bar'   => true,
			'show_in_nav_menus'   => true,
			'can_export'          => true,
			'has_archive'         => true,
			'exclude_from_search' => false,
			'publicly_queryable'  => true,
			'capability_type'     => 'post',
			'show_in_rest'        => false,
		);

		register_post_type( 'compro-group-stories', $args );
	}
}
