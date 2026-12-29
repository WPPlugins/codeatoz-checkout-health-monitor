<?php
/**
 * Signals from the store's own orders.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Compares recent orders with the store's normal pattern. Reads counts and times only.
 */
final class Order_Signals {
	/**
	 * Orders placed by shoppers. Renewals, imports and manual orders are left out.
	 */
	const SOURCES = array( 'checkout', 'store-api' );

	/**
	 * Failed payments: least number of orders and different shoppers, and least share.
	 */
	const MIN_FAILED   = 3;
	const MIN_SHOPPERS = 2;
	const MIN_SHARE    = 0.5;
	const ABOVE_NORMAL = 0.25;

	/**
	 * Quiet period: weeks compared, and normal orders expected before it counts as unusual.
	 */
	const WEEKS        = 4;
	const MIN_EXPECTED = 5;
	const MIN_QUIET    = 2 * HOUR_IN_SECONDS;

	/**
	 * Look for a payment method that recently started failing.
	 *
	 * @return array
	 */
	public static function failed_payments() {
		$since  = time() - DAY_IN_SECONDS;
		$failed = wc_get_orders(
			self::query( array( 'failed' ), $since, time() ) + array(
				'limit'   => 200,
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);

		$groups = array();
		foreach ( $failed as $order ) {
			$gateway = $order->get_payment_method();
			$shopper = $order->get_billing_email() ? strtolower( $order->get_billing_email() ) : $order->get_customer_ip_address();
			if ( '' !== $gateway ) {
				$groups[ $gateway ]['count']                = ( $groups[ $gateway ]['count'] ?? 0 ) + 1;
				$groups[ $gateway ]['shoppers'][ $shopper ] = true;
			}
		}

		$worst = null;
		foreach ( $groups as $gateway => $group ) {
			if ( $group['count'] < self::MIN_FAILED || count( $group['shoppers'] ) < self::MIN_SHOPPERS ) {
				continue;
			}
			$paid  = self::count( self::placed(), $since, time(), $gateway );
			$share = $group['count'] / ( $group['count'] + $paid );

			$past_failed = self::count( array( 'failed' ), $since - 4 * WEEK_IN_SECONDS, $since - 1, $gateway );
			$past_total  = $past_failed + self::count( self::placed(), $since - 4 * WEEK_IN_SECONDS, $since - 1, $gateway );
			$normal      = $past_total >= 10 ? $past_failed / $past_total : 0;
			if ( $share >= self::MIN_SHARE && $share >= $normal + self::ABOVE_NORMAL && ( ! $worst || $group['count'] > $worst['count'] ) ) {
				$worst = array(
					'gateway' => $gateway,
					'count'   => $group['count'],
					'total'   => $group['count'] + $paid,
				);
			}
		}

		if ( $worst ) {
			return Monitor::result(
				'fail',
				sprintf(
					/* translators: 1: payment method, 2: number of failed orders, 3: total number of orders. */
					__( '%1$s: %2$s of %3$s orders failed payment in the last 24 hours. That is much more than normal.', 'codeatoz-checkout-health-monitor' ),
					Shopper_Check::gateway_title( $worst['gateway'] ),
					number_format_i18n( $worst['count'] ),
					number_format_i18n( $worst['total'] )
				),
				__( 'Open one of the failed orders and read its notes for the reason. Then check the account and keys in the payment method settings.', 'codeatoz-checkout-health-monitor' ),
				self::orders_url( 'wc-failed' )
			);
		}

		$count = count( $failed );
		return Monitor::result(
			'pass',
			$count
				? sprintf(
					/* translators: %s: number of failed orders. */
					_n( '%s payment failed in the last 24 hours. A few failures are normal.', '%s payments failed in the last 24 hours. A few failures are normal.', $count, 'codeatoz-checkout-health-monitor' ),
					number_format_i18n( $count )
				)
				: __( 'No failed payments in the last 24 hours.', 'codeatoz-checkout-health-monitor' )
		);
	}

	/**
	 * Compare the time since the last order with the same hours in earlier weeks.
	 *
	 * @return array
	 */
	public static function order_flow() {
		$now  = time();
		$last = self::edge( 'DESC' );
		if ( ! $last ) {
			return Monitor::result( 'unknown', __( 'Waiting for your first shopper order.', 'codeatoz-checkout-health-monitor' ) );
		}

		$quiet = max( 0, $now - $last );
		$ago   = sprintf(
			/* translators: %s: length of time, such as "3 hours". */
			__( 'Last order: %s ago.', 'codeatoz-checkout-health-monitor' ),
			human_time_diff( $last, $now )
		);

		// Shift by whole weeks so nights and weekends are compared with nights and weekends.
		$shift  = max( 1, (int) ceil( $quiet / WEEK_IN_SECONDS ) ) * WEEK_IN_SECONDS;
		$first  = self::edge( 'ASC' );
		$counts = array();
		for ( $week = 1; $week <= self::WEEKS; ++$week ) {
			if ( $last - $week * $shift < $first ) {
				break;
			}
			$counts[] = self::count( self::placed(), $last - $week * $shift + 1, $now - $week * $shift );
		}

		if ( count( $counts ) < 2 ) {
			return Monitor::result( 'unknown', $ago . ' ' . __( 'Still learning your normal order pace. This needs about two weeks of orders.', 'codeatoz-checkout-health-monitor' ) );
		}

		$normal = array_sum( $counts ) / count( $counts );
		if ( $quiet >= self::MIN_QUIET && $normal >= self::MIN_EXPECTED && min( $counts ) >= 2 ) {
			$result = Monitor::result(
				'fail',
				sprintf(
					/* translators: 1: length of time, 2: usual number of orders. */
					__( 'No orders for %1$s. You normally get about %2$s orders in the same hours.', 'codeatoz-checkout-health-monitor' ),
					human_time_diff( $last, $now ),
					number_format_i18n( round( $normal ) )
				),
				__( 'Place a test order yourself in a private browser window to see where it stops.', 'codeatoz-checkout-health-monitor' ),
				wc_get_page_permalink( 'shop' )
			);
			$result['since'] = $last;
			return $result;
		}

		return Monitor::result( 'pass', $ago . ' ' . __( 'That is normal for your store.', 'codeatoz-checkout-health-monitor' ) );
	}

	/**
	 * Statuses that mean an order was placed, including custom ones from other plugins.
	 *
	 * @return string[]
	 */
	private static function placed() {
		return array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-pending', 'wc-failed', 'wc-cancelled', 'wc-checkout-draft' ) ) );
	}

	/**
	 * Find the time of the newest or oldest shopper order.
	 *
	 * @param string $direction DESC for the newest, ASC for the oldest.
	 * @return int Unix time, or zero.
	 */
	private static function edge( $direction ) {
		$orders = wc_get_orders(
			array(
				'type'        => 'shop_order',
				'status'      => self::placed(),
				'created_via' => self::SOURCES,
				'limit'       => 1,
				'orderby'     => 'date',
				'order'       => $direction,
			)
		);
		$date   = $orders ? $orders[0]->get_date_created() : null;
		return $date ? $date->getTimestamp() : 0;
	}

	/**
	 * Count matching shopper orders without loading them.
	 *
	 * @param string[] $statuses Order statuses.
	 * @param int      $from Start time.
	 * @param int      $to End time.
	 * @param string   $gateway Optional payment method.
	 * @return int
	 */
	private static function count( $statuses, $from, $to, $gateway = '' ) {
		$query = self::query( $statuses, $from, $to ) + array(
			'limit'    => 1,
			'return'   => 'ids',
			'paginate' => true,
		);
		if ( '' !== $gateway ) {
			$query['payment_method'] = $gateway;
		}
		return (int) wc_get_orders( $query )->total;
	}

	/**
	 * Build the shared part of an order query.
	 *
	 * @param string[] $statuses Order statuses.
	 * @param int      $from Start time.
	 * @param int      $to End time.
	 * @return array
	 */
	private static function query( $statuses, $from, $to ) {
		return array(
			'type'         => 'shop_order',
			'status'       => $statuses,
			'created_via'  => self::SOURCES,
			'date_created' => $from . '...' . $to,
		);
	}

	/**
	 * Link to the order list for either order storage.
	 *
	 * @param string $status Order status.
	 * @return string
	 */
	private static function orders_url( $status ) {
		return \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
			? admin_url( 'admin.php?page=wc-orders&status=' . $status )
			: admin_url( 'edit.php?post_type=shop_order&post_status=' . $status );
	}
}
