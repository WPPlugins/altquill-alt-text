<?php
/**
 * Plugin Name:       AltQuill Alt Text
 * Description:       Generates alt text for product and media images from the image plus the product name and attributes. Holds suggestions for your approval by default.
 * Version:           0.1.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            M&M Consulting Firm LLC
 * Author URI:        https://altquill.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       altquill-alt-text
 * Domain Path:       /languages
 *
 * This program is free software; you can redistribute it and/or modify it under the terms of the GNU General Public
 * License as published by the Free Software Foundation; either version 2 of the License, or (at your option) any
 * later version. It is distributed WITHOUT ANY WARRANTY; see the GNU General Public License for details.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CATALT_VERSION', '0.1.0' );
define( 'CATALT_DIR', plugin_dir_path( __FILE__ ) );

require_once CATALT_DIR . 'includes/class-catalt-client.php';
require_once CATALT_DIR . 'includes/class-catalt-plugin.php';
require_once CATALT_DIR . 'includes/class-catalt-admin.php';

add_action( 'plugins_loaded', array( 'Catalt_Plugin', 'init' ) );
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once CATALT_DIR . 'includes/class-catalt-cli.php';
	WP_CLI::add_command( 'altquill-alt-text', 'Catalt_CLI' );
}
