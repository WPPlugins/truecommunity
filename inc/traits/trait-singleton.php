<?php
/**
 * Singleton class trait.
 *
 * @package Compro
 */

namespace Compro\Traits;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Singleton trait.
 */
trait Singleton {
	/**
	 * The single instance of the class.
	 *
	 * @var object
	 */
	protected static $instance = null;

	/**
	 * Default constructor.
	 *
	 * @return void
	 */
	public function __construct() {}

	/**
	 * Get singleton instance of the class.
	 *
	 * @return object Instance of the class.
	 */
	final public static function get_instance() {
		if ( null === static::$instance ) {
			static::$instance = new static();
		}
		return static::$instance;
	}

	/**
	 * Prevent cloning of singleton instance.
	 *
	 * @return void
	 */
	private function __clone() {}

	/**
	 * Prevent unserializing of singleton instance.
	 *
	 * @return void
	 */
	final public function __wakeup() {
		throw new \Exception( 'Cannot unserialize singleton' );
	}
}

