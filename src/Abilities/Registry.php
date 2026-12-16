<?php
/**
 * Ability registration.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Abilities;

use WooCommerce\MarketplaceMCP\Gateway\WccomGateway;

defined( 'ABSPATH' ) || exit;

/**
 * Registers every ability and knows their names.
 */
final class Registry {

	const CATEGORY = 'woo-marketplace';

	/**
	 * Hook registration.
	 */
	public function register(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Register the category.
	 */
	public function register_category(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Woo Marketplace', 'woo-marketplace-mcp' ),
				'description' => __( 'Products bought on WooCommerce.com.', 'woo-marketplace-mcp' ),
			)
		);
	}

	/**
	 * Register the abilities.
	 */
	public function register_abilities(): void {
		$gateway = new WccomGateway();
		foreach ( array( new GetConnectionStatus( $gateway ), new ListPurchases( $gateway ) ) as $ability ) {
			wp_register_ability( $ability::NAME, $ability->get_args() );
		}
	}

	/**
	 * Names exposed as MCP tools.
	 *
	 * @return string[]
	 */
	public static function get_names(): array {
		return array( GetConnectionStatus::NAME, ListPurchases::NAME );
	}

	/**
	 * Metadata for read-only abilities. They are reachable only through our own MCP
	 * server, not the adapter's default server or the Abilities REST API.
	 *
	 * @return array<string, mixed>
	 */
	public static function read_only_meta(): array {
		return array(
			'show_in_rest' => false,
			'mcp'          => array( 'public' => false ),
			'annotations'  => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
		);
	}
}
