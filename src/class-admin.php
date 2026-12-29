<?php
/**
 * Checkout health administration.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the plugin's WooCommerce admin screen.
 */
final class Admin {
	/**
	 * Admin page slug.
	 */
	const PAGE = 'codeatoz-checkout-health-monitor';

	/**
	 * Diagnostics page slug.
	 */
	const DIAGNOSTICS_PAGE = 'codeatoz-checkout-health-monitor-diagnostics';

	/**
	 * Cart dry run page slug.
	 */
	const DRY_RUN_PAGE = 'codeatoz-checkout-health-monitor-dry-run';

	/**
	 * Diagnostic history page slug.
	 */
	const HISTORY_PAGE = 'codeatoz-checkout-health-monitor-history';

	/**
	 * Required capability for store diagnostics.
	 */
	const CAPABILITY = 'manage_woocommerce';

	/**
	 * Registered hook suffixes.
	 *
	 * @var string[]
	 */
	private static $screens = array();

	/**
	 * Diagnostic results for the current request.
	 *
	 * @var array
	 */
	private static $findings = array();

	/**
	 * Results of the explicitly requested public page probe.
	 *
	 * @var array|\WP_Error
	 */
	private static $probes = array();

	/**
	 * Whether the latest diagnostic report could be saved.
	 *
	 * @var bool
	 */
	private static $history_error = false;

	/**
	 * Cart calculation result for this request.
	 *
	 * @var array|\WP_Error|null
	 */
	private static $dry_run;

	/**
	 * Fixture mutation result for the current request.
	 *
	 * @var true|int|\WP_Error|null
	 */
	private static $fixture_result;

	/**
	 * Checkout Test Mode result for the current request.
	 *
	 * @var true|\WP_Error|null
	 */
	private static $test_mode_result;

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_menu', array( self::class, 'menu' ), 30 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_post_cazchm_export_history', array( self::class, 'export_history' ) );
		add_action( 'admin_init', array( self::class, 'privacy_content' ) );
	}

	/**
	 * Register the WooCommerce submenu.
	 *
	 * @return void
	 */
	public static function menu() {
		$hook = add_menu_page(
			__( 'Checkout Health', 'codeatoz-checkout-health-monitor' ),
			__( 'Checkout Health', 'codeatoz-checkout-health-monitor' ),
			self::CAPABILITY,
			self::PAGE,
			array( Health_Admin::class, 'render_health' ),
			'dashicons-heart',
			56
		);
		self::track_screen( $hook, array( Health_Admin::class, 'load_health' ) );
		add_submenu_page( self::PAGE, __( 'Health', 'codeatoz-checkout-health-monitor' ), __( 'Health', 'codeatoz-checkout-health-monitor' ), self::CAPABILITY, self::PAGE, array( Health_Admin::class, 'render_health' ) );
		self::register_screen( Health_Admin::ACTIVITY_PAGE, __( 'Activity', 'codeatoz-checkout-health-monitor' ), array( Health_Admin::class, 'render_activity' ) );
		self::register_screen( Health_Admin::SETTINGS_PAGE, __( 'Settings', 'codeatoz-checkout-health-monitor' ), array( Health_Admin::class, 'render_settings' ), array( Health_Admin::class, 'load_settings' ) );
		self::screen( self::DIAGNOSTICS_PAGE, __( 'Checkout diagnostics', 'codeatoz-checkout-health-monitor' ), 'render_diagnostics', 'run_diagnostics' );
		self::screen( self::DRY_RUN_PAGE, __( 'Cart dry run', 'codeatoz-checkout-health-monitor' ), 'render_dry_run', 'run_cart_calculation' );
		self::screen( self::HISTORY_PAGE, __( 'Checkout history', 'codeatoz-checkout-health-monitor' ), 'render_history' );
	}

	/**
	 * Register a screen under WooCommerce and attach its request handler.
	 *
	 * @param string $slug Page slug.
	 * @param string $title Translated menu and screen title.
	 * @param string $render Rendering method.
	 * @param string $load Optional request handler method.
	 * @return void
	 */
	private static function screen( $slug, $title, $render, $load = '' ) {
		self::register_screen( $slug, $title, array( self::class, $render ), $load ? array( self::class, $load ) : null );
	}

	/**
	 * Register an extension screen with the shared admin styles and capability.
	 *
	 * @since 0.6.0
	 * @param string        $slug Page slug.
	 * @param string        $title Translated menu and screen title.
	 * @param callable      $render Render callback.
	 * @param callable|null $load Optional request handler.
	 * @return void
	 */
	public static function register_screen( $slug, $title, $render, $load = null ) {
		$hook = add_submenu_page( self::PAGE, $title, $title, self::CAPABILITY, $slug, $render );
		self::track_screen( $hook, $load );
	}

	/**
	 * Track an admin screen and attach its request handler.
	 *
	 * @param string|false  $hook Hook suffix returned by WordPress.
	 * @param callable|null $load Optional request handler.
	 * @return void
	 */
	private static function track_screen( $hook, $load = null ) {
		if ( $hook ) {
			self::$screens[] = $hook;
			if ( $load ) {
				add_action( 'load-' . $hook, $load );
			}
		}
	}

	/**
	 * Load assets on the plugin's admin screen.
	 *
	 * @param string $hook Current screen hook suffix.
	 * @return void
	 */
	public static function assets( $hook ) {
		if ( ! in_array( $hook, self::$screens, true ) ) {
			return;
		}

		wp_enqueue_style(
			'cazchm-admin',
			plugins_url( '../assets/admin.css', __FILE__ ),
			array(),
			Plugin::VERSION
		);
	}

	/**
	 * Format an activity date in the store timezone.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	public static function local_scan_date( $timestamp ) {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	/**
	 * Run a diagnostic scan when submitted from the diagnostics page.
	 *
	 * @return void
	 */
	public static function run_diagnostics() {
		self::require_access();

		if ( isset( $_POST['cazchm_probe_nonce'] ) ) {
			check_admin_referer( 'cazchm_page_probe', 'cazchm_probe_nonce' );
			self::$probes = Page_Probe::run();
			return;
		}

		if ( ! isset( $_POST['cazchm_diagnostic_nonce'] ) ) {
			return;
		}

		check_admin_referer( 'cazchm_diagnostics', 'cazchm_diagnostic_nonce' );
		self::$findings      = Diagnostics::scan();
		self::$history_error = is_wp_error( History::record( self::$findings, 'admin' ) );
	}

	/**
	 * Render the diagnostic scan and its findings.
	 *
	 * @return void
	 */
	public static function render_diagnostics() {
		self::require_access();

		$statuses = self::status_labels();
		?>
		<div class="wrap cazchm">
			<header class="cazchm-header">
				<h1><?php esc_html_e( 'Checkout diagnostics', 'codeatoz-checkout-health-monitor' ); ?></h1>
				<p><?php esc_html_e( 'Check local WooCommerce settings and see where to investigate.', 'codeatoz-checkout-health-monitor' ); ?></p>
			</header>
			<section class="cazchm-help" aria-labelledby="cazchm-diagnostics-help">
				<h2 id="cazchm-diagnostics-help"><?php esc_html_e( 'How this works', 'codeatoz-checkout-health-monitor' ); ?></h2>
				<p><?php esc_html_e( 'Run a read-only scan of page assignments, checkout routes, and store settings. A scan creates no orders and cannot verify a browser checkout or payment provider.', 'codeatoz-checkout-health-monitor' ); ?></p>
				<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=advanced' ) ); ?>"><?php esc_html_e( 'Review WooCommerce page settings', 'codeatoz-checkout-health-monitor' ); ?></a></p>
			</section>
			<form action="<?php echo esc_url( self::page_url( self::DIAGNOSTICS_PAGE ) ); ?>" method="post">
				<?php wp_nonce_field( 'cazchm_diagnostics', 'cazchm_diagnostic_nonce' ); ?>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Run diagnostic scan', 'codeatoz-checkout-health-monitor' ); ?></button>
			</form>

			<?php if ( self::$history_error ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'The scan completed, but the results could not be saved.', 'codeatoz-checkout-health-monitor' ); ?></p></div>
			<?php endif; ?>
			<section class="cazchm-findings" aria-labelledby="cazchm-results">
				<h2 id="cazchm-results"><?php esc_html_e( 'Findings', 'codeatoz-checkout-health-monitor' ); ?></h2>
				<?php if ( empty( self::$findings ) ) : ?>
					<div class="cazchm-card"><p><?php esc_html_e( 'Run a scan to see findings for this store.', 'codeatoz-checkout-health-monitor' ); ?></p></div>
				<?php else : ?>
					<ul class="cazchm-finding-list">
					<?php foreach ( self::$findings as $finding ) : ?>
						<li class="cazchm-card">
							<div class="cazchm-finding-header">
								<h3><?php echo esc_html( $finding['label'] ); ?></h3>
								<span class="cazchm-status cazchm-status-<?php echo esc_attr( $finding['status'] ); ?>"><?php echo esc_html( $statuses[ $finding['status'] ] ); ?></span>
							</div>
							<p><?php echo esc_html( $finding['evidence'] ); ?></p>
							<p><?php echo esc_html( $finding['guidance'] ); ?></p>
						</li>
					<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</section>
			<?php self::render_page_probe(); ?>
		</div>
		<?php
	}

	/**
	 * Present the separate public page probe and its redacted observations.
	 *
	 * @return void
	 */
	private static function render_page_probe() {
		$pages = array(
			'cart'     => __( 'Cart page', 'codeatoz-checkout-health-monitor' ),
			'checkout' => __( 'Checkout page', 'codeatoz-checkout-health-monitor' ),
		);
		$hints = array(
			'cache-hit'    => __( 'The response included a cache hit signal.', 'codeatoz-checkout-health-monitor' ),
			'shared-cache' => __( 'The response permits shared caching. Verify that shopper cart and checkout pages bypass the cache.', 'codeatoz-checkout-health-monitor' ),
			'private'      => __( 'The response included a private or no-store directive.', 'codeatoz-checkout-health-monitor' ),
			'unknown'      => __( 'There were no recognized cache signals.', 'codeatoz-checkout-health-monitor' ),
		);
		$notes = array(
			'missing'     => __( 'The assigned page is missing, unpublished or password-protected.', 'codeatoz-checkout-health-monitor' ),
			'outside'     => __( 'The permalink did not match this store’s origin.', 'codeatoz-checkout-health-monitor' ),
			'query'       => __( 'The permalink contains additional query parameters.', 'codeatoz-checkout-health-monitor' ),
			'unavailable' => __( 'The server could not obtain an HTTP response. Check loopback access and hosting restrictions.', 'codeatoz-checkout-health-monitor' ),
		);
		?>
		<section class="cazchm-card" aria-labelledby="cazchm-probe-title">
			<h2 id="cazchm-probe-title"><?php esc_html_e( 'Public page probe', 'codeatoz-checkout-health-monitor' ); ?></h2>
			<p><?php esc_html_e( 'Send one signed-out HEAD request to each assigned page from this server. The probe shows the response status, time and cache hints. It follows no redirects, sends no shopper cookies, and saves no results. An empty cart can redirect even when checkout works.', 'codeatoz-checkout-health-monitor' ); ?></p>
			<form action="<?php echo esc_url( self::page_url( self::DIAGNOSTICS_PAGE ) ); ?>" method="post">
				<?php wp_nonce_field( 'cazchm_page_probe', 'cazchm_probe_nonce' ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Probe cart and checkout pages', 'codeatoz-checkout-health-monitor' ); ?></button>
			</form>
			<?php if ( is_wp_error( self::$probes ) ) : ?>
				<p class="notice notice-error"><?php echo esc_html( self::$probes->get_error_message() ); ?></p>
			<?php elseif ( self::$probes ) : ?>
				<dl class="cazchm-properties">
					<?php foreach ( self::$probes as $page => $probe ) : ?>
						<div><dt><?php echo esc_html( $pages[ $page ] ); ?></dt><dd>
							<?php if ( 'observed' === $probe['state'] ) : ?>
								<?php
								printf(
									/* translators: 1: HTTP status code, 2: request duration in milliseconds. */
									esc_html__( 'HTTP %1$d in %2$s ms.', 'codeatoz-checkout-health-monitor' ),
									absint( $probe['http_code'] ),
									esc_html( number_format_i18n( $probe['duration_ms'] ) )
								);
								?>
								<br><?php echo esc_html( $hints[ $probe['cache_hint'] ] ); ?>
							<?php else : ?>
								<?php echo esc_html( $notes[ $probe['state'] ] ); ?>
							<?php endif; ?>
						</dd></div>
					<?php endforeach; ?>
				</dl>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Render the most recent diagnostic records.
	 *
	 * @return void
	 */
	public static function render_history() {
		self::require_access();

		$labels  = self::status_labels();
		$sources = array(
			'admin'    => __( 'Admin', 'codeatoz-checkout-health-monitor' ),
			'cli'      => __( 'WP-CLI', 'codeatoz-checkout-health-monitor' ),
			'schedule' => __( 'Scheduled', 'codeatoz-checkout-health-monitor' ),
			'rest'     => __( 'REST API', 'codeatoz-checkout-health-monitor' ),
		);
		// These query parameters only filter retained reports or show a private report.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$source    = isset( $_GET['cazchm_source'] ) ? sanitize_key( wp_unslash( $_GET['cazchm_source'] ) ) : '';
		$status    = isset( $_GET['cazchm_status'] ) ? sanitize_key( wp_unslash( $_GET['cazchm_status'] ) ) : '';
		$requested = isset( $_GET['cazchm_report'] ) && is_string( $_GET['cazchm_report'] ) ? sanitize_text_field( wp_unslash( $_GET['cazchm_report'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$source = isset( $sources[ $source ] ) ? $source : '';
		$status = isset( $labels[ $status ] ) ? $status : '';
		$id     = ctype_digit( $requested ) ? (int) $requested : 0;
		$detail = $id ? History::report( $id ) : null;

		$recent      = History::recent( $source || $status ? History::LIMIT : 25 );
		$reports     = array_slice(
			array_filter(
				$recent,
				static function ( $report ) use ( $source, $status ) {
					return ( ! $source || $source === $report['source'] ) && ( ! $status || $report['counts'][ $status ] > 0 );
				}
			),
			0,
			25
		);
		$filters     = array(
			'cazchm_source' => $source,
			'cazchm_status' => $status,
		);
		$history_url = add_query_arg( array_filter( $filters ), self::page_url( self::HISTORY_PAGE ) );
		?>
		<div class="wrap cazchm">
			<header class="cazchm-header">
				<h1><?php esc_html_e( 'Checkout history', 'codeatoz-checkout-health-monitor' ); ?></h1>
				<p><?php esc_html_e( 'Review up to 25 matching diagnostic runs.', 'codeatoz-checkout-health-monitor' ); ?></p>
			</header>
			<section class="cazchm-help" aria-labelledby="cazchm-history-help">
				<h2 id="cazchm-history-help"><?php esc_html_e( 'How this works', 'codeatoz-checkout-health-monitor' ); ?></h2>
				<p><?php esc_html_e( 'Each saved run records its time, source, and the status of each check. The export includes up to 200 runs within the configured retention window. It omits customer data and raw responses.', 'codeatoz-checkout-health-monitor' ); ?></p>
				<p><a href="<?php echo esc_url( self::page_url( self::DIAGNOSTICS_PAGE ) ); ?>"><?php esc_html_e( 'Run checkout diagnostics', 'codeatoz-checkout-health-monitor' ); ?></a></p>
			</section>
			<?php if ( $detail ) : ?>
				<section class="cazchm-card" aria-labelledby="cazchm-run-detail">
					<h2 id="cazchm-run-detail"><?php esc_html_e( 'Diagnostic run details', 'codeatoz-checkout-health-monitor' ); ?></h2>
					<p><?php echo esc_html( self::local_scan_date( strtotime( $detail['date_utc'] ) ) ); ?> · <?php echo esc_html( $sources[ $detail['source'] ] ); ?></p>
					<p><?php esc_html_e( 'Unknown and skipped checks leave gaps in coverage. Rerun diagnostics to see current evidence and suggested fixes.', 'codeatoz-checkout-health-monitor' ); ?></p>
					<dl class="cazchm-properties">
						<?php foreach ( $detail['checks'] as $key => $result ) : ?>
							<div><dt><code><?php echo esc_html( $key ); ?></code></dt><dd><?php echo esc_html( $labels[ $result ] ); ?></dd></div>
						<?php endforeach; ?>
					</dl>
				</section>
			<?php elseif ( $id ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'That diagnostic report is unavailable or outside the retention window.', 'codeatoz-checkout-health-monitor' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $recent ) : ?>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="cazchm-actions">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::HISTORY_PAGE ); ?>">
					<label for="cazchm-history-source"><?php esc_html_e( 'Source', 'codeatoz-checkout-health-monitor' ); ?></label>
					<select name="cazchm_source" id="cazchm-history-source">
						<option value=""><?php esc_html_e( 'Any source', 'codeatoz-checkout-health-monitor' ); ?></option>
						<?php foreach ( $sources as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $source, $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<label for="cazchm-history-status"><?php esc_html_e( 'Contains result', 'codeatoz-checkout-health-monitor' ); ?></label>
					<select name="cazchm_status" id="cazchm-history-status">
						<option value=""><?php esc_html_e( 'Any result', 'codeatoz-checkout-health-monitor' ); ?></option>
						<?php foreach ( $labels as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $status, $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="submit" class="button"><?php esc_html_e( 'Apply filters', 'codeatoz-checkout-health-monitor' ); ?></button>
				</form>
				<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
					<input type="hidden" name="action" value="cazchm_export_history">
					<?php wp_nonce_field( 'cazchm_export_history' ); ?>
					<button type="submit" class="button" name="cazchm_format" value="json"><?php esc_html_e( 'Download JSON', 'codeatoz-checkout-health-monitor' ); ?></button>
					<button type="submit" class="button" name="cazchm_format" value="csv"><?php esc_html_e( 'Download CSV', 'codeatoz-checkout-health-monitor' ); ?></button>
				</form>
			<?php endif; ?>
			<?php if ( ! $reports ) : ?>
				<div class="cazchm-card"><p><?php echo esc_html( $recent ? __( 'No recent diagnostic runs match these filters.', 'codeatoz-checkout-health-monitor' ) : __( 'No recent diagnostic runs. Run a scan to start collecting results.', 'codeatoz-checkout-health-monitor' ) ); ?></p></div>
			<?php else : ?>
				<div class="cazchm-card cazchm-table-region" role="region" aria-label="<?php esc_attr_e( 'Recent diagnostic runs', 'codeatoz-checkout-health-monitor' ); ?>" tabindex="0">
					<table class="widefat striped">
						<thead><tr>
							<th scope="col"><?php esc_html_e( 'Run time', 'codeatoz-checkout-health-monitor' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Source', 'codeatoz-checkout-health-monitor' ); ?></th>
							<?php foreach ( $labels as $label ) : ?>
								<th scope="col"><?php echo esc_html( $label ); ?></th>
							<?php endforeach; ?>
						</tr></thead>
						<tbody>
							<?php foreach ( $reports as $report ) : ?>
								<tr>
									<th scope="row"><a href="<?php echo esc_url( add_query_arg( 'cazchm_report', $report['id'], $history_url ) ); ?>"><?php echo esc_html( self::local_scan_date( strtotime( $report['date_utc'] ) ) ); ?></a></th>
									<td><?php echo esc_html( $sources[ $report['source'] ] ); ?></td>
									<?php foreach ( $report['counts'] as $count ) : ?>
										<td><?php echo esc_html( number_format_i18n( $count ) ); ?></td>
									<?php endforeach; ?>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Download bounded diagnostic history for a store manager.
	 *
	 * @return void
	 */
	public static function export_history() {
		self::require_access();
		check_admin_referer( 'cazchm_export_history' );

		nocache_headers();
		$format = isset( $_POST['cazchm_format'] ) ? sanitize_key( wp_unslash( $_POST['cazchm_format'] ) ) : 'json';
		if ( 'support' === $format ) {
			header( 'Content-Disposition: attachment; filename="checkout-health-support.json"' );
			wp_send_json( Data_Admin::support_bundle(), 200, JSON_PRETTY_PRINT );
		}
		$reports = History::recent( History::LIMIT );
		if ( 'csv' === $format ) {
			header( 'Content-Type: text/csv; charset=UTF-8' );
			header( 'Content-Disposition: attachment; filename="checkout-health-history.csv"' );
			echo "id,recorded_utc,source,passed,failed,warnings,unknown,skipped\n";
			foreach ( $reports as $report ) {
				printf(
					"%d,%s,%s,%d,%d,%d,%d,%d\n",
					absint( $report['id'] ),
					esc_html( gmdate( 'c', strtotime( $report['date_utc'] ) ) ),
					esc_html( $report['source'] ),
					absint( $report['counts']['pass'] ),
					absint( $report['counts']['fail'] ),
					absint( $report['counts']['warn'] ),
					absint( $report['counts']['unknown'] ),
					absint( $report['counts']['skipped'] )
				);
			}
			exit;
		}
		header( 'Content-Disposition: attachment; filename="checkout-health-history.json"' );
		wp_send_json( $reports, 200, JSON_PRETTY_PRINT );
	}

	/**
	 * Describe local diagnostic storage in the WordPress privacy guide.
	 *
	 * @return void
	 */
	public static function privacy_content() {
		wp_add_privacy_policy_content(
			__( 'CodeAtoZ Checkout Health Monitor', 'codeatoz-checkout-health-monitor' ),
			'<p>' . esc_html__( 'Checkout Health Monitor counts recent orders and compares their times to notice when orders stop or payments fail. It reads billing emails or IP addresses of failed orders in memory only, to tell one shopper retrying from several shoppers, and does not save them. It stores check results, times, order counts, and the names of changed plugins and settings on this site. It sends nothing to outside services. If enabled, alert emails without customer data go to the address chosen in its settings.', 'codeatoz-checkout-health-monitor' ) . '</p>'
		);
	}

	/**
	 * Labels in the same order as the history status counts.
	 *
	 * @return array
	 */
	private static function status_labels() {
		return array(
			'pass'    => __( 'Passed', 'codeatoz-checkout-health-monitor' ),
			'fail'    => __( 'Failed', 'codeatoz-checkout-health-monitor' ),
			'warn'    => __( 'Warning', 'codeatoz-checkout-health-monitor' ),
			'unknown' => __( 'Unknown', 'codeatoz-checkout-health-monitor' ),
			'skipped' => __( 'Skipped', 'codeatoz-checkout-health-monitor' ),
		);
	}

	/**
	 * Handle the confirmed cart calculation.
	 *
	 * @return void
	 */
	public static function run_cart_calculation() {
		self::require_access();
		if ( isset( $_POST['cazchm_test_mode_nonce'] ) ) {
			check_admin_referer( 'cazchm_test_mode', 'cazchm_test_mode_nonce' );
			$enable                 = isset( $_POST['cazchm_test_mode_enable'] );
			self::$test_mode_result = Dry_Run::configure_test_mode( $enable, isset( $_POST['cazchm_test_mode_confirm'] ) );
			if ( true === self::$test_mode_result ) {
				if ( $enable ) {
					self::$fixture_result = Fixture::create( true );
				} else {
					delete_option( Checkout_Test::TESTER );
				}
			}
			return;
		}

		if ( isset( $_POST['cazchm_fixture_nonce'] ) ) {
			check_admin_referer( 'cazchm_fixture', 'cazchm_fixture_nonce' );
			$task      = isset( $_POST['cazchm_fixture_task'] ) ? sanitize_key( wp_unslash( $_POST['cazchm_fixture_task'] ) ) : '';
			$confirmed = isset( $_POST['cazchm_fixture_confirm'] );
			if ( 'create' === $task ) {
				self::$fixture_result = Fixture::create( $confirmed );
			} elseif ( 'remove' === $task ) {
				$id                   = isset( $_POST['cazchm_fixture_id'] ) && is_string( $_POST['cazchm_fixture_id'] ) ? absint( wp_unslash( $_POST['cazchm_fixture_id'] ) ) : 0;
				self::$fixture_result = Fixture::remove( $id, $confirmed );
			}
			return;
		}

		if ( ! isset( $_POST['cazchm_cart_nonce'] ) ) {
			return;
		}

		check_admin_referer( 'cazchm_cart', 'cazchm_cart_nonce' );
		self::$dry_run = Dry_Run::run( isset( $_POST['cazchm_cart_confirm'] ) );
	}

	/**
	 * Render the isolated cart dry run and its result.
	 *
	 * @return void
	 */
	public static function render_dry_run() {
		self::require_access();
		?>
		<div class="wrap cazchm">
			<header class="cazchm-header">
				<h1><?php esc_html_e( 'Cart dry run', 'codeatoz-checkout-health-monitor' ); ?></h1>
				<p><?php esc_html_e( 'Verify that WooCommerce recalculates totals when a test quantity changes.', 'codeatoz-checkout-health-monitor' ); ?></p>
			</header>
			<section class="cazchm-help" aria-labelledby="cazchm-cart-help">
				<h2 id="cazchm-cart-help"><?php esc_html_e( 'How this works', 'codeatoz-checkout-health-monitor' ); ?></h2>
				<p><?php esc_html_e( 'The calculation uses a virtual product and customer held in memory. It leaves shopper carts and orders untouched and excludes shipping, tax, coupons and payment providers.', 'codeatoz-checkout-health-monitor' ); ?></p>
				<p><a href="<?php echo esc_url( self::page_url( self::DIAGNOSTICS_PAGE ) ); ?>"><?php esc_html_e( 'Open read-only diagnostics', 'codeatoz-checkout-health-monitor' ); ?></a></p>
			</section>
			<section class="cazchm-card" aria-labelledby="cazchm-cart-controls">
				<h2 id="cazchm-cart-controls"><?php esc_html_e( 'Safe cart test', 'codeatoz-checkout-health-monitor' ); ?></h2>
				<p><?php esc_html_e( 'Available immediately on this store. It calculates one and two units entirely in memory, creates no product or order, calls no payment provider, and leaves shopper carts untouched.', 'codeatoz-checkout-health-monitor' ); ?></p>
				<form action="<?php echo esc_url( self::page_url( self::DRY_RUN_PAGE ) ); ?>" method="post">
					<?php wp_nonce_field( 'cazchm_cart', 'cazchm_cart_nonce' ); ?>
					<p><label><input type="checkbox" name="cazchm_cart_confirm" value="1" required> <?php esc_html_e( 'Run the isolated in-memory calculation now.', 'codeatoz-checkout-health-monitor' ); ?></label></p>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Run safe cart test', 'codeatoz-checkout-health-monitor' ); ?></button>
				</form>
			</section>
			<?php if ( is_wp_error( self::$dry_run ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( self::$dry_run->get_error_message() ); ?></p></div>
			<?php elseif ( is_array( self::$dry_run ) ) : ?>
				<section class="cazchm-card" aria-labelledby="cazchm-cart-result">
					<h2 id="cazchm-cart-result"><?php echo self::$dry_run['passed'] ? esc_html__( 'Fixture totals passed', 'codeatoz-checkout-health-monitor' ) : esc_html__( 'Fixture totals differed from expectations', 'codeatoz-checkout-health-monitor' ); ?></h2>
					<dl class="cazchm-properties">
						<div><dt><?php esc_html_e( 'One unit', 'codeatoz-checkout-health-monitor' ); ?></dt><dd><?php echo wp_kses_post( wc_price( self::$dry_run['initial'], array( 'currency' => self::$dry_run['currency'] ) ) ); ?></dd></div>
						<div><dt><?php esc_html_e( 'Two units', 'codeatoz-checkout-health-monitor' ); ?></dt><dd><?php echo wp_kses_post( wc_price( self::$dry_run['updated'], array( 'currency' => self::$dry_run['currency'] ) ) ); ?></dd></div>
					</dl>
				</section>
			<?php endif; ?>
			<?php self::render_test_mode(); ?>
			<?php self::render_fixture(); ?>
		</div>
		<?php
	}

	/**
	 * Show fixture ownership and staging-only management actions.
	 *
	 * @return void
	 */
	private static function render_fixture() {
		$fixture = Fixture::owned();
		?>
		<section class="cazchm-card" aria-labelledby="cazchm-fixture">
			<h2 id="cazchm-fixture"><?php esc_html_e( 'Private test product', 'codeatoz-checkout-health-monitor' ); ?></h2>
			<p><?php esc_html_e( 'Checkout Test Mode prepares one private, hidden virtual product with stock management disabled. It is used only in signed mock checkout sessions. The safe cart test works without it.', 'codeatoz-checkout-health-monitor' ); ?></p>
			<?php if ( is_wp_error( self::$fixture_result ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( self::$fixture_result->get_error_message() ); ?></p></div>
			<?php elseif ( true === self::$fixture_result ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Owned fixture removed.', 'codeatoz-checkout-health-monitor' ); ?></p></div>
			<?php elseif ( is_int( self::$fixture_result ) ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Owned fixture is ready.', 'codeatoz-checkout-health-monitor' ); ?></p></div>
			<?php endif; ?>
			<?php if ( is_wp_error( $fixture ) ) : ?>
				<p><?php echo esc_html( $fixture->get_error_message() ); ?></p>
			<?php elseif ( current_user_can( 'edit_products' ) && ( $fixture || Dry_Run::test_mode_enabled() ) ) : ?>
				<form action="<?php echo esc_url( self::page_url( self::DRY_RUN_PAGE ) ); ?>" method="post">
					<?php wp_nonce_field( 'cazchm_fixture', 'cazchm_fixture_nonce' ); ?>
					<?php if ( $fixture ) : ?>
						<input type="hidden" name="cazchm_fixture_id" value="<?php echo esc_attr( $fixture->get_id() ); ?>">
						<p><label><input type="checkbox" name="cazchm_fixture_confirm" value="1" required> <?php esc_html_e( 'Permanently remove this verified plugin-owned test product.', 'codeatoz-checkout-health-monitor' ); ?></label></p>
						<button type="submit" name="cazchm_fixture_task" value="remove" class="button"><?php esc_html_e( 'Remove owned fixture', 'codeatoz-checkout-health-monitor' ); ?></button>
					<?php else : ?>
						<p><label><input type="checkbox" name="cazchm_fixture_confirm" value="1" required> <?php esc_html_e( 'Create the private plugin-owned test product.', 'codeatoz-checkout-health-monitor' ); ?></label></p>
						<button type="submit" name="cazchm_fixture_task" value="create" class="button"><?php esc_html_e( 'Create test fixture', 'codeatoz-checkout-health-monitor' ); ?></button>
					<?php endif; ?>
				</form>
			<?php else : ?>
				<?php if ( ! current_user_can( 'edit_products' ) ) : ?>
					<p><?php esc_html_e( 'Your account cannot edit WooCommerce products. Ask an administrator to grant product editing permission.', 'codeatoz-checkout-health-monitor' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'Enable Checkout Test Mode above to create the private fixture. Existing verified fixtures can still be removed after Test Mode is disabled.', 'codeatoz-checkout-health-monitor' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Explain and control the explicit write-test mode.
	 *
	 * @return void
	 */
	private static function render_test_mode() {
		$enabled = Dry_Run::test_mode_enabled();
		?>
		<section class="cazchm-card" aria-labelledby="cazchm-test-mode">
			<h2 id="cazchm-test-mode"><?php esc_html_e( 'Checkout Test Mode', 'codeatoz-checkout-health-monitor' ); ?></h2>
			<p><span class="cazchm-status cazchm-status-<?php echo esc_attr( $enabled ? 'pass' : 'unknown' ); ?>"><?php echo $enabled ? esc_html__( 'Enabled', 'codeatoz-checkout-health-monitor' ) : esc_html__( 'Off', 'codeatoz-checkout-health-monitor' ); ?></span></p>
			<p><?php esc_html_e( 'When enabled, the plugin creates one hidden virtual product and permits only signed test sessions to use its mock gateway. It never submits a real payment and verifies ownership before cleanup.', 'codeatoz-checkout-health-monitor' ); ?></p>
			<p><?php esc_html_e( 'WooCommerce and third-party extensions can still observe order events. Test Mode suppresses WooCommerce core stock, payment and transactional-email behavior for owned test orders, but cannot guarantee suppression in every external integration.', 'codeatoz-checkout-health-monitor' ); ?></p>
			<?php if ( is_wp_error( self::$test_mode_result ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( self::$test_mode_result->get_error_message() ); ?></p></div>
			<?php elseif ( true === self::$test_mode_result ) : ?>
				<div class="notice notice-success"><p><?php echo $enabled ? esc_html__( 'Checkout Test Mode enabled and fixture preparation attempted.', 'codeatoz-checkout-health-monitor' ) : esc_html__( 'Checkout Test Mode disabled. Verified cleanup remains available.', 'codeatoz-checkout-health-monitor' ); ?></p></div>
			<?php endif; ?>
			<details>
				<summary><?php esc_html_e( 'Review detected integration risks', 'codeatoz-checkout-health-monitor' ); ?></summary>
				<ul>
					<?php foreach ( Dry_Run::risks() as $risk ) : ?>
						<li><strong><?php echo esc_html( $risk['label'] ); ?>:</strong> <?php echo esc_html( $risk['detail'] ); ?> <?php echo $risk['risk'] ? esc_html( $risk['guidance'] ) : ''; ?></li>
					<?php endforeach; ?>
				</ul>
			</details>
			<?php if ( current_user_can( 'manage_options' ) && ! is_multisite() ) : ?>
				<form action="<?php echo esc_url( self::page_url( self::DRY_RUN_PAGE ) ); ?>" method="post">
					<?php wp_nonce_field( 'cazchm_test_mode', 'cazchm_test_mode_nonce' ); ?>
					<?php if ( $enabled ) : ?>
						<button type="submit" class="button"><?php esc_html_e( 'Disable Checkout Test Mode', 'codeatoz-checkout-health-monitor' ); ?></button>
					<?php else : ?>
						<input type="hidden" name="cazchm_test_mode_enable" value="1">
						<p><label><input type="checkbox" name="cazchm_test_mode_confirm" value="1" required> <?php esc_html_e( 'I understand that third-party integrations may observe test-order events and want to prepare the private fixture.', 'codeatoz-checkout-health-monitor' ); ?></label></p>
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Enable Test Mode and prepare fixture', 'codeatoz-checkout-health-monitor' ); ?></button>
					<?php endif; ?>
				</form>
			<?php elseif ( is_multisite() ) : ?>
				<p><?php esc_html_e( 'Order-writing Test Mode is unavailable on multisite. The safe cart test remains available.', 'codeatoz-checkout-health-monitor' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'A site administrator must enable Checkout Test Mode.', 'codeatoz-checkout-health-monitor' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Get a plugin admin URL.
	 *
	 * @param string $page Screen slug.
	 * @return string
	 */
	public static function page_url( $page ) {
		return add_query_arg( 'page', $page, admin_url( 'admin.php' ) );
	}

	/**
	 * Require the store management capability.
	 *
	 * @return void
	 */
	public static function require_access() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view checkout health.', 'codeatoz-checkout-health-monitor' ), '', array( 'response' => 403 ) );
		}
	}
}
