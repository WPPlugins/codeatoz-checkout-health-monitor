<?php
/**
 * In-memory WooCommerce cart for fixture calculations.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

use WC_Cart;
use WC_Cart_Fees;
use WC_Customer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs the totals calculator without attaching a cart session.
 */
final class Calculation_Cart extends WC_Cart {
	/**
	 * Fictional customer for the calculation.
	 *
	 * @var WC_Customer
	 */
	private $fixture_customer;

	/**
	 * Initialise calculation dependencies without installing global cart hooks.
	 *
	 * @param WC_Customer $customer Unsaved fictional customer.
	 */
	public function __construct( WC_Customer $customer ) {
		$this->fixture_customer = $customer;
		$this->fees_api         = new WC_Cart_Fees();
	}

	/**
	 * Return the fixture lines directly, without loading a session.
	 *
	 * @return array
	 */
	public function get_cart() {
		return $this->get_cart_contents();
	}

	/**
	 * Return the unsaved fixture customer.
	 *
	 * @return WC_Customer
	 */
	public function get_customer() {
		return $this->fixture_customer;
	}

	/**
	 * Exclude shipping lookups for the virtual fixture.
	 *
	 * @return array
	 */
	public function calculate_shipping() {
		return array();
	}

	/**
	 * Leave merchant and extension fee callbacks out of this calculation.
	 *
	 * @return void
	 */
	public function calculate_fees() {}
}
