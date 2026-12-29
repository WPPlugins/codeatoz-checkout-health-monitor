<?php
/**
 * Recurring read-only checkout diagnostics.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

use RuntimeException;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owns this plugin's opt-in Action Scheduler job.
 */
final class Schedule {
	/**
	 * Settings option.
	 */
	const OPTION = 'cazchm_diagnostic_frequency';

	/**
	 * Action Scheduler hook and group.
	 */
	const HOOK  = 'cazchm_scheduled_diagnostics';
	const GROUP = 'cazchm_diagnostics';

	/**
	 * Supported intervals in seconds.
	 */
	const INTERVALS = array(
		'hourly' => HOUR_IN_SECONDS,
		'daily'  => DAY_IN_SECONDS,
	);

	/**
	 * Register the job and its supported repair hook.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'action_scheduler_ensure_recurring_actions', array( self::class, 'ensure' ) );
		add_action( 'admin_init', array( self::class, 'ensure' ) );
	}

	/**
	 * Read an allowlisted frequency.
	 *
	 * @return string
	 */
	public static function frequency() {
		$frequency = get_option( self::OPTION, 'off' );
		return is_string( $frequency ) && isset( self::INTERVALS[ $frequency ] ) ? $frequency : 'off';
	}

	/**
	 * WP and Action Scheduler may load independently.
	 *
	 * @return bool
	 */
	public static function ready() {
		return did_action( 'action_scheduler_init' ) && function_exists( 'as_schedule_recurring_action' );
	}

	/**
	 * Apply a validated admin preference and reconcile the pending job.
	 *
	 * @param string $frequency New value.
	 * @return true|WP_Error
	 */
	public static function configure( $frequency ) {
		if ( ! current_user_can( 'manage_woocommerce' ) || ( 'off' !== $frequency && ! isset( self::INTERVALS[ $frequency ] ) ) ) {
			return new WP_Error( 'cazchm_schedule_invalid', __( 'Choose one of the available scan frequencies.', 'codeatoz-checkout-health-monitor' ) );
		}

		if ( 'off' !== $frequency && ! self::ready() ) {
			return new WP_Error( 'cazchm_schedule_unavailable', __( 'Action Scheduler is unavailable. Review WooCommerce status and try again.', 'codeatoz-checkout-health-monitor' ) );
		}

		if ( self::frequency() !== $frequency ) {
			update_option( self::OPTION, $frequency, false );
			if ( self::frequency() !== $frequency ) {
				return new WP_Error( 'cazchm_schedule_save', __( 'The scan frequency could not be saved.', 'codeatoz-checkout-health-monitor' ) );
			}
			self::cancel();
		}

		if ( ! self::ensure() ) {
			return new WP_Error( 'cazchm_schedule_queue', __( 'The frequency was saved, but the scan could not be queued. Review WooCommerce Scheduled Actions.', 'codeatoz-checkout-health-monitor' ) );
		}

		return true;
	}

	/**
	 * Repair a missing recurring job.
	 *
	 * @return bool
	 */
	public static function ensure() {
		$frequency = self::frequency();
		if ( 'off' === $frequency ) {
			return true;
		}
		if ( ! self::ready() ) {
			return false;
		}

		$args = array( $frequency );
		if ( as_has_scheduled_action( self::HOOK, $args, self::GROUP ) ) {
			return true;
		}

		$interval = self::INTERVALS[ $frequency ];
		$action   = as_schedule_recurring_action( time() + $interval, $interval, self::HOOK, $args, self::GROUP, true );

		return $action > 0 || as_has_scheduled_action( self::HOOK, $args, self::GROUP );
	}

	/**
	 * Read the next due time or the active job state.
	 *
	 * @return int|bool
	 */
	public static function next() {
		$frequency = self::frequency();
		if ( 'off' === $frequency || ! self::ready() ) {
			return false;
		}

		return as_next_scheduled_action( self::HOOK, array( $frequency ), self::GROUP );
	}

	/**
	 * Cancel pending actions owned by this plugin.
	 *
	 * @return void
	 */
	public static function cancel() {
		if ( self::ready() ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
	}

	/**
	 * Run a scheduled scan if the triggering action matches the current preference.
	 *
	 * @param string $frequency Frequency stored with the action.
	 * @throws RuntimeException When the report cannot be saved.
	 * @return void
	 */
	public static function run( $frequency ) {
		if ( ! isset( self::INTERVALS[ $frequency ] ) || self::frequency() !== $frequency ) {
			return;
		}

		$findings = Diagnostics::scan();
		$report   = History::record( $findings, 'schedule' );
		Monitor::run( 'schedule' );
		if ( is_wp_error( $report ) ) {
			throw new RuntimeException( esc_html( $report->get_error_message() ) );
		}
	}
}
