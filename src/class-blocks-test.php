<?php
/**
 * Authorized WooCommerce Store API checkout flow.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

use RuntimeException;
use WC_Order;
use WP_Error;
use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verifies and binds the native checkout draft before dispatching mock payment.
 */
final class Blocks_Test {
	/**
	 * Active Store API checkout request.
	 *
	 * @var WP_REST_Request|null
	 */
	private static $request;

	/**
	 * Active signed checkout state.
	 *
	 * @var array|null
	 */
	private static $state;

	/**
	 * Register the payment presentation and scoped REST checkout hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( self::class, 'payment_method' ) );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'before' ), 10, 3 );
		add_filter( 'woocommerce_hydration_dispatch_request', array( self::class, 'hydrate' ), 10, 4 );
		add_filter( 'woocommerce_hydration_request_after_callbacks', array( self::class, 'after' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'after' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( self::class, 'mark' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'prepare_payment' ), 1 );
	}

	/**
	 * Register integration after WooCommerce has bootstrapped the Blocks registry.
	 *
	 * @param object $registry WooCommerce Blocks registry.
	 * @return void
	 */
	public static function payment_method( $registry ) {
		require_once __DIR__ . '/class-blocks-payment-method.php';
		$registry->register( new Blocks_Payment_Method() );
	}

	/**
	 * Check authority, request, and draft before permitting native order writes.
	 *
	 * @param mixed           $response Existing response.
	 * @param array           $handler Native REST handler.
	 * @param WP_REST_Request $request Incoming request.
	 * @return mixed
	 */
	public static function before( $response, $handler, $request ) {
		return self::guard( $response, $handler, $request, false );
	}

	/**
	 * Bind the checkout draft when WooCommerce server-renders its read-only hydration request.
	 *
	 * @param mixed           $response Prepared hydration response.
	 * @param WP_REST_Request $request Internal native GET.
	 * @param string          $path Hydration path.
	 * @param array           $handler Matched handler.
	 * @return mixed
	 */
	public static function hydrate( $response, $request, $path, $handler ) {
		if ( '/wc/store/v1/checkout' !== $path || 'GET' !== $request->get_method() || ! is_checkout() ) {
			return $response;
		}
		$result = self::guard( $response, $handler, $request, true );
		return is_wp_error( $result ) ? rest_convert_error_to_response( $result ) : $result;
	}

	/**
	 * Restrict the native request to the verified staging checkout session.
	 *
	 * @param mixed           $response Existing response.
	 * @param array           $handler Matched native handler.
	 * @param WP_REST_Request $request Current checkout request.
	 * @param bool            $hydrating Whether this is an internal checkout render.
	 * @return mixed
	 */
	private static function guard( $response, $handler, $request, $hydrating ) {
		if ( ! Checkout_Test::actor() || is_wp_error( $response ) || ! isset( $handler['callback'] ) ) {
			return $response;
		}

		$route = $request->get_route();
		if ( preg_match( '#^/wc/store(?:/v[0-9]+)?/cart/update-customer/?$#D', $route ) ) {
			self::apply_profile( $request );
			return $response;
		}
		if ( ! preg_match( '#^/wc/store(?:/v[0-9]+)?/checkout(?:/|$)#', $route ) ) {
			return $response;
		}

		if ( ! preg_match( '#^/wc/store(?:/v[0-9]+)?/checkout/?$#D', $route ) ||
			$request->get_header( 'Cart-Token' ) || ( ! $hydrating && ! wp_verify_nonce( $request->get_header( 'Nonce' ), 'wc_store_api' ) ) ) {
			return self::blocked();
		}

		wc_load_cart();
		$state  = Checkout_Test::context();
		$method = $request->get_method();
		if ( ! $state || 'blocks' !== $state['surface'] || ! Checkout_Test::available() ||
			! in_array( $method, array( 'GET', 'PUT', 'POST' ), true ) ||
			( 'POST' === $method && 'cazchm_mock' !== $request->get_param( 'payment_method' ) ) ) {
			return self::blocked();
		}

		$run      = $state['run'];
		$record   = Order_Ledger::find( $run );
		$draft_id = (int) WC()->session->get( 'store_api_draft_order', 0 );
		if ( $record ) {
			$draft = $draft_id > 0 ? wc_get_order( $draft_id ) : false;
			$next  = 'POST' === $method ? 'submitting' : 'draft_edit';
			if ( ! $draft || ! $draft->has_status( 'checkout-draft' ) || ! Test_Orders::owns( $run, $draft ) ||
				! Order_Ledger::transition( $run, 'draft', $next ) ) {
				return self::blocked();
			}
		} elseif ( $draft_id || ! Order_Ledger::claim( $run, $state['proof'], $state['outcome'] ) ) {
			return self::blocked();
		}

		if ( 'GET' !== $method ) {
			self::apply_profile( $request );
			$request->set_param( 'create_account', false );
			$request->set_param( 'customer_note', '' );
			$request->set_param( 'payment_data', array() );
		}
		self::$request = $request;
		self::$state   = $state;
		Checkout_Test::authorize( $state );
		return $response;
	}

	/**
	 * Preserve a draft or release an interrupted checkout after native processing.
	 *
	 * @param mixed           $response Native response.
	 * @param array           $handler Native REST handler.
	 * @param WP_REST_Request $request Current request.
	 * @return mixed
	 */
	public static function after( $response, $handler, $request ) {
		if ( self::$request === $request && isset( $handler['callback'] ) ) {
			$run = self::$state['run'];
			Order_Ledger::transition( $run, 'draft_edit', 'draft' );
			if ( 'POST' !== $request->get_method() && ! is_wp_error( $response ) && $response->get_status() < 400 ) {
				// Newer WooCommerce versions create the order only when it is submitted, so leave the run free for that.
				Order_Ledger::unclaim( $run );
			}
			Order_Ledger::transition( $run, 'running', 'interrupted' );
			Order_Ledger::transition( $run, 'submitting', 'interrupted' );
			self::$request = null;
			self::$state   = null;
			Checkout_Test::release();
		}
		return $response;
	}

	/**
	 * Tag a newly generated WooCommerce draft and bind its exact order ID.
	 *
	 * @param WC_Order $order Draft WooCommerce order.
	 * @throws RuntimeException When the candidate does not match the run.
	 * @return void
	 */
	public static function mark( $order ) {
		if ( ! self::$state ) {
			return;
		}

		$items = array_values( $order->get_items() );
		$state = self::$state;
		if ( ! $order->has_status( 'checkout-draft' ) || 1 !== count( $items ) ||
			$state['product'] !== $items[0]->get_product_id() || 1 !== $items[0]->get_quantity() ||
			10.0 !== (float) $order->get_total( 'edit' ) || get_woocommerce_currency() !== $order->get_currency( 'edit' ) ) {
			throw new RuntimeException( esc_html( self::blocked()->get_error_message() ) );
		}

		$record = Order_Ledger::find( $state['run'] );
		if ( 'running' === ( $record['state'] ?? '' ) ) {
			$order->set_created_via( 'cazchm-checkout' );
			$order->update_meta_data( Test_Orders::RUN, $state['run'] );
			$order->update_meta_data( Test_Orders::PROOF, $state['proof'] );
			self::apply_order_profile( $order );
			$order->save();

			$next = 'POST' === self::$request->get_method() ? 'submitting' : 'draft';
			if ( ! Order_Ledger::bind( $state['run'], $state['proof'], $order->get_id(), $next ) ) {
				throw new RuntimeException( esc_html( self::blocked()->get_error_message() ) );
			}
		} elseif ( ! Test_Orders::owns( $state['run'], $order ) ) {
			throw new RuntimeException( esc_html( self::blocked()->get_error_message() ) );
		}
	}

	/**
	 * Put only the bound native order into the unpaid test status before payment.
	 *
	 * @param WC_Order $order Processed order.
	 * @throws RuntimeException When the order is outside the current run.
	 * @return void
	 */
	public static function prepare_payment( $order ) {
		if ( ! self::$state ) {
			return;
		}

		$run = self::$state['run'];
		if ( ! Test_Orders::owns( $run, $order ) || 'cazchm_mock' !== $order->get_payment_method( 'edit' ) ||
			! Order_Ledger::transition( $run, 'submitting', 'awaiting_mock' ) ) {
			throw new RuntimeException( esc_html( self::blocked()->get_error_message() ) );
		}

		self::apply_order_profile( $order );
		$order->set_status( Test_Orders::STATUS );
		$order->save();
	}

	/**
	 * Replace tester address data with the fixed fictional profile.
	 *
	 * @param WP_REST_Request $request Native REST request.
	 * @return void
	 */
	private static function apply_profile( $request ) {
		$profile = self::profile();
		$request->set_param( 'billing_address', $profile );
		unset( $profile['email'] );
		$request->set_param( 'shipping_address', $profile );
	}

	/**
	 * Apply the synthetic billing profile and omit operator metadata from storage.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return void
	 */
	private static function apply_order_profile( $order ) {
		$profile = self::profile();
		$order->set_address( $profile, 'billing' );
		$order->set_customer_id( 0 );
		$order->set_customer_ip_address( '' );
		$order->set_customer_user_agent( '' );
	}

	/**
	 * Convert Classic billing keys to the Store API address shape.
	 *
	 * @return array
	 */
	private static function profile() {
		$profile = array();
		foreach ( Checkout_Test::billing_profile() as $key => $value ) {
			$profile[ substr( $key, 8 ) ] = $value;
		}
		return $profile;
	}

	/**
	 * Return a safe result for an unidentified or replayed native checkout.
	 *
	 * @return WP_Error
	 */
	private static function blocked() {
		return new WP_Error( 'cazchm_blocks_checkout_blocked', __( 'Start a fresh staging Blocks checkout with one verified fixture and the mock payment method.', 'codeatoz-checkout-health-monitor' ), array( 'status' => 403 ) );
	}
}
