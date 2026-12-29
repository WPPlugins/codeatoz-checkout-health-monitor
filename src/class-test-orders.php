<?php
/**
 * Staging-only WooCommerce order-object simulations.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

use Throwable;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product_Simple;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exercises order storage without invoking a payment gateway or using a shopper cart.
 */
final class Test_Orders {
	/**
	 * Custom order status and private ownership metadata.
	 */
	const STATUS = 'cazchm-test';
	const RUN    = '_cazchm_test_run';
	const PROOF  = '_cazchm_test_proof';

	/**
	 * Order being constructed in this request.
	 *
	 * @var WC_Order|null
	 */
	private static $creating;

	/**
	 * Register test order status and order-scoped safeguards.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'init', array( self::class, 'register_status' ) );
		add_filter( 'wc_order_statuses', array( self::class, 'statuses' ) );
		add_filter( 'woocommerce_analytics_excluded_order_statuses', array( self::class, 'exclude_from_analytics' ) );
		add_filter( 'woocommerce_can_reduce_order_stock', array( self::class, 'allow_side_effect' ), 20, 2 );
		add_filter( 'woocommerce_can_restore_order_stock', array( self::class, 'allow_side_effect' ), 20, 2 );
		add_filter( 'woocommerce_order_needs_payment', array( self::class, 'allow_side_effect' ), 20, 2 );
		foreach ( array( 'new_order', 'cancelled_order', 'failed_order', 'customer_on_hold_order', 'customer_processing_order', 'customer_completed_order', 'customer_refunded_order', 'customer_invoice', 'customer_note' ) as $email ) {
			add_filter( 'woocommerce_email_enabled_' . $email, array( self::class, 'allow_side_effect' ), 20, 2 );
		}
	}

	/**
	 * Register an order status independent of WooCommerce's paid statuses.
	 *
	 * @return void
	 */
	public static function register_status() {
		register_post_status(
			'wc-' . self::STATUS,
			array(
				'label'                     => __( 'Checkout test', 'codeatoz-checkout-health-monitor' ),
				'public'                    => false,
				'internal'                  => true,
				'exclude_from_search'       => true,
				'show_in_admin_all_list'    => false,
				'show_in_admin_status_list' => true,
			)
		);
	}

	/**
	 * Include the test status in WooCommerce's recognized statuses.
	 *
	 * @param array $statuses WooCommerce statuses.
	 * @return array
	 */
	public static function statuses( $statuses ) {
		$statuses[ 'wc-' . self::STATUS ] = __( 'Checkout test', 'codeatoz-checkout-health-monitor' );
		return $statuses;
	}

	/**
	 * Exclude the dedicated status from WooCommerce analytics.
	 *
	 * @param array $statuses Existing exclusions.
	 * @return array
	 */
	public static function exclude_from_analytics( $statuses ) {
		$statuses[] = self::STATUS;
		return $statuses;
	}

	/**
	 * Reject payment, stock or email events after verifying scoped ownership.
	 *
	 * @param bool  $allowed Existing decision.
	 * @param mixed $order WooCommerce callback context.
	 * @return bool
	 */
	public static function allow_side_effect( $allowed, $order ) {
		if ( ! $allowed || ! $order instanceof WC_Order ) {
			return $allowed;
		}

		if ( self::$creating === $order ) {
			return false;
		}

		$run = $order->get_meta( self::RUN, true, 'edit' );
		if ( ! is_string( $run ) || ! wp_is_uuid( $run, 4 ) ) {
			return $allowed;
		}

		return ! self::matches( Order_Ledger::find( $run ), $order );
	}

	/**
	 * Issue a signed, browser-session scoped token for an operator.
	 *
	 * @return string
	 */
	public static function token() {
		$session = wp_get_session_token();
		if ( ! self::can_manage() || ! Dry_Run::test_mode_enabled() || '' === $session ) {
			return '';
		}

		$payload = wp_generate_uuid4() . '.' . time();
		return $payload . '.' . self::signature( $payload, $session );
	}

	/**
	 * Run a WooCommerce order storage simulation with a verified virtual fixture.
	 *
	 * @param string $token Signed, short-lived run.
	 * @param string $outcome Mock outcome.
	 * @param bool   $confirmed Explicit consent for staging writes.
	 * @return int|WP_Error
	 */
	public static function simulate( $token, $outcome, $confirmed ) {
		$run = self::validate_token( $token );
		if ( ! $confirmed || ! $run || ! Dry_Run::test_mode_enabled() || ! self::can_manage() || ! isset( self::outcomes()[ $outcome ] ) ) {
			return self::blocked();
		}

		$fixture = Fixture::owned();
		if ( ! $fixture instanceof WC_Product_Simple || 10.0 !== (float) $fixture->get_price( 'edit' ) || 'none' !== $fixture->get_tax_status( 'edit' ) ) {
			return new WP_Error( 'cazchm_test_fixture', __( 'Create and verify the staging test fixture before running this simulation.', 'codeatoz-checkout-health-monitor' ) );
		}

		$proof = wp_generate_uuid4();
		if ( ! Order_Ledger::claim( $run, $proof, $outcome ) ) {
			return new WP_Error( 'cazchm_test_claim', __( 'The run could not be claimed. Review existing test runs before trying again.', 'codeatoz-checkout-health-monitor' ) );
		}

		add_filter( 'pre_http_request', array( Dry_Run::class, 'deny_http' ), PHP_INT_MAX );
		try {
			$order          = new WC_Order();
			self::$creating = $order;
			$order->set_created_via( 'cazchm-simulation' );
			$order->set_currency( get_woocommerce_currency() );
			$order->set_status( self::STATUS );
			$order->set_total( '10.00' );
			$order->update_meta_data( self::RUN, $run );
			$order->update_meta_data( self::PROOF, $proof );

			$line = new WC_Order_Item_Product();
			$line->set_product( $fixture );
			$line->set_quantity( 1 );
			$line->set_subtotal( '10.00' );
			$line->set_total( '10.00' );
			$order->add_item( $line );

			$id = $order->save();
			if ( $id > 0 && Order_Ledger::bind( $run, $proof, $id ) ) {
				return $id;
			}
		} catch ( Throwable $error ) {
			return self::interrupted( $run, 'running' );
		} finally {
			self::$creating = null;
			remove_filter( 'pre_http_request', array( Dry_Run::class, 'deny_http' ), PHP_INT_MAX );
		}

		return self::interrupted( $run, 'running' );
	}

	/**
	 * Delete only a verified order after a separate staging confirmation.
	 *
	 * @param string $run Ledger run ID.
	 * @param bool   $confirmed Explicit confirmation.
	 * @return true|WP_Error
	 */
	public static function remove( $run, $confirmed ) {
		if ( ! $confirmed || ! self::can_manage() ) {
			return self::blocked();
		}
		$record = Order_Ledger::find( $run );
		$order  = self::removable_order( $record );
		if ( ! $order ) {
			return new WP_Error( 'cazchm_test_unverified', __( 'This test order could not be verified for removal.', 'codeatoz-checkout-health-monitor' ) );
		}
		$id = $order->get_id();
		if ( ! Order_Ledger::transition( $run, $record['state'], 'deleting' ) ) {
			return self::blocked();
		}

		try {
			$order->delete( true );
			if ( ! wc_get_order( $id ) && Order_Ledger::transition( $run, 'deleting', 'removed' ) ) {
				return true;
			}
		} catch ( Throwable $error ) {
			return self::interrupted( $run, 'deleting' );
		}

		return self::interrupted( $run, 'deleting' );
	}

	/**
	 * List verified cleanup candidates on one page of the ledger.
	 *
	 * @param int $page One-based ledger page.
	 * @return array|WP_Error
	 */
	public static function cleanup_preview( $page ) {
		if ( ! self::can_manage() ) {
			return self::blocked();
		}

		$rows       = Order_Ledger::recent( $page );
		$candidates = array();
		foreach ( $rows as $row ) {
			if ( empty( $row['order_id'] ) || 'removed' === $row['state'] ) {
				continue;
			}
			$order = self::removable_order( Order_Ledger::find( $row['run_id'] ) );
			if ( ! $order ) {
				continue;
			}
			$candidates[] = array(
				'run_id'      => $row['run_id'],
				'order_id'    => $order->get_id(),
				'created_gmt' => $row['created_gmt'],
			);
		}

		return array(
			'page'       => $page,
			'has_more'   => 50 === count( $rows ) && $page < 10000,
			'candidates' => $candidates,
		);
	}

	/**
	 * Export one bounded page of the non-secret test order ledger.
	 *
	 * Ownership proofs never leave the server-side ledger.
	 *
	 * @param int $page One-based ledger page.
	 * @return array|WP_Error
	 */
	public static function export_page( $page ) {
		if ( ! self::can_manage() ) {
			return self::blocked();
		}

		$page = max( 1, min( 10000, absint( $page ) ) );
		$rows = array();
		foreach ( Order_Ledger::recent( $page ) as $record ) {
			$rows[] = array(
				'run_id'         => (string) $record['run_id'],
				'order_id'       => isset( $record['order_id'] ) ? (int) $record['order_id'] : null,
				'outcome'        => (string) $record['outcome'],
				'state'          => (string) $record['state'],
				'created_utc'    => mysql_to_rfc3339( $record['created_gmt'] ),
				'refunded_minor' => (int) $record['refunded_minor'],
			);
		}

		return array(
			'page'     => $page,
			'has_more' => 50 === count( $rows ) && $page < 10000,
			'records'  => $rows,
		);
	}

	/**
	 * Find an order that passes ownership, status and deletion capability checks.
	 *
	 * @param array|null $record Ownership ledger row.
	 * @return WC_Order|false
	 */
	private static function removable_order( $record ) {
		$id = (int) ( $record['order_id'] ?? 0 );
		if ( ! $id || ! in_array( $record['state'] ?? '', array( 'recorded', 'awaiting_mock', 'draft', 'interrupted' ), true ) || ! current_user_can( 'delete_shop_order', $id ) ) {
			return false;
		}
		$order = wc_get_order( $id );
		if ( ! self::matches( $record, $order ) || ! in_array( $order->get_status( 'edit' ), array( self::STATUS, 'checkout-draft', 'pending' ), true ) ) {
			return false;
		}
		return $order;
	}

	/**
	 * Record a local mock refund with no WooCommerce or provider refund call.
	 *
	 * @param string $run Owned run ID.
	 * @param string $amount Two-decimal fixture units.
	 * @param int    $expected Prior recorded amount in cents.
	 * @param bool   $confirmed Explicit staging confirmation.
	 * @return true|WP_Error
	 */
	public static function simulate_refund( $run, $amount, $expected, $confirmed ) {
		if ( ! $confirmed || ! Dry_Run::test_mode_enabled() || ! self::can_manage() ) {
			return self::blocked();
		}

		$record = Order_Ledger::find( $run );
		$id     = (int) ( $record['order_id'] ?? 0 );
		$order  = $id > 0 ? wc_get_order( $id ) : false;
		$minor  = preg_match( '/^\d{1,2}(?:\.\d{1,2})?$/D', $amount ) ? (int) round( (float) $amount * 100 ) : 0;
		if ( 'recorded' !== ( $record['state'] ?? '' ) || 'success' !== ( $record['outcome'] ?? '' ) ||
			! self::matches( $record, $order ) || self::STATUS !== $order->get_status( 'edit' ) ||
			'cazchm_mock' !== $order->get_payment_method( 'edit' ) || $order->get_date_paid( 'edit' ) ||
			$minor < 1 || $expected < 0 || $expected + $minor > (int) round( (float) $order->get_total( 'edit' ) * 100 ) ||
			! Order_Ledger::record_refund( $run, $expected, $expected + $minor ) ) {
			return new WP_Error( 'cazchm_mock_refund_failed', __( 'The simulated refund is unavailable or the balance changed. Review the owned order and its remaining balance.', 'codeatoz-checkout-health-monitor' ) );
		}

		return true;
	}

	/**
	 * Determine whether an operator may manage staging test orders.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( Admin::CAPABILITY ) && current_user_can( 'edit_shop_orders' );
	}

	/**
	 * Return supported demonstration outcomes.
	 *
	 * @return string[]
	 */
	public static function outcomes() {
		return array(
			'success' => __( 'Mock success', 'codeatoz-checkout-health-monitor' ),
			'decline' => __( 'Mock decline', 'codeatoz-checkout-health-monitor' ),
			'cancel'  => __( 'Mock cancellation', 'codeatoz-checkout-health-monitor' ),
			'pending' => __( 'Mock pending', 'codeatoz-checkout-health-monitor' ),
		);
	}

	/**
	 * Check a WooCommerce order against a server-side run.
	 *
	 * @param string   $run Run ID.
	 * @param WC_Order $order Order candidate.
	 * @return bool
	 */
	public static function owns( $run, $order ) {
		return self::matches( Order_Ledger::find( $run ), $order );
	}

	/**
	 * Validate exclusive ledger ownership of an order.
	 *
	 * @param array|null     $record Ledger result.
	 * @param WC_Order|false $order Order candidate.
	 * @return bool
	 */
	private static function matches( $record, $order ) {
		return $record && $order instanceof WC_Order &&
			(int) $record['order_id'] === $order->get_id() &&
			in_array( $order->get_created_via( 'edit' ), array( 'cazchm-simulation', 'cazchm-checkout' ), true ) &&
			hash_equals( $record['run_id'], (string) $order->get_meta( self::RUN, true, 'edit' ) ) &&
			hash_equals( $record['proof'], (string) $order->get_meta( self::PROOF, true, 'edit' ) );
	}

	/**
	 * Verify that the token is valid for this actor and browser session.
	 *
	 * @param string $token Submitted token.
	 * @return string
	 */
	private static function validate_token( $token ) {
		$parts   = explode( '.', $token );
		$session = wp_get_session_token();
		if ( 3 !== count( $parts ) || '' === $session || ! wp_is_uuid( $parts[0], 4 ) || ! ctype_digit( $parts[1] ) ) {
			return '';
		}

		$timestamp = (int) $parts[1];
		if ( $timestamp > time() || $timestamp < time() - 10 * MINUTE_IN_SECONDS ) {
			return '';
		}

		return hash_equals( self::signature( $parts[0] . '.' . $parts[1], $session ), $parts[2] ) ? $parts[0] : '';
	}

	/**
	 * Sign a token with its WordPress user and browser session.
	 *
	 * @param string $payload Token body.
	 * @param string $session WordPress session token.
	 * @return string
	 */
	private static function signature( $payload, $session ) {
		return hash_hmac( 'sha256', $payload . '|' . get_current_user_id() . '|' . $session, wp_salt( 'auth' ) );
	}

	/**
	 * Preserve the claim and ownership record after an interrupted operation.
	 *
	 * @param string $run Ledger run ID.
	 * @param string $expected Previous state.
	 * @return WP_Error
	 */
	private static function interrupted( $run, $expected ) {
		Order_Ledger::transition( $run, $expected, 'interrupted' );
		return new WP_Error( 'cazchm_test_interrupted', __( 'The operation was interrupted. Inspect the run and order before attempting recovery.', 'codeatoz-checkout-health-monitor' ) );
	}

	/**
	 * Return a safe error when a required staging condition is missing.
	 *
	 * @return WP_Error
	 */
	private static function blocked() {
		return new WP_Error( 'cazchm_test_blocked', __( 'This action requires Checkout Test Mode, order management permission, a fresh signed request, and explicit confirmation.', 'codeatoz-checkout-health-monitor' ) );
	}
}
