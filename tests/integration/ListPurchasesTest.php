<?php
/**
 * List purchases tests.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Tests;

/**
 * Covers the list-purchases ability through the Abilities API.
 */
class ListPurchasesTest extends TestCase {

	/**
	 * Run the ability.
	 *
	 * @param array<string, mixed> $input Input.
	 */
	private function run_ability( array $input = array() ) {
		return wp_get_ability( 'woo-marketplace/list-purchases' )->execute( $input );
	}

	/**
	 * Purchases are returned, with nothing secret.
	 */
	public function test_lists_purchases_without_secrets() {
		$this->connect_store();
		$this->act_as_assistant();
		$this->responses['subscriptions'] = array( 200, array( $this->subscription() ) );
		$this->responses['update-check']  = array(
			200,
			array(
				1001 => array(
					'version' => '3.2.1',
					'url'     => 'https://woocommerce.com/?SECRET-url',
					'package' => 'https://woocommerce.com/SECRET-package.zip',
				),
			),
		);

		$result = $this->run_ability();

		$this->assertNotWPError( $result );
		$this->assertSame( 1, $result['total'] );
		$this->assertTrue( $result['updates_checked'] );
		$this->assertSame(
			array(
				'product_id'          => 1001,
				'name'                => 'Bookings & Rentals',
				'type'                => 'plugin',
				'subscription_status' => 'active',
				'expires'             => '2030-05-01',
				'auto_renews'         => true,
				'sites_used'          => 1,
				'sites_allowed'       => 1,
				'connected_to_store'  => true,
				'installed'           => false,
				'active'              => false,
				'installed_version'   => '',
				'latest_version'      => '3.2.1',
				'update_available'    => false,
			),
			$result['products'][0]
		);
		$this->assertStringNotContainsString( 'SECRET', wp_json_encode( $result ) );
	}

	/**
	 * An account with no purchases is a normal, empty result.
	 */
	public function test_no_purchases() {
		$this->connect_store();
		$this->act_as_assistant();

		$result = $this->run_ability();

		$this->assertNotWPError( $result );
		$this->assertSame( 0, $result['total'] );
	}

	/**
	 * A failed request must never look like having no purchases, also when asked again.
	 *
	 * @dataProvider failures
	 * @param int   $code Status code.
	 * @param mixed $body Body.
	 */
	public function test_failed_request_is_an_error( int $code, $body ) {
		$this->connect_store();
		$this->act_as_assistant();
		$this->responses['subscriptions'] = array( $code, $body );

		foreach ( array( 'first', 'second' ) as $attempt ) {
			$result = $this->run_ability();
			$this->assertWPError( $result, $attempt );
			$this->assertSame( 'woo_marketplace_request_failed', $result->get_error_code(), $attempt );
		}
	}

	/**
	 * Failure cases.
	 */
	public function failures(): array {
		return array(
			'signed out'   => array( 401, array() ),
			'rate limited' => array( 429, array() ),
			'server error' => array( 500, array() ),
			'not JSON'     => array( 200, '<html>' ),
		);
	}

	/**
	 * An unconnected store explains itself and sends no request.
	 */
	public function test_unconnected_store() {
		$this->act_as_assistant();

		$result = $this->run_ability();

		$this->assertWPError( $result );
		$this->assertSame( 'woo_marketplace_not_connected', $result->get_error_code() );
		$this->assertNotContains( 'subscriptions', $this->requests );
	}

	/**
	 * A failed update check is reported.
	 */
	public function test_failed_update_check_is_reported() {
		$this->connect_store();
		$this->act_as_assistant();
		$this->responses['subscriptions'] = array( 200, array( $this->subscription() ) );
		$this->responses['update-check']  = array( 500, array() );

		$result = $this->run_ability();

		$this->assertNotWPError( $result );
		$this->assertFalse( $result['updates_checked'] );
	}

	/**
	 * Refresh asks WooCommerce.com again, at most once a minute.
	 */
	public function test_refresh_is_throttled() {
		$this->connect_store();
		$this->act_as_assistant();
		$this->responses['subscriptions'] = array( 200, array( $this->subscription() ) );

		$this->run_ability();
		$this->run_ability();
		$this->run_ability( array( 'refresh' => true ) );
		$this->run_ability( array( 'refresh' => true ) );

		$this->assertCount( 2, array_keys( $this->requests, 'subscriptions', true ) );
	}

	/**
	 * Filter and statuses.
	 */
	public function test_statuses_and_filter() {
		$this->connect_store();
		$this->act_as_assistant();
		$this->responses['subscriptions'] = array(
			200,
			array(
				$this->subscription( array( 'expired' => true ) ),
				$this->subscription(
					array(
						'product_id' => 1002,
						'zip_slug'   => 'other',
						'expiring'   => true,
					)
				),
				$this->subscription(
					array(
						'product_id' => 1003,
						'zip_slug'   => 'third',
						'lifetime'   => true,
					)
				),
			),
		);

		$products = array_column( $this->run_ability( array( 'show' => 'not_installed' ) )['products'], null, 'product_id' );

		$this->assertSame( 'expired', $products[1001]['subscription_status'] );
		$this->assertSame( 'expiring', $products[1002]['subscription_status'] );
		$this->assertSame( '', $products[1003]['expires'] );
		$this->assertSame( 0, $this->run_ability( array( 'show' => 'installed' ) )['total'] );
	}

	/**
	 * Other users are refused.
	 */
	public function test_permissions() {
		$ability = wp_get_ability( 'woo-marketplace/list-purchases' );

		wp_set_current_user( 0 );
		$this->assertNotTrue( $ability->check_permissions( array() ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertNotTrue( $ability->check_permissions( array() ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->assertTrue( $ability->check_permissions( array() ) );
		$this->act_as_assistant();
		$this->assertTrue( $ability->check_permissions( array() ) );
	}
}
