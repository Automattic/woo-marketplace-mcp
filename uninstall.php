<?php
/**
 * Remove the assistant user, its passwords, the role and options.
 *
 * @package WooCommerce\MarketplaceMCP
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once ABSPATH . 'wp-admin/includes/user.php';

$woo_marketplace_mcp_user = get_user_by( 'id', (int) get_option( 'woo_marketplace_mcp_user_id' ) );

// Keep the account if someone has turned it into a normal user.
if ( $woo_marketplace_mcp_user && array( 'woo_marketplace_ai' ) === array_values( $woo_marketplace_mcp_user->roles ) ) {
	wp_delete_user( $woo_marketplace_mcp_user->ID );
}

remove_role( 'woo_marketplace_ai' );
delete_option( 'woo_marketplace_mcp_user_id' );
delete_option( 'woo_marketplace_mcp_operations' );
delete_option( 'woo_marketplace_mcp.lock' );
delete_transient( 'woo_marketplace_mcp_refreshed' );
