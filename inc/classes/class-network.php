<?php
/**
 * Network handler.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Network.
 * Handles network activation checks and restrictions.
 */
class Network {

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
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'plugins_loaded', array( $this, 'prevent_network_activation' ) );
	}

	/**
	 * Prevent network activation of the plugin.
	 *
	 * @return void
	 */
	public function prevent_network_activation(): void {
		if ( is_multisite() && is_network_admin() ) {
			// If plugin is network activated, deactivate it.
			if ( is_plugin_active_for_network( plugin_basename( COMPRO_DIR_FILE ) ) ) {
				deactivate_plugins( plugin_basename( COMPRO_DIR_FILE ), true );
				wp_die( esc_html__( 'This plugin cannot be network activated. Please activate it from individual sites.', 'truecommunity' ) );
			}
		}
	}
}

