<?php
/**
 * Diagnostic WP-CLI commands.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

use WP_CLI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Run local diagnostics and read the resulting history.
 */
final class Cli {
	/**
	 * Register the supported commands.
	 *
	 * @return void
	 */
	public static function register() {
		WP_CLI::add_command( 'cazchm health', array( self::class, 'health' ) );
		WP_CLI::add_command( 'cazchm run', array( self::class, 'run' ) );
		WP_CLI::add_command( 'cazchm list', array( self::class, 'recent' ) );
		WP_CLI::add_command( 'cazchm cleanup', array( self::class, 'cleanup' ) );
	}

	/**
	 * Print a live diagnostic report without saving it.
	 *
	 * @return void
	 */
	public static function health() {
		WP_CLI::line( wp_json_encode( Diagnostics::scan(), JSON_PRETTY_PRINT ) );
	}

	/**
	 * Run diagnostics, save the status of each check and print the report.
	 *
	 * ## OPTIONS
	 *
	 * [--mode=<mode>]
	 * : Run mode. Only diagnostic is available.
	 * ---
	 * default: diagnostic
	 * options:
	 *   - diagnostic
	 * ---
	 *
	 * @param array $args Positional arguments.
	 * @param array $options Named arguments.
	 * @return void
	 */
	public static function run( $args, $options ) {
		if ( $args || 'diagnostic' !== ( $options['mode'] ?? 'diagnostic' ) ) {
			WP_CLI::error( __( 'Only the diagnostic run mode is available.', 'codeatoz-checkout-health-monitor' ) );
		}

		$findings = Diagnostics::scan();
		$id       = History::record( $findings, 'cli' );

		if ( is_wp_error( $id ) ) {
			WP_CLI::error( $id->get_error_message() );
		}

		WP_CLI::line(
			wp_json_encode(
				array(
					'id'       => $id,
					'findings' => $findings,
				),
				JSON_PRETTY_PRINT
			)
		);
	}

	/**
	 * Print recent diagnostic records as JSON.
	 *
	 * @return void
	 */
	public static function recent() {
		WP_CLI::line( wp_json_encode( History::recent(), JSON_PRETTY_PRINT ) );
	}

	/**
	 * Preview or remove verified staging test orders as an authorized WordPress user.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Preview cleanup candidates without deleting orders.
	 *
	 * [--page=<page>]
	 * : Page of ownership records to preview, starting at 1.
	 *
	 * [--run=<uuid>]
	 * : Remove the verified order for this run, after confirmation.
	 *
	 * [--yes]
	 * : Confirm permanent removal without an interactive prompt.
	 *
	 * @param array $args Positional arguments.
	 * @param array $options Named arguments.
	 * @return void
	 */
	public static function cleanup( $args, $options ) {
		if ( $args || ! Test_Orders::can_manage() ) {
			WP_CLI::error( __( 'Cleanup requires a WordPress user with permission to manage test orders. Choose the user with --user.', 'codeatoz-checkout-health-monitor' ) );
		}

		if ( isset( $options['dry-run'] ) && ! isset( $options['run'] ) && ! isset( $options['yes'] ) ) {
			$page = filter_var( $options['page'] ?? 1, FILTER_VALIDATE_INT );
			if ( false === $page || $page < 1 || $page > 10000 ) {
				WP_CLI::error( __( 'Choose a page number between 1 and 10000.', 'codeatoz-checkout-health-monitor' ) );
			}
			$preview = Test_Orders::cleanup_preview( $page );
			if ( is_wp_error( $preview ) ) {
				WP_CLI::error( $preview->get_error_message() );
			}
			WP_CLI::line( wp_json_encode( $preview, JSON_PRETTY_PRINT ) );
			return;
		}

		$run = $options['run'] ?? '';
		if ( isset( $options['dry-run'] ) || isset( $options['page'] ) || ! wp_is_uuid( $run, 4 ) ) {
			WP_CLI::error( __( 'Use --dry-run to preview cleanup or --run with an exact run UUID to remove an order.', 'codeatoz-checkout-health-monitor' ) );
		}
		WP_CLI::confirm( __( 'Permanently remove the verified order for this test run?', 'codeatoz-checkout-health-monitor' ), $options );
		$result = Test_Orders::remove( $run, true );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::success( __( 'Removed the verified test order.', 'codeatoz-checkout-health-monitor' ) );
	}
}
