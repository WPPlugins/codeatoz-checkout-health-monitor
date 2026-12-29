<?php
/**
 * Store health checks, problems and recovery.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs the health checks and follows each problem from first sight to recovery.
 */
final class Monitor {
	/**
	 * Latest results, open problems and recent events.
	 */
	const RESULTS = 'cazchm_monitor_results';
	const STATE   = 'cazchm_monitor_state';
	const EVENTS  = 'cazchm_monitor_events';

	/**
	 * Second look at a new problem before anyone is emailed.
	 */
	const RECHECK       = 'cazchm_monitor_recheck';
	const RECHECK_AFTER = 5 * MINUTE_IN_SECONDS;

	/**
	 * Largest number of events kept.
	 */
	const EVENT_LIMIT = 50;

	/**
	 * Register the background callback.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( self::RECHECK, array( self::class, 'recheck' ) );
	}

	/**
	 * Names of the checks in display order.
	 *
	 * @return array<string, string>
	 */
	public static function labels() {
		return array(
			'order_flow'      => __( 'Orders are coming in', 'codeatoz-checkout-health-monitor' ),
			'failed_payments' => __( 'Payments are going through', 'codeatoz-checkout-health-monitor' ),
			'pages'           => __( 'Cart and checkout pages', 'codeatoz-checkout-health-monitor' ),
			'cart'            => __( 'Adding to the cart', 'codeatoz-checkout-health-monitor' ),
			'payments'        => __( 'Payment methods', 'codeatoz-checkout-health-monitor' ),
			'delivery'        => __( 'Delivery options', 'codeatoz-checkout-health-monitor' ),
			'open'            => __( 'Store is open', 'codeatoz-checkout-health-monitor' ),
			'https'           => __( 'Secure connection', 'codeatoz-checkout-health-monitor' ),
		);
	}

	/**
	 * Build one check result.
	 *
	 * @param string $status pass, fail, warn, unknown or skipped.
	 * @param string $evidence What was seen.
	 * @param string $fix What to do about it.
	 * @param string $url Where to do it.
	 * @return array
	 */
	public static function result( $status, $evidence, $fix = '', $url = '' ) {
		return array(
			'status'   => $status,
			'evidence' => $evidence,
			'fix'      => $fix,
			'url'      => $url,
		);
	}

	/**
	 * Run every check and save the results. Only background runs can email.
	 *
	 * @param string $source admin, schedule or recheck.
	 * @return array Results keyed by check.
	 */
	public static function run( $source ) {
		$found = array_merge(
			self::attempt( 'order_flow', array( Order_Signals::class, 'order_flow' ) ),
			self::attempt( 'failed_payments', array( Order_Signals::class, 'failed_payments' ) ),
			self::attempt( 'pages', array( Shopper_Check::class, 'run' ) ),
			self::attempt( 'open', array( self::class, 'settings' ) )
		);

		$checks = array();
		foreach ( array_keys( self::labels() ) as $key ) {
			$checks[ $key ] = $found[ $key ] ?? self::result( 'unknown', __( 'This check could not run.', 'codeatoz-checkout-health-monitor' ) );
		}

		update_option(
			self::RESULTS,
			array(
				'time'   => time(),
				'checks' => $checks,
			),
			false
		);
		if ( 'admin' !== $source ) {
			self::follow( $checks, $source );
		}
		return $checks;
	}

	/**
	 * Take a second look, unless monitoring was turned off in the meantime.
	 *
	 * @return void
	 */
	public static function recheck() {
		if ( 'off' !== Schedule::frequency() ) {
			self::run( 'recheck' );
		}
	}

	/**
	 * Read the latest saved results.
	 *
	 * @return array Empty before the first check.
	 */
	public static function latest() {
		$saved = get_option( self::RESULTS, array() );
		if ( ! is_array( $saved ) || empty( $saved['time'] ) || ! is_array( $saved['checks'] ?? null ) ) {
			return array();
		}
		$saved['checks'] = array_intersect_key( $saved['checks'], self::labels() );
		return $saved;
	}

	/**
	 * Reduce the results to one answer.
	 *
	 * @param array $checks Results keyed by check.
	 * @return string problem, attention or healthy.
	 */
	public static function verdict( $checks ) {
		$statuses = array_column( $checks, 'status' );
		if ( in_array( 'fail', $statuses, true ) ) {
			return 'problem';
		}
		return in_array( 'warn', $statuses, true ) ? 'attention' : 'healthy';
	}

	/**
	 * Find what changed shortly before a problem was seen.
	 *
	 * @param string $key Check key.
	 * @param array  $check Check result.
	 * @return string[] Descriptions, newest first.
	 */
	public static function changes_before( $key, $check ) {
		$state = self::state()[ $key ] ?? array();
		$seen  = $state['since'] ?? time();
		$from  = isset( $check['since'] ) ? min( $check['since'] - DAY_IN_SECONDS, $seen - 2 * DAY_IN_SECONDS ) : $seen - 2 * DAY_IN_SECONDS;
		return array_map( array( Change_Log::class, 'describe' ), Change_Log::between( $from, $seen, 5 ) );
	}

	/**
	 * Read recent problem and recovery events, newest first.
	 *
	 * @return array
	 */
	public static function events() {
		$events = get_option( self::EVENTS, array() );
		return is_array( $events ) ? array_reverse( $events ) : array();
	}

	/**
	 * Read the store settings that stop shoppers altogether.
	 *
	 * @return array<string, array>
	 */
	public static function settings() {
		$scan = Diagnostics::scan();
		$open = 'pass' === $scan['visibility']['status'];
		if ( 'pass' === $scan['https']['status'] ) {
			$https = self::result( 'pass', __( 'Your store uses HTTPS.', 'codeatoz-checkout-health-monitor' ) );
		} elseif ( 'production' !== wp_get_environment_type() ) {
			$https = self::result( 'skipped', __( 'Not needed on a test site.', 'codeatoz-checkout-health-monitor' ) );
		} else {
			$https = self::result( 'warn', __( 'Your store address does not use HTTPS. Browsers warn shoppers, and many payment methods will not load.', 'codeatoz-checkout-health-monitor' ), __( 'Ask your host for an SSL certificate, then change both addresses in Settings → General to https.', 'codeatoz-checkout-health-monitor' ), admin_url( 'options-general.php' ) );
		}

		return array(
			'open'  => $open
				? self::result( 'pass', __( 'Your store is visible to everyone.', 'codeatoz-checkout-health-monitor' ) )
				: self::result( 'warn', __( '“Coming soon” mode is on, so visitors cannot shop.', 'codeatoz-checkout-health-monitor' ), __( 'Set your store to Live when you are ready to sell.', 'codeatoz-checkout-health-monitor' ), admin_url( 'admin.php?page=wc-settings&tab=site-visibility' ) ),
			'https' => $https,
		);
	}

	/**
	 * Keep an error in one check, or in another plugin it touches, from stopping the rest.
	 *
	 * @param string   $key Check key for a single result.
	 * @param callable $check Check to run.
	 * @return array<string, array>
	 */
	private static function attempt( $key, $check ) {
		try {
			$result = call_user_func( $check );
			return isset( $result['status'] ) ? array( $key => $result ) : $result;
		} catch ( Throwable $error ) {
			wc_get_logger()->warning( $error->getMessage(), array( 'source' => 'checkout-health-monitor' ) );
			return array( $key => self::result( 'unknown', __( 'This check stopped with an error. Details are in WooCommerce → Status → Logs.', 'codeatoz-checkout-health-monitor' ), '', admin_url( 'admin.php?page=wc-status&tab=logs' ) ) );
		}
	}

	/**
	 * Open, keep or close problems, then send any email that is due.
	 *
	 * A problem opens after two failed checks in a row, or at once for signals that already cover
	 * a period of time. It closes after two good scheduled checks, or one when checks run daily.
	 *
	 * @param array  $checks Results keyed by check.
	 * @param string $source schedule or recheck.
	 * @return void
	 */
	private static function follow( $checks, $source ) {
		$state   = self::state();
		$recheck = false;
		foreach ( $checks as $key => $check ) {
			$item = $state[ $key ] ?? array(
				'since'    => time(),
				'failed'   => 0,
				'good'     => 0,
				'open'     => false,
				'mailed'   => false,
				'resolved' => false,
			);

			if ( 'fail' === $check['status'] ) {
				if ( $item['resolved'] ) {
					$item['resolved'] = false;
				}
				$item['good'] = 0;
				++$item['failed'];
				$item['evidence'] = $check['evidence'];
				if ( ! $item['open'] && ( $item['failed'] >= 2 || in_array( $key, array( 'order_flow', 'failed_payments' ), true ) ) ) {
					$item['open'] = true;
					self::event( 'opened', $key, $check['evidence'] );
				}
				$recheck       = $recheck || ! $item['open'];
				$state[ $key ] = $item;
			} elseif ( isset( $state[ $key ] ) && ! $item['open'] ) {
				unset( $state[ $key ] );
			} elseif ( isset( $state[ $key ] ) && ! $item['resolved'] && 'schedule' === $source && 'unknown' !== $check['status'] ) {
				++$item['good'];
				if ( $item['good'] >= ( 'daily' === Schedule::frequency() ? 1 : 2 ) ) {
					$item['resolved'] = true;
					self::event( 'resolved', $key, $check['evidence'] );
				}
				$state[ $key ] = $item;
			}
		}

		$state = self::notify( $state, $checks );
		update_option( self::STATE, $state, false );
		if ( $recheck && Schedule::ready() ) {
			as_schedule_single_action( time() + self::RECHECK_AFTER, self::RECHECK, array(), Schedule::GROUP, true );
		}
	}

	/**
	 * Email once when problems open and once when they are over. Failed sends are tried again.
	 *
	 * @param array $state Problems keyed by check.
	 * @param array $checks Results keyed by check.
	 * @return array Updated problems.
	 */
	private static function notify( $state, $checks ) {
		$opened   = array();
		$resolved = array();
		foreach ( $state as $key => $item ) {
			if ( $item['resolved'] ) {
				if ( $item['mailed'] && Alerts::enabled() ) {
					$resolved[ $key ] = $checks[ $key ];
				} else {
					unset( $state[ $key ] );
				}
			} elseif ( $item['open'] && ! $item['mailed'] && 'fail' === $checks[ $key ]['status'] ) {
				$opened[ $key ] = $checks[ $key ];
			}
		}

		if ( $opened && Alerts::send( 'opened', $opened ) ) {
			foreach ( array_keys( $opened ) as $key ) {
				$state[ $key ]['mailed'] = true;
			}
		}
		if ( $resolved && Alerts::send( 'resolved', $resolved ) ) {
			$state = array_diff_key( $state, $resolved );
		}
		return $state;
	}

	/**
	 * Read the followed problems.
	 *
	 * @return array
	 */
	private static function state() {
		$state = get_option( self::STATE, array() );
		return is_array( $state ) ? array_intersect_key( $state, self::labels() ) : array();
	}

	/**
	 * Save one event for the activity screen.
	 *
	 * @param string $type opened or resolved.
	 * @param string $key Check key.
	 * @param string $evidence What was seen.
	 * @return void
	 */
	private static function event( $type, $key, $evidence ) {
		$events   = array_reverse( self::events() );
		$events[] = array(
			'time'     => time(),
			'type'     => $type,
			'check'    => $key,
			'evidence' => $evidence,
		);
		update_option( self::EVENTS, array_slice( $events, -self::EVENT_LIMIT ), false );
	}
}
