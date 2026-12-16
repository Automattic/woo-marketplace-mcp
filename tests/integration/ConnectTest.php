<?php
/**
 * Connection tests.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Tests;

use WooCommerce\MarketplaceMCP\Connect\ClientSetup;
use WooCommerce\MarketplaceMCP\Connect\Connections;
use WooCommerce\MarketplaceMCP\Security\Capabilities;

/**
 * Covers the assistant user, its passwords and the client formats.
 */
class ConnectTest extends TestCase {

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
	}

	/**
	 * Connections share one limited user but have separate passwords.
	 */
	public function test_create_and_revoke() {
		$connections = new Connections();
		$first       = $connections->create( 'Claude Desktop' );
		$second      = $connections->create( 'Cursor' );

		$this->assertNotWPError( $first );
		$this->assertSame( $first['username'], $second['username'] );
		$this->assertNotSame( $first['password'], $second['password'] );

		$user = $connections->get_user();
		foreach ( array( 'install_plugins', 'update_plugins', 'edit_posts', 'manage_woocommerce', 'list_users' ) as $cap ) {
			$this->assertFalse( user_can( $user, $cap ), $cap );
		}

		$all = $connections->get_all();
		$this->assertSame( array( 'Cursor', 'Claude Desktop' ), array_column( $all, 'name' ) );
		$this->assertTrue( $connections->revoke( $all[0]['uuid'] ) );
		$this->assertFalse( $connections->revoke( $all[0]['uuid'] ) );
		$this->assertCount( 1, $connections->get_all() );
	}

	/**
	 * An existing account with the same name is never taken over.
	 */
	public function test_does_not_adopt_existing_account() {
		$existing = self::factory()->user->create(
			array(
				'user_login' => Connections::LOGIN,
				'role'       => 'administrator',
			)
		);

		$result = ( new Connections() )->create( 'Cursor' );

		$this->assertNotWPError( $result );
		$this->assertNotSame( $existing, ( new Connections() )->get_user()->ID );
	}

	/**
	 * No password is created once the user has gained access.
	 */
	public function test_refuses_user_with_extra_access() {
		$connections = new Connections();
		$connections->create( 'Cursor' );
		$connections->get_user()->add_role( 'administrator' );

		$result = $connections->create( 'Cursor' );

		$this->assertWPError( $result );
		$this->assertCount( 1, $connections->get_all() );
	}

	/**
	 * Every client gets the same details, and the bundle holds no password.
	 */
	public function test_client_formats() {
		$setup = new ClientSetup( 'https://shop.example.com/wp-json/woo-marketplace/mcp' );

		$this->assertSame( 'woo-marketplace-shop-example-com', $setup->get_server_name() );
		foreach ( array( $setup->get_claude_code_command( 'ai', 'pass123' ), $setup->get_codex_command( 'ai', 'pass123' ) ) as $command ) {
			$this->assertStringContainsString( 'WP_API_URL="https://shop.example.com/wp-json/woo-marketplace/mcp"', $command );
			$this->assertStringContainsString( 'WP_API_PASSWORD="pass123"', $command );
			$this->assertStringEndsWith( '-- npx -y ' . ClientSetup::BRIDGE_PACKAGE, $command );
		}

		$cursor = json_decode( $setup->get_cursor_json( 'ai', 'pass123' ), true );
		$this->assertSame( 'pass123', $cursor['mcpServers']['woo-marketplace-shop-example-com']['env']['WP_API_PASSWORD'] );

		$manifest = $setup->get_mcpb_manifest( 'ai' );
		$this->assertSame( '${user_config.app_password}', $manifest['server']['mcp_config']['env']['WP_API_PASSWORD'] );
		$this->assertTrue( $manifest['user_config']['app_password']['sensitive'] );
	}

	/**
	 * The role holds nothing beyond reading.
	 */
	public function test_role() {
		$this->assertSame(
			array(
				'read'             => true,
				Capabilities::READ => true,
			),
			get_role( Capabilities::ROLE )->capabilities
		);
	}
}
