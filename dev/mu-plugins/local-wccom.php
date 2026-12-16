<?php
/**
 * Plugin Name: Local WooCommerce.com (development only)
 * Description: Points WooCommerce at a local copy of WooCommerce.com. Configured in .wp-env.json. Not part of the released plugin.
 *
 * Settings:
 * - WOO_MARKETPLACE_DEV_WCCOM_URL: server to use, such as https://woocommerce.test. Empty uses the real WooCommerce.com.
 * - WOO_MARKETPLACE_DEV_WCCOM_HOST: where that server is as seen from the container. Empty uses normal DNS.
 *
 * @package WooCommerce\MarketplaceMCP
 */

defined( 'ABSPATH' ) || exit;

( static function () {
	$url    = defined( 'WOO_MARKETPLACE_DEV_WCCOM_URL' ) ? untrailingslashit( (string) WOO_MARKETPLACE_DEV_WCCOM_URL ) : '';
	$target = defined( 'WOO_MARKETPLACE_DEV_WCCOM_HOST' ) ? (string) WOO_MARKETPLACE_DEV_WCCOM_HOST : '';
	$host   = (string) wp_parse_url( $url, PHP_URL_HOST );

	if ( '' === $host || 'local' !== wp_get_environment_type() ) {
		return;
	}

	$is_local_wccom = static function ( $request_url ) use ( $host ) {
		return wp_parse_url( $request_url, PHP_URL_HOST ) === $host;
	};

	// WooCommerce's own hooks for the server address.
	add_filter(
		'woocommerce_helper_api_base',
		static function () use ( $url ) {
			return $url . '/wp-json/helper/1.0';
		}
	);
	add_filter(
		'woo_com_base_url',
		static function () use ( $url ) {
			return $url . '/';
		}
	);

	// Some WooCommerce code has the real address written in, so send those requests to the local server too.
	add_filter(
		'pre_http_request',
		static function ( $response, $args, $request_url ) use ( $url ) {
			$real = 'https://woocommerce.com/';
			if ( false !== $response || 0 !== strpos( $request_url, $real ) ) {
				return $response;
			}
			return wp_remote_request( $url . '/' . substr( $request_url, strlen( $real ) ), $args );
		},
		10,
		3
	);

	// The local server has a private address and its own certificate. Allow both, for this host only.
	add_filter(
		'http_request_host_is_external',
		static function ( $external, $request_host ) use ( $host ) {
			return $external || $request_host === $host;
		},
		10,
		2
	);
	add_filter(
		'http_request_args',
		static function ( $args, $request_url ) use ( $is_local_wccom ) {
			if ( $is_local_wccom( $request_url ) ) {
				$args['sslverify'] = false;
			}
			return $args;
		},
		10,
		2
	);

	// Inside the container the name points to the container itself, so send it to the Docker host.
	if ( '' !== $target ) {
		add_action(
			'http_api_curl',
			static function ( $handle, $args, $request_url ) use ( $host, $target, $is_local_wccom ) {
				if ( ! $is_local_wccom( $request_url ) ) {
					return;
				}
				$port = wp_parse_url( $request_url, PHP_URL_PORT );
				if ( ! $port ) {
					$port = 'http' === wp_parse_url( $request_url, PHP_URL_SCHEME ) ? 80 : 443;
				}
				curl_setopt( $handle, CURLOPT_RESOLVE, array( $host . ':' . $port . ':' . gethostbyname( $target ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Runs on WordPress's own handle.
			},
			10,
			3
		);
	}
} )();
