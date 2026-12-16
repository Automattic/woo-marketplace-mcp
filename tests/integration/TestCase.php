<?php
/**
 * Shared test code.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Tests;

use WooCommerce\MarketplaceMCP\Security\Capabilities;

/**
 * Fakes WooCommerce.com at the HTTP layer, so WooCommerce's own helper code runs.
 */
abstract class TestCase extends \WP_UnitTestCase {

	/**
	 * Fake responses by endpoint.
	 *
	 * @var array<string, array{0: int, 1: mixed}>
	 */
	protected $responses = array();

	/**
	 * Requested endpoints.
	 *
	 * @var string[]
	 */
	protected $requests = array();

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		Capabilities::register_role();
		\WC_Helper::_flush_subscriptions_cache();
		\WC_Helper_Updater::flush_updates_cache();
		\WC_Helper_API_Backoff::clear_all();
		$this->responses = array(
			'subscriptions' => array( 200, array() ),
			'update-check'  => array( 200, array() ),
		);
		add_filter( 'pre_http_request', array( $this, 'fake_http' ), 10, 3 );
	}

	/**
	 * Answer every request. Nothing leaves the test site.
	 *
	 * @param mixed  $response Response.
	 * @param array  $args     Arguments.
	 * @param string $url      Address.
	 */
	public function fake_http( $response, $args, $url ) {
		$endpoint         = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$this->requests[] = $endpoint;
		if ( ! isset( $this->responses[ $endpoint ] ) ) {
			return new \WP_Error( 'blocked', 'Not faked: ' . $endpoint );
		}
		list( $code, $body ) = $this->responses[ $endpoint ];
		return array(
			'headers'  => array(),
			'body'     => is_string( $body ) ? $body : wp_json_encode( $body ),
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Connect the store with fake credentials.
	 */
	protected function connect_store(): void {
		\WC_Helper_Options::update(
			'auth',
			array(
				'access_token'        => 'SECRET-token',
				'access_token_secret' => 'SECRET-token-secret',
				'site_id'             => 77,
			)
		);
	}

	/**
	 * A subscription as WooCommerce.com returns it.
	 *
	 * @param array<string, mixed> $values Values to change.
	 * @return array<string, mixed>
	 */
	protected function subscription( array $values = array() ): array {
		return array_merge(
			array(
				'product_key'    => 'SECRET-key',
				'product_id'     => 1001,
				'product_name'   => 'Bookings &amp; Rentals',
				'product_type'   => 'plugin',
				'product_status' => 'publish',
				'product_slug'   => 'bookings',
				'zip_slug'       => 'woocommerce-bookings',
				'product_url'    => 'https://woocommerce.com/products/bookings/?SECRET-url',
				'owner_email'    => 'SECRET@example.com',
				'is_shared'      => false,
				'key_type'       => 'single',
				'lifetime'       => false,
				'connections'    => array( 77 ),
				'expires'        => strtotime( '2030-05-01 00:00:00 UTC' ),
				'expired'        => false,
				'expiring'       => false,
				'sites_max'      => 1,
				'sites_active'   => 1,
				'autorenew'      => true,
				'maxed'          => true,
			),
			$values
		);
	}

	/**
	 * Sign in as the assistant role.
	 */
	protected function act_as_assistant(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Capabilities::ROLE ) ) );
	}
}
