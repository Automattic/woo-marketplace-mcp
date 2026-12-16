<?php
/**
 * Install product ability.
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
 * Installs one purchase and leaves it inactive.
 */
final class InstallProduct {

	const NAME = 'woo-marketplace/install-product';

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
			'label'               => __( 'Install product', 'woo-marketplace-mcp' ),
			'description'         => __( 'Download and install one WooCommerce.com purchase on this store. It is left inactive, so the store does not change for shoppers. Before calling this, tell the store owner the product name and version and get their agreement. Themes also start using one of the subscription\'s sites when connected_to_store is false. Can take a minute. If it times out, do not repeat it: use get-operation.', 'woo-marketplace-mcp' ),
			'category'            => Registry::CATEGORY,
			'input_schema'        => Registry::product_input_schema(),
			'output_schema'       => Registry::change_output_schema( array( 'installed', 'already_installed' ) ),
			'execute_callback'    => array( $this, 'execute' ),
			'permission_callback' => array( Capabilities::class, 'can_install' ),
			'meta'                => Registry::change_meta( false ),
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
			'install',
			$product_id,
			function ( callable $note ) use ( $product_id ) {
				return $this->installer->install( $product_id, $note );
			}
		);
	}
}
