<?php
/**
 * Plugin Name:       Nayvara Flow for WooCommerce
 * Plugin URI:        https://github.com/nayvara-ai/flow-woocommerce
 * Description:       Shows which carrier and pickup point Flow recommends for each order, to the people who pack your orders.
 * Version:           0.1.2
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.2
 * Author:            Nayvara
 * Author URI:        https://nayvara.ai
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       nayvara-flow
 * Update URI:        https://github.com/nayvara-ai/flow-woocommerce
 *
 * @package Nayvara\Flow
 */

defined( 'ABSPATH' ) || exit;

define( 'NAYVARA_FLOW_VERSION', '0.1.2' );
define( 'NAYVARA_FLOW_FILE', __FILE__ );
define( 'NAYVARA_FLOW_DIR', plugin_dir_path( __FILE__ ) );

require_once NAYVARA_FLOW_DIR . 'includes/class-pkce.php';
require_once NAYVARA_FLOW_DIR . 'includes/class-settings.php';
require_once NAYVARA_FLOW_DIR . 'includes/class-gate.php';
require_once NAYVARA_FLOW_DIR . 'includes/class-client.php';
require_once NAYVARA_FLOW_DIR . 'includes/class-parcel.php';
require_once NAYVARA_FLOW_DIR . 'includes/class-recommendation-view.php';
require_once NAYVARA_FLOW_DIR . 'includes/class-connect.php';
require_once NAYVARA_FLOW_DIR . 'includes/class-admin-page.php';
require_once NAYVARA_FLOW_DIR . 'includes/class-order-widget.php';
require_once NAYVARA_FLOW_DIR . 'includes/class-updater.php';

// WordPress checks for updates in the background too, and whether or not WooCommerce is there.
( new \Nayvara\Flow\Updater() )->register();

// The widget works the same with orders in their own tables (HPOS) and as posts.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		// Without WooCommerce there are no orders to show anything on.
		if ( ! class_exists( 'WooCommerce' ) || ! is_admin() ) {
			return;
		}
		$settings = new \Nayvara\Flow\Settings();
		$client   = new \Nayvara\Flow\Client( $settings );
		( new \Nayvara\Flow\Connect( $settings, $client ) )->register();
		( new \Nayvara\Flow\Admin_Page( $settings, $client ) )->register();
		( new \Nayvara\Flow\Order_Widget( $settings, $client ) )->register();
	}
);
