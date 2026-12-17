<?php
/**
 * Installs and activates purchases.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Services;

use WooCommerce\MarketplaceMCP\Gateway\WccomGateway;
use Throwable;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Callers check permission first: WordPress's upgrader and activation functions do not.
 */
class Installer {

	/**
	 * WooCommerce.com access.
	 *
	 * @var WccomGateway
	 */
	private $gateway;

	/**
	 * Requirement checks.
	 *
	 * @var Requirements
	 */
	private $requirements;

	/**
	 * Health check.
	 *
	 * @var HealthCheck
	 */
	private $health;

	/**
	 * Constructor.
	 *
	 * @param WccomGateway $gateway      WooCommerce.com access.
	 * @param Requirements $requirements Requirement checks.
	 * @param HealthCheck  $health       Health check.
	 */
	public function __construct( WccomGateway $gateway, Requirements $requirements, HealthCheck $health ) {
		$this->gateway      = $gateway;
		$this->requirements = $requirements;
		$this->health       = $health;
	}

	/**
	 * Install a purchase without activating it.
	 *
	 * @param int      $product_id Product ID.
	 * @param callable $note       Records the product's name and version.
	 * @return array<string, mixed>|WP_Error
	 */
	public function install( int $product_id, callable $note ) {
		$site = $this->requirements->check_site();
		if ( is_wp_error( $site ) ) {
			return $site;
		}

		$product = $this->gateway->find_product( $product_id );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$note( $product['name'], $product['installed_version'] );
		if ( $product['installed'] ) {
			return $this->result( 'already_installed', $product, __( 'This product is already installed. Nothing was changed.', 'woo-marketplace-mcp' ) );
		}
		if ( 'expired' === $product['subscription_status'] ) {
			return new WP_Error( 'woo_marketplace_expired', __( 'The subscription for this product has expired, so it cannot be downloaded. The store owner can renew it on WooCommerce.com.', 'woo-marketplace-mcp' ) );
		}
		if ( ! $product['can_download'] ) {
			return new WP_Error( 'woo_marketplace_no_free_site', __( 'Every site included in this subscription is in use, so it cannot be downloaded for this store. The store owner can disconnect another site or buy another subscription on WooCommerce.com.', 'woo-marketplace-mcp' ) );
		}
		if ( $this->gateway->is_wccom_installing( $product_id ) ) {
			return new WP_Error( 'woo_marketplace_wccom_installing', __( 'WooCommerce.com is already installing this product. Wait for it to finish, then use list-purchases.', 'woo-marketplace-mcp' ) );
		}

		$package = $this->gateway->fetch_package( $product_id );
		if ( is_wp_error( $package ) ) {
			return $package;
		}

		$type = (string) $package->get_product_type();
		$new  = in_array( $type, array( 'plugin', 'theme' ), true )
			? $this->requirements->check_package( $product_id, $type, $package->get_unpacked_path() )
			: new WP_Error( 'woo_marketplace_not_installable', __( 'This product is not a plugin or theme, so it cannot be installed.', 'woo-marketplace-mcp' ) );
		if ( is_wp_error( $new ) ) {
			$this->gateway->discard_package( $package );
			return $new;
		}
		$note( $new['name'], $new['version'] );

		$moved = $this->gateway->move_package( $package );
		$this->gateway->forget_installed();

		// WooCommerce's installer also reports success when it changed nothing, so look at the files.
		$file   = 'theme' === $type ? get_theme_root() . '/' . $new['folder'] . '/style.css' : WP_PLUGIN_DIR . '/' . $new['file'];
		$exists = is_readable( $file ) && get_file_data( $file, array( 'version' => 'Version' ) )['version'] === $new['version'];
		if ( is_wp_error( $moved ) || ! $exists ) {
			return new WP_Error( 'woo_marketplace_install_failed', __( 'The files could not be put in place, so the install did not finish. An administrator can find the details under WooCommerce > Status > Logs.', 'woo-marketplace-mcp' ) );
		}

		return $this->result(
			'installed',
			array(
				'type'              => $type,
				'name'              => $new['name'],
				'installed_version' => $new['version'],
				'active'            => false,
			) + $this->refresh( $product_id, $product ),
			'theme' === $type
				? __( 'The theme is installed but not active. An administrator can switch to it under Appearance > Themes.', 'woo-marketplace-mcp' )
				: __( 'The plugin is installed but not active. Ask the store owner before activating it with activate-product.', 'woo-marketplace-mcp' )
		);
	}

	/**
	 * Activate an installed WooCommerce.com plugin, and switch it off again if the store breaks.
	 *
	 * @param int      $product_id Product ID.
	 * @param callable $note       Records the product's name and version.
	 * @return array<string, mixed>|WP_Error
	 */
	public function activate( int $product_id, callable $note ) {
		if ( is_multisite() ) {
			return new WP_Error( 'woo_marketplace_multisite', __( 'Activating is not supported on a WordPress multisite network.', 'woo-marketplace-mcp' ) );
		}

		$product = $this->gateway->find_product( $product_id );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$note( $product['name'], $product['installed_version'] );
		if ( ! $product['installed'] ) {
			return new WP_Error( 'woo_marketplace_not_installed', __( 'This product is not installed. Use install-product first.', 'woo-marketplace-mcp' ) );
		}
		if ( 'theme' === $product['type'] ) {
			return new WP_Error( 'woo_marketplace_theme', __( 'Themes cannot be activated from here, because that changes how the whole store looks. An administrator can switch themes under Appearance > Themes.', 'woo-marketplace-mcp' ) );
		}
		if ( $product['active'] ) {
			return $this->result( 'already_active', $product, __( 'This plugin is already active. Nothing was changed.', 'woo-marketplace-mcp' ) );
		}

		$file  = $product['file'];
		$ready = $this->requirements->check_plugin( $file );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		$before = $this->health->run();
		$level  = ob_get_level();
		try {
			$activated = activate_plugin( $file );
		} catch ( Throwable $error ) {
			wc_get_logger()->error( $error->getMessage(), array( 'source' => 'woo-marketplace-mcp' ) );
			// It may have crashed after WordPress marked it active.
			if ( is_plugin_active( $file ) ) {
				$this->undo_activation( $product );
			}
			return new WP_Error( 'woo_marketplace_plugin_crashed', __( 'The plugin crashed while it was being activated, so it is not active. It is still installed. An administrator can find the details under WooCommerce > Status > Logs.', 'woo-marketplace-mcp' ) );
		} finally {
			// WordPress leaves its output buffer open when a plugin throws. Anything the
			// plugin printed would then end up in front of the JSON reply.
			while ( ob_get_level() > $level && ob_end_clean() ) {
				continue;
			}
		}

		// WordPress also returns an error when the plugin printed something but is now active.
		if ( ! is_plugin_active( $file ) ) {
			return new WP_Error(
				'woo_marketplace_activation_failed',
				sprintf(
					/* translators: %s: reason. */
					__( 'The plugin could not be activated: %s', 'woo-marketplace-mcp' ),
					is_wp_error( $activated ) ? sanitize_text_field( $activated->get_error_message() ) : __( 'WordPress gave no reason.', 'woo-marketplace-mcp' )
				)
			);
		}

		$this->gateway->forget_installed();
		$current = $this->refresh( $product_id, $product );
		$health  = $this->health->compare( $before, $this->health->run() );

		if ( 'broken' === $health ) {
			$this->undo_activation( $product );
			return new WP_Error( 'woo_marketplace_store_broke', __( 'The store stopped loading correctly after the plugin was activated, so it was switched off again. The plugin is still installed. Its own database changes, if any, were not undone.', 'woo-marketplace-mcp' ) );
		}

		return $this->result(
			'activated',
			array( 'active' => true ) + $current,
			'passed' === $health
				? __( 'The plugin is active and the store still loads.', 'woo-marketplace-mcp' )
				: __( 'The plugin is active, but this store could not check its own pages. Ask the store owner to open the store and make sure it loads.', 'woo-marketplace-mcp' )
		);
	}

	/**
	 * Switch a plugin off and free the site its activation took.
	 *
	 * @param array<string, mixed> $product Product before the activation.
	 */
	private function undo_activation( array $product ): void {
		// Silent, because the plugin's own code may be what is broken.
		deactivate_plugins( $product['file'], true );
		if ( ! $product['connected_to_store'] ) {
			$this->gateway->disconnect_plugin( $product['file'] );
		}
	}

	/**
	 * The product after a change. Falls back to what was known before if WooCommerce.com does not answer.
	 *
	 * @param int                  $product_id Product ID.
	 * @param array<string, mixed> $product    Product before the change.
	 * @return array<string, mixed>
	 */
	private function refresh( int $product_id, array $product ): array {
		$current = $this->gateway->find_product( $product_id );
		return is_wp_error( $current ) ? $product : $current;
	}

	/**
	 * Build a result.
	 *
	 * @param string               $status  Status.
	 * @param array<string, mixed> $product Product.
	 * @param string               $message What happened.
	 * @return array<string, mixed>
	 */
	private function result( string $status, array $product, string $message ): array {
		return array(
			'status'             => $status,
			'product_id'         => $product['product_id'],
			'name'               => $product['name'],
			'type'               => $product['type'],
			'version'            => $product['installed_version'],
			'active'             => $product['active'],
			'connected_to_store' => $product['connected_to_store'],
			'message'            => $message,
		);
	}
}
