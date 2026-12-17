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
 * only our own capabilities, never a core one such as install_plugins.
 */
final class Capabilities {

	const READ    = 'woo_marketplace_read';
	const INSTALL = 'woo_marketplace_install';
	const ROLE    = 'woo_marketplace_ai';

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
	 * Whether an administrator has allowed assistants to install and activate. Off by
	 * default. Stored as a capability of the AI role, so there is no second setting to disagree with.
	 */
	public static function are_installs_allowed(): bool {
		$role = get_role( self::ROLE );
		return $role && $role->has_cap( self::INSTALL );
	}

	/**
	 * Allow or stop installs and activation for every connected assistant.
	 *
	 * @param bool $allowed Whether to allow them.
	 */
	public static function set_installs_allowed( bool $allowed ): void {
		self::register_role();
		$role = get_role( self::ROLE );
		if ( $allowed ) {
			$role->add_cap( self::INSTALL );
		} else {
			$role->remove_cap( self::INSTALL );
		}
	}

	/**
	 * Whether the current user may install and activate purchases. The setting also applies
	 * to administrators who connect an assistant with their own password.
	 */
	public static function can_install(): bool {
		return self::are_installs_allowed()
			&& ( current_user_can( self::INSTALL ) || self::can_change_products() );
	}

	/**
	 * Whether the current user may do by hand what the setting lets assistants do.
	 */
	public static function can_change_products(): bool {
		return current_user_can( 'install_plugins' ) && current_user_can( 'install_themes' ) && current_user_can( 'activate_plugins' );
	}

	/**
	 * Whether the current user may create and revoke assistant connections.
	 */
	public static function can_manage_connections(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'create_users' ) && current_user_can( 'edit_users' );
	}
}
