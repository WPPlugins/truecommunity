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
		add_filter( 'plugin_action_links_' . plugin_basename( COMPRO_DIR_FILE ), array( $this, 'plugin_action_links' ) );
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

	/**
	 * Add Settings, Docs and Upgrade links to the Plugins screen row.
	 *
	 * @param array $links Existing action links.
	 *
	 * @return array
	 */
	public function plugin_action_links( $links ): array {
		$custom = array(
			'settings' => sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ), esc_html__( 'Settings', 'truecommunity' ) ),
			'docs'     => sprintf( '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_url( 'https://truecommunitypro.com/docs/' ), esc_html__( 'Docs', 'truecommunity' ) ),
		);

		// Only show the upgrade link while Pro is not active.
		if ( ! defined( 'COMPROPLUS_VERSION' ) ) {
			$custom['upgrade'] = sprintf( '<a href="%s" target="_blank" rel="noopener noreferrer" style="color:#1e8a3c;font-weight:600;">%s</a>', esc_url( 'https://truecommunitypro.com/pricing/' ), esc_html__( 'Upgrade', 'truecommunity' ) );
		}

		return array_merge( $custom, (array) $links );
	}
}
