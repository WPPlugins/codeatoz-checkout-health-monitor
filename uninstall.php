<?php
/**
 * Remove optional local Free diagnostics data upon WordPress plugin deletion.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete diagnostics, change records and preferences on an opted-in site.
 *
 * @return void
 */
function cazchm_uninstall_site() {
	if ( 'yes' !== get_option( 'cazchm_delete_on_uninstall' ) ) {
		return;
	}

	foreach ( array( 'cazchm_run', 'cazchm_change' ) as $type ) {
		$offset = 0;
		do {
			$ids = get_posts(
				array(
					'post_type'      => $type,
					'post_status'    => 'private',
					'posts_per_page' => 50,
					'fields'         => 'ids',
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'offset'         => $offset,
				)
			);
			foreach ( $ids as $id ) {
				$post_type = get_post_type( $id );
				if ( $post_type !== $type || ! wp_delete_post( $id, true ) ) {
					++$offset;
				}
			}
			$batch_size = count( $ids );
		} while ( 50 === $batch_size );
	}

	foreach (
		array(
			'cazchm_diagnostic_frequency',
			'cazchm_diagnostic_alert_recipient',
			'cazchm_alert_email',
			'cazchm_alert_error',
			'cazchm_monitor_results',
			'cazchm_monitor_state',
			'cazchm_monitor_events',
			'cazchm_history_days',
			'cazchm_checkout_tester',
			'cazchm_checkout_test_mode',
			'cazchm_delete_on_uninstall',
		) as $option
	) {
		delete_option( $option );
	}
	delete_transient( 'cazchm_cart_api_status' );
}

if ( ! is_multisite() ) {
	cazchm_uninstall_site();
	return;
}

$cazchm_offset = 0;
do {
	$cazchm_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 50,
			'offset' => $cazchm_offset,
		)
	);
	foreach ( $cazchm_sites as $cazchm_site_id ) {
		switch_to_blog( $cazchm_site_id );
		try {
			cazchm_uninstall_site();
		} finally {
			restore_current_blog();
		}
	}
	$cazchm_batch   = count( $cazchm_sites );
	$cazchm_offset += $cazchm_batch;
} while ( 50 === $cazchm_batch );
