<?php
/**
 * Uninstall preference and support data.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the support file from an allowlist.
 */
final class Data_Admin {
	/**
	 * Opt-in key used by the uninstaller.
	 */
	const DELETE_ON_UNINSTALL = 'cazchm_delete_on_uninstall';

	/**
	 * Build the allowlisted contents of the preview and support export.
	 *
	 * @return array
	 */
	public static function support_bundle() {
		$reports = History::recent( 1 );
		return array(
			'version'         => 1,
			'plugin_version'  => Plugin::VERSION,
			'wordpress'       => get_bloginfo( 'version' ),
			'woocommerce'     => WC_VERSION,
			'php'             => PHP_VERSION,
			'environment'     => wp_get_environment_type(),
			'scan_frequency'  => Schedule::frequency(),
			'retention_days'  => History::retention_days(),
			'last_diagnostic' => $reports[0] ?? null,
			'health'          => array_column( array_map( null, array_keys( Monitor::latest()['checks'] ?? array() ), array_column( Monitor::latest()['checks'] ?? array(), 'status' ) ), 1, 0 ),
		);
	}
}
