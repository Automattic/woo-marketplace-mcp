<?php
/**
 * WooCommerce.com MCP block under WooCommerce > Settings > Advanced > WooCommerce.com.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Connect;

use WooCommerce\MarketplaceMCP\Gateway\WccomGateway;
use WooCommerce\MarketplaceMCP\Mcp\ServerProvider;
use WooCommerce\MarketplaceMCP\Security\Capabilities;
use WooCommerce\MarketplaceMCP\Services\Operations;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Connects AI clients and lists existing connections.
 */
final class ConnectPage {

	const SLUG         = 'woo-marketplace-mcp';
	const NONCE_CREATE = 'woo_marketplace_mcp_create';
	const NONCE_REVOKE = 'woo_marketplace_mcp_revoke';
	const NONCE_BUNDLE = 'woo_marketplace_mcp_bundle';
	const NONCE_ACCESS = 'woo_marketplace_mcp_access';

	/**
	 * New connection to show once: client, username and password.
	 *
	 * @var array<string, string>|null
	 */
	private $created = null;

	/**
	 * Error from the submitted form.
	 *
	 * @var WP_Error|null
	 */
	private $error = null;

	/**
	 * Hook registration.
	 */
	public function register(): void {
		add_action( 'load-woocommerce_page_wc-settings', array( $this, 'load' ) );
		// Runs after WooCommerce closes its settings form, because forms cannot be nested.
		add_action( 'woocommerce_after_settings_advanced', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::NONCE_REVOKE, array( $this, 'handle_revoke' ) );
		add_action( 'admin_post_' . self::NONCE_BUNDLE, array( $this, 'handle_bundle' ) );
		add_action( 'admin_post_' . self::NONCE_ACCESS, array( $this, 'handle_access' ) );
	}

	/**
	 * Whether this request is for our settings section and the user may manage connections.
	 */
	private static function is_current_screen(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only picks what to show.
		$tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return 'advanced' === $tab && 'woocommerce_com' === $section && Capabilities::can_manage_connections();
	}

	/**
	 * Handle the create form before any output. The password is shown in this response
	 * and is never stored in readable form.
	 */
	public function load(): void {
		if ( ! self::is_current_screen() ) {
			return;
		}
		wp_enqueue_style( self::SLUG, plugins_url( 'assets/connect.css', WOO_MARKETPLACE_MCP_FILE ), array(), WOO_MARKETPLACE_MCP_VERSION );
		wp_enqueue_script( self::SLUG, plugins_url( 'assets/connect.js', WOO_MARKETPLACE_MCP_FILE ), array( 'wp-i18n', 'wp-a11y' ), WOO_MARKETPLACE_MCP_VERSION, true );

		if ( ! isset( $_POST['woo_marketplace_client'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked below.
			return;
		}
		check_admin_referer( self::NONCE_CREATE );
		nocache_headers();

		$client  = sanitize_key( wp_unslash( $_POST['woo_marketplace_client'] ) );
		$clients = ClientSetup::get_clients();
		if ( ! isset( $clients[ $client ] ) ) {
			$this->error = new WP_Error( 'woo_marketplace_unknown_client', __( 'Choose an assistant from the list.', 'woo-marketplace-mcp' ) );
			return;
		}

		$result = ( new Connections() )->create( $clients[ $client ] );
		if ( is_wp_error( $result ) ) {
			$this->error = $result;
			return;
		}
		$this->created = array( 'client' => $client ) + $result;
	}

	/**
	 * Revoke a connection.
	 */
	public function handle_revoke(): void {
		check_admin_referer( self::NONCE_REVOKE );
		if ( ! Capabilities::can_manage_connections() ) {
			wp_die( esc_html__( 'You cannot do this.', 'woo-marketplace-mcp' ), 403 );
		}
		$uuid    = isset( $_POST['uuid'] ) ? sanitize_text_field( wp_unslash( $_POST['uuid'] ) ) : '';
		$revoked = ( new Connections() )->revoke( $uuid );
		wp_safe_redirect( add_query_arg( 'revoked', $revoked ? '1' : '0', self::get_url() ) );
		exit;
	}

	/**
	 * Allow or stop installs.
	 */
	public function handle_access(): void {
		check_admin_referer( self::NONCE_ACCESS );
		$allow = isset( $_POST['allow'] ) && '1' === $_POST['allow'];
		// Anyone who manages connections may turn this off. Turning it on needs the same access by hand.
		if ( ! Capabilities::can_manage_connections() || ( $allow && ! Capabilities::can_change_products() ) ) {
			wp_die( esc_html__( 'You cannot do this.', 'woo-marketplace-mcp' ), 403 );
		}
		Capabilities::set_installs_allowed( $allow );
		wp_safe_redirect( add_query_arg( 'installs', $allow ? '1' : '0', self::get_url() ) );
		exit;
	}

	/**
	 * Download the Claude Desktop bundle.
	 */
	public function handle_bundle(): void {
		check_admin_referer( self::NONCE_BUNDLE );
		$user = ( new Connections() )->get_user();
		if ( ! $user || ! Capabilities::can_manage_connections() ) {
			wp_die( esc_html__( 'You cannot do this.', 'woo-marketplace-mcp' ), 403 );
		}
		$setup = new ClientSetup( ServerProvider::get_url() );
		$path  = $setup->create_mcpb_file( $user->user_login );
		if ( null === $path ) {
			wp_die( esc_html__( 'This server cannot create the file because the PHP zip extension is missing. Ask your host to turn it on.', 'woo-marketplace-mcp' ), 500 );
		}

		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $setup->get_server_name() . '.mcpb' ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams a small temporary file.
		wp_delete_file( $path );
		exit;
	}

	/**
	 * Address of the block.
	 */
	private static function get_url(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=advanced&section=woocommerce_com#' . self::SLUG );
	}

	/**
	 * Render the block.
	 */
	public function render(): void {
		if ( ! self::is_current_screen() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification -- Only picks a message. Saving other settings keeps the address, so ignore posts.
		$revoked = isset( $_GET['revoked'] ) && empty( $_POST ) ? sanitize_key( wp_unslash( $_GET['revoked'] ) ) : '';
		?>
		<?php // The wc-settings-prevent-change-event class stops WooCommerce treating these fields as unsaved settings. ?>
		<div id="<?php echo esc_attr( self::SLUG ); ?>" class="wmm wc-settings-prevent-change-event">
			<h2><?php esc_html_e( 'WooCommerce.com MCP', 'woo-marketplace-mcp' ); ?></h2>
			<p class="wmm-intro"><?php esc_html_e( 'Connect an AI assistant so you can ask it what you have bought on WooCommerce.com and which products need an update. You can also allow it to install them.', 'woo-marketplace-mcp' ); ?></p>

			<?php
			// phpcs:ignore WordPress.Security.NonceVerification -- Only picks a message.
			$installs = isset( $_GET['installs'] ) && empty( $_POST ) ? sanitize_key( wp_unslash( $_GET['installs'] ) ) : '';
			if ( '1' === $installs ) {
				wp_admin_notice( esc_html__( 'Assistants can now install and activate purchases. Restart your assistant so it finds the new tools.', 'woo-marketplace-mcp' ), self::notice( 'success' ) );
			} elseif ( '0' === $installs ) {
				wp_admin_notice( esc_html__( 'Assistants can no longer install or activate anything.', 'woo-marketplace-mcp' ), self::notice( 'success' ) );
			}
			if ( $this->error ) {
				wp_admin_notice( esc_html( $this->error->get_error_message() ), self::notice( 'error' ) );
			} elseif ( '1' === $revoked ) {
				wp_admin_notice( esc_html__( 'Connection revoked. That assistant can no longer reach your store.', 'woo-marketplace-mcp' ), self::notice( 'success' ) );
			} elseif ( '0' === $revoked ) {
				wp_admin_notice( esc_html__( 'That connection was already gone.', 'woo-marketplace-mcp' ), self::notice( 'warning' ) );
			}

			$blocked = $this->render_status();
			if ( $this->created ) {
				$this->render_created( $this->created );
			} else {
				$this->render_form( $blocked );
			}
			$this->render_connections();
			$this->render_access();
			$this->render_activity();
			?>
		</div>
		<?php
	}

	/**
	 * Notice arguments. "inline" stops WordPress moving the notice to the top of the settings screen.
	 *
	 * @param string $type Notice type.
	 * @return array<string, mixed>
	 */
	private static function notice( string $type ): array {
		return array(
			'type'               => $type,
			'additional_classes' => array( 'inline' ),
		);
	}

	/**
	 * Render the checks.
	 *
	 * @return bool Whether something stops new connections from working.
	 */
	private function render_status(): bool {
		$gateway    = new WccomGateway();
		$passwords  = wp_is_application_passwords_available();
		$permalinks = (bool) get_option( 'permalink_structure' );
		$connected  = $gateway->is_connected();
		$manager    = 'active' === $gateway->get_update_manager_status();

		$checks = array(
			array( $passwords, __( 'Secure sign-in is available', 'woo-marketplace-mcp' ), __( 'Application passwords are off. Your store needs HTTPS, or a security plugin has turned them off.', 'woo-marketplace-mcp' ), '' ),
			array( $permalinks, __( 'Permalinks are set up', 'woo-marketplace-mcp' ), __( 'Permalinks are set to Plain. Choose any other option.', 'woo-marketplace-mcp' ), admin_url( 'options-permalink.php' ) ),
			array( $connected, __( 'Store is connected to WooCommerce.com', 'woo-marketplace-mcp' ), __( 'Store is not connected to WooCommerce.com, so assistants cannot see your purchases.', 'woo-marketplace-mcp' ), $gateway->get_connect_url() ),
			array( $manager, __( 'WooCommerce.com Update Manager is active', 'woo-marketplace-mcp' ), __( 'WooCommerce.com Update Manager is not active. Assistants still work, but WordPress cannot install WooCommerce.com updates without it.', 'woo-marketplace-mcp' ), admin_url( 'plugins.php' ) ),
		);
		?>
		<h3><?php esc_html_e( 'Store status', 'woo-marketplace-mcp' ); ?></h3>
		<ul class="wmm-checks">
			<?php foreach ( $checks as list( $ok, $good, $bad, $fix ) ) : ?>
				<li class="<?php echo $ok ? 'is-ok' : 'is-problem'; ?>">
					<span class="dashicons <?php echo $ok ? 'dashicons-yes-alt' : 'dashicons-warning'; ?>" aria-hidden="true"></span>
					<span>
						<?php echo esc_html( $ok ? $good : $bad ); ?>
						<?php if ( ! $ok && $fix ) : ?>
							<a href="<?php echo esc_url( $fix ); ?>"><?php esc_html_e( 'Fix this', 'woo-marketplace-mcp' ); ?></a>
						<?php endif; ?>
					</span>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
		return ! $passwords || ! $permalinks;
	}

	/**
	 * Render the form that creates a connection.
	 *
	 * @param bool $blocked Whether the form is disabled.
	 */
	private function render_form( bool $blocked ): void {
		?>
		<h3><?php esc_html_e( 'Connect an assistant', 'woo-marketplace-mcp' ); ?></h3>
		<form method="post" action="<?php echo esc_url( self::get_url() ); ?>">
			<?php wp_nonce_field( self::NONCE_CREATE ); ?>
			<p>
				<label for="wmm-client"><?php esc_html_e( 'Which assistant do you use?', 'woo-marketplace-mcp' ); ?></label><br />
				<select id="wmm-client" name="woo_marketplace_client">
					<?php foreach ( ClientSetup::get_clients() as $id => $name ) : ?>
						<option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $name ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
			<p class="description"><?php esc_html_e( 'Your computer needs Node.js 18 or later. ChatGPT on the web cannot connect yet.', 'woo-marketplace-mcp' ); ?></p>
			<p><button type="submit" class="button button-primary" <?php disabled( $blocked ); ?>><?php esc_html_e( 'Create connection', 'woo-marketplace-mcp' ); ?></button></p>
		</form>
		<?php
	}

	/**
	 * Render setup steps for a new connection.
	 *
	 * @param array<string, string> $created Client, username and password.
	 */
	private function render_created( array $created ): void {
		$setup    = new ClientSetup( ServerProvider::get_url() );
		$username = $created['username'];
		$password = $created['password'];
		$clients  = ClientSetup::get_clients();
		?>
		<div class="wmm-created">
			<h3>
				<?php
				/* translators: %s: AI client name. */
				echo esc_html( sprintf( __( 'Finish connecting %s', 'woo-marketplace-mcp' ), $clients[ $created['client'] ] ) );
				?>
			</h3>
			<p><strong><?php esc_html_e( 'The password below is shown only once. Finish these steps before you leave this page.', 'woo-marketplace-mcp' ); ?></strong></p>
			<ol>
				<?php
				switch ( $created['client'] ) {
					case 'claude-desktop':
						$bundle = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::NONCE_BUNDLE ), self::NONCE_BUNDLE );
						?>
						<li><a class="button button-primary" href="<?php echo esc_url( $bundle ); ?>"><?php esc_html_e( 'Download for Claude Desktop', 'woo-marketplace-mcp' ); ?></a></li>
						<li><?php esc_html_e( 'Double-click the downloaded file and choose Install.', 'woo-marketplace-mcp' ); ?></li>
						<li><?php esc_html_e( 'When Claude asks for the connection password, paste this:', 'woo-marketplace-mcp' ); ?><?php $this->render_copy( __( 'Connection password', 'woo-marketplace-mcp' ), $password ); ?></li>
						<?php
						break;
					case 'claude-code':
						?>
						<li><?php esc_html_e( 'Run this in a terminal:', 'woo-marketplace-mcp' ); ?><?php $this->render_copy( __( 'Command', 'woo-marketplace-mcp' ), $setup->get_claude_code_command( $username, $password ) ); ?></li>
						<li><?php esc_html_e( 'Start a new Claude Code session.', 'woo-marketplace-mcp' ); ?></li>
						<?php
						break;
					case 'codex-cli':
						?>
						<li><?php esc_html_e( 'Run this in a terminal:', 'woo-marketplace-mcp' ); ?><?php $this->render_copy( __( 'Command', 'woo-marketplace-mcp' ), $setup->get_codex_command( $username, $password ) ); ?></li>
						<li><?php esc_html_e( 'Start a new Codex session. Codex desktop on the same computer uses this connection too.', 'woo-marketplace-mcp' ); ?></li>
						<?php
						break;
					case 'codex-desktop':
						?>
						<li><?php esc_html_e( 'In the app, open Settings, then MCP servers, then Add server, and choose STDIO.', 'woo-marketplace-mcp' ); ?></li>
						<li>
							<?php esc_html_e( 'Enter these values:', 'woo-marketplace-mcp' ); ?>
							<?php
							$this->render_copy( __( 'Name', 'woo-marketplace-mcp' ), $setup->get_server_name() );
							$this->render_copy( __( 'Command', 'woo-marketplace-mcp' ), 'npx' );
							$this->render_copy( __( 'Argument 1', 'woo-marketplace-mcp' ), '-y' );
							$this->render_copy( __( 'Argument 2', 'woo-marketplace-mcp' ), ClientSetup::BRIDGE_PACKAGE );
							?>
						</li>
						<li>
							<?php esc_html_e( 'Add these environment variables:', 'woo-marketplace-mcp' ); ?>
							<?php
							foreach ( $setup->get_env( $username, $password ) as $name => $value ) {
								$this->render_copy( $name, $value );
							}
							?>
						</li>
						<li><?php esc_html_e( 'Save, then choose Restart.', 'woo-marketplace-mcp' ); ?></li>
						<?php
						break;
					case 'cursor':
						?>
						<li><?php esc_html_e( 'Open the file .cursor/mcp.json in your home folder, or create it.', 'woo-marketplace-mcp' ); ?></li>
						<li><?php esc_html_e( 'Paste this. If the file already lists other servers, add only the inner entry next to them:', 'woo-marketplace-mcp' ); ?><?php $this->render_copy( __( 'Configuration', 'woo-marketplace-mcp' ), $setup->get_cursor_json( $username, $password ) ); ?></li>
						<li><?php esc_html_e( 'Restart Cursor.', 'woo-marketplace-mcp' ); ?></li>
						<?php
						break;
				}
				?>
				<li><?php esc_html_e( 'Ask your assistant: "What have I bought on WooCommerce.com?"', 'woo-marketplace-mcp' ); ?></li>
			</ol>
			<p class="description"><?php esc_html_e( 'Never paste the password into a chat. If someone else sees it, revoke the connection below.', 'woo-marketplace-mcp' ); ?></p>
			<p><a href="<?php echo esc_url( self::get_url() ); ?>"><?php esc_html_e( 'I have finished', 'woo-marketplace-mcp' ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * Render a value with a copy button.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 */
	private function render_copy( string $label, string $value ): void {
		?>
		<span class="wmm-copy">
			<span class="wmm-copy-label"><?php echo esc_html( $label ); ?></span>
			<code><?php echo esc_html( $value ); ?></code>
			<button type="button" class="button wmm-copy-button" hidden>
				<?php esc_html_e( 'Copy', 'woo-marketplace-mcp' ); ?>
				<span class="screen-reader-text"><?php echo esc_html( $label ); ?></span>
			</button>
		</span>
		<?php
	}

	/**
	 * Render existing connections.
	 */
	private function render_connections(): void {
		$connections = ( new Connections() )->get_all();
		?>
		<h3><?php esc_html_e( 'Connected assistants', 'woo-marketplace-mcp' ); ?></h3>
		<?php if ( ! $connections ) : ?>
			<p><?php esc_html_e( 'No assistants are connected.', 'woo-marketplace-mcp' ); ?></p>
			<?php return; ?>
		<?php endif; ?>
		<table class="widefat striped wmm-connections">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Assistant', 'woo-marketplace-mcp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Created', 'woo-marketplace-mcp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last used', 'woo-marketplace-mcp' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'woo-marketplace-mcp' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $connections as $connection ) : ?>
					<tr>
						<td><?php echo esc_html( $connection['name'] ); ?></td>
						<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $connection['created'] ) ); ?></td>
						<td><?php echo esc_html( $connection['last_used'] ? wp_date( get_option( 'date_format' ), $connection['last_used'] ) : __( 'Never', 'woo-marketplace-mcp' ) ); ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<?php wp_nonce_field( self::NONCE_REVOKE, '_wpnonce', true ); ?>
								<input type="hidden" name="action" value="<?php echo esc_attr( self::NONCE_REVOKE ); ?>" />
								<input type="hidden" name="uuid" value="<?php echo esc_attr( $connection['uuid'] ); ?>" />
								<button type="submit" class="button button-link-delete">
									<?php esc_html_e( 'Revoke', 'woo-marketplace-mcp' ); ?>
									<span class="screen-reader-text"><?php echo esc_html( $connection['name'] ); ?></span>
								</button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render the setting that lets assistants install.
	 */
	private function render_access(): void {
		$allowed = Capabilities::are_installs_allowed();
		?>
		<h3><?php esc_html_e( 'What assistants can do', 'woo-marketplace-mcp' ); ?></h3>
		<p>
			<strong><?php echo esc_html( $allowed ? __( 'Assistants can list, install and activate purchases.', 'woo-marketplace-mcp' ) : __( 'Assistants can only look.', 'woo-marketplace-mcp' ) ); ?></strong>
			<?php esc_html_e( 'This applies to every connected assistant.', 'woo-marketplace-mcp' ); ?>
		</p>
		<?php if ( ! $allowed ) : ?>
			<p><?php esc_html_e( 'If you allow installs, assistants can install products you have bought on WooCommerce.com and activate plugins. They cannot install anything else. Most assistants ask you before each change, but your store cannot check that they did. Back up your store first.', 'woo-marketplace-mcp' ); ?></p>
		<?php endif; ?>
		<?php if ( $allowed || Capabilities::can_change_products() ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( self::NONCE_ACCESS, '_wpnonce', true ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( self::NONCE_ACCESS ); ?>" />
				<input type="hidden" name="allow" value="<?php echo $allowed ? '0' : '1'; ?>" />
				<button type="submit" class="button"><?php echo esc_html( $allowed ? __( 'Stop allowing installs', 'woo-marketplace-mcp' ) : __( 'Allow installs', 'woo-marketplace-mcp' ) ); ?></button>
			</form>
		<?php else : ?>
			<p><?php esc_html_e( 'Only an administrator who can install plugins and themes can allow this.', 'woo-marketplace-mcp' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render recent changes.
	 */
	private function render_activity(): void {
		$operations = array_slice( ( new Operations() )->get_all(), 0, 10 );
		if ( ! $operations ) {
			return;
		}
		$actions  = array(
			'install'  => __( 'Install', 'woo-marketplace-mcp' ),
			'activate' => __( 'Activate', 'woo-marketplace-mcp' ),
		);
		$statuses = array(
			'running'   => __( 'Running', 'woo-marketplace-mcp' ),
			'succeeded' => __( 'Done', 'woo-marketplace-mcp' ),
			'failed'    => __( 'Failed', 'woo-marketplace-mcp' ),
		);
		?>
		<h3><?php esc_html_e( 'Recent activity', 'woo-marketplace-mcp' ); ?></h3>
		<div class="wmm-scroll">
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Time', 'woo-marketplace-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Assistant', 'woo-marketplace-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Action', 'woo-marketplace-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Product', 'woo-marketplace-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Result', 'woo-marketplace-mcp' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $operations as $operation ) : ?>
						<?php
						$user = get_userdata( $operation['user_id'] );
						/* translators: %d: product ID. */
						$product = $operation['product_name'] ? trim( $operation['product_name'] . ' ' . $operation['version'] ) : sprintf( __( 'Product %d', 'woo-marketplace-mcp' ), $operation['product_id'] );
						?>
						<tr>
							<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $operation['started'] ) ); ?></td>
							<td><?php echo esc_html( $operation['assistant'] ? $operation['assistant'] : ( $user ? $user->display_name : '' ) ); ?></td>
							<td><?php echo esc_html( $actions[ $operation['action'] ] ?? $operation['action'] ); ?></td>
							<td><?php echo esc_html( $product ); ?></td>
							<td><strong><?php echo esc_html( $statuses[ $operation['status'] ] ?? $operation['status'] ); ?></strong> <?php echo esc_html( $operation['message'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
