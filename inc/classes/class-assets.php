<?php
/**
 * Assets handler.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use Compro\Classes\Assets\Main;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Assets.
 * Handles script localization and asset management.
 */
class Assets {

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
	 * Register WordPress hooks for asset management.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Initialize stories assets
		Main::get_instance();
	}
}

