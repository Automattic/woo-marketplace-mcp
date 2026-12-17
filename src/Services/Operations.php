<?php
/**
 * Lock and log for changes.
 *
 * @package WooCommerce\MarketplaceMCP
 */

namespace WooCommerce\MarketplaceMCP\Services;

use Throwable;
use WP_Application_Passwords;
use WP_Error;
use WP_Upgrader;

defined( 'ABSPATH' ) || exit;

/**
 * Runs one change at a time and records every attempt, so an assistant that stopped
 * waiting can still find out what happened.
 */
class Operations {

	const OPTION  = 'woo_marketplace_mcp_operations';
	const LOCK    = 'woo_marketplace_mcp';
	const TIMEOUT = 30 * MINUTE_IN_SECONDS;
	const KEEP    = 50;

	/**
	 * Run a change.
	 *
	 * @param string   $action     install or activate.
	 * @param int      $product_id Product ID.
	 * @param callable $change     Gets a function that records the product's name and version. Returns a result array or WP_Error.
	 * @return array<string, mixed>|WP_Error
	 */
	public function run( string $action, int $product_id, callable $change ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		if ( ! WP_Upgrader::create_lock( self::LOCK, self::TIMEOUT ) ) {
			return new WP_Error( 'woo_marketplace_busy', __( 'Another change is still running on this store. Use get-operation to see when it finishes, then try again.', 'woo-marketplace-mcp' ) );
		}

		// Finish the change even if the assistant stops waiting.
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 5 * MINUTE_IN_SECONDS ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Downloads can be slow.
		}

		$id   = $this->start( $action, $product_id );
		$done = false;

		// A fatal error or exit in a plugin's own code skips everything after the callback.
		register_shutdown_function(
			function () use ( $id, &$done ) {
				if ( ! $done ) {
					$this->finish( $id, $this->interrupted() );
					WP_Upgrader::release_lock( self::LOCK );
				}
			}
		);

		try {
			$result = $change(
				function ( string $name, string $version ) use ( $id ) {
					$this->update(
						$id,
						array(
							'product_name' => $name,
							'version'      => $version,
						)
					);
				}
			);
		} catch ( Throwable $error ) {
			wc_get_logger()->error( $error->getMessage(), array( 'source' => 'woo-marketplace-mcp' ) );
			$result = new WP_Error( 'woo_marketplace_unexpected', __( 'Something unexpected went wrong. Use list-purchases to check the product. An administrator can find the details under WooCommerce > Status > Logs.', 'woo-marketplace-mcp' ) );
		}

		$this->finish( $id, $result );
		WP_Upgrader::release_lock( self::LOCK );
		$done = true;

		return is_wp_error( $result ) ? $result : array( 'operation_id' => $id ) + $result;
	}

	/**
	 * Recorded changes, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_all(): array {
		$operations = get_option( self::OPTION, array() );
		$operations = is_array( $operations ) ? $operations : array();
		foreach ( $operations as &$operation ) {
			// The server was stopped before it could record the end.
			if ( 'running' === $operation['status'] && $operation['started'] < time() - self::TIMEOUT ) {
				$operation['status']  = 'failed';
				$operation['message'] = $this->interrupted()->get_error_message();
			}
		}
		return $operations;
	}

	/**
	 * Result for a change that stopped half way.
	 */
	private function interrupted(): WP_Error {
		return new WP_Error( 'woo_marketplace_interrupted', __( 'The change stopped before it finished. Use list-purchases to check whether the product is installed and active before trying again.', 'woo-marketplace-mcp' ) );
	}

	/**
	 * Record the start.
	 *
	 * @param string $action     Action.
	 * @param int    $product_id Product ID.
	 */
	private function start( string $action, int $product_id ): string {
		$id         = wp_generate_uuid4();
		$operations = $this->get_all();
		array_unshift(
			$operations,
			array(
				'operation_id' => $id,
				'action'       => $action,
				'product_id'   => $product_id,
				'product_name' => '',
				'version'      => '',
				'status'       => 'running',
				'message'      => '',
				'started'      => time(),
				'finished'     => 0,
				'user_id'      => get_current_user_id(),
				'assistant'    => $this->get_assistant_name(),
			)
		);
		update_option( self::OPTION, array_slice( $operations, 0, self::KEEP ), false );
		return $id;
	}

	/**
	 * Record the end.
	 *
	 * @param string                        $id     Operation ID.
	 * @param array<string, mixed>|WP_Error $result Result.
	 */
	private function finish( string $id, $result ): void {
		$failed = is_wp_error( $result );
		$this->update(
			$id,
			array(
				'finished' => time(),
				'status'   => $failed ? 'failed' : 'succeeded',
				'message'  => $failed ? $result->get_error_message() : $result['message'],
			)
		);
	}

	/**
	 * Change a record.
	 *
	 * @param string               $id     Operation ID.
	 * @param array<string, mixed> $values New values.
	 */
	private function update( string $id, array $values ): void {
		$operations = $this->get_all();
		foreach ( $operations as $key => $operation ) {
			if ( $operation['operation_id'] === $id ) {
				$operations[ $key ] = $values + $operation;
			}
		}
		update_option( self::OPTION, $operations, false );
	}

	/**
	 * Name of the connection that is making this request.
	 */
	private function get_assistant_name(): string {
		$uuid     = rest_get_authenticated_app_password();
		$password = $uuid ? WP_Application_Passwords::get_user_application_password( get_current_user_id(), $uuid ) : null;
		return $password ? (string) $password['name'] : '';
	}
}
