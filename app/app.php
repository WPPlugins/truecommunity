<?php
/**
 * Mobile app support.
 *
 * Everything the TrueCommunity mobile app needs from the plugin lives in this
 * folder, kept out of core. Core only offers generic extension points, which
 * this module plugs into:
 *
 * - PHP: the `compro_main_data` filter, plus WordPress' own hooks.
 * - JS:  the `compro.layout.showChrome` filter and `compro.page.title` action.
 *
 * @package Compro
 */

namespace Compro\App;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

require_once __DIR__ . '/inc/class-in-app-mode.php';
require_once __DIR__ . '/inc/class-web-session.php';

In_App_Mode::get_instance();
Web_Session::get_instance();
