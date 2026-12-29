<?php
/**
 * Mock gateway presentation for WooCommerce Blocks.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loads the payment method only for the signed staging tester.
 */
final class Blocks_Payment_Method extends AbstractPaymentMethodType {
	/**
	 * Matches the WooCommerce gateway ID.
	 *
	 * @var string
	 */
	protected $name = 'cazchm_mock';

	/**
	 * The staging checkout service owns configuration.
	 *
	 * @return void
	 */
	public function initialize() {}

	/**
	 * Recognize the Blocks run in the current session.
	 *
	 * @return bool
	 */
	public function is_active() {
		$state = Checkout_Test::context();
		return $state && 'blocks' === $state['surface'] && ( ! did_action( 'wp_loaded' ) || Checkout_Test::available() );
	}

	/**
	 * Register frontend code and its WooCommerce dependencies.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'cazchm-blocks-payment',
			plugins_url( '../assets/blocks-payment.js', __FILE__ ),
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-api-fetch' ),
			Plugin::VERSION,
			true
		);
		return array( 'cazchm-blocks-payment' );
	}

	/**
	 * Return translatable labels and the native authenticated REST nonce.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		return array(
			'label'       => __( 'Staging test payment', 'codeatoz-checkout-health-monitor' ),
			'description' => __( 'Simulated payment. No funds will be charged.', 'codeatoz-checkout-health-monitor' ),
			'restNonce'   => wp_create_nonce( 'wp_rest' ),
		);
	}
}
