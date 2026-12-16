<?php
/**
 * MCP server registration.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Mcp;

use WooCommerce\MarketplaceMCP\Abilities\Registry;
use WooCommerce\MarketplaceMCP\Security\Capabilities;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The only class that calls the MCP Adapter, which may still change before 1.0.
 */
final class ServerProvider {

	const REST_NAMESPACE = 'woo-marketplace';
	const REST_ROUTE     = 'mcp';

	/**
	 * Hook registration.
	 */
	public function register(): void {
		add_action( 'mcp_adapter_init', array( $this, 'create_server' ) );
	}

	/**
	 * Address that AI clients connect to.
	 */
	public static function get_url(): string {
		return rest_url( self::REST_NAMESPACE . '/' . self::REST_ROUTE );
	}

	/**
	 * Create the server, with one tool per ability.
	 *
	 * @param \WP\MCP\Core\McpAdapter $adapter MCP Adapter.
	 */
	public function create_server( $adapter ): void {
		$result = $adapter->create_server(
			'woo-marketplace',
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			__( 'Woo Marketplace', 'woo-marketplace-mcp' ),
			__( 'WooCommerce.com purchases for this store.', 'woo-marketplace-mcp' ),
			WOO_MARKETPLACE_MCP_VERSION,
			array( \WP\MCP\Transport\HttpTransport::class ),
			null,
			null,
			Registry::get_names(),
			array(),
			array(),
			array( $this, 'check_access' )
		);

		if ( is_wp_error( $result ) ) {
			wc_get_logger()->error( $result->get_error_message(), array( 'source' => 'woo-marketplace-mcp' ) );
		}
	}

	/**
	 * Whether the current user may use the server at all.
	 *
	 * @return true|WP_Error
	 */
	public function check_access() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'woo_marketplace_unauthorized', __( 'Sign in with a WordPress application password.', 'woo-marketplace-mcp' ), array( 'status' => 401 ) );
		}
		if ( ! Capabilities::can_read() ) {
			return new WP_Error( 'woo_marketplace_forbidden', __( 'This user cannot use the Woo Marketplace tools.', 'woo-marketplace-mcp' ), array( 'status' => 403 ) );
		}
		return true;
	}
}
