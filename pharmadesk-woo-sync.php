<?php
/**
 * Plugin Name: PharmaDesk WooCommerce Sync
 * Description: Syncs WooCommerce stock and orders with the PharmaDesk wholesale distribution API. One-way stock pull from PharmaDesk to WooCommerce and order push from WooCommerce to PharmaDesk, with logs and a dashboard.
 * Version: 1.0.0
 * Author: Wildan M
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * WC requires at least: 7.0
 * Text Domain: pharmadesk-woo-sync
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'PDWS_VERSION', '1.0.0' );
define( 'PDWS_PLUGIN_FILE', __FILE__ );
define( 'PDWS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'PDWS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once PDWS_PLUGIN_DIR . 'includes/class-pdws-installer.php';
require_once PDWS_PLUGIN_DIR . 'includes/class-pdws-logger.php';
require_once PDWS_PLUGIN_DIR . 'includes/class-pdws-api-client.php';
require_once PDWS_PLUGIN_DIR . 'includes/class-pdws-stock-sync.php';
require_once PDWS_PLUGIN_DIR . 'includes/class-pdws-order-sync.php';
require_once PDWS_PLUGIN_DIR . 'includes/class-pdws-cron.php';
require_once PDWS_PLUGIN_DIR . 'includes/class-pdws-admin.php';
require_once PDWS_PLUGIN_DIR . 'includes/class-pdws-plugin.php';

register_activation_hook( __FILE__, [ 'PDWS_Installer', 'activate' ] );
register_deactivation_hook( __FILE__, [ 'PDWS_Installer', 'deactivate' ] );

add_action( 'plugins_loaded', function () {
    PDWS_Plugin::instance()->boot();
} );
