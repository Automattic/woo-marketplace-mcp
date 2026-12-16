<?php
/**
 * MCP server tests.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Tests;

use WooCommerce\MarketplaceMCP\Abilities\Registry;

/**
 * Covers exposure and access.
 */
class ServerTest extends TestCase {

	/**
	 * Only the server's own route exposes the abilities.
	 */
	public function test_abilities_are_not_public_elsewhere() {
		foreach ( array_merge( Registry::get_names(), array( 'woo-marketplace/install-product', 'woo-marketplace/activate-product' ) ) as $name ) {
			$meta = wp_get_ability( $name )->get_meta();
			$this->assertFalse( $meta['show_in_rest'], $name );
			$this->assertFalse( $meta['mcp']['public'], $name );
			$this->assertSame( in_array( $name, Registry::get_names(), true ), $meta['annotations']['readonly'], $name );
		}
	}

	/**
	 * The route refuses visitors and users without access.
	 */
	public function test_route_access() {
		$this->assertArrayHasKey( '/woo-marketplace/mcp', rest_get_server()->get_routes() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->initialize()->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$this->assertSame( 403, $this->initialize()->get_status() );
		$this->act_as_assistant();
		$this->assertSame( 200, $this->initialize()->get_status() );
	}

	/**
	 * Send an initialize request.
	 */
	private function initialize(): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/woo-marketplace/mcp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'Accept', 'application/json, text/event-stream' );
		$request->set_body( '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"test","version":"1"}}}' );
		return rest_get_server()->dispatch( $request );
	}
}
