<?php
/**
 * Free plugin bootstrap.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers features once the WooCommerce dependency is available.
 */
final class Plugin {
	/**
	 * Free plugin version.
	 */
	const VERSION = '1.0.0';

	/**
	 * Minimum supported WooCommerce version.
	 */
	const MIN_WOOCOMMERCE = '9.0';

	/**
	 * Register the plugin.
	 *
	 * @return void
	 */
	public static function register() {
		if ( ! defined( 'WC_VERSION' ) || version_compare( WC_VERSION, self::MIN_WOOCOMMERCE, '<' ) ) {
			add_action( 'admin_notices', array( self::class, 'dependency_notice' ) );
			return;
		}

		require_once __DIR__ . '/class-diagnostics.php';
		require_once __DIR__ . '/class-page-probe.php';
		require_once __DIR__ . '/class-dry-run.php';
		require_once __DIR__ . '/class-fixture.php';
		require_once __DIR__ . '/class-order-ledger.php';
		require_once __DIR__ . '/class-test-orders.php';
		require_once __DIR__ . '/class-checkout-test.php';
		require_once __DIR__ . '/class-blocks-test.php';
		require_once __DIR__ . '/class-test-order-admin.php';
		require_once __DIR__ . '/class-history.php';
		require_once __DIR__ . '/class-schedule.php';
		require_once __DIR__ . '/class-alerts.php';
		require_once __DIR__ . '/class-order-signals.php';
		require_once __DIR__ . '/class-shopper-check.php';
		require_once __DIR__ . '/class-monitor.php';
		require_once __DIR__ . '/class-change-log.php';
		require_once __DIR__ . '/class-admin.php';
		require_once __DIR__ . '/class-health-admin.php';
		require_once __DIR__ . '/class-data-admin.php';
		require_once __DIR__ . '/class-rest.php';

		add_action( 'init', array( History::class, 'register' ) );
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once __DIR__ . '/class-cli.php';
			Cli::register();
		}

		Schedule::register();
		Monitor::register();
		Fixture::register();
		Change_Log::register();
		Test_Orders::register();
		Test_Order_Admin::register();
		Checkout_Test::register();
		Blocks_Test::register();
		add_action( 'admin_menu', array( Test_Order_Admin::class, 'menu' ), 31 );
		Admin::register();
		Health_Admin::register();
	}

	/**
	 * Cancel the plugin's recurring jobs when it is deactivated.
	 *
	 * @return void
	 */
	public static function deactivate() {
		require_once __DIR__ . '/class-schedule.php';
		Schedule::cancel();
	}

	/**
	 * Inform plugin administrators of an unavailable dependency.
	 *
	 * @return void
	 */
	public static function dependency_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html__( 'CodeAtoZ Checkout Health Monitor requires WooCommerce 9.0 or later to be active.', 'codeatoz-checkout-health-monitor' )
		);
	}
}
