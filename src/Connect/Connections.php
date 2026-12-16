<?php
/**
 * Assistant user and its application passwords.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Connect;

use WooCommerce\MarketplaceMCP\Security\Capabilities;
use WP_Application_Passwords;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and revokes connections. Each AI client gets its own application password.
 */
final class Connections {

	const USER_OPTION = 'woo_marketplace_mcp_user_id';
	const APP_ID      = '6f0f6f0e-3d0b-4c53-9d5f-0d1f8a7c2b41';
	const LOGIN       = 'woo-marketplace-ai';

	/**
	 * The assistant user, if it exists.
	 */
	public function get_user(): ?WP_User {
		$user = get_user_by( 'id', (int) get_option( self::USER_OPTION ) );
		return $user ? $user : null;
	}

	/**
	 * Create a connection.
	 *
	 * @param string $name Name shown in the list of connections.
	 * @return array{username: string, password: string}|WP_Error
	 */
	public function create( string $name ) {
		$user = $this->get_or_create_user();
		if ( is_wp_error( $user ) ) {
			return $user;
		}

		// The password works on the whole REST API, so refuse if someone has since given
		// this user more access than the assistant role has.
		if ( array( Capabilities::ROLE ) !== array_values( $user->roles ) || user_can( $user, 'edit_posts' ) || user_can( $user, 'manage_woocommerce' ) || user_can( $user, 'install_plugins' ) ) {
			return new WP_Error(
				'woo_marketplace_user_has_extra_access',
				sprintf(
					/* translators: 1: username, 2: role name. */
					__( 'The user "%1$s" has more access than it should. Set its role to "%2$s" only, then try again.', 'woo-marketplace-mcp' ),
					$user->user_login,
					__( 'Marketplace AI assistant', 'woo-marketplace-mcp' )
				)
			);
		}

		if ( ! wp_is_application_passwords_available_for_user( $user ) ) {
			return new WP_Error( 'woo_marketplace_no_application_passwords', __( 'Application passwords are not available. The store needs HTTPS, or a security plugin has turned them off.', 'woo-marketplace-mcp' ) );
		}

		$created = WP_Application_Passwords::create_new_application_password(
			$user->ID,
			array(
				'name'   => $name,
				'app_id' => self::APP_ID,
			)
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}

		return array(
			'username' => $user->user_login,
			'password' => $created[0],
		);
	}

	/**
	 * Existing connections, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_all(): array {
		$user = $this->get_user();
		return $user ? array_reverse( WP_Application_Passwords::get_user_application_passwords( $user->ID ) ) : array();
	}

	/**
	 * Revoke one connection.
	 *
	 * @param string $uuid Application password ID.
	 */
	public function revoke( string $uuid ): bool {
		$user = $this->get_user();
		return $user && true === WP_Application_Passwords::delete_application_password( $user->ID, $uuid );
	}

	/**
	 * Find or create the assistant user.
	 *
	 * @return WP_User|WP_Error
	 */
	private function get_or_create_user() {
		$user = $this->get_user();
		if ( $user ) {
			return $user;
		}

		Capabilities::register_role();

		// Never adopt an existing account that happens to have this name.
		$login  = self::LOGIN;
		$suffix = 2;
		while ( username_exists( $login ) ) {
			$login = self::LOGIN . '-' . $suffix;
			++$suffix;
		}

		$user_id = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_pass'    => wp_generate_password( 64, true, true ),
				'display_name' => __( 'Marketplace AI assistant', 'woo-marketplace-mcp' ),
				'role'         => Capabilities::ROLE,
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		update_option( self::USER_OPTION, $user_id, false );
		return get_user_by( 'id', $user_id );
	}
}
