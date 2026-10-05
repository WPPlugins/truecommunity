<?php
/**
 * Register Hooks class.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use Compro\Classes\Register_Hooks\Activation;
use Compro\Classes\Register_Hooks\Deactivation;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Register_Hooks.
 * Handles plugin registration hooks.
 */
class Register_Hooks {

	use Singleton;

	/**
	 * Plugin activation hook.
	 *
	 * @param bool $network_wide Whether the plugin is being network activated.
	 * @return void
	 */
	public static function activate( $network_wide = false ): void {
		// Refuse network activation before any table or option is created.
		if ( is_multisite() && $network_wide ) {
			wp_die(
				esc_html__( 'This plugin cannot be network activated. Please activate it from individual sites.', 'truecommunity' ),
				esc_html__( 'Plugin activation failed', 'truecommunity' ),
				array( 'back_link' => true )
			);
		}

		Activation::get_instance()->handle();
	}

	/**
	 * Plugin deactivation hook.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		Deactivation::get_instance()->handle();
	}
}

