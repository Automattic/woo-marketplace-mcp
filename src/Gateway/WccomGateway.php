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
		$rows = $this->get_rows();
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		return array(
			'products'        => array_values( array_map( array( $this, 'to_product' ), $rows ) ),
			'updates_checked' => $this->were_updates_checked(),
		);
	}

	/**
	 * One product, for a change. With several subscriptions for it, the one that is most
	 * useful to this store wins: connected here, then unexpired with a free site, then unexpired.
	 *
	 * The result is for our own services only. It has two fields more than the public
	 * ones: file (main plugin file or theme stylesheet) and can_download.
	 *
	 * @param int $product_id Product ID.
	 * @return array<string, mixed>|WP_Error
	 */
	public function find_product( int $product_id ) {
		$rows = $this->get_rows();
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$best       = null;
		$best_score = -1;
		foreach ( $rows as $row ) {
			if ( (int) $row['product_id'] !== $product_id ) {
				continue;
			}
			$valid     = ! empty( $row['product_key'] ) && empty( $row['expired'] );
			$connected = ! empty( $row['active'] );
			$usable    = $valid && ( $connected || empty( $row['maxed'] ) );
			$score     = ( $usable ? 4 : 0 ) + ( $valid ? 2 : 0 ) + ( $connected ? 1 : 0 );
			if ( $score > $best_score ) {
				$best_score = $score;
				$best       = $this->to_product( $row ) + array(
					'file'         => (string) ( $row['local']['path'] ?? '' ),
					'can_download' => $usable,
				);
			}
		}

		return $best ?? new WP_Error( 'woo_marketplace_not_purchased', __( 'This product is not among the store\'s WooCommerce.com purchases. Use list-purchases to find the right product_id.', 'woo-marketplace-mcp' ) );
	}

	/**
	 * Whether WooCommerce.com is installing this product right now.
	 *
	 * @param int $product_id Product ID.
	 */
	public function is_wccom_installing( int $product_id ): bool {
		$this->load_installer();
		$state = \WC_WCCOM_Site_Installation_State_Storage::get_state( $product_id );
		return $state
			&& \WC_WCCOM_Site_Installation_State::STEP_STATUS_IN_PROGRESS === $state->get_last_step_status()
			&& (int) $state->get_started_date() > time() - HOUR_IN_SECONDS;
	}

	/**
	 * Download and unpack a product into WordPress's upgrade folder.
	 *
	 * Runs WooCommerce's own installer steps, but not its installation manager. The manager
	 * saves its progress per product, and an old or failed run there blocks every later one.
	 *
	 * @param int $product_id Product ID.
	 * @return object|WP_Error WooCommerce's installation state.
	 */
	public function fetch_package( int $product_id ) {
		$this->load_installer();
		$state = \WC_WCCOM_Site_Installation_State::initiate_new( $product_id, 'woo-marketplace-mcp' );

		$result = $this->run_installer_steps( $state, array( 'Get_Product_Info', 'Download_Product', 'Unpack_Product' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// WooCommerce checks only for an empty path here.
		if ( ! is_string( $state->get_unpacked_path() ) ) {
			return new WP_Error( 'woo_marketplace_unpack_failed', __( 'The downloaded package could not be unpacked. Nothing was installed.', 'woo-marketplace-mcp' ) );
		}
		return $state;
	}

	/**
	 * Move an unpacked package into place. For a theme, WooCommerce also connects the subscription.
	 *
	 * @param object $state State from fetch_package().
	 * @return true|WP_Error
	 */
	public function move_package( $state ) {
		return $this->run_installer_steps( $state, array( 'Move_Product' ) );
	}

	/**
	 * Delete an unpacked package that will not be installed.
	 *
	 * @param object $state State from fetch_package().
	 */
	public function discard_package( $state ): void {
		global $wp_filesystem;
		$path = $state->get_unpacked_path();
		if ( is_string( $path ) && '' !== $path && $wp_filesystem ) {
			$wp_filesystem->delete( $path, true );
		}
	}

	/**
	 * Forget which products are installed and connected, after a change.
	 */
	public function forget_installed(): void {
		wp_clean_plugins_cache( false );
		wp_clean_themes_cache( false );
		\WC_Helper::get_local_woo_plugins( false );
		\WC_Helper::get_local_woo_themes( false );
		\WC_Helper::_flush_subscriptions_cache();
	}

	/**
	 * Free the site that WooCommerce connected when it activated a plugin.
	 *
	 * @param string $file Main plugin file.
	 */
	public function disconnect_plugin( string $file ): void {
		\WC_Helper::deactivated_plugin( $file );
	}

	/**
	 * Run installer steps on a state that is not saved.
	 *
	 * @param object   $state State.
	 * @param string[] $steps Step names.
	 * @return true|WP_Error
	 */
	private function run_installer_steps( $state, array $steps ) {
		try {
			foreach ( $steps as $step ) {
				$class = 'WC_WCCOM_Site_Installation_Step_' . $step;
				( new $class( $state ) )->run();
			}
		} catch ( \WC_REST_WCCOM_Site_Installer_Error $error ) {
			wc_get_logger()->error( $error->get_error_code() . ': ' . wp_strip_all_tags( (string) $error->get_error_message() ), array( 'source' => 'woo-marketplace-mcp' ) );
			return new WP_Error( 'woo_marketplace_' . $error->get_error_code(), $this->get_installer_message( $error->get_error_code() ) );
		}
		return true;
	}

	/**
	 * Explain an installer error. The original text can hold server paths, so it only goes to the log.
	 *
	 * @param string $code WooCommerce's error code.
	 */
	private function get_installer_message( string $code ): string {
		switch ( $code ) {
			case 'product_info_failed':
			case 'invalid_product_info_response':
				return __( 'WooCommerce.com did not return details for this product. Nothing was installed. Try again later.', 'woo-marketplace-mcp' );
			case 'wccom_product_missing_subscription':
				return __( 'WooCommerce.com found no subscription for this product. Nothing was installed.', 'woo-marketplace-mcp' );
			case 'wccom_product_missing_package':
			case 'wporg_product_missing_download_link':
				return __( 'WooCommerce.com did not offer a download for this product. Nothing was installed. The subscription may have expired or have no free site.', 'woo-marketplace-mcp' );
			case 'missing_download_path':
				return __( 'The download failed. Nothing was installed. Try again later.', 'woo-marketplace-mcp' );
			case 'missing_unpacked_path':
				return __( 'The downloaded package could not be unpacked. Nothing was installed.', 'woo-marketplace-mcp' );
			default:
				return __( 'WooCommerce\'s installer reported an error. An administrator can find the details under WooCommerce > Status > Logs.', 'woo-marketplace-mcp' );
		}
	}

	/**
	 * Load the installer. WooCommerce does this only while it builds its own REST routes.
	 */
	private function load_installer(): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		\WC_WCCOM_Site::register_rest_namespace( array() );
	}

	/**
	 * Rows from WooCommerce, or why there are none.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private function get_rows() {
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

		return $rows;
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
