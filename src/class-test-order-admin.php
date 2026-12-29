<?php
/**
 * Test order simulation and ownership review.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

use WC_Product_Simple;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides a staging UI for explicitly confirmed order storage tests.
 */
final class Test_Order_Admin {
	/**
	 * WooCommerce menu slug.
	 */
	const PAGE = 'codeatoz-checkout-health-monitor-test-orders';

	/**
	 * Current page and submitted result.
	 *
	 * @var int
	 */
	private static $page = 1;

	/**
	 * Result reported by the service.
	 *
	 * @var int|true|\WP_Error|null
	 */
	private static $result;

	/**
	 * Whether a tester setting was submitted.
	 *
	 * @var bool
	 */
	private static $tester_setting = false;

	/**
	 * Whether a mock refund was submitted.
	 *
	 * @var bool
	 */
	private static $refunding = false;

	/**
	 * Register the protected ledger export handler.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_post_cazchm_export_test_orders', array( self::class, 'export' ) );
	}

	/**
	 * Download one bounded page of the non-secret test order ledger.
	 *
	 * @return void
	 */
	public static function export() {
		self::require_access();
		check_admin_referer( 'cazchm_export_test_orders', 'cazchm_export_nonce' );
		$page   = isset( $_POST['cazchm_page'] ) ? max( 1, min( 10000, absint( wp_unslash( $_POST['cazchm_page'] ) ) ) ) : 1;
		$format = isset( $_POST['cazchm_format'] ) ? sanitize_key( wp_unslash( $_POST['cazchm_format'] ) ) : 'json';
		$export = Test_Orders::export_page( $page );
		if ( is_wp_error( $export ) ) {
			wp_die( esc_html( $export->get_error_message() ), '', array( 'response' => 403 ) );
		}

		nocache_headers();
		if ( 'csv' === $format ) {
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="codeatoz-test-orders.csv"' );
			$output = fopen( 'php://output', 'w' );
			if ( false === $output ) {
				wp_die( esc_html__( 'The export could not be opened.', 'codeatoz-checkout-health-monitor' ) );
			}
			fputcsv( $output, array( 'run_id', 'order_id', 'outcome', 'state', 'created_utc', 'refunded_minor' ) );
			foreach ( $export['records'] as $record ) {
				fputcsv( $output, array_values( $record ) );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- A streamed download is not a filesystem write.
			fclose( $output );
			exit;
		}

		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="codeatoz-test-orders.json"' );
		echo wp_json_encode( $export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		exit;
	}

	/**
	 * Register the screen with the shared plugin admin styles.
	 *
	 * @return void
	 */
	public static function menu() {
		Admin::register_screen(
			self::PAGE,
			__( 'Checkout test orders', 'codeatoz-checkout-health-monitor' ),
			array( self::class, 'render' ),
			array( self::class, 'load' )
		);
	}

	/**
	 * Validate a submitted simulation or cleanup action.
	 *
	 * @return void
	 */
	public static function load() {
		self::require_access();

		// Display pagination only changes which records are read.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		self::$page = isset( $_GET['cazchm_page'] ) ? max( 1, min( 10000, absint( $_GET['cazchm_page'] ) ) ) : 1;

		if ( ! isset( $_POST['cazchm_test_order_nonce'] ) ) {
			return;
		}

		check_admin_referer( 'cazchm_test_orders', 'cazchm_test_order_nonce' );
		$task      = isset( $_POST['cazchm_test_order_task'] ) ? sanitize_key( wp_unslash( $_POST['cazchm_test_order_task'] ) ) : '';
		$confirmed = isset( $_POST['cazchm_test_order_confirm'] );

		if ( 'tester' === $task ) {
			self::$tester_setting = true;
			$id                   = isset( $_POST['cazchm_tester_id'] ) && is_string( $_POST['cazchm_tester_id'] ) ? absint( wp_unslash( $_POST['cazchm_tester_id'] ) ) : 0;
			self::$result         = Checkout_Test::configure( $id, $confirmed );
			return;
		}

		if ( 'refund' === $task ) {
			self::$refunding = true;
			$run             = isset( $_POST['cazchm_test_order_run'] ) ? sanitize_text_field( wp_unslash( $_POST['cazchm_test_order_run'] ) ) : '';
			$amount          = isset( $_POST['cazchm_mock_amount'] ) ? sanitize_text_field( wp_unslash( $_POST['cazchm_mock_amount'] ) ) : '';
			$expected        = isset( $_POST['cazchm_refunded'] ) ? absint( wp_unslash( $_POST['cazchm_refunded'] ) ) : -1;
			self::$result    = Test_Orders::simulate_refund( $run, $amount, $expected, $confirmed );
			return;
		}

		if ( 'simulate' === $task ) {
			$token        = isset( $_POST['cazchm_test_order_token'] ) ? sanitize_text_field( wp_unslash( $_POST['cazchm_test_order_token'] ) ) : '';
			$outcome      = isset( $_POST['cazchm_test_order_outcome'] ) ? sanitize_key( wp_unslash( $_POST['cazchm_test_order_outcome'] ) ) : '';
			self::$result = Test_Orders::simulate( $token, $outcome, $confirmed );
		} elseif ( 'remove' === $task ) {
			$run          = isset( $_POST['cazchm_test_order_run'] ) ? sanitize_text_field( wp_unslash( $_POST['cazchm_test_order_run'] ) ) : '';
			self::$result = Test_Orders::remove( $run, $confirmed );
		}
	}

	/**
	 * Show the runtime restriction, simulation form, and owned order ledger.
	 *
	 * @return void
	 */
	public static function render() {
		self::require_access();

		$token    = Test_Orders::token();
		$outcomes = Test_Orders::outcomes();
		?>
		<div class="wrap cazchm">
			<header class="cazchm-header">
				<h1><?php esc_html_e( 'Checkout test orders', 'codeatoz-checkout-health-monitor' ); ?></h1>
			</header>
			<section class="cazchm-help" aria-labelledby="cazchm-test-order-help">
				<h2 id="cazchm-test-order-help"><?php esc_html_e( 'How this works', 'codeatoz-checkout-health-monitor' ); ?></h2>
				<p><?php esc_html_e( 'Simulate storing an order with the private fixture. Each simulation writes a clearly marked WooCommerce test order and records the selected mock outcome. It skips the storefront checkout, real payment gateways, and shopper sessions.', 'codeatoz-checkout-health-monitor' ); ?></p>
				<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::DRY_RUN_PAGE ) ); ?>"><?php esc_html_e( 'Manage Checkout Test Mode and fixture', 'codeatoz-checkout-health-monitor' ); ?></a></p>
			</section>
			<?php if ( is_wp_error( self::$result ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( self::$result->get_error_message() ); ?></p></div>
			<?php elseif ( true === self::$result ) : ?>
				<div class="notice notice-success"><p><?php self::success_message(); ?></p></div>
			<?php elseif ( is_int( self::$result ) ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Test order recorded.', 'codeatoz-checkout-health-monitor' ); ?></p></div>
			<?php endif; ?>
			<section class="cazchm-card" aria-labelledby="cazchm-test-order-run">
				<h2 id="cazchm-test-order-run"><?php esc_html_e( 'Order storage simulation', 'codeatoz-checkout-health-monitor' ); ?></h2>
				<?php if ( '' !== $token && Fixture::owned() instanceof WC_Product_Simple ) : ?>
					<form method="post" action="<?php echo esc_url( self::url() ); ?>">
						<?php wp_nonce_field( 'cazchm_test_orders', 'cazchm_test_order_nonce' ); ?>
						<input type="hidden" name="cazchm_test_order_task" value="simulate">
						<input type="hidden" name="cazchm_test_order_token" value="<?php echo esc_attr( $token ); ?>">
						<label for="cazchm-test-outcome"><?php esc_html_e( 'Mock outcome', 'codeatoz-checkout-health-monitor' ); ?></label>
						<select id="cazchm-test-outcome" name="cazchm_test_order_outcome">
							<?php foreach ( $outcomes as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p><label><input type="checkbox" name="cazchm_test_order_confirm" value="1" required> <?php esc_html_e( 'Create one plugin-owned test order. I understand that extensions may observe order events.', 'codeatoz-checkout-health-monitor' ); ?></label></p>
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Run order simulation', 'codeatoz-checkout-health-monitor' ); ?></button>
					</form>
				<?php else : ?>
					<p><?php esc_html_e( 'Enable Checkout Test Mode, prepare its private fixture, and reload this page with a fresh administrator login.', 'codeatoz-checkout-health-monitor' ); ?></p>
				<?php endif; ?>
			</section>
			<?php if ( current_user_can( 'manage_options' ) ) : ?>
				<section class="cazchm-card" aria-labelledby="cazchm-checkout-tester">
					<h2 id="cazchm-checkout-tester"><?php esc_html_e( 'Staging checkout tester', 'codeatoz-checkout-health-monitor' ); ?></h2>
					<p><?php esc_html_e( 'Assign a disposable WooCommerce customer using an example.invalid address. Sign in with that customer account in a separate browser session and open the staging launch page. A tester ID of 0 disables the mock gateway.', 'codeatoz-checkout-health-monitor' ); ?></p>
					<form method="post" action="<?php echo esc_url( self::url() ); ?>">
						<input type="hidden" name="cazchm_test_order_nonce" value="<?php echo esc_attr( wp_create_nonce( 'cazchm_test_orders' ) ); ?>">
						<input type="hidden" name="cazchm_test_order_task" value="tester">
						<label for="cazchm-tester-id"><?php esc_html_e( 'Customer user ID', 'codeatoz-checkout-health-monitor' ); ?></label>
						<input id="cazchm-tester-id" name="cazchm_tester_id" type="number" min="0" required value="<?php echo esc_attr( (int) get_option( Checkout_Test::TESTER ) ); ?>">
						<p><label><input type="checkbox" name="cazchm_test_order_confirm" value="1"> <?php esc_html_e( 'I confirm this account is disposable and used solely for testing.', 'codeatoz-checkout-health-monitor' ); ?></label></p>
						<button type="submit" class="button"><?php esc_html_e( 'Save staging tester', 'codeatoz-checkout-health-monitor' ); ?></button>
					</form>
					<p><a href="<?php echo esc_url( Checkout_Test::url() ); ?>"><?php esc_html_e( 'Staging checkout launch page', 'codeatoz-checkout-health-monitor' ); ?></a></p>
				</section>
			<?php endif; ?>
			<?php self::render_ledger( $outcomes, '' !== $token ); ?>
		</div>
		<?php
	}

	/**
	 * Render the feedback for the confirmed action.
	 *
	 * @return void
	 */
	private static function success_message() {
		if ( self::$tester_setting ) {
			esc_html_e( 'Staging tester settings saved.', 'codeatoz-checkout-health-monitor' );
		} elseif ( self::$refunding ) {
			esc_html_e( 'Simulated refund recorded. No funds were moved.', 'codeatoz-checkout-health-monitor' );
		} else {
			esc_html_e( 'Verified test order removed.', 'codeatoz-checkout-health-monitor' );
		}
	}

	/**
	 * List owned test records and offer confirmed cleanup.
	 *
	 * @param array $outcomes Outcome labels.
	 * @param bool  $editable Whether staging writes are available.
	 * @return void
	 */
	private static function render_ledger( $outcomes, $editable ) {
		$rows   = Order_Ledger::recent( self::$page );
		$states = array(
			'running'       => __( 'Started', 'codeatoz-checkout-health-monitor' ),
			'draft'         => __( 'Blocks draft', 'codeatoz-checkout-health-monitor' ),
			'awaiting_mock' => __( 'Mock payment pending', 'codeatoz-checkout-health-monitor' ),
			'recorded'      => __( 'Recorded', 'codeatoz-checkout-health-monitor' ),
			'deleting'      => __( 'Removing', 'codeatoz-checkout-health-monitor' ),
			'removed'       => __( 'Removed', 'codeatoz-checkout-health-monitor' ),
			'interrupted'   => __( 'Review required', 'codeatoz-checkout-health-monitor' ),
		);
		?>
		<section class="cazchm-card cazchm-table-region" aria-labelledby="cazchm-test-order-history" tabindex="<?php echo esc_attr( $rows ? '0' : '-1' ); ?>">
			<h2 id="cazchm-test-order-history"><?php esc_html_e( 'Test order history', 'codeatoz-checkout-health-monitor' ); ?></h2>
			<p><?php esc_html_e( 'Download this ledger page for audit or cleanup review. Private ownership proofs are never included.', 'codeatoz-checkout-health-monitor' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cazchm_export_test_orders">
				<input type="hidden" name="cazchm_page" value="<?php echo esc_attr( self::$page ); ?>">
				<?php wp_nonce_field( 'cazchm_export_test_orders', 'cazchm_export_nonce' ); ?>
				<button type="submit" name="cazchm_format" value="json" class="button"><?php esc_html_e( 'Download JSON', 'codeatoz-checkout-health-monitor' ); ?></button>
				<button type="submit" name="cazchm_format" value="csv" class="button"><?php esc_html_e( 'Download CSV', 'codeatoz-checkout-health-monitor' ); ?></button>
			</form>
			<?php if ( ! $rows ) : ?>
				<p><?php esc_html_e( 'There are no test orders on this page.', 'codeatoz-checkout-health-monitor' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead><tr>
						<th scope="col"><?php esc_html_e( 'Run', 'codeatoz-checkout-health-monitor' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Order ID', 'codeatoz-checkout-health-monitor' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Mock outcome', 'codeatoz-checkout-health-monitor' ); ?></th>
						<th scope="col"><?php esc_html_e( 'State', 'codeatoz-checkout-health-monitor' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Cleanup', 'codeatoz-checkout-health-monitor' ); ?></th>
					</tr></thead>
					<tbody>
						<?php foreach ( $rows as $record ) : ?>
							<tr>
								<th scope="row">
									<?php echo esc_html( get_date_from_gmt( $record['created_gmt'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ); ?>
									<br><code><?php echo esc_html( $record['run_id'] ); ?></code>
								</th>
								<td><?php echo esc_html( $record['order_id'] ?? '—' ); ?></td>
								<td><?php echo esc_html( $outcomes[ $record['outcome'] ] ?? '—' ); ?></td>
								<td><?php echo esc_html( $states[ $record['state'] ] ?? '—' ); ?></td>
								<td>
									<?php if ( $editable && in_array( $record['state'], array( 'recorded', 'awaiting_mock', 'draft', 'interrupted' ), true ) && ! empty( $record['order_id'] ) ) : ?>
										<form method="post" action="<?php echo esc_url( self::url( self::$page ) ); ?>">
											<input type="hidden" name="cazchm_test_order_nonce" value="<?php echo esc_attr( wp_create_nonce( 'cazchm_test_orders' ) ); ?>">
											<input type="hidden" name="cazchm_test_order_task" value="remove">
											<input type="hidden" name="cazchm_test_order_run" value="<?php echo esc_attr( $record['run_id'] ); ?>">
											<label><input type="checkbox" name="cazchm_test_order_confirm" value="1" required> <?php esc_html_e( 'Confirm permanent removal', 'codeatoz-checkout-health-monitor' ); ?></label>
											<button type="submit" class="button"><?php esc_html_e( 'Remove order', 'codeatoz-checkout-health-monitor' ); ?></button>
										</form>
										<?php self::render_refund( $record ); ?>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
			<?php if ( self::$page > 1 ) : ?>
				<a href="<?php echo esc_url( self::url( self::$page - 1 ) ); ?>"><?php esc_html_e( 'Previous page', 'codeatoz-checkout-health-monitor' ); ?></a>
			<?php endif; ?>
			<?php if ( 50 === count( $rows ) && self::$page < 10000 ) : ?>
				<a href="<?php echo esc_url( self::url( self::$page + 1 ) ); ?>"><?php esc_html_e( 'Next page', 'codeatoz-checkout-health-monitor' ); ?></a>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Display mock refund controls only for a completed native test checkout.
	 *
	 * @param array $record Ledger row.
	 * @return void
	 */
	private static function render_refund( $record ) {
		if ( 'recorded' !== $record['state'] || 'success' !== $record['outcome'] ) {
			return;
		}
		$order = wc_get_order( (int) $record['order_id'] );
		if ( ! $order || 'cazchm_mock' !== $order->get_payment_method( 'edit' ) || ! Test_Orders::owns( $record['run_id'], $order ) ) {
			return;
		}

		$refunded  = (int) $record['refunded_minor'];
		$remaining = (int) round( (float) $order->get_total( 'edit' ) * 100 ) - $refunded;
		?>
		<details>
			<summary><?php esc_html_e( 'Simulate a refund', 'codeatoz-checkout-health-monitor' ); ?></summary>
			<p>
				<?php
				printf(
					/* translators: %s: remaining mock refundable amount in the order currency. */
					esc_html__( 'Remaining simulated balance %s.', 'codeatoz-checkout-health-monitor' ),
					wp_kses_post( wc_price( max( 0, $remaining ) / 100, array( 'currency' => $order->get_currency( 'edit' ) ) ) )
				);
				?>
			</p>
			<?php if ( $remaining > 0 ) : ?>
				<form method="post" action="<?php echo esc_url( self::url( self::$page ) ); ?>">
					<input type="hidden" name="cazchm_test_order_nonce" value="<?php echo esc_attr( wp_create_nonce( 'cazchm_test_orders' ) ); ?>">
					<input type="hidden" name="cazchm_test_order_task" value="refund">
					<input type="hidden" name="cazchm_test_order_run" value="<?php echo esc_attr( $record['run_id'] ); ?>">
					<input type="hidden" name="cazchm_refunded" value="<?php echo esc_attr( $refunded ); ?>">
					<label><?php esc_html_e( 'Mock refund amount', 'codeatoz-checkout-health-monitor' ); ?>
						<input type="number" name="cazchm_mock_amount" min="0.01" max="<?php echo esc_attr( number_format( $remaining / 100, 2, '.', '' ) ); ?>" step="0.01" required>
					</label>
					<p><label><input type="checkbox" name="cazchm_test_order_confirm" value="1" required> <?php esc_html_e( 'Record this simulation without moving funds.', 'codeatoz-checkout-health-monitor' ); ?></label></p>
					<button type="submit" class="button"><?php esc_html_e( 'Record mock refund', 'codeatoz-checkout-health-monitor' ); ?></button>
				</form>
			<?php endif; ?>
		</details>
		<?php
	}

	/**
	 * Get the test order screen URL.
	 *
	 * @param int $page Display page.
	 * @return string
	 */
	private static function url( $page = 1 ) {
		return add_query_arg( 'cazchm_page', $page, admin_url( 'admin.php?page=' . self::PAGE ) );
	}

	/**
	 * Require both store and order management capabilities.
	 *
	 * @return void
	 */
	private static function require_access() {
		if ( ! Test_Orders::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to manage test orders.', 'codeatoz-checkout-health-monitor' ), '', array( 'response' => 403 ) );
		}
	}
}
