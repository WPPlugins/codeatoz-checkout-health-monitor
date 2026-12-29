<?php
/**
 * Time-ordered WooCommerce configuration and software changes.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores component identifiers and setting names without storing values.
 */
final class Change_Log {
	/**
	 * Private event post type.
	 */
	const TYPE = 'cazchm_change';

	/**
	 * Repeated changes to the same item within this time count as one.
	 */
	const REPEAT = 10 * MINUTE_IN_SECONDS;

	/**
	 * Checkout-related option keys that can be recorded without recording values.
	 */
	const OPTIONS = array(
		'woocommerce_cart_page_id',
		'woocommerce_checkout_page_id',
		'woocommerce_myaccount_page_id',
		'woocommerce_currency',
		'woocommerce_default_country',
		'woocommerce_allowed_countries',
		'woocommerce_ship_to_countries',
		'woocommerce_calc_taxes',
		'woocommerce_prices_include_tax',
		'woocommerce_enable_guest_checkout',
		'woocommerce_enable_signup_and_login_from_checkout',
		'woocommerce_coming_soon',
		'permalink_structure',
	);

	/**
	 * Register private storage, change sources and the admin screen.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'init', array( self::class, 'register_storage' ) );
		add_action( 'added_option', array( self::class, 'option_changed' ) );
		add_action( 'updated_option', array( self::class, 'option_changed' ) );
		add_action( 'deleted_option', array( self::class, 'option_changed' ) );
		add_action( 'activated_plugin', array( self::class, 'plugin_activated' ) );
		add_action( 'deactivated_plugin', array( self::class, 'plugin_deactivated' ) );
		add_action( 'switch_theme', array( self::class, 'theme_switched' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( self::class, 'upgraded' ), 10, 2 );
		add_action( 'woocommerce_shipping_zone_method_added', array( self::class, 'shipping_changed' ), 10, 2 );
		add_action( 'woocommerce_shipping_zone_method_deleted', array( self::class, 'shipping_changed' ), 10, 2 );
		add_action( 'woocommerce_shipping_zone_method_status_toggled', array( self::class, 'shipping_changed' ), 10, 2 );
		add_action( 'post_updated', array( self::class, 'page_updated' ), 10, 3 );
	}

	/**
	 * Register the private post type for per-site events.
	 *
	 * @return void
	 */
	public static function register_storage() {
		register_post_type(
			self::TYPE,
			array(
				'label'              => __( 'Checkout changes', 'codeatoz-checkout-health-monitor' ),
				'public'             => false,
				'publicly_queryable' => false,
				'show_ui'            => false,
				'show_in_rest'       => false,
				'rewrite'            => false,
				'query_var'          => false,
				'supports'           => false,
			)
		);
	}

	/**
	 * Record a known setting name. WordPress does not pass values to this callback.
	 *
	 * @param string $option Changed option.
	 * @return void
	 */
	public static function option_changed( $option ) {
		if ( in_array( $option, self::OPTIONS, true ) ) {
			self::record( 'setting', $option );
			return;
		}

		// Some gateways refresh tokens in their settings, so only count changes made by a store manager.
		if ( ! preg_match( '/^woocommerce_([a-zA-Z0-9_-]+)_settings$/D', $option, $match ) || ! did_action( 'woocommerce_init' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( preg_match( '/^(.+)_[0-9]+$/D', $match[1], $instance ) && isset( WC()->shipping()->get_shipping_methods()[ $instance[1] ] ) ) {
			self::record( 'shipping', $instance[1] );
		} elseif ( isset( WC()->payment_gateways()->payment_gateways()[ $match[1] ] ) ) {
			self::record( 'payment', $match[1] );
		}
	}

	/**
	 * Record that a delivery method was added, removed, or switched on or off.
	 *
	 * @param int    $instance Method instance.
	 * @param string $method Method ID.
	 * @return void
	 */
	public static function shipping_changed( $instance, $method ) {
		self::record( 'shipping', $method );
	}

	/**
	 * Record an edit to the assigned cart or checkout page, without its content.
	 *
	 * @param int      $id Page ID.
	 * @param \WP_Post $after Page after the edit.
	 * @param \WP_Post $before Page before the edit.
	 * @return void
	 */
	public static function page_updated( $id, $after, $before ) {
		if ( 'page' !== $after->post_type || ( $after->post_content === $before->post_content && $after->post_status === $before->post_status && $after->post_name === $before->post_name ) ) {
			return;
		}
		foreach ( array( 'cart', 'checkout' ) as $page ) {
			if ( wc_get_page_id( $page ) === $id ) {
				self::record( 'page', $page );
			}
		}
	}

	/**
	 * Record a plugin activation.
	 *
	 * @param string $plugin Plugin file.
	 * @return void
	 */
	public static function plugin_activated( $plugin ) {
		self::record( 'plugin-on', $plugin );
	}

	/**
	 * Record a plugin deactivation.
	 *
	 * @param string $plugin Plugin file.
	 * @return void
	 */
	public static function plugin_deactivated( $plugin ) {
		self::record( 'plugin-off', $plugin );
	}

	/**
	 * Record the new theme stylesheet identifier.
	 *
	 * @param string   $name New theme name.
	 * @param WP_Theme $theme New theme.
	 * @return void
	 */
	public static function theme_switched( $name, $theme ) {
		self::record( 'theme-switch', $theme->get_stylesheet() );
	}

	/**
	 * Record a completed WordPress update and its affected components.
	 *
	 * @param object $upgrader WordPress upgrader.
	 * @param array  $details Update details.
	 * @return void
	 */
	public static function upgraded( $upgrader, $details ) {
		if ( 'update' !== ( $details['action'] ?? '' ) ) {
			return;
		}

		$type = $details['type'] ?? '';
		if ( 'core' === $type ) {
			self::record( 'core-update', 'WordPress' );
		} elseif ( in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			$components = $details[ $type . 's' ] ?? array( $details[ $type ] ?? '' );
			foreach ( array_slice( (array) $components, 0, 100 ) as $component ) {
				self::record( $type . '-update', $component );
			}
		}
	}

	/**
	 * Save and prune plugin-owned event data.
	 *
	 * @param string $type Event category.
	 * @param string $identifier Valid source identifier.
	 * @return void
	 */
	private static function record( $type, $identifier ) {
		if ( ! post_type_exists( self::TYPE ) || ! is_string( $identifier ) ||
			! preg_match( '#^[a-zA-Z0-9_.-]+(?:/[a-zA-Z0-9_.-]+)?$#D', $identifier ) ||
			strlen( $identifier ) > 150 || str_contains( $identifier, '..' ) ) {
			return;
		}

		foreach ( self::between( time() - self::REPEAT, time(), 30 ) as $recent ) {
			if ( $identifier === $recent->post_title && $type === $recent->post_content ) {
				return;
			}
		}

		$id = wp_insert_post(
			array(
				'post_type'    => self::TYPE,
				'post_status'  => 'private',
				'post_author'  => 0,
				'post_title'   => $identifier,
				'post_content' => $type,
			),
			true
		);

		if ( is_wp_error( $id ) ) {
			return;
		}

		// Keep background housekeeping bounded even after bulk updates.
		$old = get_posts(
			array(
				'post_type'      => self::TYPE,
				'post_status'    => 'private',
				'fields'         => 'ids',
				'posts_per_page' => 10,
				'offset'         => 200,
				'orderby'        => array(
					'date' => 'DESC',
					'ID'   => 'DESC',
				),
			)
		);
		foreach ( $old as $old_id ) {
			if ( self::TYPE === get_post_type( $old_id ) ) {
				wp_delete_post( $old_id, true );
			}
		}

		/**
		 * Fires after a safe checkout-related change has been saved.
		 *
		 * @since 0.12.0
		 * @param int    $id Event ID.
		 * @param string $type Event category.
		 * @param string $identifier Component identifier or setting name.
		 */
		do_action( 'cazchm_change_recorded', $id, $type, $identifier );
	}

	/**
	 * Query the latest private checkout-related changes.
	 *
	 * @param int $limit Maximum number of changes to retrieve.
	 * @return WP_Post[]
	 */
	public static function recent( $limit = 30 ) {
		return get_posts(
			array(
				'post_type'      => self::TYPE,
				'post_status'    => 'private',
				'posts_per_page' => min( 30, max( 1, $limit ) ),
				'orderby'        => array(
					'date' => 'DESC',
					'ID'   => 'DESC',
				),
			)
		);
	}

	/**
	 * Query changes saved within a period, newest first.
	 *
	 * @param int $from Start time.
	 * @param int $to End time.
	 * @param int $limit Maximum number of changes to retrieve.
	 * @return WP_Post[]
	 */
	public static function between( $from, $to, $limit ) {
		return get_posts(
			array(
				'post_type'      => self::TYPE,
				'post_status'    => 'private',
				'posts_per_page' => min( 30, max( 1, $limit ) ),
				'orderby'        => array(
					'date' => 'DESC',
					'ID'   => 'DESC',
				),
				'date_query'     => array(
					array(
						'column'    => 'post_date_gmt',
						'after'     => gmdate( 'Y-m-d H:i:s', $from ),
						'before'    => gmdate( 'Y-m-d H:i:s', $to ),
						'inclusive' => true,
					),
				),
			)
		);
	}

	/**
	 * Describe a saved change in plain words.
	 *
	 * @param WP_Post $event Saved change.
	 * @param bool    $dated Whether to add how long ago it happened.
	 * @return string
	 */
	public static function describe( $event, $dated = true ) {
		$formats = array(
			/* translators: %s: setting name. */
			'setting'       => __( 'Setting changed: %s', 'codeatoz-checkout-health-monitor' ),
			/* translators: %s: payment method name. */
			'payment'       => __( 'Payment settings changed: %s', 'codeatoz-checkout-health-monitor' ),
			/* translators: %s: delivery method name. */
			'shipping'      => __( 'Delivery method changed: %s', 'codeatoz-checkout-health-monitor' ),
			/* translators: %s: page name. */
			'page'          => __( 'Page edited: %s', 'codeatoz-checkout-health-monitor' ),
			/* translators: %s: plugin name. */
			'plugin-on'     => __( 'Plugin turned on: %s', 'codeatoz-checkout-health-monitor' ),
			/* translators: %s: plugin name. */
			'plugin-off'    => __( 'Plugin turned off: %s', 'codeatoz-checkout-health-monitor' ),
			/* translators: %s: plugin name. */
			'plugin-update' => __( 'Plugin updated: %s', 'codeatoz-checkout-health-monitor' ),
			/* translators: %s: theme name. */
			'theme-switch'  => __( 'Theme switched to: %s', 'codeatoz-checkout-health-monitor' ),
			/* translators: %s: theme name. */
			'theme-update'  => __( 'Theme updated: %s', 'codeatoz-checkout-health-monitor' ),
			/* translators: %s: the word WordPress. */
			'core-update'   => __( 'Updated: %s', 'codeatoz-checkout-health-monitor' ),
		);
		$text    = sprintf( $formats[ $event->post_content ] ?? '%s', self::name( $event->post_content, $event->post_title ) );
		if ( ! $dated ) {
			return $text;
		}
		/* translators: 1: description of a change, 2: length of time, such as "20 minutes". */
		return sprintf( __( '%1$s (%2$s ago)', 'codeatoz-checkout-health-monitor' ), $text, human_time_diff( get_post_time( 'U', true, $event ) ) );
	}

	/**
	 * Turn a saved identifier into the name a store manager knows.
	 *
	 * @param string $type Change type.
	 * @param string $identifier Saved identifier.
	 * @return string
	 */
	private static function name( $type, $identifier ) {
		if ( str_starts_with( $type, 'plugin' ) ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$name = get_plugins()[ $identifier ]['Name'] ?? '';
		} elseif ( str_starts_with( $type, 'theme' ) ) {
			$name = wp_get_theme( $identifier )->get( 'Name' );
		} elseif ( 'payment' === $type ) {
			$name = Shopper_Check::gateway_title( $identifier );
		} elseif ( 'shipping' === $type ) {
			$method = WC()->shipping()->get_shipping_methods()[ $identifier ] ?? null;
			$name   = $method ? $method->get_method_title() : '';
		} elseif ( 'page' === $type ) {
			$name = 'cart' === $identifier ? __( 'Cart', 'codeatoz-checkout-health-monitor' ) : __( 'Checkout', 'codeatoz-checkout-health-monitor' );
		} else {
			$name = self::setting_names()[ $identifier ] ?? '';
		}
		return $name ? wp_strip_all_tags( $name ) : $identifier;
	}

	/**
	 * Names for the tracked settings.
	 *
	 * @return array<string, string>
	 */
	private static function setting_names() {
		return array(
			'woocommerce_cart_page_id'          => __( 'Cart page', 'codeatoz-checkout-health-monitor' ),
			'woocommerce_checkout_page_id'      => __( 'Checkout page', 'codeatoz-checkout-health-monitor' ),
			'woocommerce_myaccount_page_id'     => __( 'My account page', 'codeatoz-checkout-health-monitor' ),
			'woocommerce_currency'              => __( 'Currency', 'codeatoz-checkout-health-monitor' ),
			'woocommerce_default_country'       => __( 'Store country', 'codeatoz-checkout-health-monitor' ),
			'woocommerce_allowed_countries'     => __( 'Selling locations', 'codeatoz-checkout-health-monitor' ),
			'woocommerce_ship_to_countries'     => __( 'Shipping locations', 'codeatoz-checkout-health-monitor' ),
			'woocommerce_calc_taxes'            => __( 'Taxes on or off', 'codeatoz-checkout-health-monitor' ),
			'woocommerce_prices_include_tax'    => __( 'Prices with or without tax', 'codeatoz-checkout-health-monitor' ),
			'woocommerce_enable_guest_checkout' => __( 'Guest checkout', 'codeatoz-checkout-health-monitor' ),
			'woocommerce_enable_signup_and_login_from_checkout' => __( 'Account creation during checkout', 'codeatoz-checkout-health-monitor' ),
			'woocommerce_coming_soon'           => __( 'Store visibility', 'codeatoz-checkout-health-monitor' ),
			'permalink_structure'               => __( 'Permalinks', 'codeatoz-checkout-health-monitor' ),
		);
	}
}
