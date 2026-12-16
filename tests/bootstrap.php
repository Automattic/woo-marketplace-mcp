<?php
/**
 * Test bootstrap. Run through `npm test`, never against a store you care about.
 *
 * @package WooCommerce\MarketplaceMCP
 */

$woo_marketplace_mcp_tests = getenv( 'WP_TESTS_DIR' );

require_once dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
require_once $woo_marketplace_mcp_tests . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require WP_PLUGIN_DIR . '/woocommerce/woocommerce.php';
		require WP_PLUGIN_DIR . '/mcp-adapter/mcp-adapter.php';
		require dirname( __DIR__ ) . '/woo-marketplace-mcp.php';
	}
);
tests_add_filter(
	'setup_theme',
	static function () {
		WC_Install::install();
		// Load the roles that WooCommerce just added.
		$GLOBALS['wp_roles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_roles();
	}
);

require $woo_marketplace_mcp_tests . '/includes/bootstrap.php';
require_once __DIR__ . '/integration/TestCase.php';
