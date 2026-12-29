<?php
/**
 * Owned product fixture for supported staging sites.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

use Throwable;
use WC_Product;
use WC_Product_Simple;
use WP_REST_Request;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates or removes the single private, non-stock-managed fixture for this site.
 */
final class Fixture {
	/**
	 * Site registry option.
	 */
	const REGISTRY = 'cazchm_checkout_fixture';

	/**
	 * Durable exclusive claim for changes to the site registry.
	 */
	const LOCK = 'cazchm_checkout_fixture_lock';

	/**
	 * Protected metadata on the owned product.
	 */
	const MARKER = '_cazchm_fixture_proof';

	/**
	 * Keep the fixture out of shopper product views and purchases.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'woocommerce_is_purchasable', array( self::class, 'purchasable' ), 20, 2 );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'protect_store_api' ), 10, 3 );
	}

	/**
	 * Prevent a fixture from being bought through an ordinary cart.
	 *
	 * @param bool       $purchasable Current WooCommerce decision.
	 * @param WC_Product $product Product being checked.
	 * @return bool
	 */
	public static function purchasable( $purchasable, $product ) {
		$id = $product->get_id();
		return self::registered_product( $id ) ? Checkout_Test::fixture_allowed( $id ) : $purchasable;
	}

	/**
	 * Guard explicit Store API lookups, including versions that return hidden products by ID.
	 *
	 * @param mixed           $response Response prepared by another callback.
	 * @param array           $handler REST route handler.
	 * @param WP_REST_Request $request REST request.
	 * @return mixed
	 */
	public static function protect_store_api( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! preg_match( '#^/wc/store(?:/v[0-9]+)?/products/([^/]+)/?$#D', $request->get_route(), $matches ) || ! get_option( self::REGISTRY ) ) {
			return $response;
		}

		$selected = $matches[1];
		if ( ctype_digit( $selected ) ) {
			$id = (int) $selected;
		} else {
			$post = get_page_by_path( $selected, OBJECT, 'product' );
			$id   = (int) ( $post->ID ?? 0 );
		}

		if ( self::registered_product( $id ) ) {
			return new WP_Error( 'cazchm_fixture_not_found', __( 'Product not found.', 'codeatoz-checkout-health-monitor' ), array( 'status' => 404 ) );
		}

		return $response;
	}

	/**
	 * Match a registry product or a fixture marked during an interrupted creation.
	 *
	 * @param int $id Product ID.
	 * @return bool
	 */
	private static function registered_product( $id ) {
		$registry = get_option( self::REGISTRY );
		if ( $id < 1 || ! is_array( $registry ) ) {
			return false;
		}

		if ( isset( $registry['id'] ) ) {
			return $id === (int) $registry['id'];
		}

		$proof  = $registry['proof'] ?? '';
		$marker = get_post_meta( $id, self::MARKER, true );
		return is_string( $proof ) && wp_is_uuid( $proof, 4 ) && is_string( $marker ) && hash_equals( $proof, $marker );
	}

	/**
	 * Read the registered product with its ownership and invariants verified.
	 *
	 * @return WC_Product_Simple|WP_Error|null
	 */
	public static function owned() {
		$registry = get_option( self::REGISTRY, null );
		if ( null === $registry ) {
			return null;
		}

		$id    = (int) ( $registry['id'] ?? 0 );
		$proof = $registry['proof'] ?? '';
		if ( $id < 1 || ! is_string( $proof ) || ! wp_is_uuid( $proof, 4 ) ) {
			return self::unverified();
		}

		$product = wc_get_product( $id );
		if ( ! $product instanceof WC_Product_Simple ) {
			return self::unverified();
		}

		$marker = $product->get_meta( self::MARKER, true, 'edit' );
		if ( ! is_string( $marker ) || ! hash_equals( $proof, $marker ) || ! $product->get_virtual( 'edit' ) || $product->get_manage_stock( 'edit' ) || 'private' !== $product->get_status( 'edit' ) || 'hidden' !== $product->get_catalog_visibility( 'edit' ) ) {
			return self::unverified();
		}

		return $product;
	}

	/**
	 * Provision the fixture following explicit staging confirmation.
	 *
	 * @param bool $confirmed Whether the operator confirmed the environment.
	 * @return int|WP_Error
	 */
	public static function create( $confirmed ) {
		if ( ! self::allowed( $confirmed ) ) {
			return self::blocked();
		}
		if ( ! self::claim() ) {
			return self::busy();
		}

		try {
			$existing = self::owned();
			if ( is_wp_error( $existing ) ) {
				return $existing;
			}
			if ( $existing ) {
				return $existing->get_id();
			}

			$proof = wp_generate_uuid4();
			if ( ! add_option( self::REGISTRY, array( 'proof' => $proof ), '', false ) ) {
				return self::unverified();
			}

			$product = new WC_Product_Simple();
			$product->set_name( __( 'Checkout Health Monitor test fixture', 'codeatoz-checkout-health-monitor' ) );
			$product->set_status( 'private' );
			$product->set_catalog_visibility( 'hidden' );
			$product->set_virtual( true );
			$product->set_manage_stock( false );
			$product->set_tax_status( 'none' );
			$product->set_regular_price( '10' );
			$product->set_price( '10' );
			$product->update_meta_data( self::MARKER, $proof );
			$id = $product->save();

			// Retain the pending proof if a save or the registry update is interrupted.
			if ( $id < 1 || ! update_option(
				self::REGISTRY,
				array(
					'id'    => $id,
					'proof' => $proof,
				),
				false
			) ) {
				return self::unverified();
			}

			return $id;
		} catch ( Throwable $error ) {
			return self::unverified();
		} finally {
			delete_option( self::LOCK );
		}
	}

	/**
	 * Remove only the product verified by the registry and confirmation form.
	 *
	 * @param int  $id Product ID selected by the operator.
	 * @param bool $confirmed Whether the operator confirmed removal.
	 * @return true|WP_Error
	 */
	public static function remove( $id, $confirmed ) {
		if ( true !== $confirmed || ! current_user_can( Admin::CAPABILITY ) || ! current_user_can( 'delete_product', $id ) ) {
			return self::blocked();
		}
		if ( ! self::claim() ) {
			return self::busy();
		}

		try {
			$product = self::owned();
			if ( ! $product instanceof WC_Product_Simple || $product->get_id() !== $id ) {
				return self::unverified();
			}

			$product->delete( true );
			if ( get_post( $id ) || ! delete_option( self::REGISTRY ) ) {
				return self::unverified();
			}

			return true;
		} catch ( Throwable $error ) {
			return self::unverified();
		} finally {
			delete_option( self::LOCK );
		}
	}

	/**
	 * Check actor and environment before allowing changes.
	 *
	 * @param bool $confirmed Confirmation from the current operation.
	 * @return bool
	 */
	private static function allowed( $confirmed ) {
		return true === $confirmed && current_user_can( Admin::CAPABILITY ) && current_user_can( 'edit_products' ) && Dry_Run::test_mode_enabled();
	}

	/**
	 * Claim the site fixture exclusively using the option name's unique index.
	 *
	 * @return bool
	 */
	private static function claim() {
		global $wpdb;

		// A duplicate row must fail without modifying the current holder's claim.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)", self::LOCK, 'fixture_change', 'no' ) );
		if ( 1 === $inserted ) {
			wp_cache_delete( 'notoptions', 'options' );
			return true;
		}

		return false;
	}

	/**
	 * Error for a change without sufficient scope or permission.
	 *
	 * @return WP_Error
	 */
	private static function blocked() {
		return new WP_Error( 'cazchm_fixture_blocked', __( 'Creating a fixture requires permission, confirmation, and Checkout Test Mode. Verified cleanup remains available after Test Mode is disabled.', 'codeatoz-checkout-health-monitor' ) );
	}

	/**
	 * Error for an existing or interrupted fixture mutation.
	 *
	 * @return WP_Error
	 */
	private static function busy() {
		return new WP_Error( 'cazchm_fixture_busy', __( 'A fixture change is in progress or was interrupted. Verify the staging fixture before clearing the claim.', 'codeatoz-checkout-health-monitor' ) );
	}

	/**
	 * Error when ownership cannot be proved.
	 *
	 * @return WP_Error
	 */
	private static function unverified() {
		return new WP_Error( 'cazchm_fixture_unverified', __( 'The registered fixture could not be verified. Review its ownership before making any further changes.', 'codeatoz-checkout-health-monitor' ) );
	}
}
