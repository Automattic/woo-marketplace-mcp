<?php
/**
 * Checks before a change.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Services;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Basic requirements. This is not a compatibility test.
 */
class Requirements {

	/**
	 * Whether this site can install products at all.
	 *
	 * @return true|WP_Error
	 */
	public function check_site() {
		if ( is_multisite() ) {
			return new WP_Error( 'woo_marketplace_multisite', __( 'Installing is not supported on a WordPress multisite network.', 'woo-marketplace-mcp' ) );
		}
		if ( ! wp_is_file_mod_allowed( 'woo_marketplace_install' ) ) {
			return new WP_Error( 'woo_marketplace_file_changes_off', __( 'This site does not allow file changes (DISALLOW_FILE_MODS), so nothing can be installed from here. Ask whoever manages the hosting.', 'woo-marketplace-mcp' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		foreach ( array( WP_CONTENT_DIR, WP_PLUGIN_DIR, get_theme_root() ) as $folder ) {
			if ( ! wp_is_writable( $folder ) ) {
				return $this->not_writable();
			}
		}
		return WP_Filesystem() ? true : $this->not_writable();
	}

	/**
	 * Inspect an unpacked package before it is moved into place.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $type       plugin or theme, according to WooCommerce.com.
	 * @param string $path       Folder it was unpacked into.
	 * @return array{name: string, version: string, folder: string, file: string}|WP_Error
	 */
	public function check_package( int $product_id, string $type, string $path ) {
		$entries = array_values( array_diff( (array) scandir( $path ), array( '.', '..', '__MACOSX' ) ) );
		$folder  = $entries[0] ?? '';
		$source  = trailingslashit( $path ) . $folder;
		if ( 1 !== count( $entries ) || ! is_dir( $source ) ) {
			return $this->invalid_package();
		}

		$file = 'theme' === $type ? 'style.css' : $this->find_plugin_file( $source );
		if ( '' === $file || ! is_readable( $source . '/' . $file ) ) {
			return $this->invalid_package();
		}

		$headers = get_file_data(
			$source . '/' . $file,
			array(
				'name'       => 'theme' === $type ? 'Theme Name' : 'Plugin Name',
				'version'    => 'Version',
				'wordpress'  => 'Requires at least',
				'php'        => 'Requires PHP',
				'wc'         => 'WC requires at least',
				'product_id' => 'Woo',
			)
		);
		$name    = sanitize_text_field( $headers['name'] );
		if ( '' === $name ) {
			return $this->invalid_package();
		}

		$declared = (int) strtok( $headers['product_id'], ':' );
		if ( $declared && $declared !== $product_id ) {
			return new WP_Error( 'woo_marketplace_wrong_package', __( 'The downloaded package belongs to a different product. Nothing was installed.', 'woo-marketplace-mcp' ) );
		}

		$versions = $this->check_versions( $name, $headers['wordpress'], $headers['php'], $headers['wc'] );
		if ( is_wp_error( $versions ) ) {
			return $versions;
		}

		$destination = trailingslashit( 'theme' === $type ? get_theme_root() : WP_PLUGIN_DIR ) . $folder;
		if ( file_exists( $destination ) ) {
			return new WP_Error(
				'woo_marketplace_folder_exists',
				sprintf(
					/* translators: %s: folder name. */
					__( 'A folder named "%s" already exists on this store, so nothing was installed. It may be left over from an earlier install, or belong to a different product. An administrator needs to check it.', 'woo-marketplace-mcp' ),
					sanitize_text_field( $folder )
				)
			);
		}

		return array(
			'name'    => $name,
			'version' => sanitize_text_field( $headers['version'] ),
			'folder'  => $folder,
			'file'    => 'theme' === $type ? $folder : $folder . '/' . $file,
		);
	}

	/**
	 * Whether an installed plugin can run on this store.
	 *
	 * @param string $file Main plugin file.
	 * @return true|WP_Error
	 */
	public function check_plugin( string $file ) {
		$headers = get_file_data(
			WP_PLUGIN_DIR . '/' . $file,
			array(
				'name'      => 'Plugin Name',
				'wordpress' => 'Requires at least',
				'php'       => 'Requires PHP',
				'wc'        => 'WC requires at least',
			)
		);
		return $this->check_versions( sanitize_text_field( $headers['name'] ), $headers['wordpress'], $headers['php'], $headers['wc'] );
	}

	/**
	 * Compare declared minimums with this store.
	 *
	 * @param string $name Product name.
	 * @param string $wp   Minimum WordPress version, or empty.
	 * @param string $php  Minimum PHP version, or empty.
	 * @param string $wc   Minimum WooCommerce version, or empty.
	 * @return true|WP_Error
	 */
	private function check_versions( string $name, string $wp, string $php, string $wc ) {
		$problems = array();
		if ( ! is_wp_version_compatible( $wp ) ) {
			/* translators: 1: required version, 2: current version. */
			$problems[] = sprintf( __( 'WordPress %1$s (this store has %2$s)', 'woo-marketplace-mcp' ), $wp, wp_get_wp_version() );
		}
		if ( ! is_php_version_compatible( $php ) ) {
			/* translators: 1: required version, 2: current version. */
			$problems[] = sprintf( __( 'PHP %1$s (this store has %2$s)', 'woo-marketplace-mcp' ), $php, PHP_VERSION );
		}
		if ( '' !== $wc && version_compare( WC_VERSION, $wc, '<' ) ) {
			/* translators: 1: required version, 2: current version. */
			$problems[] = sprintf( __( 'WooCommerce %1$s (this store has %2$s)', 'woo-marketplace-mcp' ), $wc, WC_VERSION );
		}
		if ( ! $problems ) {
			return true;
		}
		return new WP_Error(
			'woo_marketplace_requirements_not_met',
			sanitize_text_field(
				sprintf(
					/* translators: 1: product name, 2: list of requirements. */
					__( '%1$s needs at least: %2$s. Nothing was changed.', 'woo-marketplace-mcp' ),
					$name,
					implode( '; ', $problems )
				)
			)
		);
	}

	/**
	 * The plugin's main file, or an empty string.
	 *
	 * @param string $folder Plugin folder.
	 */
	private function find_plugin_file( string $folder ): string {
		foreach ( (array) scandir( $folder ) as $file ) {
			if ( '.php' === substr( $file, -4 ) && '' !== get_file_data( $folder . '/' . $file, array( 'name' => 'Plugin Name' ) )['name'] ) {
				return $file;
			}
		}
		return '';
	}

	/**
	 * Error for a package without a recognizable plugin or theme.
	 */
	private function invalid_package(): WP_Error {
		return new WP_Error( 'woo_marketplace_invalid_package', __( 'The downloaded package does not contain a plugin or theme that WordPress can use. Nothing was installed.', 'woo-marketplace-mcp' ) );
	}

	/**
	 * Error for a filesystem that needs a password or is read-only.
	 */
	private function not_writable(): WP_Error {
		return new WP_Error( 'woo_marketplace_not_writable', __( 'WordPress cannot write to this store\'s plugin or theme folders, so nothing can be installed from here. Ask whoever manages the hosting.', 'woo-marketplace-mcp' ) );
	}
}
