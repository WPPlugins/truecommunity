<?php
/**
 * In-app mode: community pages shown inside the mobile app's web view.
 *
 * Such pages leave out the chrome the app already provides — the admin bar and
 * the web app's top bar, nav menu and sidebar drawer — and report their names
 * to the app for its header.
 *
 * @package Compro
 */

namespace Compro\App;

use Compro\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class In_App_Mode
 */
class In_App_Mode {

	use Singleton;

	/**
	 * Cookie that marks a web session as shown inside the app.
	 *
	 * @var string
	 */
	const COOKIE = 'compro_in_app';

	/**
	 * Register hooks.
	 */
	protected function __construct() {
		add_action( 'init', array( $this, 'remember_in_app_request' ) );
		add_filter( 'show_admin_bar', array( $this, 'hide_admin_bar' ) );
		add_filter( 'body_class', array( $this, 'add_body_class' ) );
		add_filter( 'compro_main_data', array( $this, 'add_main_data' ) );
		// After core has registered `compro-main` (default priority).
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ), 20 );
	}

	/**
	 * Whether this page is being shown inside the app.
	 *
	 * The app's web view gets the cookie from the login bridge
	 * (Web_Session::handle_app_login), or asks with ?compro_in_app=1 when it has
	 * to load a page without the bridge.
	 *
	 * @return bool
	 */
	public static function is_in_app(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display flag.
		return ! empty( $_COOKIE[ self::COOKIE ] ) || ! empty( $_GET['compro_in_app'] );
	}

	/**
	 * Remember in-app mode for the rest of the web view's session.
	 *
	 * @return void
	 */
	public static function remember(): void {
		if ( ! headers_sent() ) {
			setcookie( self::COOKIE, '1', 0, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true );
		}
		$_COOKIE[ self::COOKIE ] = '1';
	}

	/**
	 * A page asked for in-app mode with ?compro_in_app=1 (the app's fallback when
	 * it can't use the login bridge): keep it on for the rest of the session.
	 *
	 * @return void
	 */
	public function remember_in_app_request(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display flag.
		if ( ! empty( $_GET['compro_in_app'] ) && empty( $_COOKIE[ self::COOKIE ] ) ) {
			self::remember();
		}
	}

	/**
	 * No admin bar inside the app — it has its own header.
	 *
	 * @param bool $show Whether to show the admin bar.
	 * @return bool
	 */
	public function hide_admin_bar( $show ) {
		return self::is_in_app() ? false : $show;
	}

	/**
	 * Body class for in-app pages, for in-app-only styling.
	 *
	 * @param string[] $classes Body classes.
	 * @return string[]
	 */
	public function add_body_class( $classes ) {
		if ( self::is_in_app() ) {
			$classes[] = 'compro-in-app';
		}
		return $classes;
	}

	/**
	 * Expose the flag to the web app as comproMainData.inApp.
	 *
	 * @param array $data Localized app data.
	 * @return array
	 */
	public function add_main_data( $data ) {
		$data['inApp'] = self::is_in_app();
		return $data;
	}

	/**
	 * In-app pages only: load the app module's script and styles.
	 *
	 * The script registers the JS hooks core reads while it mounts, so it must
	 * print before `compro-main`; declaring it as a dependency is the only way
	 * to guarantee that order (the pro add-on does the same).
	 *
	 * @return void
	 */
	public function enqueue_assets(): void {
		if ( ! self::is_in_app() ) {
			return;
		}

		$scripts = wp_scripts();
		if ( ! isset( $scripts->registered['compro-main'] ) ) {
			return;
		}

		$asset_file = COMPRO_DIR_PATH . 'build/app.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = require $asset_file;

		wp_enqueue_script(
			'compro-app',
			COMPRO_DIR_URL . '/build/app.js',
			isset( $asset['dependencies'] ) ? $asset['dependencies'] : array(),
			isset( $asset['version'] ) ? $asset['version'] : filemtime( COMPRO_DIR_PATH . 'build/app.js' ),
			true
		);

		$compro_main = $scripts->registered['compro-main'];
		if ( ! in_array( 'compro-app', $compro_main->deps, true ) ) {
			$compro_main->deps[] = 'compro-app';
		}

		$style_path = COMPRO_DIR_PATH . 'build/app-style.css';
		if ( file_exists( $style_path ) ) {
			wp_enqueue_style(
				'compro-app-style',
				COMPRO_DIR_URL . '/build/app-style.css',
				array( 'compro-main-style' ),
				filemtime( $style_path )
			);
		}
	}
}
