<?php
/**
 * Plugin Name:       Woo Marketplace for AI Assistants
 * Description:       Lets AI assistants list, install and update your WooCommerce.com purchases. Requires the MCP Adapter plugin.
 * Version:           0.1.0
 * Requires at least: 7.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce, mcp-adapter
 * Author:            Automattic
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       woo-marketplace-mcp
 *
 * @package WooCommerce\MarketplaceMCP
 */

defined( 'ABSPATH' ) || exit;

define( 'WOO_MARKETPLACE_MCP_VERSION', '0.1.0' );
define( 'WOO_MARKETPLACE_MCP_FILE', __FILE__ );

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'WooCommerce\\MarketplaceMCP\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$path = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
);

register_activation_hook( __FILE__, array( \WooCommerce\MarketplaceMCP\Security\Capabilities::class, 'register_role' ) );
add_action( 'plugins_loaded', array( \WooCommerce\MarketplaceMCP\Plugin::class, 'init' ) );
