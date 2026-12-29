<?php
/**
 * Guarded staging checkout sessions.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

use WC_Order;
use WC_Product_Simple;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Restricts the mock gateway to a disposable WooCommerce customer on staging.
 */
final class Checkout_Test {
	/**
	 * Site configuration and private WooCommerce session key.
	 */
	const TESTER = 'cazchm_checkout_tester';
	const KEY    = 'cazchm_staging_run';

	/**
	 * Checkout context authorized in this request.
	 *
	 * @var array|null
	 */
	private static $authorized;

	/**
	 * Register only scoped staging checkout behavior.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'template_redirect', array( self::class, 'launch' ), 5 );
		add_filter( 'woocommerce_payment_gateways', array( self::class, 'add_gateway' ) );
		add_filter( 'woocommerce_available_payment_gateways', array( self::class, 'gateways' ), 100 );
		add_filter( 'woocommerce_checkout_posted_data', array( self::class, 'fixture_billing' ) );
		add_filter( 'woocommerce_checkout_get_value', array( self::class, 'prefill' ), 10, 2 );
		add_filter( 'woocommerce_checkout_update_customer_data', array( self::class, 'allow_customer_update' ) );
		add_action( 'woocommerce_after_checkout_validation', array( self::class, 'authorize_classic' ), 99, 2 );
		add_action( 'woocommerce_checkout_create_order', array( self::class, 'mark_classic' ) );
		add_action( 'woocommerce_checkout_order_created', array( self::class, 'bind_classic' ) );
		add_filter( 'woocommerce_order_needs_payment', array( self::class, 'needs_mock_payment' ), 90, 2 );
	}

	/**
	 * Save the dedicated tester only after explicit consent.
	 *
	 * @param int  $id Customer ID or zero to disable.
	 * @param bool $confirmed Confirmation of staging and dedicated account.
	 * @return true|WP_Error
	 */
	public static function configure( $id, $confirmed ) {
		if ( ! current_user_can( 'manage_options' ) || ! Test_Orders::can_manage() ) {
			return self::blocked();
		}
		if ( 0 === $id ) {
			delete_option( self::TESTER );
			return true;
		}
		if ( ! $confirmed || ! Dry_Run::test_mode_enabled() || ! self::eligible( $id ) ) {
			return new WP_Error( 'cazchm_tester_invalid', __( 'Enable Checkout Test Mode, choose a dedicated customer account with an example.invalid email, and confirm the account is only for testing.', 'codeatoz-checkout-health-monitor' ) );
		}

		update_option( self::TESTER, $id, false );
		return (int) get_option( self::TESTER ) === $id ? true : self::blocked();
	}

	/**
	 * Return the same-site staging launch page.
	 *
	 * @return string
	 */
	public static function url() {
		return add_query_arg( 'cazchm_checkout_test', '1', home_url( '/' ) );
	}

	/**
	 * Render the staging launch page and handle a nonce-verified start.
	 *
	 * @return void
	 */
	public static function launch() {
		// A query parameter selects the endpoint. Its mutating action has a separate nonce.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['cazchm_checkout_test'] ) ) {
			return;
		}

		nocache_headers();
		if ( ! self::actor() || ! Dry_Run::test_mode_enabled() || ! WC()->session || ! WC()->cart ) {
			wp_die( esc_html( self::blocked()->get_error_message() ), '', array( 'response' => 403 ) );
		}

		$error = null;
		if ( isset( $_POST['cazchm_launch_nonce'] ) ) {
			check_admin_referer( 'cazchm_launch', 'cazchm_launch_nonce' );
			$outcome = isset( $_POST['cazchm_outcome'] ) ? sanitize_key( wp_unslash( $_POST['cazchm_outcome'] ) ) : '';
			$error   = self::start( $outcome, isset( $_POST['cazchm_confirm_staging'] ) );
			if ( ! is_wp_error( $error ) ) {
				wp_safe_redirect( wc_get_checkout_url(), 303 );
				exit;
			}
		}

		ob_start();
		?>
		<p><?php esc_html_e( 'Start with an empty cart in this disposable test customer account. The test uses a fixed fictional billing profile. The mock gateway never charges a card.', 'codeatoz-checkout-health-monitor' ); ?></p>
		<?php if ( is_wp_error( $error ) ) : ?>
			<p role="alert"><?php echo esc_html( $error->get_error_message() ); ?></p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( self::url() ); ?>">
			<?php wp_nonce_field( 'cazchm_launch', 'cazchm_launch_nonce' ); ?>
			<label for="cazchm-launch-outcome"><?php esc_html_e( 'Mock outcome', 'codeatoz-checkout-health-monitor' ); ?></label>
			<select name="cazchm_outcome" id="cazchm-launch-outcome">
				<?php foreach ( Test_Orders::outcomes() as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<p><label><input type="checkbox" name="cazchm_confirm_staging" value="1" required> <?php esc_html_e( 'I understand that this creates a plugin-owned test order and extensions may observe order events.', 'codeatoz-checkout-health-monitor' ); ?></label></p>
			<button type="submit"><?php esc_html_e( 'Start mock checkout', 'codeatoz-checkout-health-monitor' ); ?></button>
		</form>
		<?php
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The form escapes all dynamic output.
		wp_die( ob_get_clean(), esc_html__( 'Staging checkout test', 'codeatoz-checkout-health-monitor' ), array( 'response' => 200 ) );
	}

	/**
	 * Bind a new run to the dedicated customer's WC and WP browser sessions.
	 *
	 * @param string $outcome Selected mock outcome.
	 * @param bool   $confirmed Explicit staging confirmation.
	 * @return true|WP_Error
	 */
	private static function start( $outcome, $confirmed ) {
		$fixture = Fixture::owned();
		$page_id = wc_get_page_id( 'checkout' );
		$page    = $page_id > 0 ? get_post( $page_id ) : null;
		if ( ! $page || 'publish' !== $page->post_status || 'yes' === get_option( 'woocommerce_coming_soon' ) ) {
			return new WP_Error( 'cazchm_checkout_page', __( 'This mock checkout requires an accessible checkout page.', 'codeatoz-checkout-health-monitor' ) );
		}

		$surface = has_block( 'woocommerce/checkout', $page ) ? 'blocks' : ( has_shortcode( $page->post_content, 'woocommerce_checkout' ) ? 'classic' : '' );
		if ( '' === $surface || WC()->session->get( 'store_api_draft_order' ) ) {
			return self::blocked();
		}
		if ( ! $confirmed || ! isset( Test_Orders::outcomes()[ $outcome ] ) || ! $fixture instanceof WC_Product_Simple || ! WC()->cart->is_empty() || WC()->session->get( 'order_awaiting_payment' ) ) {
			return new WP_Error( 'cazchm_checkout_start', __( 'An empty test cart and verified fixture are required. Clear any pending checkout before starting a new run.', 'codeatoz-checkout-health-monitor' ) );
		}

		$state              = array(
			'run'     => wp_generate_uuid4(),
			'proof'   => wp_generate_uuid4(),
			'product' => $fixture->get_id(),
			'outcome' => $outcome,
			'issued'  => time(),
			'surface' => $surface,
		);
		$state['signature'] = self::signature( $state );
		WC()->session->set( self::KEY, $state );

		if ( ! WC()->cart->add_to_cart( $fixture->get_id(), 1 ) ) {
			WC()->session->__unset( self::KEY );
			return self::blocked();
		}

		WC()->session->set_customer_session_cookie( true );
		return true;
	}

	/**
	 * Add the payment class after WooCommerce has loaded its gateway API.
	 *
	 * @param array $gateways Payment classes.
	 * @return array
	 */
	public static function add_gateway( $gateways ) {
		require_once __DIR__ . '/class-mock-gateway.php';
		$gateways[] = Mock_Gateway::class;
		return $gateways;
	}

	/**
	 * Limit a dedicated tester to the mock gateway and hide it from visitors.
	 *
	 * @param array $gateways Native available gateways.
	 * @return array
	 */
	public static function gateways( $gateways ) {
		if ( ! self::actor() ) {
			unset( $gateways['cazchm_mock'] );
			return $gateways;
		}

		return self::available() && isset( $gateways['cazchm_mock'] )
			? array( 'cazchm_mock' => $gateways['cazchm_mock'] ) : array();
	}

	/**
	 * Allow the exact fixture in a signed staging session.
	 *
	 * @param int $id Product ID.
	 * @return bool
	 */
	public static function fixture_allowed( $id ) {
		$state = self::context();
		return $state && $id === $state['product'];
	}

	/**
	 * Check the session and every item before offering the mock method.
	 *
	 * @return bool
	 */
	public static function available() {
		$state = self::context();
		if ( ! $state || ! did_action( 'wp_loaded' ) || ! WC()->cart || is_checkout_pay_page() ) {
			return false;
		}

		$lines = array_values( WC()->cart->get_cart() );
		return 1 === count( $lines ) && $state['product'] === (int) $lines[0]['product_id'] &&
			1 === (int) $lines[0]['quantity'] && ! WC()->cart->get_applied_coupons() &&
			10.0 === (float) WC()->cart->get_total( 'edit' );
	}

	/**
	 * Supply a fixed fictional billing profile and discard order comments.
	 *
	 * @param array $data WooCommerce posted data.
	 * @return array
	 */
	public static function fixture_billing( $data ) {
		return self::context() ? array_replace( $data, self::billing_profile(), array( 'order_comments' => '' ) ) : $data;
	}

	/**
	 * Prefill the fixture fields on the Classic checkout surface.
	 *
	 * @param mixed  $value Current field value.
	 * @param string $field Checkout field.
	 * @return mixed
	 */
	public static function prefill( $value, $field ) {
		return self::context() ? ( self::billing_profile()[ $field ] ?? $value ) : $value;
	}

	/**
	 * Fixed synthetic billing profile.
	 *
	 * @return array
	 */
	public static function billing_profile() {
		return array(
			'billing_first_name' => 'Casey',
			'billing_last_name'  => 'Test',
			'billing_company'    => '',
			'billing_address_1'  => '100 Fixture Avenue',
			'billing_address_2'  => '',
			'billing_city'       => 'Testville',
			'billing_state'      => 'CA',
			'billing_postcode'   => '90210',
			'billing_country'    => 'US',
			'billing_email'      => 'checkout@example.invalid',
			'billing_phone'      => '2025550142',
		);
	}

	/**
	 * Keep test billing fields out of the tester's WordPress profile.
	 *
	 * @param bool $allowed Existing WooCommerce decision.
	 * @return bool
	 */
	public static function allow_customer_update( $allowed ) {
		return $allowed && ! self::actor();
	}

	/**
	 * Reserve the signed run after native Classic checkout validation.
	 *
	 * @param array    $data WooCommerce form fields.
	 * @param WP_Error $errors Validation errors.
	 * @return void
	 */
	public static function authorize_classic( $data, $errors ) {
		$mock = 'cazchm_mock' === ( $data['payment_method'] ?? '' );
		if ( ! $mock && ! self::actor() ) {
			return;
		}
		if ( $errors->has_errors() ) {
			return;
		}

		$state = self::context();
		$email = $data['billing_email'] ?? '';
		if ( ! $mock || ! $state || 'classic' !== $state['surface'] || ! self::available() || ! self::fictional_email( $email ) ||
			! empty( $data['createaccount'] ) || WC()->session->get( 'order_awaiting_payment' ) ||
			! Order_Ledger::claim( $state['run'], $state['proof'], $state['outcome'] ) ) {
			$errors->add( 'cazchm_checkout_rejected', self::blocked()->get_error_message() );
			return;
		}

		self::authorize( $state );
	}

	/**
	 * Scope synchronous payment and network controls to an authorized run.
	 *
	 * @param array $state Verified checkout context.
	 * @return void
	 */
	public static function authorize( $state ) {
		self::$authorized = $state;
		add_filter( 'pre_http_request', array( Dry_Run::class, 'deny_http' ), PHP_INT_MAX );
	}

	/**
	 * Restore temporary request controls after the native Store API callback.
	 *
	 * @return void
	 */
	public static function release() {
		self::$authorized = null;
		remove_filter( 'pre_http_request', array( Dry_Run::class, 'deny_http' ), PHP_INT_MAX );
	}

	/**
	 * Set the test marker before the order is written.
	 *
	 * @param WC_Order $order Order being created.
	 * @return void
	 */
	public static function mark_classic( $order ) {
		if ( self::$authorized ) {
			$order->set_created_via( 'cazchm-checkout' );
			$order->set_status( Test_Orders::STATUS );
			$order->set_customer_id( 0 );
			$order->set_customer_ip_address( '' );
			$order->set_customer_user_agent( '' );
			$order->update_meta_data( Test_Orders::RUN, self::$authorized['run'] );
			$order->update_meta_data( Test_Orders::PROOF, self::$authorized['proof'] );
		}
	}

	/**
	 * Bind the order created by WooCommerce to the claimed run.
	 *
	 * @param WC_Order $order Newly saved order.
	 * @throws \RuntimeException When the order cannot be safely bound.
	 * @return void
	 */
	public static function bind_classic( $order ) {
		if ( ! self::$authorized ) {
			return;
		}

		if ( ! self::valid_order( $order ) || ! Order_Ledger::bind( self::$authorized['run'], self::$authorized['proof'], $order->get_id(), 'awaiting_mock' ) ) {
			Order_Ledger::transition( self::$authorized['run'], 'running', 'interrupted' );
			throw new \RuntimeException( esc_html( self::blocked()->get_error_message() ) );
		}
	}

	/**
	 * Let the authorized request dispatch to the mock gateway once.
	 *
	 * @param bool     $needs_payment Existing checkout decision.
	 * @param WC_Order $order Candidate order.
	 * @return bool
	 */
	public static function needs_mock_payment( $needs_payment, $order ) {
		return $needs_payment || ( self::$authorized && self::available() && self::valid_order( $order ) &&
			'awaiting_mock' === ( Order_Ledger::find( self::$authorized['run'] )['state'] ?? '' ) &&
			Test_Orders::owns( self::$authorized['run'], $order ) );
	}

	/**
	 * Finalize the exact server-owned order once, without invoking a payment provider.
	 *
	 * @param int $id WooCommerce order ID.
	 * @return array|WP_Error
	 */
	public static function settle( $id ) {
		$order = wc_get_order( $id );
		if ( ! self::$authorized || ! self::context() || ! self::available() ||
			! self::valid_order( $order ) || ! Test_Orders::owns( self::$authorized['run'], $order ) ||
			! Order_Ledger::transition( self::$authorized['run'], 'awaiting_mock', 'settling' ) ) {
			return self::blocked();
		}

		$run = self::$authorized['run'];
		try {
			// Some WooCommerce versions transition a Blocks order to pending right before dispatch.
			$order->set_status( Test_Orders::STATUS );
			$order->save();
		} catch ( \Throwable $error ) {
			Order_Ledger::transition( $run, 'settling', 'interrupted' );
			return self::blocked();
		}
		if ( ! Order_Ledger::transition( $run, 'settling', 'recorded' ) ) {
			return self::blocked();
		}

		$outcome = self::$authorized['outcome'];
		WC()->cart->empty_cart();
		WC()->session->__unset( self::KEY );
		WC()->session->__unset( 'order_awaiting_payment' );
		WC()->session->__unset( 'store_api_draft_order' );
		return array(
			'outcome' => $outcome,
			'order'   => $order,
		);
	}

	/**
	 * Reject mismatches between the captured run and the stored order.
	 *
	 * @param WC_Order|false $order Order candidate.
	 * @return bool
	 */
	private static function valid_order( $order ) {
		if ( ! $order instanceof WC_Order || 'cazchm-checkout' !== $order->get_created_via( 'edit' ) ||
			self::$authorized['run'] !== $order->get_meta( Test_Orders::RUN, true, 'edit' ) ||
			! hash_equals( self::$authorized['proof'], (string) $order->get_meta( Test_Orders::PROOF, true, 'edit' ) ) ||
			'cazchm_mock' !== $order->get_payment_method( 'edit' ) || 10.0 !== (float) $order->get_total( 'edit' ) ||
			get_woocommerce_currency() !== $order->get_currency( 'edit' ) ) {
			return false;
		}

		$items = array_values( $order->get_items() );
		return 1 === count( $items ) && self::$authorized['product'] === $items[0]->get_product_id() && 1 === $items[0]->get_quantity();
	}

	/**
	 * Load and verify the session, actor, fixture, and expiry.
	 *
	 * @return array|null
	 */
	public static function context() {
		if ( ! self::actor() || ! Dry_Run::test_mode_enabled() || ! WC()->session || '' === wp_get_session_token() ) {
			return null;
		}

		$state = WC()->session->get( self::KEY );
		if ( ! is_array( $state ) || ! isset( $state['signature'], $state['issued'], $state['product'], $state['surface'] ) ||
			! hash_equals( $state['signature'], self::signature( $state ) ) || $state['issued'] > time() ||
			$state['issued'] < time() - 10 * MINUTE_IN_SECONDS ) {
			return null;
		}

		$fixture = Fixture::owned();
		return $fixture instanceof WC_Product_Simple && $state['product'] === $fixture->get_id() &&
			10.0 === (float) $fixture->get_price( 'edit' ) && 'none' === $fixture->get_tax_status( 'edit' ) ? $state : null;
	}

	/**
	 * Sign the initial run state and bind it to both native session identities.
	 *
	 * @param array $state Server-generated run state.
	 * @return string
	 */
	private static function signature( $state ) {
		$parts = array( $state['run'], $state['proof'], $state['product'], $state['outcome'], $state['issued'], $state['surface'], get_current_user_id(), WC()->session->get_customer_id(), wp_get_session_token() );
		return hash_hmac( 'sha256', implode( '|', $parts ), wp_salt( 'auth' ) );
	}

	/**
	 * Identify the configured disposable tester only.
	 *
	 * @return bool
	 */
	public static function actor() {
		$id = get_current_user_id();
		return $id > 0 && (int) get_option( self::TESTER ) === $id && self::eligible( $id );
	}

	/**
	 * Require a WooCommerce customer without additional roles or a real email.
	 *
	 * @param int $id Customer ID.
	 * @return bool
	 */
	private static function eligible( $id ) {
		$user = get_userdata( $id );
		return $user && array( 'customer' ) === array_values( $user->roles ) && self::fictional_email( $user->user_email );
	}

	/**
	 * Accept the reserved example domain for fixture addresses only.
	 *
	 * @param string $email Candidate address.
	 * @return bool
	 */
	private static function fictional_email( $email ) {
		return is_string( $email ) && is_email( $email ) && str_ends_with( strtolower( $email ), '@example.invalid' );
	}

	/**
	 * Return a safe error for a blocked storefront operation.
	 *
	 * @return WP_Error
	 */
	private static function blocked() {
		return new WP_Error( 'cazchm_checkout_blocked', __( 'A fresh signed staging session, one owned fixture, and fictional example.invalid billing details are required.', 'codeatoz-checkout-health-monitor' ) );
	}
}
