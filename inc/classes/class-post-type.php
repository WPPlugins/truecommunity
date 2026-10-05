<?php
/**
 * Post type handler.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use Compro\Classes\Post_Types\Stories;
use Compro\Classes\Post_Types\Groups;
use Compro\Classes\Post_Types\Group_Stories;
use Compro\Classes\Post_Types\Entity_Stories;
use Compro\Classes\Post_Types\Compro_Courses;
use Compro\Classes\Post_Types\Compro_Lessons;
use Compro\Classes\Post_Types\Compro_Video_Embed;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Post_Type.
 * Handles custom post type registration.
 */
class Post_Type {

	use Singleton;

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		Stories::get_instance();
		Groups::get_instance();
		Group_Stories::get_instance();
		Entity_Stories::get_instance();
		Compro_Courses::get_instance();
		Compro_Lessons::get_instance();
		Compro_Video_Embed::get_instance();
	}
}
