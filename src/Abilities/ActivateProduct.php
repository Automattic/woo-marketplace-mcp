<?php
/**
 * Activate product ability.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Abilities;

use WooCommerce\MarketplaceMCP\Security\Capabilities;
use WooCommerce\MarketplaceMCP\Services\Installer;
use WooCommerce\MarketplaceMCP\Services\Operations;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Activates one installed WooCommerce.com plugin.
 */
final class ActivateProduct {

	const NAME = 'woo-marketplace/activate-product';

	/**
	 * Installer.
	 *
	 * @var Installer
	 */
	private $installer;

	/**
	 * Lock and log.
	 *
	 * @var Operations
	 */
	private $operations;

	/**
	 * Constructor.
	 *
	 * @param Installer  $installer  Installer.
	 * @param Operations $operations Lock and log.
	 */
	public function __construct( Installer $installer, Operations $operations ) {
		$this->installer  = $installer;
		$this->operations = $operations;
	}

	/**
	 * Registration arguments.
	 *
	 * @return array<string, mixed>
	 */
	public function get_args(): array {
		return array(
			'label'               => __( 'Activate product', 'woo-marketplace-mcp' ),
			'description'         => __( 'Switch on one installed WooCommerce.com plugin. This changes the live store and runs the plugin\'s code. Before calling this, tell the store owner the product name, and that it uses one of the subscription\'s sites when connected_to_store is false, and get their agreement. If the store stops loading, the plugin is switched off again. Does not work for themes. If it times out, do not repeat it: use get-operation.', 'woo-marketplace-mcp' ),
			'category'            => Registry::CATEGORY,
			'input_schema'        => Registry::product_input_schema(),
			'output_schema'       => Registry::change_output_schema( array( 'activated', 'already_active' ) ),
			'execute_callback'    => array( $this, 'execute' ),
			'permission_callback' => array( Capabilities::class, 'can_install' ),
			'meta'                => Registry::change_meta( true ),
		);
	}

	/**
	 * Run the ability.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute( $input ) {
		$product_id = (int) $input['product_id'];
		return $this->operations->run(
			'activate',
			$product_id,
			function ( callable $note ) use ( $product_id ) {
				return $this->installer->activate( $product_id, $note );
			}
		);
	}
}
