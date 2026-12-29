<?php
/**
 * Staging-only in-memory cart check.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

use WC_Cart_Totals;
use WC_Customer;
use WC_Product_Simple;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks WooCommerce totals using a virtual fixture and an independent cart.
 */
final class Dry_Run {
	/**
	 * Explicit site-level opt-in for controlled fixture and mock-order writes.
	 */
	const TEST_MODE = 'cazchm_checkout_test_mode';

	/**
	 * The in-memory calculation is safe on every supported WooCommerce site.
	 *
	 * @return bool
	 */
	public static function supported() {
		return true;
	}

	/**
	 * Check whether an administrator explicitly enabled controlled write tests.
	 *
	 * @return bool
	 */
	public static function test_mode_enabled() {
		return 'yes' === get_option( self::TEST_MODE, 'no' ) && ! is_multisite();
	}

	/**
	 * Enable or disable controlled fixture and mock-order writes.
	 *
	 * @param bool $enabled Desired state.
	 * @param bool $confirmed Explicit risk acknowledgement.
	 * @return true|WP_Error
	 */
	public static function configure_test_mode( $enabled, $confirmed ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'cazchm_test_mode_permission', __( 'Only a site administrator can change Checkout Test Mode.', 'codeatoz-checkout-health-monitor' ) );
		}
		if ( ! $enabled ) {
			delete_option( self::TEST_MODE );
			return true;
		}
		if ( ! $confirmed || is_multisite() ) {
			return new WP_Error( 'cazchm_test_mode_confirmation', __( 'Confirm the integration risk before enabling Checkout Test Mode. Multisite is not supported.', 'codeatoz-checkout-health-monitor' ) );
		}
		update_option( self::TEST_MODE, 'yes', false );
		return self::test_mode_enabled() ? true : new WP_Error( 'cazchm_test_mode_save', __( 'Checkout Test Mode could not be enabled.', 'codeatoz-checkout-health-monitor' ) );
	}

	/**
	 * Report integration signals as warnings without blocking safe tests.
	 *
	 * @return array
	 */
	public static function risks() {
		$environment = wp_get_environment_type();
		$plugins     = (array) get_option( 'active_plugins', array() );
		$allowed     = array(
			'woocommerce/woocommerce.php',
			'codeatoz-checkout-health-monitor/codeatoz-checkout-health-monitor.php',
			'codeatoz-checkout-health-monitor-pro/codeatoz-checkout-health-monitor-pro.php',
			'plugin-check/plugin.php',
		);
		$unknown     = array_values( array_diff( $plugins, $allowed ) );

		return array(
			array(
				'risk'     => ! in_array( $environment, array( 'local', 'staging' ), true ),
				'label'    => __( 'Environment', 'codeatoz-checkout-health-monitor' ),
				'detail'   => sprintf(
					/* translators: %s: detected WordPress environment type. */
					__( 'Detected: %s.', 'codeatoz-checkout-health-monitor' ),
					$environment
				),
				'guidance' => __( 'Production can use the safe cart test. Enable order-writing tests only when you accept that third-party integrations may observe test events.', 'codeatoz-checkout-health-monitor' ),
			),
			array(
				'risk'     => is_multisite(),
				'label'    => __( 'Multisite', 'codeatoz-checkout-health-monitor' ),
				'detail'   => is_multisite() ? __( 'This is a multisite installation.', 'codeatoz-checkout-health-monitor' ) : __( 'This is a single-site installation.', 'codeatoz-checkout-health-monitor' ),
				'guidance' => __( 'Checkout Test Mode is unavailable on multisite. Safe read-only diagnostics and the in-memory cart test remain available.', 'codeatoz-checkout-health-monitor' ),
			),
			array(
				'risk'     => (bool) wp_get_mu_plugins(),
				'label'    => __( 'Must-use plugins', 'codeatoz-checkout-health-monitor' ),
				'detail'   => wp_get_mu_plugins() ? __( 'One or more must-use plugins are active.', 'codeatoz-checkout-health-monitor' ) : __( 'No must-use plugins are active.', 'codeatoz-checkout-health-monitor' ),
				'guidance' => __( 'Must-use plugins may observe WooCommerce order events. Review their behavior before enabling order-writing tests.', 'codeatoz-checkout-health-monitor' ),
			),
			array(
				'risk'     => (bool) $unknown,
				'label'    => __( 'Other active plugins', 'codeatoz-checkout-health-monitor' ),
				'detail'   => $unknown ? sprintf(
					/* translators: %d: number of other active plugins. */
					_n( '%d other plugin is active.', '%d other plugins are active.', count( $unknown ), 'codeatoz-checkout-health-monitor' ),
					count( $unknown )
				) : __( 'No other plugins are active.', 'codeatoz-checkout-health-monitor' ),
				'guidance' => __( 'Other plugins may react to test-order hooks. The mock gateway never submits a real payment, but external automation cannot be universally suppressed.', 'codeatoz-checkout-health-monitor' ),
			),
		);
	}

	/**
	 * Calculate one and two units of a fictional fixture without creating records.
	 *
	 * @param bool $confirmed Whether the operator acknowledged the staging restriction.
	 * @return array|WP_Error
	 */
	public static function run( $confirmed ) {
		if ( ! current_user_can( 'manage_woocommerce' ) || true !== $confirmed ) {
			return new WP_Error( 'cazchm_dry_run_blocked', __( 'The safe cart test requires store management permission and confirmation.', 'codeatoz-checkout-health-monitor' ) );
		}

		require_once __DIR__ . '/class-calculation-cart.php';

		$customer = new WC_Customer();
		$product  = new WC_Product_Simple();
		$product->set_virtual( true );
		$product->set_tax_status( 'none' );
		$product->set_regular_price( '10' );
		$product->set_price( '10' );

		$cart = new Calculation_Cart( $customer );
		$line = array(
			'data'       => $product,
			'quantity'   => 1,
			'line_total' => 0,
		);

		add_filter( 'pre_http_request', array( self::class, 'deny_http' ), PHP_INT_MAX );
		try {
			$cart->set_cart_contents( array( 'cazchm_fixture' => $line ) );
			new WC_Cart_Totals( $cart );
			$initial = $cart->get_total( 'edit' );

			$line['quantity'] = 2;
			$cart->set_cart_contents( array( 'cazchm_fixture' => $line ) );
			new WC_Cart_Totals( $cart );
			$updated = $cart->get_total( 'edit' );

			return array(
				'passed'   => 10.0 === (float) $initial && 20.0 === (float) $updated,
				'initial'  => (float) $initial,
				'updated'  => (float) $updated,
				'currency' => get_woocommerce_currency(),
			);
		} finally {
			remove_filter( 'pre_http_request', array( self::class, 'deny_http' ), PHP_INT_MAX );
		}
	}

	/**
	 * Keep requests made through the WordPress HTTP API out of the dry run.
	 *
	 * @return WP_Error
	 */
	public static function deny_http() {
		return new WP_Error( 'cazchm_dry_run_local', __( 'Outbound requests are disabled during the local cart calculation.', 'codeatoz-checkout-health-monitor' ) );
	}
}
