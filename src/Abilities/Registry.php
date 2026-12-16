<?php
/**
 * Ability registration.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Abilities;

use WooCommerce\MarketplaceMCP\Gateway\WccomGateway;
use WooCommerce\MarketplaceMCP\Security\Capabilities;
use WooCommerce\MarketplaceMCP\Services\HealthCheck;
use WooCommerce\MarketplaceMCP\Services\Installer;
use WooCommerce\MarketplaceMCP\Services\Operations;
use WooCommerce\MarketplaceMCP\Services\Requirements;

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
		$gateway    = new WccomGateway();
		$operations = new Operations();
		$installer  = new Installer( $gateway, new Requirements(), new HealthCheck() );
		$abilities  = array(
			new GetConnectionStatus( $gateway ),
			new ListPurchases( $gateway ),
			new GetOperation( $operations ),
			new InstallProduct( $installer, $operations ),
			new ActivateProduct( $installer, $operations ),
		);
		foreach ( $abilities as $ability ) {
			wp_register_ability( $ability::NAME, $ability->get_args() );
		}
	}

	/**
	 * Names exposed as MCP tools. Tools that make changes are left out until an
	 * administrator allows them. Each one also checks permission when it runs.
	 *
	 * @return string[]
	 */
	public static function get_names(): array {
		$names = array( GetConnectionStatus::NAME, ListPurchases::NAME, GetOperation::NAME );
		return Capabilities::are_installs_allowed() ? array_merge( $names, array( InstallProduct::NAME, ActivateProduct::NAME ) ) : $names;
	}

	/**
	 * Metadata for read-only abilities. They are reachable only through our own MCP
	 * server, not the adapter's default server or the Abilities REST API.
	 *
	 * @return array<string, mixed>
	 */
	public static function read_only_meta(): array {
		return self::meta( true, false );
	}

	/**
	 * Metadata for abilities that change the store. Equally hard to reach.
	 *
	 * @param bool $destructive Whether clients should treat it as risky.
	 * @return array<string, mixed>
	 */
	public static function change_meta( bool $destructive ): array {
		return self::meta( false, $destructive );
	}

	/**
	 * Input for abilities that take one product.
	 *
	 * @return array<string, mixed>
	 */
	public static function product_input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'product_id' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'From list-purchases.', 'woo-marketplace-mcp' ),
				),
			),
			'required'             => array( 'product_id' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Output of abilities that change one product.
	 *
	 * @param string[] $statuses Possible statuses.
	 * @return array<string, mixed>
	 */
	public static function change_output_schema( array $statuses ): array {
		$string  = array( 'type' => 'string' );
		$boolean = array( 'type' => 'boolean' );

		return array(
			'type'       => 'object',
			'properties' => array(
				'operation_id'       => $string,
				'status'             => array(
					'type' => 'string',
					'enum' => $statuses,
				),
				'product_id'         => array( 'type' => 'integer' ),
				'name'               => $string,
				'type'               => $string,
				'version'            => $string,
				'active'             => $boolean,
				'connected_to_store' => array(
					'type'        => 'boolean',
					'description' => __( 'Whether the subscription is in use on this store, which takes one of its sites.', 'woo-marketplace-mcp' ),
				),
				'message'            => $string,
			),
		);
	}

	/**
	 * Build metadata.
	 *
	 * @param bool $read_only   Whether it changes nothing.
	 * @param bool $destructive Whether clients should treat it as risky.
	 * @return array<string, mixed>
	 */
	private static function meta( bool $read_only, bool $destructive ): array {
		return array(
			'show_in_rest' => false,
			'mcp'          => array( 'public' => false ),
			'annotations'  => array(
				'readonly'    => $read_only,
				'destructive' => $destructive,
				'idempotent'  => true,
			),
		);
	}
}
