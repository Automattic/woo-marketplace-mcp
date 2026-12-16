<?php
/**
 * Plugin bootstrap.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP;

use WooCommerce\MarketplaceMCP\Abilities\Registry;
use WooCommerce\MarketplaceMCP\Connect\ConnectPage;
use WooCommerce\MarketplaceMCP\Mcp\ServerProvider;

defined( 'ABSPATH' ) || exit;

/**
 * Checks requirements and wires up the plugin.
 */
final class Plugin {

	const MIN_WC_VERSION      = '11.3';
	const MIN_ADAPTER_VERSION = '0.7.3';

	/**
	 * Start the plugin, or show a notice when a requirement is missing.
	 */
	public static function init(): void {
		$problems = self::get_requirement_problems();
		if ( $problems ) {
			add_action(
				'admin_notices',
				static function () use ( $problems ) {
					if ( ! current_user_can( 'activate_plugins' ) ) {
						return;
					}
					printf(
						'<div class="notice notice-error"><p><strong>%s</strong> %s</p></div>',
						esc_html__( 'Woo Marketplace for AI Assistants is not running.', 'woo-marketplace-mcp' ),
						esc_html( implode( ' ', $problems ) )
					);
				}
			);
			return;
		}

		( new Registry() )->register();
		( new ServerProvider() )->register();

		if ( is_admin() ) {
			( new ConnectPage() )->register();
		}
	}

	/**
	 * Requires Plugins cannot enforce versions, so they are checked here.
	 *
	 * @return string[]
	 */
	private static function get_requirement_problems(): array {
		$problems = array();

		if ( ! defined( 'WC_VERSION' ) || version_compare( WC_VERSION, self::MIN_WC_VERSION, '<' ) ) {
			/* translators: %s: version number. */
			$problems[] = sprintf( __( 'It needs WooCommerce %s or later.', 'woo-marketplace-mcp' ), self::MIN_WC_VERSION );
		}
		if ( ! defined( 'WP_MCP_VERSION' ) || version_compare( WP_MCP_VERSION, self::MIN_ADAPTER_VERSION, '<' ) ) {
			/* translators: %s: version number. */
			$problems[] = sprintf( __( 'It needs the MCP Adapter plugin, version %s or later.', 'woo-marketplace-mcp' ), self::MIN_ADAPTER_VERSION );
		}

		return $problems;
	}
}
