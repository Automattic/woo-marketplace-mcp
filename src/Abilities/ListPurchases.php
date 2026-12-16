<?php
/**
 * List purchases ability.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Abilities;

use WooCommerce\MarketplaceMCP\Gateway\WccomGateway;
use WooCommerce\MarketplaceMCP\Security\Capabilities;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Lists WooCommerce.com purchases.
 */
final class ListPurchases {

	const NAME = 'woo-marketplace/list-purchases';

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
		$string  = array( 'type' => 'string' );
		$integer = array( 'type' => 'integer' );
		$boolean = array( 'type' => 'boolean' );

		return array(
			'label'               => __( 'List WooCommerce.com purchases', 'woo-marketplace-mcp' ),
			'description'         => __( 'List the plugins and themes this store owner bought on WooCommerce.com, whether each is installed, and whether an update is available. Also lists installed WooCommerce.com products that have no subscription. These are the store owner\'s own purchases, not subscriptions sold to the store\'s customers.', 'woo-marketplace-mcp' ),
			'category'            => Registry::CATEGORY,
			'input_schema'        => array(
				'type'                 => 'object',
				'default'              => array(),
				'properties'           => array(
					'show'    => array(
						'type'        => 'string',
						'enum'        => array( 'all', 'installed', 'not_installed', 'updates' ),
						'default'     => 'all',
						'description' => __( 'Which products to list.', 'woo-marketplace-mcp' ),
					),
					'refresh' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => __( 'Ask WooCommerce.com for fresh data instead of using saved data. Use only when a recent purchase is missing. Works at most once a minute.', 'woo-marketplace-mcp' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'products'        => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'product_id'          => $integer,
								'name'                => $string,
								'type'                => array(
									'type' => 'string',
									'enum' => array( 'plugin', 'theme', 'other' ),
								),
								'subscription_status' => array(
									'type'        => 'string',
									'enum'        => array( 'active', 'expiring', 'expired', 'none' ),
									'description' => __( 'none means the product is installed without a subscription on the connected account.', 'woo-marketplace-mcp' ),
								),
								'expires'             => array(
									'type'        => 'string',
									'description' => __( 'Date as YYYY-MM-DD. Empty when it does not expire or has no subscription.', 'woo-marketplace-mcp' ),
								),
								'auto_renews'         => $boolean,
								'sites_used'          => $integer,
								'sites_allowed'       => array(
									'type'        => 'integer',
									'description' => __( '0 means WooCommerce.com gave no limit.', 'woo-marketplace-mcp' ),
								),
								'connected_to_store'  => array(
									'type'        => 'boolean',
									'description' => __( 'Whether the subscription is in use on this store.', 'woo-marketplace-mcp' ),
								),
								'installed'           => $boolean,
								'active'              => array(
									'type'        => 'boolean',
									'description' => __( 'Whether the installed plugin or theme is switched on.', 'woo-marketplace-mcp' ),
								),
								'installed_version'   => $string,
								'latest_version'      => $string,
								'update_available'    => $boolean,
							),
						),
					),
					'total'           => $integer,
					'updates_checked' => array(
						'type'        => 'boolean',
						'description' => __( 'False when WooCommerce.com could not be asked about updates, so an update may exist even if update_available is false.', 'woo-marketplace-mcp' ),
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
		if ( ! empty( $input['refresh'] ) ) {
			$this->gateway->refresh();
		}

		$result = $this->gateway->get_products();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$show     = $input['show'] ?? 'all';
		$products = array_values(
			array_filter(
				$result['products'],
				static function ( array $product ) use ( $show ): bool {
					switch ( $show ) {
						case 'installed':
							return $product['installed'];
						case 'not_installed':
							return ! $product['installed'];
						case 'updates':
							return $product['update_available'];
						default:
							return true;
					}
				}
			)
		);

		return array(
			'products'        => $products,
			'total'           => count( $products ),
			'updates_checked' => $result['updates_checked'],
		);
	}
}
