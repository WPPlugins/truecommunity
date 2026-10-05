<?php
/**
 * Groups post type handler.
 *
 * @package Compro
 */

namespace Compro\Classes\Post_Types;

use Compro\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Groups.
 * Handles Groups (compro_groups) custom post type registration.
 */
class Groups {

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
		add_action( 'init', array( $this, 'register_groups_post_type' ) );
	}

	/**
	 * Register 'compro_groups' custom post type.
	 *
	 * @return void
	 */
	public function register_groups_post_type(): void {
		$labels = array(
			'name'                  => _x( 'Groups', 'Post Type General Name', 'truecommunity' ),
			'singular_name'         => _x( 'Group', 'Post Type Singular Name', 'truecommunity' ),
			'menu_name'             => __( 'Groups', 'truecommunity' ),
			'name_admin_bar'        => __( 'Groups', 'truecommunity' ),
			'archives'              => __( 'Groups Archives', 'truecommunity' ),
			'attributes'            => __( 'Groups Attributes', 'truecommunity' ),
			'parent_item_colon'     => __( 'Parent Group:', 'truecommunity' ),
			'all_items'             => __( 'All Groups', 'truecommunity' ),
			'add_new_item'          => __( 'Add New Group', 'truecommunity' ),
			'add_new'               => __( 'Add New', 'truecommunity' ),
			'new_item'              => __( 'New Group', 'truecommunity' ),
			'edit_item'             => __( 'Edit Group', 'truecommunity' ),
			'update_item'           => __( 'Update Group', 'truecommunity' ),
			'view_item'             => __( 'View Group', 'truecommunity' ),
			'view_items'            => __( 'View Groups', 'truecommunity' ),
			'search_items'          => __( 'Search Groups', 'truecommunity' ),
			'not_found'             => __( 'Not found', 'truecommunity' ),
			'not_found_in_trash'    => __( 'Not found in Trash', 'truecommunity' ),
			'featured_image'        => __( 'Featured Image', 'truecommunity' ),
			'set_featured_image'    => __( 'Set featured image', 'truecommunity' ),
			'remove_featured_image' => __( 'Remove featured image', 'truecommunity' ),
			'use_featured_image'    => __( 'Use as featured image', 'truecommunity' ),
			'insert_into_item'      => __( 'Insert into Group', 'truecommunity' ),
			'uploaded_to_this_item' => __( 'Uploaded to this Group', 'truecommunity' ),
			'items_list'            => __( 'Groups list', 'truecommunity' ),
			'items_list_navigation' => __( 'Groups list navigation', 'truecommunity' ),
			'filter_items_list'     => __( 'Filter Groups list', 'truecommunity' ),
		);

		$args = array(
			'label'                 => __( 'Groups', 'truecommunity' ),
			'description'           => __( 'Community Groups post type', 'truecommunity' ),
			'labels'                => $labels,
			'supports'              => array( 'title', 'editor', 'comments' ),
			'taxonomies'            => array(),
			'hierarchical'          => false,
			'public'                => true,
			'show_ui'               => true,
			'show_in_menu'          => false,
			'menu_position'         => 6,
			'menu_icon'             => 'dashicons-groups',
			'show_in_admin_bar'     => true,
			'show_in_nav_menus'     => true,
			'can_export'            => true,
			'has_archive'           => true,
			'exclude_from_search'   => false,
			'publicly_queryable'    => true,
			'capability_type'       => 'post',
			'show_in_rest'          => false,
		);

		register_post_type( 'compro_groups', $args );
	}
}
