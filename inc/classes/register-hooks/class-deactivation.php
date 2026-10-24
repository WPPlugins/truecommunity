<?php
/**
 * Deactivation class.
 *
 * @package Compro
 */

namespace Compro\Classes\Register_Hooks;

use Compro\Traits\Singleton;
use Compro\Classes\Cron;
use Compro\Classes\Stories;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Deactivation.
 * Handles plugin deactivation.
 */
class Deactivation {

	use Singleton;

	/**
	 * Initialize class.
	 *
	 * @return void
	 */
	protected function __construct() {
		// Constructor for singleton
	}

	/**
	 * Plugin deactivation hook.
	 *
	 * @return void
	 */
	public function handle(): void {
		// Unschedule user-migration cron.
		Cron::get_instance()->unschedule();

		// Unschedule the stories search index backfill.
		Stories::get_instance()->unschedule_search_index_backfill();

		// Flush rewrite rules on deactivation
		flush_rewrite_rules();
	}
}

