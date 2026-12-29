<?php
/**
 * Read-only WooCommerce configuration checks.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Evaluates local configuration without creating a cart or checkout session.
 */
final class Diagnostics {
	/**
	 * Collect local findings.
	 *
	 * @return array<string, array{label: string, status: string, evidence: string, guidance: string}>
	 */
	public static function scan() {
		$findings = array(
			'cart'     => self::page( 'cart', __( 'Cart page', 'codeatoz-checkout-health-monitor' ), 'woocommerce/cart', 'woocommerce_cart' ),
			'checkout' => self::page( 'checkout', __( 'Checkout page', 'codeatoz-checkout-health-monitor' ), 'woocommerce/checkout', 'woocommerce_checkout' ),
			'account'  => self::page( 'myaccount', __( 'My account page', 'codeatoz-checkout-health-monitor' ), '', 'woocommerce_my_account' ),
		);

		$cart_id     = wc_get_page_id( 'cart' );
		$checkout_id = wc_get_page_id( 'checkout' );
		$separate    = $cart_id > 0 && $checkout_id > 0 && $cart_id !== $checkout_id;

		$findings['page_assignment'] = self::finding(
			__( 'Page assignments', 'codeatoz-checkout-health-monitor' ),
			$separate ? 'pass' : 'fail',
			$separate ? __( 'Cart and checkout are assigned to separate pages.', 'codeatoz-checkout-health-monitor' ) : __( 'Cart and checkout need separate page assignments.', 'codeatoz-checkout-health-monitor' ),
			__( 'Review the cart and checkout pages in WooCommerce → Settings → Advanced.', 'codeatoz-checkout-health-monitor' )
		);

		$https = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );

		$findings['https'] = self::finding(
			__( 'Store URL', 'codeatoz-checkout-health-monitor' ),
			$https ? 'pass' : 'warn',
			$https ? __( 'WordPress generates an HTTPS home URL.', 'codeatoz-checkout-health-monitor' ) : __( 'WordPress generates a home URL without HTTPS.', 'codeatoz-checkout-health-monitor' ),
			__( 'For a live store, verify HTTPS on the public checkout and review the WordPress Address and Site Address settings. This check reads configuration only.', 'codeatoz-checkout-health-monitor' )
		);

		$pretty_links = (bool) get_option( 'permalink_structure' );

		$findings['permalinks'] = self::finding(
			__( 'Permalinks', 'codeatoz-checkout-health-monitor' ),
			$pretty_links ? 'pass' : 'warn',
			$pretty_links ? __( 'A custom permalink structure is configured.', 'codeatoz-checkout-health-monitor' ) : __( 'WordPress uses plain permalinks.', 'codeatoz-checkout-health-monitor' ),
			__( 'Review Settings → Permalinks if REST or checkout endpoints return 404. A configured structure does not verify web server rewrites.', 'codeatoz-checkout-health-monitor' )
		);

		$findings['store_api'] = self::store_api();

		$findings['visibility']     = self::visibility();
		$findings['cookie_domain']  = self::cookie_domain();
		$findings['currency']       = self::currency();
		$findings['billing_fields'] = self::billing_fields();
		$findings['payments']       = self::payments();
		$findings['shipping']       = self::shipping();
		$findings['tax']            = self::tax();
		$findings['scheduler']      = self::scheduler();

		return $findings;
	}

	/**
	 * Inspect a WooCommerce page assignment and its checkout markup.
	 *
	 * @param string $key WooCommerce page setting suffix.
	 * @param string $label Finding label.
	 * @param string $block Expected block name, if available.
	 * @param string $shortcode Expected shortcode.
	 * @return array
	 */
	private static function page( $key, $label, $block, $shortcode ) {
		$page_id  = wc_get_page_id( $key );
		$page     = $page_id > 0 ? get_post( $page_id ) : null;
		$guidance = __( 'Review WooCommerce → Settings → Advanced, then inspect the assigned page. Site builders and reusable blocks may require a manual review.', 'codeatoz-checkout-health-monitor' );

		if ( ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status || '' !== $page->post_password ) {
			return self::finding( $label, 'fail', __( 'The assigned page is missing, unpublished, or password-protected.', 'codeatoz-checkout-health-monitor' ), $guidance );
		}

		if ( '' !== $block && has_block( $block, $page->post_content ) ) {
			return self::finding( $label, 'pass', __( 'The published page contains the WooCommerce block.', 'codeatoz-checkout-health-monitor' ), $guidance );
		}

		if ( has_shortcode( $page->post_content, $shortcode ) ) {
			return self::finding( $label, 'pass', __( 'The published page contains the WooCommerce shortcode.', 'codeatoz-checkout-health-monitor' ), $guidance );
		}

		return self::finding( $label, 'warn', __( 'The expected block or shortcode was not found directly in the published page.', 'codeatoz-checkout-health-monitor' ), $guidance );
	}

	/**
	 * Inspect the Store API. In the admin this asks the store's own cart endpoint, at most once in five minutes.
	 *
	 * @return array
	 */
	private static function store_api() {
		$label    = __( 'Store API routes', 'codeatoz-checkout-health-monitor' );
		$guidance = __( 'Verify WooCommerce is active and look for a security plugin that restricts the REST API.', 'codeatoz-checkout-health-monitor' );

		if ( is_admin() ) {
			// WooCommerce does not load these routes in the admin, so ask the store itself.
			$status   = Shopper_Check::cart_api_status();
			$evidence = array(
				'pass'    => __( 'The cart service answers signed-out visitors.', 'codeatoz-checkout-health-monitor' ),
				'fail'    => __( 'The cart service refuses signed-out visitors or returns an error.', 'codeatoz-checkout-health-monitor' ),
				'unknown' => __( 'This server could not visit its own store, so the cart service was not checked.', 'codeatoz-checkout-health-monitor' ),
			);
			return self::finding( $label, $status, $evidence[ $status ], $guidance );
		}

		$routes     = rest_get_server()->get_routes();
		$registered = isset( $routes['/wc/store/v1/checkout'], $routes['/wc/store/v1/cart'] );

		return self::finding(
			$label,
			$registered ? 'pass' : 'fail',
			$registered ? __( 'The checkout and cart routes are registered locally.', 'codeatoz-checkout-health-monitor' ) : __( 'The Store API cart or checkout route is missing locally.', 'codeatoz-checkout-health-monitor' ),
			$guidance
		);
	}

	/**
	 * Inspect WooCommerce's native Coming soon configuration.
	 *
	 * @return array
	 */
	private static function visibility() {
		$label    = __( 'Store visibility', 'codeatoz-checkout-health-monitor' );
		$guidance = __( 'Review WooCommerce → Settings → Site visibility. Verify the checkout as a signed-out visitor to account for caching or separate maintenance tools.', 'codeatoz-checkout-health-monitor' );
		if ( 'yes' !== get_option( 'woocommerce_coming_soon' ) ) {
			return self::finding( $label, 'pass', __( 'WooCommerce Coming soon is off in settings.', 'codeatoz-checkout-health-monitor' ), $guidance );
		}

		$store_only = 'yes' === get_option( 'woocommerce_store_pages_only' );
		$evidence   = $store_only ? __( 'WooCommerce Coming soon is enabled for store pages.', 'codeatoz-checkout-health-monitor' ) : __( 'WooCommerce Coming soon is enabled for the entire site.', 'codeatoz-checkout-health-monitor' );
		return self::finding( $label, 'warn', $evidence, $guidance );
	}

	/**
	 * Check whether a configured WordPress cookie domain applies to the store host.
	 *
	 * @return array
	 */
	private static function cookie_domain() {
		$label    = __( 'Cookie domain', 'codeatoz-checkout-health-monitor' );
		$guidance = __( 'If a cart disappears between pages, review your store URLs and verify the shopper session cookie in a private browser window.', 'codeatoz-checkout-health-monitor' );
		$domain   = defined( 'COOKIE_DOMAIN' ) ? strtolower( ltrim( (string) COOKIE_DOMAIN, '.' ) ) : '';
		if ( '' === $domain ) {
			return self::finding( $label, 'pass', __( 'WordPress uses its default cookie domain.', 'codeatoz-checkout-health-monitor' ), $guidance );
		}
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return self::finding( $label, 'unknown', __( 'The store host could not be read from the configured home URL.', 'codeatoz-checkout-health-monitor' ), $guidance );
		}

		$host    = strtolower( $host );
		$matches = $host === $domain || str_ends_with( $host, '.' . $domain );
		$summary = $matches ? __( 'The configured cookie domain matches the store host.', 'codeatoz-checkout-health-monitor' ) : __( 'The configured cookie domain does not cover the store host.', 'codeatoz-checkout-health-monitor' );
		return self::finding( $label, $matches ? 'pass' : 'warn', $summary, $guidance );
	}

	/**
	 * Check local base country and currency for recognized codes.
	 *
	 * @return array
	 */
	private static function currency() {
		$currency = get_woocommerce_currency();
		$region   = wc_get_base_location();
		$valid    = isset( get_woocommerce_currencies()[ $currency ], WC()->countries->get_countries()[ $region['country'] ] );

		return self::finding(
			__( 'Country and currency', 'codeatoz-checkout-health-monitor' ),
			$valid ? 'pass' : 'warn',
			$valid ? __( 'WooCommerce recognizes the store country and currency.', 'codeatoz-checkout-health-monitor' ) : __( 'The store country or currency is unrecognized.', 'codeatoz-checkout-health-monitor' ),
			__( 'Review the store address and currency in WooCommerce → Settings → General. Individual payment methods can have tighter restrictions.', 'codeatoz-checkout-health-monitor' )
		);
	}

	/**
	 * Describe known billing fields without constructing a shopper session.
	 *
	 * @return array
	 */
	private static function billing_fields() {
		$label    = __( 'Required billing fields', 'codeatoz-checkout-health-monitor' );
		$guidance = __( 'These are WooCommerce’s billing address field definitions for the store country. Verify the visible fields in your checkout, including any Blocks or extension changes.', 'codeatoz-checkout-health-monitor' );
		$country  = wc_get_base_location()['country'];
		if ( ! isset( WC()->countries->get_countries()[ $country ] ) ) {
			return self::finding( $label, 'unknown', __( 'The configured store country is unrecognized.', 'codeatoz-checkout-health-monitor' ), $guidance );
		}

		$labels = array(
			'billing_first_name' => __( 'First name', 'codeatoz-checkout-health-monitor' ),
			'billing_last_name'  => __( 'Last name', 'codeatoz-checkout-health-monitor' ),
			'billing_company'    => __( 'Company', 'codeatoz-checkout-health-monitor' ),
			'billing_country'    => __( 'Country', 'codeatoz-checkout-health-monitor' ),
			'billing_address_1'  => __( 'Street address', 'codeatoz-checkout-health-monitor' ),
			'billing_address_2'  => __( 'Address line 2', 'codeatoz-checkout-health-monitor' ),
			'billing_city'       => __( 'City', 'codeatoz-checkout-health-monitor' ),
			'billing_state'      => __( 'State or region', 'codeatoz-checkout-health-monitor' ),
			'billing_postcode'   => __( 'Postal code', 'codeatoz-checkout-health-monitor' ),
			'billing_phone'      => __( 'Phone', 'codeatoz-checkout-health-monitor' ),
			'billing_email'      => __( 'Email', 'codeatoz-checkout-health-monitor' ),
		);
		$fields = WC()->countries->get_address_fields( $country );
		$names  = array();
		foreach ( $labels as $key => $name ) {
			if ( ! empty( $fields[ $key ]['required'] ) && empty( $fields[ $key ]['hidden'] ) ) {
				$names[] = $name;
			}
		}
		if ( ! $names ) {
			return self::finding( $label, 'unknown', __( 'No recognized billing fields are marked required for the store country.', 'codeatoz-checkout-health-monitor' ), $guidance );
		}
		$evidence = sprintf(
			/* translators: %s: the required WooCommerce billing field label or list of labels. */
			_n( '%s is marked as required.', '%s are marked as required.', count( $names ), 'codeatoz-checkout-health-monitor' ),
			wp_sprintf( '%l', $names )
		);
		return self::finding( $label, 'pass', $evidence, $guidance );
	}

	/**
	 * Check core offline gateway configuration without querying providers.
	 *
	 * @return array
	 */
	private static function payments() {
		$label    = __( 'Offline payment settings', 'codeatoz-checkout-health-monitor' );
		$guidance = __( 'Review WooCommerce → Settings → Payments. Gateway availability depends on the cart, currency and customer context.', 'codeatoz-checkout-health-monitor' );

		foreach ( array( 'bacs', 'cheque', 'cod' ) as $gateway ) {
			$settings = get_option( "woocommerce_{$gateway}_settings", array() );
			if ( 'yes' === ( $settings['enabled'] ?? '' ) ) {
				return self::finding( $label, 'pass', __( 'A built-in offline payment method is enabled in settings.', 'codeatoz-checkout-health-monitor' ), $guidance );
			}
		}

		return self::finding( $label, 'unknown', __( 'No built-in offline method is enabled. Other gateway settings and provider availability were not inspected.', 'codeatoz-checkout-health-monitor' ), $guidance );
	}

	/**
	 * Check whether local shipping calculations are enabled.
	 *
	 * @return array
	 */
	private static function shipping() {
		$enabled = wc_shipping_enabled();

		return self::finding(
			__( 'Shipping configuration', 'codeatoz-checkout-health-monitor' ),
			$enabled ? 'unknown' : 'skipped',
			$enabled ? __( 'Shipping is enabled. No shipping rates were requested.', 'codeatoz-checkout-health-monitor' ) : __( 'Shipping calculations are disabled.', 'codeatoz-checkout-health-monitor' ),
			__( 'Review shipping zones and methods in WooCommerce → Settings → Shipping if the store sells physical products.', 'codeatoz-checkout-health-monitor' )
		);
	}

	/**
	 * Inspect WooCommerce's local tax configuration.
	 *
	 * @return array
	 */
	private static function tax() {
		$enabled  = wc_tax_enabled();
		$label    = __( 'Tax configuration', 'codeatoz-checkout-health-monitor' );
		$guidance = __( 'Confirm your tax settings and rates for the places you sell. A local settings scan cannot verify that a tax result is correct.', 'codeatoz-checkout-health-monitor' );
		if ( ! $enabled && 'yes' === get_option( 'woocommerce_prices_include_tax' ) ) {
			return self::finding( $label, 'warn', __( 'Prices are marked as including tax while WooCommerce tax calculations are disabled.', 'codeatoz-checkout-health-monitor' ), $guidance );
		}
		if ( $enabled && ! in_array( get_option( 'woocommerce_tax_based_on', 'shipping' ), array( 'shipping', 'billing', 'base' ), true ) ) {
			return self::finding( $label, 'warn', __( 'WooCommerce tax calculations use an unrecognized address basis.', 'codeatoz-checkout-health-monitor' ), $guidance );
		}

		return self::finding(
			$label,
			$enabled ? 'unknown' : 'skipped',
			$enabled ? __( 'Taxes are enabled. No tax rates were calculated or requested.', 'codeatoz-checkout-health-monitor' ) : __( 'WooCommerce tax calculations are disabled.', 'codeatoz-checkout-health-monitor' ),
			$guidance
		);
	}

	/**
	 * Check the local scheduler API and WP-Cron setting.
	 *
	 * @return array
	 */
	private static function scheduler() {
		$label    = __( 'Scheduled actions', 'codeatoz-checkout-health-monitor' );
		$guidance = __( 'Review WooCommerce → Status → Scheduled Actions. If WP-Cron is disabled, confirm that your host runs scheduled jobs.', 'codeatoz-checkout-health-monitor' );

		if ( ! function_exists( 'as_next_scheduled_action' ) || ! did_action( 'action_scheduler_init' ) ) {
			return self::finding( $label, 'warn', __( 'Action Scheduler is not ready.', 'codeatoz-checkout-health-monitor' ), $guidance );
		}

		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			return self::finding( $label, 'warn', __( 'Action Scheduler is ready and WordPress request-driven cron is disabled.', 'codeatoz-checkout-health-monitor' ), $guidance );
		}

		return self::finding( $label, 'pass', __( 'Action Scheduler is ready and WordPress request-driven cron is enabled.', 'codeatoz-checkout-health-monitor' ), $guidance );
	}

	/**
	 * Create a finding with user-facing evidence and guidance.
	 *
	 * @param string $label Finding title.
	 * @param string $status Finding status.
	 * @param string $evidence Observed evidence.
	 * @param string $guidance Remediation and coverage.
	 * @return array
	 */
	private static function finding( $label, $status, $evidence, $guidance ) {
		return array(
			'label'    => $label,
			'status'   => $status,
			'evidence' => $evidence,
			'guidance' => $guidance,
		);
	}
}
