<?php
/**
 * Settings admin menu.
 *
 * Registers the top-level "TrueCommunity" admin menu and wires up its sub-pages
 * (General settings, Migrate Users). The individual pages own their own logic;
 * this class only builds the menu container.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use Compro\Classes\Settings\Configuration;
use Compro\Classes\Settings\Dashboard;
use Compro\Classes\Settings\General;
use Compro\Classes\Settings\Modules;
use Compro\Classes\Settings\Migration;
use Compro\Classes\Settings\Mail;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Settings.
 */
class Settings {

	use Singleton;

	/**
	 * Admin menu slug.
	 *
	 * @var string
	 */
	const MENU_SLUG = 'compro-settings';

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
		$this->instantiate_classes();
	}

	/**
	 * Instantiate settings sub-page classes.
	 *
	 * @return void
	 */
	protected function instantiate_classes(): void {
		Dashboard::get_instance();     // "Dashboard" page (stats, activity, requests) — default screen.
		General::get_instance();       // "General" page (logos, items per page, upload limits).
		Configuration::get_instance(); // "Configuration" page (community name + slug).
		Modules::get_instance();       // "Modules" page (enable/disable features).
		Mail::get_instance();          // "Mail" page (sender identity, branding, email toggles).
		Migration::get_instance();     // "Migrate Users" page.
	}

	/**
	 * Register the top-level "TrueCommunity" admin menu.
	 *
	 * The default screen is provided by the General settings page, which
	 * registers a submenu that shares this menu slug.
	 *
	 * @return void
	 */
	public function register_admin_menu(): void {
		add_menu_page(
			__( 'TrueCommunity', 'truecommunity' ),
			__( 'TrueCommunity', 'truecommunity' ),
			'manage_options',
			self::MENU_SLUG,
			'',
			'dashicons-groups',
			30
		);
	}
}
