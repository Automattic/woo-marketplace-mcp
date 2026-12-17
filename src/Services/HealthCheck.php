<?php
/**
 * Store health check.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Asks the store for a few of its own pages, to see whether a change broke it. It finds
 * crashes, not wrong behavior.
 */
class HealthCheck {

	/**
	 * Status of each page. Pages that could not be reached are 0.
	 *
	 * @return array<string, int>
	 */
	public function run(): array {
		$pages = array(
			home_url( '/' ),
			wc_get_page_permalink( 'shop' ),
			admin_url( 'admin-ajax.php' ),
			rest_url( 'woo-marketplace/mcp' ),
		);

		$statuses = array();
		foreach ( array_unique( $pages ) as $page ) {
			$response          = wp_remote_get(
				add_query_arg( 'woo-marketplace-check', wp_rand(), $page ),
				array(
					'timeout'   => 15, // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- A slow store is not a broken one.
					/** This filter is documented in wp-includes/class-wp-http-streams.php */
					'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
				)
			);
			$statuses[ $page ] = (int) wp_remote_retrieve_response_code( $response );

			// Many hosts block requests to themselves. Do not wait for every page to time out.
			if ( 0 === $statuses[ $page ] ) {
				break;
			}
		}
		return $statuses;
	}

	/**
	 * Compare two runs. Only a page that worked before and crashes now counts as broken.
	 *
	 * @param array<string, int> $before First run.
	 * @param array<string, int> $after  Second run.
	 * @return string passed, broken or not_checked.
	 */
	public function compare( array $before, array $after ): string {
		$result = 'not_checked';
		foreach ( $before as $page => $status ) {
			if ( 0 === $status || $status >= 500 || empty( $after[ $page ] ) ) {
				continue;
			}
			if ( $after[ $page ] >= 500 ) {
				return 'broken';
			}
			$result = 'passed';
		}
		return $result;
	}
}
