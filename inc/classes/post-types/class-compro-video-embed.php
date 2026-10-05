<?php
/**
 * Video Embed post type handler.
 *
 * Lightweight CPT for storing embedded video URLs as WP posts,
 * so each video can have its own likes, reactions, and comments.
 *
 * @package Compro
 */

namespace Compro\Classes\Post_Types;

use Compro\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Compro_Video_Embed.
 */
class Compro_Video_Embed {

	use Singleton;

	protected function __construct() {
		$this->setup_hooks();
	}

	protected function setup_hooks(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
	}

	public function register_post_type(): void {
		register_post_type(
			'compro_video_embed',
			array(
				'public'       => false,
				'show_ui'      => false,
				'show_in_rest' => false,
				'supports'     => array( 'comments' ),
				'labels'       => array(
					'name'          => __( 'Video Embeds', 'truecommunity' ),
					'singular_name' => __( 'Video Embed', 'truecommunity' ),
				),
			)
		);
	}
}
