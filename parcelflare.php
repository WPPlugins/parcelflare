<?php
/**
 * Plugin Name:       Parcelflare – Royal Mail Click & Drop for WooCommerce
 * Description:       Sync WooCommerce orders to Royal Mail Click &amp; Drop automatically. Print shipping labels without copying addresses by hand. Not affiliated with or endorsed by Royal Mail.
 * Version:           0.1.4
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Rhys Jones
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       parcelflare
 * Domain Path:       /languages
 * WC requires at least: 8.0
 * WC tested up to:   11.2
 *
 * This plugin is not affiliated with or endorsed by Royal Mail Group Ltd.
 * "Royal Mail" and "Click & Drop" are trademarks of Royal Mail Group Ltd.
 *
 * @package OrderSyncForClickDrop
 */

defined( 'ABSPATH' ) || exit;

define( 'PARCELFLARE_VERSION', '0.1.4' );
define( 'PARCELFLARE_FILE', __FILE__ );
define( 'PARCELFLARE_DIR', plugin_dir_path( __FILE__ ) );
define( 'PARCELFLARE_URL', plugin_dir_url( __FILE__ ) );

require_once PARCELFLARE_DIR . 'includes/class-parcelflare-settings.php';
require_once PARCELFLARE_DIR . 'includes/class-parcelflare-logger.php';
require_once PARCELFLARE_DIR . 'includes/class-parcelflare-api-result.php';
require_once PARCELFLARE_DIR . 'includes/class-parcelflare-api-client.php';
require_once PARCELFLARE_DIR . 'includes/class-parcelflare-countries.php';
require_once PARCELFLARE_DIR . 'includes/class-parcelflare-order-mapper.php';
require_once PARCELFLARE_DIR . 'includes/class-parcelflare-sync-service.php';
require_once PARCELFLARE_DIR . 'includes/class-parcelflare-alerts.php';
require_once PARCELFLARE_DIR . 'includes/class-parcelflare-health.php';
require_once PARCELFLARE_DIR . 'includes/class-parcelflare-reviews.php';
require_once PARCELFLARE_DIR . 'includes/class-parcelflare-plugin.php';

register_activation_hook( __FILE__, array( 'Parcelflare_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Parcelflare_Plugin', 'deactivate' ) );

// Declare compatibility with WooCommerce High-Performance Order Storage.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action( 'plugins_loaded', array( 'Parcelflare_Plugin', 'instance' ), 20 );

/**
 * Accessor for the plugin singleton.
 *
 * @return Parcelflare_Plugin
 */
function parcelflare() {
	return Parcelflare_Plugin::instance();
}
