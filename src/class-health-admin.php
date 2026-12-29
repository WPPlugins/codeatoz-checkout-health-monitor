<?php
/**
 * Health, activity and settings screens.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The three everyday screens. Detailed tools stay available from Settings.
 */
final class Health_Admin {
	/**
	 * Screen slugs.
	 */
	const ACTIVITY_PAGE = 'codeatoz-checkout-health-monitor-activity';
	const SETTINGS_PAGE = 'codeatoz-checkout-health-monitor-settings';

	/**
	 * Settings result for this request.
	 *
	 * @var true|\WP_Error|null
	 */
	private static $result;

	/**
	 * Message shown after a successful settings request.
	 *
	 * @var string
	 */
	private static $message = '';

	/**
	 * Keep detailed tools out of the menu and add a link on the Plugins screen.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_head', array( self::class, 'tidy_menu' ) );
		add_filter( 'submenu_file', array( self::class, 'highlight' ) );
		add_filter( 'plugin_action_links_codeatoz-checkout-health-monitor/codeatoz-checkout-health-monitor.php', array( self::class, 'plugin_link' ) );
	}

	/**
	 * Detailed tools with their descriptions.
	 *
	 * @return array<string, array>
	 */
	private static function tools() {
		return array(
			Admin::DIAGNOSTICS_PAGE => array( __( 'Settings scan', 'codeatoz-checkout-health-monitor' ), __( 'A detailed technical check of your WooCommerce settings and pages.', 'codeatoz-checkout-health-monitor' ) ),
			Admin::HISTORY_PAGE     => array( __( 'Scan history', 'codeatoz-checkout-health-monitor' ), __( 'Earlier settings scans, with JSON and CSV downloads.', 'codeatoz-checkout-health-monitor' ) ),
			Admin::DRY_RUN_PAGE     => array( __( 'Cart calculation and Test Mode', 'codeatoz-checkout-health-monitor' ), __( 'Check cart totals, or turn on Test Mode for mock orders.', 'codeatoz-checkout-health-monitor' ) ),
			Test_Order_Admin::PAGE  => array( __( 'Test orders', 'codeatoz-checkout-health-monitor' ), __( 'Create and remove mock orders. Best used on a staging site.', 'codeatoz-checkout-health-monitor' ) ),
		);
	}

	/**
	 * Remove detailed tools from the menu after WordPress has checked access to them.
	 *
	 * @return void
	 */
	public static function tidy_menu() {
		foreach ( array_keys( self::tools() ) as $page ) {
			remove_submenu_page( Admin::PAGE, $page );
		}
	}

	/**
	 * Highlight Settings while a detailed tool is open.
	 *
	 * @param string|null $file Current submenu file.
	 * @return string|null
	 */
	public static function highlight( $file ) {
		global $plugin_page;
		return is_string( $plugin_page ) && isset( self::tools()[ $plugin_page ] ) ? self::SETTINGS_PAGE : $file;
	}

	/**
	 * Add a link to the health screen on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public static function plugin_link( $links ) {
		array_unshift( $links, '<a href="' . esc_url( Admin::page_url( Admin::PAGE ) ) . '">' . esc_html__( 'Store health', 'codeatoz-checkout-health-monitor' ) . '</a>' );
		return $links;
	}

	/**
	 * Start monitoring or check now, then return to the health screen.
	 *
	 * @return void
	 */
	public static function load_health() {
		Admin::require_access();
		if ( ! isset( $_POST['cazchm_health_nonce'] ) ) {
			return;
		}
		check_admin_referer( 'cazchm_health', 'cazchm_health_nonce' );

		$notice = 'checked';
		if ( isset( $_POST['cazchm_start'] ) ) {
			$notice = is_wp_error( Schedule::configure( 'hourly' ) ) ? 'error' : 'started';
			if ( 'started' === $notice && current_user_can( 'manage_options' ) && is_wp_error( Alerts::configure( true ) ) ) {
				$notice = 'no-email';
			}
		}
		Monitor::run( 'admin' );
		wp_safe_redirect( add_query_arg( 'cazchm_notice', $notice, Admin::page_url( Admin::PAGE ) ) );
		exit;
	}

	/**
	 * Show one clear answer, then problems, then everything else.
	 *
	 * @return void
	 */
	public static function render_health() {
		Admin::require_access();

		$latest                      = Monitor::latest();
		$checks                      = $latest['checks'] ?? array();
		$active                      = 'off' !== Schedule::frequency();
		$verdict                     = $checks ? Monitor::verdict( $checks ) : 'new';
		$complete                    = 'pass' === ( $checks['cart']['status'] ?? '' ) && 'pass' === ( $checks['payments']['status'] ?? '' );
		$verdicts                    = array(
			'new'       => array( 'dashicons-heart', __( 'Know when your store stops taking orders', 'codeatoz-checkout-health-monitor' ), __( 'One click checks your store now and keeps watching it. Nothing is sent outside your site.', 'codeatoz-checkout-health-monitor' ) ),
			'healthy'   => array( 'dashicons-yes-alt', __( 'Healthy', 'codeatoz-checkout-health-monitor' ), $complete ? __( 'No problems found. Shoppers should be able to order.', 'codeatoz-checkout-health-monitor' ) : __( 'No problems found, but some checks could not run. See the list below.', 'codeatoz-checkout-health-monitor' ) ),
			'attention' => array( 'dashicons-warning', __( 'Needs attention', 'codeatoz-checkout-health-monitor' ), __( 'Your store may be working, but something should be looked at.', 'codeatoz-checkout-health-monitor' ) ),
			'problem'   => array( 'dashicons-dismiss', __( 'Problem', 'codeatoz-checkout-health-monitor' ), __( 'Something may be stopping shoppers from ordering.', 'codeatoz-checkout-health-monitor' ) ),
		);
		list( $icon, $title, $text ) = $verdicts[ $verdict ];

		$issues = array();
		foreach ( array( 'fail', 'warn' ) as $status ) {
			$issues += array_filter( $checks, static fn ( $check ) => $status === $check['status'] );
		}
		$others = array_diff_key( $checks, $issues );
		?>
		<div class="wrap cazchm">
			<h1 class="cazchm-title"><?php esc_html_e( 'Checkout Health', 'codeatoz-checkout-health-monitor' ); ?></h1>
			<?php self::health_notice(); ?>
			<section class="cazchm-hero cazchm-hero-<?php echo esc_attr( $verdict ); ?>" aria-labelledby="cazchm-verdict">
				<span class="dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
				<div class="cazchm-hero-text">
					<h2 id="cazchm-verdict"><?php echo esc_html( $title ); ?></h2>
					<p><?php echo esc_html( $text ); ?></p>
					<?php if ( $latest ) : ?>
						<p class="cazchm-small">
							<?php
							/* translators: %s: length of time, such as "5 minutes". */
							echo esc_html( sprintf( __( 'Checked %s ago.', 'codeatoz-checkout-health-monitor' ), human_time_diff( $latest['time'] ) ) . ' ' . self::monitoring_summary() );
							?>
						</p>
					<?php endif; ?>
				</div>
				<form method="post" action="<?php echo esc_url( Admin::page_url( Admin::PAGE ) ); ?>">
					<?php wp_nonce_field( 'cazchm_health', 'cazchm_health_nonce' ); ?>
					<?php if ( ! $active ) : ?>
						<button type="submit" name="cazchm_start" value="1" class="button button-primary button-hero"><?php esc_html_e( 'Start monitoring', 'codeatoz-checkout-health-monitor' ); ?></button>
					<?php endif; ?>
					<?php if ( $active || $latest ) : ?>
						<button type="submit" class="button"><?php esc_html_e( 'Check now', 'codeatoz-checkout-health-monitor' ); ?></button>
					<?php endif; ?>
				</form>
			</section>

			<?php if ( ! $active ) : ?>
				<section class="cazchm-card" aria-labelledby="cazchm-start-title">
					<h2 id="cazchm-start-title"><?php esc_html_e( 'What “Start monitoring” does', 'codeatoz-checkout-health-monitor' ); ?></h2>
					<ul class="cazchm-bullets">
						<li><?php esc_html_e( 'Checks every hour that shoppers can open your cart and checkout, add a product, and see payment and delivery options.', 'codeatoz-checkout-health-monitor' ); ?></li>
						<li><?php esc_html_e( 'Watches for orders that stop and payments that start failing.', 'codeatoz-checkout-health-monitor' ); ?></li>
						<li>
							<?php
							if ( current_user_can( 'manage_options' ) && Alerts::recipient() ) {
								/* translators: %s: email address. */
								echo esc_html( sprintf( __( 'Emails %s when something breaks, and again when it is fixed.', 'codeatoz-checkout-health-monitor' ), Alerts::recipient() ) );
							} else {
								esc_html_e( 'Email alerts can be turned on by a site administrator in Settings.', 'codeatoz-checkout-health-monitor' );
							}
							?>
						</li>
						<li><?php esc_html_e( 'Never places an order and never charges anyone.', 'codeatoz-checkout-health-monitor' ); ?></li>
					</ul>
				</section>
			<?php endif; ?>

			<?php
			foreach ( $issues as $key => $check ) {
				self::issue( $key, $check );
			}
			?>

			<?php if ( $others ) : ?>
				<section class="cazchm-card" aria-labelledby="cazchm-checks-title">
					<h2 id="cazchm-checks-title"><?php echo esc_html( $issues ? __( 'Other checks', 'codeatoz-checkout-health-monitor' ) : __( 'What was checked', 'codeatoz-checkout-health-monitor' ) ); ?></h2>
					<ul class="cazchm-checks">
						<?php foreach ( $others as $key => $check ) : ?>
							<li>
								<span class="dashicons <?php echo esc_attr( 'pass' === $check['status'] ? 'dashicons-yes-alt cazchm-ok' : 'dashicons-minus cazchm-idle' ); ?>" aria-hidden="true"></span>
								<div>
									<strong><?php echo esc_html( Monitor::labels()[ $key ] ); ?></strong>
									<span class="screen-reader-text"><?php echo esc_html( 'pass' === $check['status'] ? __( 'Passed.', 'codeatoz-checkout-health-monitor' ) : __( 'Not checked.', 'codeatoz-checkout-health-monitor' ) ); ?></span>
									<p><?php echo esc_html( $check['evidence'] ); ?></p>
								</div>
							</li>
						<?php endforeach; ?>
					</ul>
					<p class="cazchm-small"><?php esc_html_e( 'These checks stop before payment, so they cannot prove that a real card payment works. Place a real test order after big changes.', 'codeatoz-checkout-health-monitor' ); ?></p>
				</section>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Show one problem with what to do and what changed before it.
	 *
	 * @param string $key Check key.
	 * @param array  $check Check result.
	 * @return void
	 */
	private static function issue( $key, $check ) {
		$failed  = 'fail' === $check['status'];
		$changes = $failed ? Monitor::changes_before( $key, $check ) : array();
		?>
		<section class="cazchm-card cazchm-issue cazchm-issue-<?php echo esc_attr( $check['status'] ); ?>" aria-labelledby="cazchm-issue-<?php echo esc_attr( $key ); ?>">
			<h2 id="cazchm-issue-<?php echo esc_attr( $key ); ?>">
				<?php echo esc_html( Monitor::labels()[ $key ] ); ?>
				<span class="cazchm-status cazchm-status-<?php echo esc_attr( $check['status'] ); ?>"><?php echo esc_html( $failed ? __( 'Problem', 'codeatoz-checkout-health-monitor' ) : __( 'Needs attention', 'codeatoz-checkout-health-monitor' ) ); ?></span>
			</h2>
			<p class="cazchm-evidence"><?php echo esc_html( $check['evidence'] ); ?></p>
			<?php if ( $check['fix'] ) : ?>
				<p><strong><?php esc_html_e( 'What to do:', 'codeatoz-checkout-health-monitor' ); ?></strong> <?php echo esc_html( $check['fix'] ); ?></p>
			<?php endif; ?>
			<?php if ( $check['url'] ) : ?>
				<p><a class="button button-primary" href="<?php echo esc_url( $check['url'] ); ?>"><?php esc_html_e( 'Open the right page', 'codeatoz-checkout-health-monitor' ); ?></a></p>
			<?php endif; ?>
			<?php if ( $failed ) : ?>
				<div class="cazchm-changes">
					<h3><?php esc_html_e( 'What changed shortly before', 'codeatoz-checkout-health-monitor' ); ?></h3>
					<?php if ( $changes ) : ?>
						<ul class="cazchm-bullets">
							<?php foreach ( $changes as $change ) : ?>
								<li><?php echo esc_html( $change ); ?></li>
							<?php endforeach; ?>
						</ul>
						<p class="cazchm-small"><?php esc_html_e( 'These may or may not be related.', 'codeatoz-checkout-health-monitor' ); ?></p>
					<?php else : ?>
						<p><?php esc_html_e( 'No plugin, theme or checkout setting change was recorded in the two days before.', 'codeatoz-checkout-health-monitor' ); ?></p>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Confirm the last action on the health screen.
	 *
	 * @return void
	 */
	private static function health_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects a fixed message only.
		$key      = isset( $_GET['cazchm_notice'] ) ? sanitize_key( wp_unslash( $_GET['cazchm_notice'] ) ) : '';
		$messages = array(
			'checked'  => array( 'success', __( 'Your store was checked just now.', 'codeatoz-checkout-health-monitor' ) ),
			'started'  => array( 'success', __( 'Monitoring is on. Your store is checked every hour.', 'codeatoz-checkout-health-monitor' ) ),
			'no-email' => array( 'warning', __( 'Monitoring is on, but email alerts need a valid address in Settings.', 'codeatoz-checkout-health-monitor' ) ),
			'error'    => array( 'error', __( 'Monitoring could not start. Look at WooCommerce → Status → Scheduled Actions.', 'codeatoz-checkout-health-monitor' ) ),
		);
		if ( isset( $messages[ $key ] ) ) {
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $messages[ $key ][0] ), esc_html( $messages[ $key ][1] ) );
		}
	}

	/**
	 * Describe the background checks in one sentence.
	 *
	 * @return string
	 */
	private static function monitoring_summary() {
		$frequency = Schedule::frequency();
		if ( 'off' === $frequency ) {
			return __( 'Automatic checks are off.', 'codeatoz-checkout-health-monitor' );
		}
		$next = Schedule::next();
		if ( ! $next || ( is_int( $next ) && $next < time() - Schedule::INTERVALS[ $frequency ] ) ) {
			return __( 'Automatic checks are late. Ask your host whether WordPress scheduled tasks (WP-Cron) are running.', 'codeatoz-checkout-health-monitor' );
		}
		return 'hourly' === $frequency ? __( 'Automatic checks run every hour.', 'codeatoz-checkout-health-monitor' ) : __( 'Automatic checks run once a day.', 'codeatoz-checkout-health-monitor' );
	}

	/**
	 * Show problems, recoveries and changes on one timeline.
	 *
	 * @return void
	 */
	public static function render_activity() {
		Admin::require_access();

		$labels = Monitor::labels();
		$rows   = array();
		foreach ( Monitor::events() as $event ) {
			if ( isset( $labels[ $event['check'] ] ) ) {
				$opened = 'opened' === $event['type'];
				$rows[] = array(
					'time'   => $event['time'],
					'status' => $opened ? 'fail' : 'pass',
					'kind'   => $opened ? __( 'Problem', 'codeatoz-checkout-health-monitor' ) : __( 'Fixed', 'codeatoz-checkout-health-monitor' ),
					'text'   => $labels[ $event['check'] ] . ': ' . $event['evidence'],
				);
			}
		}
		foreach ( Change_Log::recent() as $change ) {
			$rows[] = array(
				'time'   => get_post_time( 'U', true, $change ),
				'status' => 'skipped',
				'kind'   => __( 'Change', 'codeatoz-checkout-health-monitor' ),
				'text'   => Change_Log::describe( $change, false ),
			);
		}
		usort( $rows, static fn ( $a, $b ) => $b['time'] <=> $a['time'] );
		?>
		<div class="wrap cazchm">
			<h1 class="cazchm-title"><?php esc_html_e( 'Activity', 'codeatoz-checkout-health-monitor' ); ?></h1>
			<p><?php esc_html_e( 'Problems, fixes and changes in the order they happened. Look for a change just before a problem.', 'codeatoz-checkout-health-monitor' ); ?></p>
			<section class="cazchm-card" aria-label="<?php esc_attr_e( 'Timeline', 'codeatoz-checkout-health-monitor' ); ?>">
				<?php if ( ! $rows ) : ?>
					<p><?php esc_html_e( 'Nothing yet. Plugin updates, checkout settings and problems will appear here.', 'codeatoz-checkout-health-monitor' ); ?></p>
				<?php else : ?>
					<ol class="cazchm-timeline">
						<?php foreach ( $rows as $row ) : ?>
							<li>
								<time datetime="<?php echo esc_attr( gmdate( 'c', $row['time'] ) ); ?>"><?php echo esc_html( Admin::local_scan_date( $row['time'] ) ); ?></time>
								<span class="cazchm-status cazchm-status-<?php echo esc_attr( $row['status'] ); ?>"><?php echo esc_html( $row['kind'] ); ?></span>
								<span><?php echo esc_html( $row['text'] ); ?></span>
							</li>
						<?php endforeach; ?>
					</ol>
				<?php endif; ?>
			</section>
			<p class="cazchm-small"><?php esc_html_e( 'Only names are recorded. The values of your settings are never saved here.', 'codeatoz-checkout-health-monitor' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Save settings or send a test email.
	 *
	 * @return void
	 */
	public static function load_settings() {
		Admin::require_access();
		if ( ! isset( $_POST['cazchm_settings_nonce'] ) ) {
			return;
		}
		check_admin_referer( 'cazchm_settings', 'cazchm_settings_nonce' );

		$frequency    = isset( $_POST['cazchm_frequency'] ) ? sanitize_key( wp_unslash( $_POST['cazchm_frequency'] ) ) : '';
		self::$result = Schedule::configure( $frequency );
		if ( true === self::$result && current_user_can( 'manage_options' ) ) {
			$address      = isset( $_POST['cazchm_alert_email'] ) && is_string( $_POST['cazchm_alert_email'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['cazchm_alert_email'] ) ) ) : '';
			self::$result = Alerts::configure( isset( $_POST['cazchm_alert_enabled'] ), $address );

			$days = isset( $_POST['cazchm_days'] ) ? absint( wp_unslash( $_POST['cazchm_days'] ) ) : 0;
			if ( in_array( $days, History::RETENTION_CHOICES, true ) ) {
				update_option( History::RETENTION_OPTION, $days, false );
			}
			update_option( Data_Admin::DELETE_ON_UNINSTALL, isset( $_POST['cazchm_delete'] ) ? 'yes' : 'no', false );
		}
		self::$message = __( 'Settings saved.', 'codeatoz-checkout-health-monitor' );

		if ( true === self::$result && isset( $_POST['cazchm_test_email'] ) ) {
			self::$result  = Alerts::test();
			self::$message = __( 'Settings saved and test email sent. Check your inbox and spam folder.', 'codeatoz-checkout-health-monitor' );
		}
	}

	/**
	 * Show every setting on one screen, with detailed tools below.
	 *
	 * @return void
	 */
	public static function render_settings() {
		Admin::require_access();

		$admin       = current_user_can( 'manage_options' );
		$frequencies = array(
			'hourly' => __( 'Every hour (recommended)', 'codeatoz-checkout-health-monitor' ),
			'daily'  => __( 'Once a day', 'codeatoz-checkout-health-monitor' ),
			'off'    => __( 'Off', 'codeatoz-checkout-health-monitor' ),
		);
		?>
		<div class="wrap cazchm">
			<h1 class="cazchm-title"><?php esc_html_e( 'Checkout Health settings', 'codeatoz-checkout-health-monitor' ); ?></h1>
			<?php if ( is_wp_error( self::$result ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( self::$result->get_error_message() ); ?></p></div>
			<?php elseif ( true === self::$result ) : ?>
				<div class="notice notice-success"><p><?php echo esc_html( self::$message ); ?></p></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( Admin::page_url( self::SETTINGS_PAGE ) ); ?>" class="cazchm-card">
				<?php wp_nonce_field( 'cazchm_settings', 'cazchm_settings_nonce' ); ?>
				<h2><label for="cazchm-frequency"><?php esc_html_e( 'Check my store', 'codeatoz-checkout-health-monitor' ); ?></label></h2>
				<select id="cazchm-frequency" name="cazchm_frequency">
					<?php foreach ( $frequencies as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $value, Schedule::frequency() ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>

				<?php if ( $admin ) : ?>
					<h2><?php esc_html_e( 'Email alerts', 'codeatoz-checkout-health-monitor' ); ?></h2>
					<p><label><input type="checkbox" name="cazchm_alert_enabled" value="1" <?php checked( Alerts::enabled() ); ?>> <?php esc_html_e( 'Email me when something breaks, and again when it is fixed', 'codeatoz-checkout-health-monitor' ); ?></label></p>
					<p>
						<label for="cazchm-alert-email"><?php esc_html_e( 'Send to', 'codeatoz-checkout-health-monitor' ); ?></label><br>
						<input type="email" id="cazchm-alert-email" name="cazchm_alert_email" value="<?php echo esc_attr( Alerts::recipient() ); ?>" autocomplete="email">
					</p>
					<?php if ( Alerts::mail_error() ) : ?>
						<p class="cazchm-evidence"><?php esc_html_e( 'WordPress could not send the last email. Check your site’s email setup.', 'codeatoz-checkout-health-monitor' ); ?></p>
					<?php endif; ?>

					<h2><?php esc_html_e( 'Saved data', 'codeatoz-checkout-health-monitor' ); ?></h2>
					<p>
						<label for="cazchm-days"><?php esc_html_e( 'Keep scan history for', 'codeatoz-checkout-health-monitor' ); ?></label><br>
						<select id="cazchm-days" name="cazchm_days">
							<?php foreach ( History::RETENTION_CHOICES as $choice ) : ?>
								<option value="<?php echo esc_attr( $choice ); ?>" <?php selected( History::retention_days(), $choice ); ?>>
									<?php
									/* translators: %s: number of days. */
									echo esc_html( sprintf( __( '%s days', 'codeatoz-checkout-health-monitor' ), number_format_i18n( $choice ) ) );
									?>
								</option>
							<?php endforeach; ?>
						</select>
					</p>
					<p><label><input type="checkbox" name="cazchm_delete" value="1" <?php checked( 'yes', get_option( Data_Admin::DELETE_ON_UNINSTALL ) ); ?>> <?php esc_html_e( 'Delete this plugin’s history and settings when I delete the plugin', 'codeatoz-checkout-health-monitor' ); ?></label></p>
				<?php else : ?>
					<p><?php esc_html_e( 'A site administrator can change email alerts and saved data.', 'codeatoz-checkout-health-monitor' ); ?></p>
				<?php endif; ?>
				<div class="cazchm-actions">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save settings', 'codeatoz-checkout-health-monitor' ); ?></button>
					<?php if ( $admin ) : ?>
						<button type="submit" name="cazchm_test_email" value="1" class="button"><?php esc_html_e( 'Save and send a test email', 'codeatoz-checkout-health-monitor' ); ?></button>
					<?php endif; ?>
				</div>
			</form>

			<details class="cazchm-card">
				<summary><?php esc_html_e( 'Advanced tools for developers and support', 'codeatoz-checkout-health-monitor' ); ?></summary>
				<ul class="cazchm-checks">
					<?php foreach ( self::tools() as $page => list( $title, $text ) ) : ?>
						<li><div><a href="<?php echo esc_url( Admin::page_url( $page ) ); ?>"><?php echo esc_html( $title ); ?></a><p><?php echo esc_html( $text ); ?></p></div></li>
					<?php endforeach; ?>
				</ul>
				<h3><?php esc_html_e( 'Support file', 'codeatoz-checkout-health-monitor' ); ?></h3>
				<p><?php esc_html_e( 'This is everything the file contains: software versions and check results. It has no customer details, passwords or web addresses.', 'codeatoz-checkout-health-monitor' ); ?></p>
				<pre class="cazchm-support-preview" tabindex="0"><?php echo esc_html( wp_json_encode( Data_Admin::support_bundle(), JSON_PRETTY_PRINT ) ); ?></pre>
				<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
					<input type="hidden" name="action" value="cazchm_export_history">
					<input type="hidden" name="cazchm_format" value="support">
					<?php wp_nonce_field( 'cazchm_export_history' ); ?>
					<button type="submit" class="button"><?php esc_html_e( 'Download support file', 'codeatoz-checkout-health-monitor' ); ?></button>
				</form>
			</details>
		</div>
		<?php
	}
}
