<?php
/**
 * Install and activate tests.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Tests;

use WooCommerce\MarketplaceMCP\Abilities\Registry;
use WooCommerce\MarketplaceMCP\Security\Capabilities;
use WooCommerce\MarketplaceMCP\Services\Operations;

/**
 * Runs WooCommerce's real installer on small packages made here.
 */
class InstallTest extends TestCase {

	const FOLDER = 'wmm-test-product';

	/**
	 * Package to serve as a download.
	 *
	 * @var string
	 */
	private $package = '';

	/**
	 * Health check answers, in order. Empty means every page works.
	 *
	 * @var int[]
	 */
	private $pages = array();

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$this->delete_test_product();
		$this->forget_dependencies();
		delete_option( Operations::LOCK . '.lock' );
		Capabilities::set_installs_allowed( true );
		$this->connect_store();
		$this->act_as_assistant();
		$this->offer( array( 'connections' => array() ) );
		$this->make_package();
		add_filter( 'pre_http_request', array( $this, 'fake_files_and_pages' ), 20, 3 );
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		$this->delete_test_product();
		Capabilities::set_installs_allowed( false );
		parent::tear_down();
	}

	/**
	 * Serve the package and the store's own pages.
	 *
	 * @param mixed  $response Response.
	 * @param array  $args     Arguments.
	 * @param string $url      Address.
	 */
	public function fake_files_and_pages( $response, $args, $url ) {
		$code = 0;
		if ( false !== strpos( $url, 'SECRET-package.zip' ) && $this->package ) {
			copy( $this->package, $args['filename'] );
			$code = 200;
		} elseif ( false !== strpos( $url, 'woo-marketplace-check' ) ) {
			$code = $this->pages ? array_shift( $this->pages ) : 200;
		}
		if ( ! $code ) {
			return $response;
		}
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => $args['filename'],
		);
	}

	/**
	 * Offer the product on the fake WooCommerce.com.
	 *
	 * @param array<string, mixed> $values Subscription values.
	 * @param string               $type   plugin or theme.
	 */
	private function offer( array $values = array(), string $type = 'plugin' ): void {
		$values += array(
			'zip_slug'     => self::FOLDER,
			'product_type' => $type,
			'maxed'        => false,
			'sites_active' => 0,
		);

		$this->responses['subscriptions'] = array( 200, array( $this->subscription( $values ) ) );
		$this->responses['update-check']  = array(
			200,
			array(
				1001 => array(
					'version' => '1.2.3',
					'url'     => 'https://woocommerce.com/',
					'package' => 'https://woocommerce.com/SECRET-package.zip',
				),
			),
		);
		$this->responses['info']          = array(
			200,
			array(
				'_product_type' => $type,
				'name'          => 'Test Product',
			),
		);
		$this->responses['activate']      = array( 200, array() );
		$this->responses['deactivate']    = array( 200, array() );
	}

	/**
	 * Build a package.
	 *
	 * @param string                $headers Extra header lines.
	 * @param string                $code    Plugin code.
	 * @param array<string, string> $files   Files instead of the normal plugin, by path.
	 */
	private function make_package( string $headers = 'Woo: 1001:abc', string $code = '', array $files = array() ): void {
		$files         = $files ? $files : array( self::FOLDER . '/main.php' => "<?php\n/*\nPlugin Name: Test Product\nVersion: 1.2.3\n$headers\n*/\n$code" );
		$this->package = wp_tempnam( 'wmm' );
		$zip           = new \ZipArchive();
		$zip->open( $this->package, \ZipArchive::OVERWRITE );
		foreach ( $files as $name => $content ) {
			$zip->addFromString( $name, $content );
		}
		$zip->close();
	}

	/**
	 * Remove what a test installed.
	 */
	private function delete_test_product(): void {
		\WP_Filesystem();
		foreach ( array( WP_PLUGIN_DIR, get_theme_root() ) as $root ) {
			$GLOBALS['wp_filesystem']->delete( $root . '/' . self::FOLDER, true );
		}
		wp_clean_plugins_cache( false );
		wp_clean_themes_cache( false );
		\WC_Helper::get_local_woo_plugins( false );
		\WC_Helper::get_local_woo_themes( false );
	}

	/**
	 * Make WordPress read plugin dependencies again. It normally does so once per request.
	 */
	private function forget_dependencies(): void {
		$initialized = new \ReflectionProperty( \WP_Plugin_Dependencies::class, 'initialized' );
		$initialized->setAccessible( true );
		$initialized->setValue( null, false );
		foreach ( array( 'plugins', 'dependency_filepaths', 'dependencies', 'dependency_slugs' ) as $name ) {
			$property = new \ReflectionProperty( \WP_Plugin_Dependencies::class, $name );
			$property->setAccessible( true );
			$property->setValue( null, null );
		}
	}

	/**
	 * Run an ability on the test product.
	 *
	 * @param string $name Short name.
	 */
	private function run_ability( string $name ) {
		return wp_get_ability( 'woo-marketplace/' . $name )->execute( array( 'product_id' => 1001 ) );
	}

	/**
	 * Expect an error and that nothing was installed.
	 *
	 * @param string $code Error code without prefix.
	 */
	private function assert_refused( string $code ): void {
		$result = $this->run_ability( 'install-product' );
		$this->assertWPError( $result );
		$this->assertSame( 'woo_marketplace_' . $code, $result->get_error_code() );
		$this->assertStringNotContainsString( 'SECRET', $result->get_error_message() );
		$this->assertDirectoryDoesNotExist( WP_PLUGIN_DIR . '/' . self::FOLDER );
		$this->assertSame( array(), glob( WP_CONTENT_DIR . '/upgrade/*SECRET*' ), 'Unpacked files are left over.' );
		$this->assertFalse( get_option( Operations::LOCK . '.lock' ), 'The lock was not released.' );
	}

	/**
	 * The assistant installs with only our own capabilities, and nothing is activated.
	 */
	public function test_install() {
		$this->assertFalse( current_user_can( 'install_plugins' ) );

		$result = $this->run_ability( 'install-product' );

		$this->assertNotWPError( $result );
		$this->assertSame( 'installed', $result['status'] );
		$this->assertSame( '1.2.3', $result['version'] );
		$this->assertFalse( $result['active'] );
		$this->assertFileExists( WP_PLUGIN_DIR . '/' . self::FOLDER . '/main.php' );
		$this->assertFalse( is_plugin_active( self::FOLDER . '/main.php' ) );
		$this->assertNotContains( 'activate', $this->requests, 'Installing a plugin must not use a site.' );
		$this->assertStringNotContainsString( 'SECRET', wp_json_encode( array( $result, get_option( Operations::OPTION ) ) ) );
		$this->assertFalse( get_option( 'wccom-product-installation-state-1001' ) );

		$this->assertSame( 'already_installed', $this->run_ability( 'install-product' )['status'] );
	}

	/**
	 * Subscriptions that do not allow a download.
	 */
	public function test_subscription_problems() {
		$this->offer(
			array(
				'connections' => array(),
				'expired'     => true,
			)
		);
		$this->assert_refused( 'expired' );

		\WC_Helper::_flush_subscriptions_cache();
		$this->offer(
			array(
				'connections' => array( 5 ),
				'maxed'       => true,
			)
		);
		$this->assert_refused( 'no_free_site' );

		\WC_Helper::_flush_subscriptions_cache();
		$this->responses['subscriptions'] = array( 200, array() );
		$this->assert_refused( 'not_purchased' );
		$this->assertNotContains( 'info', $this->requests );
	}

	/**
	 * A fully used subscription still works on a store it is connected to.
	 */
	public function test_full_subscription_connected_here() {
		$this->offer(
			array(
				'connections' => array( 77 ),
				'maxed'       => true,
			)
		);
		$this->assertSame( 'installed', $this->run_ability( 'install-product' )['status'] );
	}

	/**
	 * Packages that must not be installed.
	 *
	 * @dataProvider bad_packages
	 * @param string                $error   Error code.
	 * @param string                $headers Header lines.
	 * @param array<string, string> $files   Files.
	 */
	public function test_bad_packages( string $error, string $headers, array $files = array() ) {
		$this->make_package( $headers, '', $files );
		$this->assert_refused( $error );
	}

	/**
	 * Bad packages.
	 */
	public function bad_packages(): array {
		return array(
			'new PHP'         => array( 'requirements_not_met', 'Requires PHP: 99.0' ),
			'new WordPress'   => array( 'requirements_not_met', 'Requires at least: 99.0' ),
			'new WooCommerce' => array( 'requirements_not_met', 'WC requires at least: 99.0' ),
			'other product'   => array( 'wrong_package', 'Woo: 2002:abc' ),
			'no plugin'       => array( 'invalid_package', '', array( self::FOLDER . '/readme.txt' => 'Hello' ) ),
			'loose files'     => array(
				'invalid_package',
				'',
				array(
					'a.php' => '<?php // Plugin Name: A',
					'b.php' => '',
				),
			),
		);
	}

	/**
	 * Failures on the way.
	 */
	public function test_download_problems() {
		file_put_contents( $this->package, 'not a zip' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assert_refused( 'unpack_failed' );

		$this->package = '';
		$this->assert_refused( 'missing_download_path' );

		$this->responses['info'] = array( 500, array() );
		$this->assert_refused( 'product_info_failed' );

		$this->offer( array( 'connections' => array() ) );
		$this->responses['update-check'] = array( 200, array( 1001 => array( 'version' => '1.2.3' ) ) );
		$this->assert_refused( 'wccom_product_missing_package' );
	}

	/**
	 * Files of something else are never replaced.
	 */
	public function test_existing_folder() {
		$this->offer(
			array(
				'connections' => array(),
				'zip_slug'    => 'another-name',
			)
		);
		wp_mkdir_p( WP_PLUGIN_DIR . '/' . self::FOLDER );
		file_put_contents( WP_PLUGIN_DIR . '/' . self::FOLDER . '/mine.txt', 'mine' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$result = $this->run_ability( 'install-product' );

		$this->assertWPError( $result );
		$this->assertSame( 'woo_marketplace_folder_exists', $result->get_error_code() );
		$this->assertSame( array( 'mine.txt' ), array_values( array_diff( scandir( WP_PLUGIN_DIR . '/' . self::FOLDER ), array( '.', '..' ) ) ) );
	}

	/**
	 * Sites where files cannot change.
	 */
	public function test_file_changes_not_allowed() {
		add_filter( 'file_mod_allowed', '__return_false' );
		$this->assert_refused( 'file_changes_off' );
		remove_filter( 'file_mod_allowed', '__return_false' );

		$ftp = static function () {
			return 'ftpext';
		};
		add_filter( 'filesystem_method', $ftp );
		$this->assert_refused( 'not_writable' );
		remove_filter( 'filesystem_method', $ftp );
	}

	/**
	 * A run by WooCommerce.com is respected while it is recent. An old one does not block forever.
	 */
	public function test_run_by_woocommerce_com() {
		$state = array(
			'idempotency_key'  => 'theirs',
			'last_step_name'   => 'download_product',
			'last_step_status' => 'in-progress',
			'last_step_error'  => null,
			'started_date'     => time(),
		);
		update_option( 'wccom-product-installation-state-1001', $state );
		$this->assert_refused( 'wccom_installing' );

		update_option( 'wccom-product-installation-state-1001', array( 'started_date' => time() - DAY_IN_SECONDS ) + $state );
		$this->assertSame( 'installed', $this->run_ability( 'install-product' )['status'] );
		$this->assertSame( 'theirs', get_option( 'wccom-product-installation-state-1001' )['idempotency_key'] );
	}

	/**
	 * Themes install but are not switched to.
	 */
	public function test_theme() {
		$active = get_stylesheet();
		$this->offer( array( 'connections' => array() ), 'theme' );
		$this->make_package(
			'',
			'',
			array(
				self::FOLDER . '/style.css' => "/*\nTheme Name: Test Theme\nVersion: 1.2.3\nWoo: 1001:abc\n*/",
				self::FOLDER . '/index.php' => '<?php',
			)
		);

		$this->assertSame( 'installed', $this->run_ability( 'install-product' )['status'] );
		$this->assertFileExists( get_theme_root() . '/' . self::FOLDER . '/style.css' );
		$this->assertContains( 'activate', $this->requests, 'WooCommerce connects a theme when it is installed.' );

		$result = $this->run_ability( 'activate-product' );
		$this->assertSame( 'woo_marketplace_theme', $result->get_error_code() );
		$this->assertSame( $active, get_stylesheet() );
	}

	/**
	 * Activation works, uses a site, and is repeatable.
	 */
	public function test_activate() {
		$this->assertSame( 'woo_marketplace_not_installed', $this->run_ability( 'activate-product' )->get_error_code() );
		$this->run_ability( 'install-product' );

		$result = $this->run_ability( 'activate-product' );

		$this->assertNotWPError( $result );
		$this->assertSame( 'activated', $result['status'] );
		$this->assertTrue( $result['active'] );
		$this->assertTrue( is_plugin_active( self::FOLDER . '/main.php' ) );
		$this->assertContains( 'activate', $this->requests );
		$this->assertSame( 'already_active', $this->run_ability( 'activate-product' )['status'] );
	}

	/**
	 * A plugin that breaks the store is switched off and its site is freed.
	 */
	public function test_activation_that_breaks_the_store() {
		$this->run_ability( 'install-product' );
		$pages       = count( ( new \WooCommerce\MarketplaceMCP\Services\HealthCheck() )->run() );
		$this->pages = array_merge( array_fill( 0, $pages, 200 ), array( 500 ) );
		add_action(
			'woocommerce_helper_subscription_activate_success',
			function () {
				$this->offer( array( 'connections' => array( 77 ) ) );
			}
		);

		$result = $this->run_ability( 'activate-product' );

		$this->assertWPError( $result );
		$this->assertSame( 'woo_marketplace_store_broke', $result->get_error_code() );
		$this->assertFalse( is_plugin_active( self::FOLDER . '/main.php' ) );
		$this->assertContains( 'deactivate', $this->requests );
	}

	/**
	 * A store that was already failing, or cannot check itself, does not blame the plugin.
	 */
	public function test_health_check_is_fair() {
		$health = new \WooCommerce\MarketplaceMCP\Services\HealthCheck();
		$this->assertSame( 'not_checked', $health->compare( array( 'a' => 500 ), array( 'a' => 500 ) ) );
		$this->assertSame( 'not_checked', $health->compare( array( 'a' => 0 ), array( 'a' => 0 ) ) );
		$this->assertSame( 'not_checked', $health->compare( array( 'a' => 200 ), array( 'a' => 0 ) ) );
		$this->assertSame( 'passed', $health->compare( array( 'a' => 401 ), array( 'a' => 401 ) ) );
		$this->assertSame(
			'broken',
			$health->compare(
				array(
					'a' => 200,
					'b' => 200,
				),
				array(
					'a' => 200,
					'b' => 500,
				)
			)
		);
	}

	/**
	 * A plugin that needs another plugin is not activated.
	 */
	public function test_missing_dependency() {
		$this->make_package( "Woo: 1001:abc\nRequires Plugins: some-missing-plugin" );
		$this->run_ability( 'install-product' );

		$this->forget_dependencies();
		$result = $this->run_ability( 'activate-product' );

		$this->assertWPError( $result );
		$this->assertSame( 'woo_marketplace_activation_failed', $result->get_error_code() );
		$this->assertFalse( is_plugin_active( self::FOLDER . '/main.php' ) );
	}

	/**
	 * A plugin that throws while it loads is reported, and the lock is released.
	 */
	public function test_plugin_that_throws() {
		// PHP includes a plugin file once per request, so this one needs its own name.
		$code = "<?php\n/*\nPlugin Name: Test Product\nVersion: 1.2.3\nWoo: 1001:abc\n*/\necho 'SECRET-output';\nthrow new Exception( 'SECRET-path' );";
		$this->make_package( '', '', array( self::FOLDER . '/throws.php' => $code ) );
		$this->run_ability( 'install-product' );
		$level  = ob_get_level();
		$result = $this->run_ability( 'activate-product' );
		$left   = ob_get_level() - $level;
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
		$this->assertSame( 0, $left, 'An output buffer was left open.' );

		$this->assertWPError( $result );
		$this->assertSame( 'woo_marketplace_plugin_crashed', $result->get_error_code() );
		$this->assertStringNotContainsString( 'SECRET', $result->get_error_message() );
		$this->assertFalse( is_plugin_active( self::FOLDER . '/throws.php' ) );
		$this->assertFalse( get_option( Operations::LOCK . '.lock' ) );
	}

	/**
	 * A plugin that crashes after WordPress marked it active does not stay on.
	 */
	public function test_crash_after_activation() {
		$this->run_ability( 'install-product' );
		add_action(
			'activated_plugin',
			static function () {
				throw new \Error( 'late crash' );
			}
		);
		$level  = ob_get_level();
		$result = $this->run_ability( 'activate-product' );
		$left   = ob_get_level() - $level;
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
		$this->assertSame( 0, $left, 'An output buffer was left open.' );

		$this->assertWPError( $result );
		$this->assertSame( 'woo_marketplace_plugin_crashed', $result->get_error_code() );
		$this->assertFalse( is_plugin_active( self::FOLDER . '/main.php' ) );
	}

	/**
	 * One change at a time.
	 */
	public function test_lock() {
		update_option( Operations::LOCK . '.lock', time() );
		$result = $this->run_ability( 'install-product' );
		$this->assertSame( 'woo_marketplace_busy', $result->get_error_code() );
		$this->assertNotEmpty( get_option( Operations::LOCK . '.lock' ), 'Another run\'s lock must stay.' );

		update_option( Operations::LOCK . '.lock', time() - DAY_IN_SECONDS );
		$this->assertSame( 'installed', $this->run_ability( 'install-product' )['status'] );
	}

	/**
	 * Results can be read later, including a change that never finished.
	 */
	public function test_get_operation() {
		$ability = wp_get_ability( 'woo-marketplace/get-operation' );
		delete_option( Operations::OPTION );
		$this->assertSame( array(), $ability->execute( array() )['operations'] );

		$this->run_ability( 'activate-product' );
		$done = $this->run_ability( 'install-product' );

		$latest = $ability->execute( array() )['operations'];
		$this->assertSame( array( 'succeeded', 'failed' ), array_column( $latest, 'status' ) );
		$this->assertSame( array( '1.2.3', '' ), array_column( $latest, 'version' ) );
		$this->assertSame( 'Test Product', $latest[0]['product_name'] );
		$this->assertNotEmpty( $latest[1]['product_name'], 'A failed change also has a name.' );
		$this->assertArrayNotHasKey( 'user_id', $latest[0] );
		$this->assertCount( 1, $ability->execute( array( 'operation_id' => $done['operation_id'] ) )['operations'] );
		$this->assertWPError( $ability->execute( array( 'operation_id' => 'nope' ) ) );

		$stored               = get_option( Operations::OPTION );
		$stored[0]['status']  = 'running';
		$stored[0]['started'] = time() - DAY_IN_SECONDS;
		update_option( Operations::OPTION, $stored );
		$this->assertSame( 'failed', $ability->execute( array() )['operations'][0]['status'] );
	}

	/**
	 * Off means off, for everyone and at every layer.
	 */
	public function test_setting_and_permissions() {
		$this->assertContains( 'woo-marketplace/install-product', Registry::get_names() );
		$ability = wp_get_ability( 'woo-marketplace/install-product' );
		$input   = array( 'product_id' => 1001 );
		$this->assertTrue( $ability->check_permissions( $input ) );

		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$manager = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		wp_set_current_user( $admin );
		$this->assertTrue( $ability->check_permissions( $input ) );
		wp_set_current_user( $manager );
		$this->assertNotTrue( $ability->check_permissions( $input ) );

		Capabilities::set_installs_allowed( false );
		$this->assertNotContains( 'woo-marketplace/install-product', Registry::get_names() );
		foreach ( array( 'install-product', 'activate-product' ) as $name ) {
			wp_set_current_user( $admin );
			$this->assertWPError( $this->run_ability( $name ) );
			$this->act_as_assistant();
			$this->assertWPError( $this->run_ability( $name ) );
		}
		$this->assertNotContains( 'info', $this->requests );
	}
}
