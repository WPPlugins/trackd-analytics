<?php
/**
 * Plugin Name:       trackd.one – Privacy-friendly Analytics
 * Plugin URI:        https://trackd.one/docs/wordpress/
 * Description:       Cookieless, privacy-friendly analytics by trackd.one: pageviews, WooCommerce revenue, form submissions, downloads and outbound links. No cookies, no fingerprinting.
 * Version:           1.3.6
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            trackd.one
 * Author URI:        https://trackd.one
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       trackd-analytics
 * Domain Path:       /languages
 *
 * @package TrackdAnalytics
 */

// No direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TRACKD_VERSION', '1.3.6' );
define( 'TRACKD_FILE', __FILE__ );
define( 'TRACKD_DIR', plugin_dir_path( __FILE__ ) );
define( 'TRACKD_URL', plugin_dir_url( __FILE__ ) );
define( 'TRACKD_DEFAULT_SERVER', 'https://trackd.one' );

require_once TRACKD_DIR . 'includes/class-trackd-http.php';
require_once TRACKD_DIR . 'includes/class-trackd-settings.php';
require_once TRACKD_DIR . 'includes/class-trackd-tracker.php';
require_once TRACKD_DIR . 'includes/class-trackd-woocommerce.php';
require_once TRACKD_DIR . 'includes/class-trackd-proxy.php';
require_once TRACKD_DIR . 'includes/class-trackd-dashboard-widget.php';
require_once TRACKD_DIR . 'includes/class-trackd-connection.php';
require_once TRACKD_DIR . 'includes/class-trackd-admin.php';

Trackd_Tracker::init();
Trackd_WooCommerce::init();
Trackd_Proxy::init();

if ( is_admin() ) {
	Trackd_Admin::init();
	Trackd_Dashboard_Widget::init();
	Trackd_Connection::init();
}

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage (the
 * plugin only uses the WC_Order CRUD API) and the block-based checkout (the
 * plugin does not touch the checkout itself).
 *
 * @return void
 */
function trackd_declare_woocommerce_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', TRACKD_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', TRACKD_FILE, true );
	}
}
add_action( 'before_woocommerce_init', 'trackd_declare_woocommerce_compatibility' );

/**
 * Tell the WP Consent API that this plugin respects its consent categories
 * (otherwise it lists the plugin as "not registered").
 */
add_filter( 'wp_consent_api_registered_' . plugin_basename( TRACKD_FILE ), '__return_true' );
