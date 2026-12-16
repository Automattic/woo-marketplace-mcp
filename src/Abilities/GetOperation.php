<?php
/**
 * Get operation ability.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Abilities;

use WooCommerce\MarketplaceMCP\Security\Capabilities;
use WooCommerce\MarketplaceMCP\Services\Operations;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reports earlier installs and activations.
 */
final class GetOperation {

	const NAME   = 'woo-marketplace/get-operation';
	const LATEST = 5;

	/**
	 * Lock and log.
	 *
	 * @var Operations
	 */
	private $operations;

	/**
	 * Constructor.
	 *
	 * @param Operations $operations Lock and log.
	 */
	public function __construct( Operations $operations ) {
		$this->operations = $operations;
	}

	/**
	 * Registration arguments.
	 *
	 * @return array<string, mixed>
	 */
	public function get_args(): array {
		$string = array( 'type' => 'string' );

		return array(
			'label'               => __( 'Get operation', 'woo-marketplace-mcp' ),
			'description'         => __( 'See whether an earlier install or activation finished, and its result. Use this after install-product or activate-product timed out or said another change is running. Without an operation_id it returns the latest five.', 'woo-marketplace-mcp' ),
			'category'            => Registry::CATEGORY,
			'input_schema'        => array(
				'type'                 => 'object',
				'default'              => array(),
				'properties'           => array(
					'operation_id' => array(
						'type'        => 'string',
						'description' => __( 'From an earlier result. Leave out after a timeout.', 'woo-marketplace-mcp' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'operations' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'operation_id' => $string,
								'action'       => array(
									'type' => 'string',
									'enum' => array( 'install', 'activate' ),
								),
								'product_id'   => array( 'type' => 'integer' ),
								'product_name' => $string,
								'version'      => $string,
								'status'       => array(
									'type' => 'string',
									'enum' => array( 'running', 'succeeded', 'failed' ),
								),
								'message'      => $string,
								'started'      => array(
									'type'        => 'string',
									'description' => __( 'Time in UTC.', 'woo-marketplace-mcp' ),
								),
								'finished'     => array(
									'type'        => 'string',
									'description' => __( 'Time in UTC. Empty when it did not finish.', 'woo-marketplace-mcp' ),
								),
							),
						),
					),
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
	 * @param array<string, mixed>|null $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute( $input = array() ) {
		$id         = $input['operation_id'] ?? '';
		$operations = $this->operations->get_all();

		if ( '' !== $id ) {
			$operations = wp_list_filter( $operations, array( 'operation_id' => $id ) );
			if ( ! $operations ) {
				return new WP_Error( 'woo_marketplace_no_operation', __( 'No operation has this ID. Leave out operation_id to see the latest ones.', 'woo-marketplace-mcp' ) );
			}
		}

		return array(
			'operations' => array_map(
				static function ( array $operation ): array {
					return array(
						'operation_id' => $operation['operation_id'],
						'action'       => $operation['action'],
						'product_id'   => $operation['product_id'],
						'product_name' => $operation['product_name'],
						'version'      => $operation['version'],
						'status'       => $operation['status'],
						'message'      => $operation['message'],
						'started'      => gmdate( 'Y-m-d\TH:i:s\Z', $operation['started'] ),
						'finished'     => $operation['finished'] ? gmdate( 'Y-m-d\TH:i:s\Z', $operation['finished'] ) : '',
					);
				},
				array_slice( array_values( $operations ), 0, self::LATEST )
			),
		);
	}
}
