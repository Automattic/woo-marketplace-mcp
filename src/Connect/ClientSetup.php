<?php
/**
 * Setup instructions per AI client.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Connect;

defined( 'ABSPATH' ) || exit;

/**
 * Turns one set of connection details into the format each client needs.
 */
final class ClientSetup {

	const BRIDGE_PACKAGE = '@automattic/mcp-wordpress-remote@0.5.6';

	/**
	 * MCP server address.
	 *
	 * @var string
	 */
	private $url;

	/**
	 * Constructor.
	 *
	 * @param string $url MCP server address.
	 */
	public function __construct( string $url ) {
		$this->url = esc_url_raw( $url );
	}

	/**
	 * Supported clients.
	 *
	 * @return array<string, string> Client ID to name.
	 */
	public static function get_clients(): array {
		return array(
			'claude-desktop' => 'Claude Desktop',
			'claude-code'    => 'Claude Code',
			'codex-desktop'  => 'Codex desktop',
			'codex-cli'      => 'Codex CLI and IDE extension',
			'cursor'         => 'Cursor',
		);
	}

	/**
	 * Name for this store's server. Includes the host so two stores do not clash.
	 */
	public function get_server_name(): string {
		$host = (string) wp_parse_url( $this->url, PHP_URL_HOST );
		$port = wp_parse_url( $this->url, PHP_URL_PORT );
		return trim( 'woo-marketplace-' . sanitize_title( str_replace( '.', '-', $host . ( $port ? '-' . $port : '' ) ) ), '-' );
	}

	/**
	 * Environment variables for the bridge.
	 *
	 * @param string $username Username.
	 * @param string $password Application password.
	 * @return array<string, string>
	 */
	public function get_env( string $username, string $password ): array {
		return array(
			'WP_API_URL'      => $this->url,
			'WP_API_USERNAME' => $username,
			'WP_API_PASSWORD' => $password,
			'OAUTH_ENABLED'   => 'false',
		);
	}

	/**
	 * Claude Code command.
	 *
	 * @param string $username Username.
	 * @param string $password Application password.
	 */
	public function get_claude_code_command( string $username, string $password ): string {
		return sprintf(
			'claude mcp add %s --transport stdio --scope user %s -- npx -y %s',
			$this->get_env_flags( $username, $password ),
			$this->get_server_name(),
			self::BRIDGE_PACKAGE
		);
	}

	/**
	 * Codex command.
	 *
	 * @param string $username Username.
	 * @param string $password Application password.
	 */
	public function get_codex_command( string $username, string $password ): string {
		return sprintf(
			'codex mcp add %s %s -- npx -y %s',
			$this->get_server_name(),
			$this->get_env_flags( $username, $password ),
			self::BRIDGE_PACKAGE
		);
	}

	/**
	 * Cursor configuration.
	 *
	 * @param string $username Username.
	 * @param string $password Application password.
	 */
	public function get_cursor_json( string $username, string $password ): string {
		return (string) wp_json_encode(
			array(
				'mcpServers' => array(
					$this->get_server_name() => array(
						'command' => 'npx',
						'args'    => array( '-y', self::BRIDGE_PACKAGE ),
						'env'     => $this->get_env( $username, $password ),
					),
				),
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
		);
	}

	/**
	 * Claude Desktop bundle manifest. It has no password: Claude Desktop asks for it.
	 *
	 * @param string $username Username.
	 * @return array<string, mixed>
	 */
	public function get_mcpb_manifest( string $username ): array {
		$host = (string) wp_parse_url( $this->url, PHP_URL_HOST );

		return array(
			// 0.2 rather than 0.3: the woocommerce-claude plugin found that Claude Desktop
			// cannot disconnect 0.3 bundles of this kind.
			'manifest_version' => '0.2',
			'name'             => $this->get_server_name(),
			'display_name'     => 'Woo Marketplace: ' . $host,
			'version'          => WOO_MARKETPLACE_MCP_VERSION,
			'description'      => 'See the WooCommerce.com purchases for ' . $host . '.',
			'author'           => array(
				'name' => 'Automattic',
				'url'  => 'https://woocommerce.com/',
			),
			'license'          => 'GPL-3.0-or-later',
			'server'           => array(
				'type'        => 'node',
				'entry_point' => 'server/index.js',
				'mcp_config'  => array(
					'command' => 'npx',
					'args'    => array( '-y', self::BRIDGE_PACKAGE ),
					'env'     => $this->get_env( $username, '${user_config.app_password}' ),
				),
			),
			'user_config'      => array(
				'app_password' => array(
					'type'        => 'string',
					'title'       => 'Connection password',
					'description' => 'The password your store showed when you created this connection.',
					'required'    => true,
					'sensitive'   => true,
				),
			),
			'compatibility'    => array(
				'platforms' => array( 'darwin', 'win32' ),
				'runtimes'  => array( 'node' => '>=18.0.0' ),
			),
		);
	}

	/**
	 * Write the Claude Desktop bundle to a temporary file.
	 *
	 * @param string $username Username.
	 * @return string|null Path, or null when it cannot be created.
	 */
	public function create_mcpb_file( string $username ): ?string {
		if ( ! class_exists( \ZipArchive::class ) ) {
			return null;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$path = wp_tempnam( 'woo-marketplace.mcpb' );
		$zip  = new \ZipArchive();
		if ( ! $path || true !== $zip->open( $path, \ZipArchive::OVERWRITE ) ) {
			return null;
		}
		$zip->addFromString( 'manifest.json', (string) wp_json_encode( $this->get_mcpb_manifest( $username ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		// The format needs an entry point, but mcp_config.command is what runs.
		$zip->addFromString( 'server/index.js', "// Not used. The manifest starts @automattic/mcp-wordpress-remote with npx.\n" );
		$zip->close();

		return $path;
	}

	/**
	 * Environment flags for a command. Double quotes work in POSIX shells, cmd and PowerShell.
	 *
	 * @param string $username Username.
	 * @param string $password Application password.
	 */
	private function get_env_flags( string $username, string $password ): string {
		$flags = array();
		foreach ( $this->get_env( $username, $password ) as $name => $value ) {
			$flags[] = sprintf( '--env %s="%s"', $name, preg_replace( '/["`$\\\\\s]/', '', $value ) );
		}
		return implode( ' ', $flags );
	}
}
