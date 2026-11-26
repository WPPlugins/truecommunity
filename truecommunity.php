<?php
/**
 * Plugin Name:       TrueCommunity
 * Description:       Build and manage online communities with advanced membership, groups, and engagement features.
 * Requires at least: 6.3
 * Requires PHP:      8.0
 * Version:           0.2.0
 * Author:            TrueCommunity
 * Author URI:        https://truecommunitypro.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       truecommunity
 *
 * @package           Compro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

define( 'COMPRO_VERSION', '0.2.0' );
define( 'COMPRO_DIR_PATH', plugin_dir_path( __FILE__ ) );
define( 'COMPRO_DIR_URL', untrailingslashit( plugin_dir_url( __FILE__ ) ) );
define( 'COMPRO_DIR_FILE', __FILE__ );
define( 'COMPRO_CACHE_GROUP', 'compro' );
define( 'COMPRO_CACHE_CHANGED_GROUP', 'compro_changed' );

// Network tables are shared across sites, so the "last changed" marker must be too.
wp_cache_add_global_groups( array( COMPRO_CACHE_CHANGED_GROUP ) );

/**
 * Load utility files.
 */
require_once COMPRO_DIR_PATH . 'vendor/autoload.php';
require_once COMPRO_DIR_PATH . 'inc/utils/autoload.php';

// Load Config class before functions.php
Compro\Classes\Config::get_instance();

require_once COMPRO_DIR_PATH . 'inc/helpers/functions.php';

// Mobile app support, kept in its own module (it plugs into core's hooks).
require_once COMPRO_DIR_PATH . 'app/app.php';

// Register activation and deactivation hooks
register_activation_hook( COMPRO_DIR_FILE, array( 'Compro\Classes\Register_Hooks', 'activate' ) );
register_deactivation_hook( COMPRO_DIR_FILE, array( 'Compro\Classes\Register_Hooks', 'deactivate' ) );

$compro = Compro\Classes\Main::get_instance();

// Initialize Network class to prevent network activation
Compro\Classes\Network::get_instance();

