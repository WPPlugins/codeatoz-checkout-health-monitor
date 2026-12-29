<?php
/**
 * Opt-in problem and recovery emails.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends short plain-text emails without customer data.
 */
final class Alerts {
	/**
	 * Stores a fingerprint of the address that an administrator agreed to use.
	 */
	const PREFERENCE = 'cazchm_diagnostic_alert_recipient';

	/**
	 * Optional address used instead of the site administration email.
	 */
	const ADDRESS = 'cazchm_alert_email';

	/**
	 * Whether WordPress rejected the last email.
	 */
	const ERROR = 'cazchm_alert_error';

	/**
	 * Return the chosen address, or the site administration email.
	 *
	 * @return string
	 */
	public static function recipient() {
		$chosen = get_option( self::ADDRESS, '' );
		$email  = is_string( $chosen ) && '' !== $chosen ? $chosen : get_option( 'admin_email' );
		return is_string( $email ) && is_email( $email ) ? $email : '';
	}

	/**
	 * Check whether the current recipient was opted in.
	 *
	 * @return bool
	 */
	public static function enabled() {
		$email = self::recipient();
		$hash  = get_option( self::PREFERENCE, '' );

		return '' !== $email && is_string( $hash ) && hash_equals( $hash, self::recipient_hash( $email ) );
	}

	/**
	 * Turn emails on or off.
	 *
	 * @param bool        $enabled Whether to opt in.
	 * @param string|null $address New address, empty for the site email, or null to keep the current one.
	 * @return true|WP_Error
	 */
	public static function configure( $enabled, $address = null ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'cazchm_alert_permission', __( 'Only a site administrator can change email alerts.', 'codeatoz-checkout-health-monitor' ) );
		}
		if ( null !== $address ) {
			if ( '' !== $address && ! is_email( $address ) ) {
				return new WP_Error( 'cazchm_alert_address', __( 'Enter a valid email address.', 'codeatoz-checkout-health-monitor' ) );
			}
			if ( '' === $address || get_option( 'admin_email' ) === $address ) {
				delete_option( self::ADDRESS );
			} else {
				update_option( self::ADDRESS, $address, false );
			}
		}
		if ( ! $enabled ) {
			delete_option( self::PREFERENCE );
			delete_option( self::ERROR );
			return true;
		}

		$email = self::recipient();
		if ( '' === $email ) {
			return new WP_Error( 'cazchm_alert_address', __( 'Enter a valid email address.', 'codeatoz-checkout-health-monitor' ) );
		}
		if ( ! self::enabled() ) {
			update_option( self::PREFERENCE, self::recipient_hash( $email ), false );
		}
		return self::enabled() ? true : new WP_Error( 'cazchm_alert_save', __( 'The alert settings could not be saved.', 'codeatoz-checkout-health-monitor' ) );
	}

	/**
	 * Send one email about one or more problems.
	 *
	 * @param string $type opened or resolved.
	 * @param array  $checks Results keyed by check.
	 * @return bool Whether WordPress accepted the email.
	 */
	public static function send( $type, $checks ) {
		if ( ! self::enabled() ) {
			return false;
		}

		$site   = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$labels = Monitor::labels();
		$lines  = array();
		foreach ( $checks as $key => $check ) {
			$lines[] = '* ' . $labels[ $key ];
			$lines[] = '  ' . $check['evidence'];
			if ( 'opened' === $type ) {
				$changes = Monitor::changes_before( $key, $check );
				if ( $check['fix'] ) {
					/* translators: %s: suggested action. */
					$lines[] = '  ' . sprintf( __( 'What to do: %s', 'codeatoz-checkout-health-monitor' ), $check['fix'] );
				}
				if ( $changes ) {
					$lines[] = '  ' . __( 'Changed shortly before (may or may not be related):', 'codeatoz-checkout-health-monitor' );
					foreach ( $changes as $change ) {
						$lines[] = '  - ' . $change;
					}
				}
			}
			$lines[] = '';
		}

		if ( 'opened' === $type ) {
			/* translators: %s: site name. */
			$subject = sprintf( __( '[%s] Your checkout needs attention', 'codeatoz-checkout-health-monitor' ), $site );
			$intro   = __( 'Checkout Health Monitor found a problem that may stop shoppers from ordering:', 'codeatoz-checkout-health-monitor' );
		} else {
			/* translators: %s: site name. */
			$subject = sprintf( __( '[%s] Checkout problem solved', 'codeatoz-checkout-health-monitor' ), $site );
			$intro   = __( 'Good news. This is working again:', 'codeatoz-checkout-health-monitor' );
		}
		array_unshift( $lines, $intro, '' );
		$lines[] = __( 'See your store health:', 'codeatoz-checkout-health-monitor' );
		$lines[] = admin_url( 'admin.php?page=' . Admin::PAGE );

		return self::mail( $subject, implode( "\n", $lines ) );
	}

	/**
	 * Send a test email to the current address.
	 *
	 * @return true|WP_Error
	 */
	public static function test() {
		if ( ! current_user_can( 'manage_options' ) || '' === self::recipient() ) {
			return new WP_Error( 'cazchm_alert_permission', __( 'Only a site administrator can send a test email.', 'codeatoz-checkout-health-monitor' ) );
		}
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: %s: site name. */
		$sent = self::mail( sprintf( __( '[%s] Test alert', 'codeatoz-checkout-health-monitor' ), $site ), __( 'Checkout Health Monitor can reach you at this address. You will only hear from it when something breaks, and again when it is fixed.', 'codeatoz-checkout-health-monitor' ) );
		return $sent ? true : new WP_Error( 'cazchm_alert_mail', __( 'WordPress could not send the email. Check your site’s email setup.', 'codeatoz-checkout-health-monitor' ) );
	}

	/**
	 * Read whether WordPress rejected the last email.
	 *
	 * @return bool
	 */
	public static function mail_error() {
		return 'yes' === get_option( self::ERROR );
	}

	/**
	 * Hand an email to WordPress and remember a rejection.
	 *
	 * @param string $subject Subject.
	 * @param string $message Plain-text message.
	 * @return bool
	 */
	private static function mail( $subject, $message ) {
		$sent = (bool) wp_mail( self::recipient(), $subject, $message );
		if ( $sent ) {
			delete_option( self::ERROR );
		} else {
			update_option( self::ERROR, 'yes', false );
		}
		return $sent;
	}

	/**
	 * Bind consent to the current email and current site keys.
	 *
	 * @param string $address Email address.
	 * @return string
	 */
	private static function recipient_hash( $address ) {
		return hash_hmac( 'sha256', $address, wp_salt( 'auth' ) );
	}
}
