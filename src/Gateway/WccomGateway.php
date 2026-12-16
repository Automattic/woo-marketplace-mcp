<?php
/**
 * Access to WooCommerce's WooCommerce.com helper.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Gateway;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The only class that calls WooCommerce's helper classes. They are not a documented
 * extension API, so any change in WooCommerce should need a fix here and nowhere else.
 */
class WccomGateway {

	const REFRESH_THROTTLE = 'woo_marketplace_mcp_refreshed';

	/**
	 * Whether the store is connected to WooCommerce.com.
	 */
	public function is_connected(): bool {
		return \WC_Helper::is_site_connected();
	}

	/**
	 * Where a merchant connects the store.
	 */
	public function get_connect_url(): string {
		return admin_url( 'admin.php?page=wc-admin&tab=my-subscriptions&path=%2Fextensions' );
	}

	/**
	 * Status of the plugin that delivers WooCommerce.com updates.
	 *
	 * @return string active, inactive or not_installed.
	 */
	public function get_update_manager_status(): string {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		if ( \WC_Woo_Update_Manager_Plugin::is_plugin_active() ) {
			return 'active';
		}
		return \WC_Woo_Update_Manager_Plugin::is_plugin_installed() ? 'inactive' : 'not_installed';
	}

	/**
	 * Drop cached data so the next read asks WooCommerce.com again. Limited to once a
	 * minute, and leaves WooCommerce's own rate-limit backoff in place.
	 */
	public function refresh(): void {
		if ( get_transient( self::REFRESH_THROTTLE ) ) {
			return;
		}
		set_transient( self::REFRESH_THROTTLE, 1, MINUTE_IN_SECONDS );
		\WC_Helper::_flush_subscriptions_cache();
		\WC_Helper_Updater::expire_updates_cache();
	}

	/**
	 * Purchases, plus installed WooCommerce.com products that have no subscription.
	 *
	 * @return array{products: array<int, array<string, mixed>>, updates_checked: bool}|WP_Error
	 */
	public function get_products() {
		if ( ! $this->is_connected() ) {
			return new WP_Error(
				'woo_marketplace_not_connected',
				sprintf(
					/* translators: %s: URL. */
					__( 'This store is not connected to WooCommerce.com. An administrator can connect it at %s', 'woo-marketplace-mcp' ),
					$this->get_connect_url()
				)
			);
		}

		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$rows = \WC_Helper::get_subscription_list_data();

		// WooCommerce returns an empty list when the request fails. Report the failure
		// instead, so it is never mistaken for having no purchases.
		$error = $this->get_request_error();
		if ( $error ) {
			return $error;
		}

		return array(
			'products'        => array_values( array_map( array( $this, 'to_product' ), $rows ) ),
			'updates_checked' => $this->were_updates_checked(),
		);
	}

	/**
	 * The last subscriptions request failure, if the current data depends on it.
	 */
	private function get_request_error(): ?WP_Error {
		$error = \WC_Helper::get_api_error();
		if ( $error ) {
			return new WP_Error( 'woo_marketplace_request_failed', wp_strip_all_tags( $error['message'] ) );
		}
		if (
			! \WC_Helper::has_cached_subscriptions()
			&& \WC_Helper_API_Backoff::is_rate_limited( \WC_Helper_API_Backoff::REQUEST_TYPE_SUBSCRIPTIONS )
		) {
			return new WP_Error( 'woo_marketplace_request_failed', __( 'WooCommerce.com is limiting requests from this store. Try again later.', 'woo-marketplace-mcp' ) );
		}
		return null;
	}

	/**
	 * Whether the update information is current.
	 */
	private function were_updates_checked(): bool {
		if ( \WC_Helper_API_Backoff::is_rate_limited( \WC_Helper_API_Backoff::REQUEST_TYPE_UPDATE_CHECK ) ) {
			return false;
		}
		$data = get_transient( '_woocommerce_helper_updates' );
		return ! is_array( $data ) || empty( $data['errors'] );
	}

	/**
	 * Copy only known-safe fields. The source rows also hold product keys and owner emails.
	 *
	 * @param array<string, mixed> $row Row from WC_Helper.
	 * @return array<string, mixed>
	 */
	private function to_product( array $row ): array {
		$local            = $row['local'] ?? array();
		$has_subscription = ! empty( $row['product_key'] );
		$expires          = (int) ( $row['expires'] ?? 0 );
		$type             = $row['product_type'] ?? ( $local['type'] ?? '' );

		if ( ! $has_subscription ) {
			$status = 'none';
		} elseif ( ! empty( $row['expired'] ) ) {
			$status = 'expired';
		} elseif ( ! empty( $row['expiring'] ) ) {
			$status = 'expiring';
		} else {
			$status = 'active';
		}

		return array(
			'product_id'          => (int) $row['product_id'],
			'name'                => $this->to_text( $row['product_name'] ?? '' ),
			'type'                => in_array( $type, array( 'plugin', 'theme' ), true ) ? $type : 'other',
			'subscription_status' => $status,
			'expires'             => $has_subscription && empty( $row['lifetime'] ) && $expires > 0 ? gmdate( 'Y-m-d', $expires ) : '',
			'auto_renews'         => ! empty( $row['autorenew'] ),
			'sites_used'          => (int) ( $row['sites_active'] ?? 0 ),
			'sites_allowed'       => (int) ( $row['sites_max'] ?? 0 ),
			'connected_to_store'  => ! empty( $row['active'] ),
			'installed'           => ! empty( $local['installed'] ),
			'active'              => ! empty( $local['active'] ),
			'installed_version'   => $this->to_text( $local['version'] ?? '' ),
			'latest_version'      => $this->to_text( $row['version'] ?? '' ),
			'update_available'    => ! empty( $row['has_update'] ),
		);
	}

	/**
	 * Plain text on one line.
	 *
	 * @param mixed $value Value from WooCommerce.com or a plugin header.
	 */
	private function to_text( $value ): string {
		return is_scalar( $value ) ? sanitize_text_field( html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ) ) : '';
	}
}
