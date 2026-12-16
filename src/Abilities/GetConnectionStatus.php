<?php
/**
 * Connection status ability.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Abilities;

use WooCommerce\MarketplaceMCP\Gateway\WccomGateway;
use WooCommerce\MarketplaceMCP\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Reports whether the store is ready.
 */
final class GetConnectionStatus {

	const NAME = 'woo-marketplace/get-connection-status';

	/**
	 * WooCommerce.com access.
	 *
	 * @var WccomGateway
	 */
	private $gateway;

	/**
	 * Constructor.
	 *
	 * @param WccomGateway $gateway WooCommerce.com access.
	 */
	public function __construct( WccomGateway $gateway ) {
		$this->gateway = $gateway;
	}

	/**
	 * Registration arguments.
	 *
	 * @return array<string, mixed>
	 */
	public function get_args(): array {
		return array(
			'label'               => __( 'Get connection status', 'woo-marketplace-mcp' ),
			'description'         => __( 'Check whether this store is connected to WooCommerce.com and which versions it runs. Use this first, or when another marketplace tool fails. It also tells you whether you may install products. Updating products is not possible yet.', 'woo-marketplace-mcp' ),
			'category'            => Registry::CATEGORY,
			'input_schema'        => array(
				'type'                 => 'object',
				'default'              => array(),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'store_name'          => array( 'type' => 'string' ),
					'store_url'           => array( 'type' => 'string' ),
					'connected'           => array( 'type' => 'boolean' ),
					'connect_url'         => array(
						'type'        => 'string',
						'description' => __( 'Page where an administrator connects the store. Empty when already connected.', 'woo-marketplace-mcp' ),
					),
					'update_manager'      => array(
						'type'        => 'string',
						'enum'        => array( 'active', 'inactive', 'not_installed' ),
						'description' => __( 'WooCommerce.com Update Manager plugin, which delivers updates.', 'woo-marketplace-mcp' ),
					),
					'can_install'         => array(
						'type'        => 'boolean',
						'description' => __( 'Whether install-product and activate-product may be used. If false, an administrator can allow them under WooCommerce > Settings > Advanced > WooCommerce.com, and you may then need to reconnect to see the tools.', 'woo-marketplace-mcp' ),
					),
					'wordpress_version'   => array( 'type' => 'string' ),
					'woocommerce_version' => array( 'type' => 'string' ),
					'php_version'         => array( 'type' => 'string' ),
				),
			),
			'execute_callback'    => array( $this, 'execute' ),
			'permission_callback' => array( Capabilities::class, 'can_read' ),
			'meta'                => Registry::read_only_meta(),
		);
	}

	/**
	 * Run the ability.
	 *
	 * @return array<string, mixed>
	 */
	public function execute(): array {
		$connected = $this->gateway->is_connected();

		return array(
			'store_name'          => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'store_url'           => home_url( '/' ),
			'connected'           => $connected,
			'connect_url'         => $connected ? '' : $this->gateway->get_connect_url(),
			'update_manager'      => $this->gateway->get_update_manager_status(),
			'can_install'         => Capabilities::can_install(),
			'wordpress_version'   => wp_get_wp_version(),
			'woocommerce_version' => WC_VERSION,
			'php_version'         => PHP_VERSION,
		);
	}
}
