<?php
/**
 * Version class.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Version.
 * Manages plugin version stored in options table.
 */
class Version {

	use Singleton;

	const OPTION_KEY = 'compro_version';

	/**
	 * Initialize class.
	 *
	 * @return void
	 */
	protected function __construct() {}

	/**
	 * Save current plugin version to options table.
	 *
	 * @return void
	 */
	public function save(): void {
		update_option( self::OPTION_KEY, COMPRO_VERSION );
	}

	/**
	 * Get the saved plugin version from options table.
	 *
	 * @return string
	 */
	public function get_saved(): string {
		return (string) get_option( self::OPTION_KEY, '' );
	}

	/**
	 * Check if saved version differs from current version.
	 *
	 * @return bool
	 */
	public function needs_update(): bool {
		return version_compare( $this->get_saved(), COMPRO_VERSION, '<' );
	}
}
