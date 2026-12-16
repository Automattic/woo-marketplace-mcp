<?php
/**
 * Capabilities and role.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Security;

defined( 'ABSPATH' ) || exit;

/**
 * An application password works on the whole REST API. The AI role therefore gets
 * only our own capability, never a core one such as install_plugins.
 */
final class Capabilities {

	const READ = 'woo_marketplace_read';
	const ROLE = 'woo_marketplace_ai';

	/**
	 * Create the role. Safe to call more than once.
	 */
	public static function register_role(): void {
		if ( ! get_role( self::ROLE ) ) {
			add_role(
				self::ROLE,
				__( 'Marketplace AI assistant', 'woo-marketplace-mcp' ),
				array(
					'read'     => true,
					self::READ => true,
				)
			);
		}
	}

	/**
	 * Whether the current user may read marketplace data.
	 */
	public static function can_read(): bool {
		return current_user_can( self::READ ) || current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Whether the current user may create and revoke assistant connections.
	 */
	public static function can_manage_connections(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'create_users' ) && current_user_can( 'edit_users' );
	}
}
