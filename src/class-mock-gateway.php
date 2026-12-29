<?php
/**
 * WooCommerce staging mock payment method.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

use WC_Payment_Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Simulates payment outcomes for an already verified staging checkout order.
 */
final class Mock_Gateway extends WC_Payment_Gateway {
	/**
	 * Initialize the gateway without editable payment options.
	 */
	public function __construct() {
		$this->id                 = 'cazchm_mock';
		$this->title              = __( 'Staging test payment', 'codeatoz-checkout-health-monitor' );
		$this->method_title       = $this->title;
		$this->method_description = __( 'Available only in an explicitly authorized staging checkout session.', 'codeatoz-checkout-health-monitor' );
		$this->description        = __( 'Simulated payment. No funds will be charged.', 'codeatoz-checkout-health-monitor' );
		$this->has_fields         = false;
		$this->enabled            = Dry_Run::test_mode_enabled() && get_option( Checkout_Test::TESTER ) ? 'yes' : 'no';
	}

	/**
	 * Offer the mock method only in an eligible staging cart.
	 *
	 * @return bool
	 */
	public function is_available() {
		return Checkout_Test::available();
	}

	/**
	 * Report the simulated result after rejecting unowned or replayed orders.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$result = Checkout_Test::settle( $order_id );
		if ( is_wp_error( $result ) ) {
			wc_add_notice( $result->get_error_message(), 'error' );
			return array( 'result' => 'failure' );
		}

		if ( in_array( $result['outcome'], array( 'success', 'pending' ), true ) ) {
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $result['order'] ),
			);
		}

		wc_add_notice(
			'decline' === $result['outcome'] ? __( 'The test payment was declined.', 'codeatoz-checkout-health-monitor' ) : __( 'The test payment was canceled.', 'codeatoz-checkout-health-monitor' ),
			'error'
		);
		return array( 'result' => 'failure' );
	}
}
