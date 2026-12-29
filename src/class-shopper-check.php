<?php
/**
 * Guest shopper check through the store's own cart API.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

use WC_Product;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Visits this store as a signed-out shopper, up to but never including placing an order.
 */
final class Shopper_Check {
	/**
	 * Seconds to wait for each response from this site.
	 */
	const TIMEOUT = 10;

	/**
	 * Short-lived answer from the cart API.
	 */
	const API_STATUS = 'cazchm_cart_api_status';

	/**
	 * Settings that common gateways use for their test mode.
	 */
	const TEST_SETTINGS = array( 'testmode', 'test_mode', 'sandbox', 'sandbox_mode' );

	/**
	 * Run the page, cart, payment and delivery checks.
	 *
	 * @return array<string, array>
	 */
	public static function run() {
		$checks = array( 'pages' => self::pages() ) + self::cart();
		if ( 'warn' === $checks['pages']['status'] && $checks['pages'] === $checks['cart'] ) {
			$checks['cart'] = Monitor::result( 'skipped', __( 'Not checked, because the store could not be visited.', 'codeatoz-checkout-health-monitor' ) );
		}
		return $checks;
	}

	/**
	 * Ask the public cart API for an empty cart, and remember the answer for five minutes.
	 *
	 * @return string pass, fail or unknown.
	 */
	public static function cart_api_status() {
		$status = get_transient( self::API_STATUS );
		if ( ! in_array( $status, array( 'pass', 'fail', 'unknown' ), true ) ) {
			$problem = self::api_problem( self::api( 'GET', 'cart' ) );
			$status  = 'pass';
			if ( $problem ) {
				$status = self::unreachable() === $problem ? 'unknown' : 'fail';
			}
			set_transient( self::API_STATUS, $status, 5 * MINUTE_IN_SECONDS );
		}
		return $status;
	}

	/**
	 * Check that the cart and checkout pages exist and load for a guest.
	 *
	 * @return array
	 */
	private static function pages() {
		$url      = admin_url( 'admin.php?page=wc-settings&tab=advanced' );
		$findings = Diagnostics::scan();
		foreach ( array( 'cart', 'checkout', 'page_assignment' ) as $key ) {
			if ( 'fail' === $findings[ $key ]['status'] ) {
				return Monitor::result(
					'fail',
					$findings[ $key ]['label'] . ': ' . $findings[ $key ]['evidence'],
					__( 'Choose a published cart page and a published checkout page in the WooCommerce settings.', 'codeatoz-checkout-health-monitor' ),
					$url
				);
			}
		}

		$unreached = false;
		foreach ( array( 'cart', 'checkout' ) as $key ) {
			$reply = self::request( 'GET', get_permalink( wc_get_page_id( $key ) ) );
			$code  = (int) wp_remote_retrieve_response_code( $reply );
			if ( in_array( $code, array( 404, 500 ), true ) ) {
				return Monitor::result(
					'fail',
					sprintf(
						/* translators: 1: page name, 2: HTTP status code. */
						__( '%1$s: shoppers get error %2$d instead of the page.', 'codeatoz-checkout-health-monitor' ),
						$findings[ $key ]['label'],
						$code
					),
					404 === $code
						? __( 'Open Settings → Permalinks and choose Save Changes, then check again.', 'codeatoz-checkout-health-monitor' )
						: __( 'A plugin or theme is probably crashing the page. Look at WooCommerce → Status → Logs, and undo the most recent change if you can.', 'codeatoz-checkout-health-monitor' ),
					404 === $code ? admin_url( 'options-permalink.php' ) : admin_url( 'admin.php?page=wc-status&tab=logs' )
				);
			}
			$unreached = $unreached || $code < 200 || $code >= 400;
		}

		if ( $unreached ) {
			return self::unreachable();
		}
		return Monitor::result( 'pass', __( 'Your cart and checkout pages load for shoppers.', 'codeatoz-checkout-health-monitor' ) );
	}

	/**
	 * Put a real product in a temporary guest cart and read what a shopper is offered.
	 *
	 * @return array<string, array>
	 */
	private static function cart() {
		$enabled = self::enabled_gateways();
		$skipped = array(
			'payments' => self::payments( $enabled, null ),
			'delivery' => Monitor::result( 'skipped', __( 'Not checked, because the shopping cart check did not finish.', 'codeatoz-checkout-health-monitor' ) ),
		);

		$first  = self::api( 'GET', 'cart' );
		$broken = self::api_problem( $first );
		if ( $broken ) {
			return array( 'cart' => $broken ) + $skipped;
		}

		$token   = (string) wp_remote_retrieve_header( $first, 'cart-token' );
		$guest   = array(
			'Cart-Token' => $token,
			// Older WooCommerce versions need this as well as the cart token.
			'Nonce'      => (string) wp_remote_retrieve_header( $first, 'nonce' ),
		);
		$product = self::product();
		if ( ! $product || '' === $token ) {
			$message = $product
				? __( 'WooCommerce did not start a guest cart, so this check could not finish.', 'codeatoz-checkout-health-monitor' )
				: __( 'Not checked, because no product is for sale to guests. This is normal if shoppers must sign in before buying.', 'codeatoz-checkout-health-monitor' );
			return array( 'cart' => Monitor::result( $product ? 'warn' : 'skipped', $message, '', admin_url( 'edit.php?post_type=product' ) ) ) + $skipped;
		}

		$added = self::api(
			'POST',
			'cart/add-item',
			$guest,
			array(
				'id'       => $product->get_id(),
				'quantity' => max( 1, (int) $product->get_min_purchase_quantity() ),
			)
		);
		$cart  = self::body( $added );
		if ( empty( $cart['items'] ) ) {
			$broken = self::api_problem( $added );
			if ( ! $broken || 'fail' !== $broken['status'] || (int) wp_remote_retrieve_response_code( $added ) < 500 ) {
				$broken = Monitor::result(
					'warn',
					sprintf(
						/* translators: %s: product name. */
						__( 'A guest could not add “%s” to the cart.', 'codeatoz-checkout-health-monitor' ),
						$product->get_name()
					),
					__( 'This is normal if shoppers must sign in before buying. Otherwise, open the product in a private browser window and try to buy it.', 'codeatoz-checkout-health-monitor' ),
					$product->get_permalink()
				);
			}
			return array( 'cart' => $broken ) + $skipped;
		}

		$base = self::address();
		if ( ! empty( $cart['needs_shipping'] ) && $base ) {
			$located = self::body( self::api( 'POST', 'cart/update-customer', $guest, array( 'shipping_address' => $base ) ) );
			$cart    = empty( $located['items'] ) ? $cart : $located;
		}
		foreach ( $cart['items'] as $item ) {
			self::api( 'POST', 'cart/remove-item', $guest, array( 'key' => $item['key'] ?? '' ) );
		}

		return array(
			'cart'     => Monitor::result(
				'pass',
				sprintf(
					/* translators: %s: product name. */
					__( 'A guest can add “%s” to the cart.', 'codeatoz-checkout-health-monitor' ),
					$product->get_name()
				)
			),
			'payments' => self::payments( $enabled, $cart ),
			'delivery' => self::delivery( $cart, $base, $product ),
		);
	}

	/**
	 * Decide whether the shopper is offered a way to pay.
	 *
	 * @param array      $enabled Titles of gateways that are turned on, keyed by ID.
	 * @param array|null $cart Cart response, or null when it was unavailable.
	 * @return array
	 */
	private static function payments( $enabled, $cart ) {
		if ( ! $enabled ) {
			return self::no_payment( __( 'Every payment method is turned off, so nobody can pay.', 'codeatoz-checkout-health-monitor' ) );
		}
		if ( $cart && isset( $cart['payment_methods'] ) && (int) ( $cart['totals']['total_price'] ?? 0 ) > 0 ) {
			if ( ! array_diff( (array) $cart['payment_methods'], array( 'cazchm_mock' ) ) ) {
				return self::no_payment( __( 'Payment methods are turned on, but none is offered to a guest who is ready to pay.', 'codeatoz-checkout-health-monitor' ) );
			}
			$enabled = array_intersect_key( $enabled, array_flip( $cart['payment_methods'] ) );
		}

		$testing = 'production' === wp_get_environment_type() ? self::test_mode_gateways() : array();
		if ( $testing ) {
			return Monitor::result(
				'warn',
				sprintf(
					/* translators: %s: payment method name or list of names. */
					__( 'Still in test mode: %s. Shoppers cannot make real payments with it.', 'codeatoz-checkout-health-monitor' ),
					wp_sprintf( '%l', $testing )
				),
				__( 'Switch it to live mode in the payment settings.', 'codeatoz-checkout-health-monitor' ),
				admin_url( 'admin.php?page=wc-settings&tab=checkout' )
			);
		}

		if ( ! $cart ) {
			return Monitor::result( 'unknown', __( 'Payment methods are turned on, but the plugin could not confirm that shoppers see them.', 'codeatoz-checkout-health-monitor' ) );
		}
		if ( ! $enabled ) {
			return Monitor::result( 'pass', __( 'Shoppers are offered a way to pay.', 'codeatoz-checkout-health-monitor' ) );
		}
		return Monitor::result(
			'pass',
			sprintf(
				/* translators: %s: payment method name or list of names. */
				__( 'Shoppers can choose: %s.', 'codeatoz-checkout-health-monitor' ),
				wp_sprintf( '%l', array_values( $enabled ) )
			)
		);
	}

	/**
	 * Decide whether the shopper is offered a delivery option.
	 *
	 * @param array      $cart Cart response.
	 * @param array      $base Test address in the store's own country.
	 * @param WC_Product $product Product used for the check.
	 * @return array
	 */
	private static function delivery( $cart, $base, $product ) {
		if ( empty( $cart['needs_shipping'] ) ) {
			return Monitor::result( 'skipped', __( 'The tested product does not need delivery.', 'codeatoz-checkout-health-monitor' ) );
		}
		if ( ! $base ) {
			return Monitor::result( 'skipped', __( 'Your store does not deliver to its own country, so there was no address to test.', 'codeatoz-checkout-health-monitor' ) );
		}

		$rates = 0;
		foreach ( (array) ( $cart['shipping_rates'] ?? array() ) as $package ) {
			$rates += count( (array) ( $package['shipping_rates'] ?? array() ) );
		}
		if ( $rates ) {
			return Monitor::result(
				'pass',
				sprintf(
					/* translators: %d: number of delivery options. */
					_n( 'Shoppers in your country see %d delivery option.', 'Shoppers in your country see %d delivery options.', $rates, 'codeatoz-checkout-health-monitor' ),
					$rates
				)
			);
		}

		$settings = admin_url( 'admin.php?page=wc-settings&tab=shipping' );
		if ( empty( $base['postcode'] ) ) {
			return Monitor::result(
				'warn',
				__( 'No delivery option appeared, but your store address has no postcode, so this may be a false alarm.', 'codeatoz-checkout-health-monitor' ),
				__( 'Add your full store address in the WooCommerce general settings, then check again.', 'codeatoz-checkout-health-monitor' ),
				admin_url( 'admin.php?page=wc-settings&tab=general' )
			);
		}
		return Monitor::result(
			'fail',
			sprintf(
				/* translators: %s: product name. */
				__( 'No delivery option is offered for “%s” to an address in your own country, so shoppers cannot finish the order.', 'codeatoz-checkout-health-monitor' ),
				$product->get_name()
			),
			__( 'Add a shipping method with a cost to the zone that covers your country.', 'codeatoz-checkout-health-monitor' ),
			$settings
		);
	}

	/**
	 * Report that shoppers have no way to pay.
	 *
	 * @param string $evidence What was observed.
	 * @return array
	 */
	private static function no_payment( $evidence ) {
		return Monitor::result(
			'fail',
			$evidence,
			__( 'Turn on at least one payment method and check its settings.', 'codeatoz-checkout-health-monitor' ),
			admin_url( 'admin.php?page=wc-settings&tab=checkout' )
		);
	}

	/**
	 * Titles of the gateways that are turned on, without the plugin's mock gateway.
	 *
	 * @return array<string, string>
	 */
	private static function enabled_gateways() {
		$titles = array();
		foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
			if ( 'yes' === $gateway->enabled && 'cazchm_mock' !== $gateway->id ) {
				$titles[ $gateway->id ] = self::gateway_title( $gateway->id );
			}
		}
		return $titles;
	}

	/**
	 * Name a gateway the way the store manager sees it.
	 *
	 * @param string $id Gateway ID.
	 * @return string
	 */
	public static function gateway_title( $id ) {
		$gateway = WC()->payment_gateways()->payment_gateways()[ $id ] ?? null;
		$title   = $gateway ? wp_strip_all_tags( (string) ( $gateway->get_method_title() ? $gateway->get_method_title() : $gateway->title ) ) : '';
		return '' === $title ? $id : $title;
	}

	/**
	 * Find enabled gateways that say they are in test mode.
	 *
	 * @return string[]
	 */
	private static function test_mode_gateways() {
		$titles = array();
		foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
			if ( 'yes' !== $gateway->enabled || 'cazchm_mock' === $gateway->id || ! is_array( $gateway->settings ) ) {
				continue;
			}
			foreach ( self::TEST_SETTINGS as $setting ) {
				if ( 'yes' === ( $gateway->settings[ $setting ] ?? '' ) ) {
					$titles[] = self::gateway_title( $gateway->id );
					break;
				}
			}
		}
		return array_values( array_unique( $titles ) );
	}

	/**
	 * Choose a popular product that a guest should be able to buy.
	 *
	 * @return WC_Product|null
	 */
	private static function product() {
		// Prices and buying can depend on who is signed in, so choose as a guest.
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		try {
			return self::guest_product();
		} finally {
			wp_set_current_user( $user );
		}
	}

	/**
	 * Find a product, or one exact variation, that is for sale to the current user.
	 *
	 * @return WC_Product|null
	 */
	private static function guest_product() {
		$ids = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => 30,
				'fields'         => 'ids',
				'orderby'        => array(
					'meta_value_num' => 'DESC',
					'ID'             => 'DESC',
				),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One bounded background query.
				'meta_key'       => 'total_sales',
			)
		);
		$choice = null;
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( $product && $product->is_type( 'variable' ) ) {
				$product = self::variation( $product );
			}
			if ( ! $product || ! $product->is_type( array( 'simple', 'variation' ) ) || ! self::for_sale( $product ) ) {
				continue;
			}
			if ( $product->needs_shipping() ) {
				return $product;
			}
			$choice = $choice ?? $product;
		}
		return $choice;
	}

	/**
	 * Choose a variation that needs no further choices from the shopper.
	 *
	 * @param WC_Product $parent_product Variable product.
	 * @return WC_Product|null
	 */
	private static function variation( $parent_product ) {
		foreach ( array_slice( $parent_product->get_children(), 0, 10 ) as $id ) {
			$variation = wc_get_product( $id );
			if ( $variation && 'publish' === $variation->get_status() && ! in_array( '', $variation->get_attributes(), true ) && self::for_sale( $variation ) ) {
				return $variation;
			}
		}
		return null;
	}

	/**
	 * Whether a product has a price, is in stock and can be bought.
	 *
	 * @param WC_Product $product Product.
	 * @return bool
	 */
	private static function for_sale( $product ) {
		return $product->is_purchasable() && $product->is_in_stock() && (float) $product->get_price() > 0;
	}

	/**
	 * Use the store's own address for the delivery check.
	 *
	 * @return array Empty when the store does not deliver to its own country.
	 */
	private static function address() {
		$countries = WC()->countries;
		$country   = $countries->get_base_country();
		if ( ! isset( $countries->get_shipping_countries()[ $country ] ) ) {
			return array();
		}
		return array(
			'country'   => $country,
			'state'     => $countries->get_base_state(),
			'postcode'  => $countries->get_base_postcode(),
			'city'      => $countries->get_base_city(),
			'address_1' => $countries->get_base_address(),
		);
	}

	/**
	 * Call the public cart API as a guest.
	 *
	 * @param string $method HTTP method.
	 * @param string $route Route within the Store API.
	 * @param array  $headers Headers that identify the guest cart.
	 * @param array  $data Request data.
	 * @return array|\WP_Error
	 */
	private static function api( $method, $route, $headers = array(), $data = array() ) {
		return self::request( $method, rest_url( 'wc/store/v1/' . $route ), $headers, $data );
	}

	/**
	 * Send one signed-out request to this same site.
	 *
	 * @param string $method HTTP method.
	 * @param string $url Address on this site.
	 * @param array  $headers Extra headers.
	 * @param array  $data Request data.
	 * @return array|\WP_Error
	 */
	private static function request( $method, $url, $headers = array(), $data = array() ) {
		return wp_remote_request(
			$url,
			array(
				'method'      => $method,
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'cookies'     => array(),
				'headers'     => $headers + array( 'Cache-Control' => 'no-cache' ),
				'user-agent'  => 'CheckoutHealthMonitor/' . Plugin::VERSION,
				'body'        => $data ? $data : null,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter for requests to the same site.
			)
		);
	}

	/**
	 * Decode a cart response.
	 *
	 * @param array|\WP_Error $reply HTTP reply.
	 * @return array
	 */
	private static function body( $reply ) {
		$data = json_decode( wp_remote_retrieve_body( $reply ), true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Tell a broken cart API apart from a firewall that only blocks this check.
	 *
	 * @param array|\WP_Error $reply HTTP reply.
	 * @return array|null
	 */
	private static function api_problem( $reply ) {
		$code = (int) wp_remote_retrieve_response_code( $reply );
		$data = self::body( $reply );
		if ( 200 === $code && isset( $data['items'] ) ) {
			return null;
		}

		$answered = isset( $data['code'] ) || in_array( $code, array( 404, 500 ), true );
		if ( ! $answered ) {
			return self::unreachable();
		}

		$blocks = has_block( 'woocommerce/checkout', wc_get_page_id( 'checkout' ) );
		if ( $blocks ) {
			/* translators: %d: HTTP status code. */
			$message = __( 'The WooCommerce cart service answers with error %d. Your checkout page needs it, so shoppers cannot order.', 'codeatoz-checkout-health-monitor' );
		} else {
			/* translators: %d: HTTP status code. */
			$message = __( 'The WooCommerce cart service answers with error %d. Your classic checkout may still work, but express payment buttons may not.', 'codeatoz-checkout-health-monitor' );
		}
		return Monitor::result(
			$blocks ? 'fail' : 'warn',
			sprintf( $message, $code ),
			__( 'Check security plugins for a setting that blocks the REST API for visitors, and allow “wc/store”.', 'codeatoz-checkout-health-monitor' ),
			admin_url( 'plugins.php' )
		);
	}

	/**
	 * Say plainly that the store could not be visited from its own server.
	 *
	 * @return array
	 */
	private static function unreachable() {
		return Monitor::result(
			'warn',
			__( 'Your server could not visit its own store, so the plugin cannot see what shoppers see. Shoppers may not be affected.', 'codeatoz-checkout-health-monitor' ),
			__( 'Ask your host to allow “loopback requests”, or allow this server in your firewall. Tools → Site Health shows more detail.', 'codeatoz-checkout-health-monitor' ),
			admin_url( 'site-health.php' )
		);
	}
}
