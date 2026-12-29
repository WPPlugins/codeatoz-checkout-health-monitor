<?php
/**
 * Explicit same-site HTTP observations for assigned checkout pages.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Observes response status, duration and cache hints with a signed-out HEAD request.
 */
final class Page_Probe {
	/**
	 * Probe the two assigned storefront pages on explicit request.
	 *
	 * @return array|WP_Error
	 */
	public static function run() {
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			return new WP_Error( 'cazchm_probe_access', __( 'Store management permission is required to probe checkout pages.', 'codeatoz-checkout-health-monitor' ) );
		}

		$origin = self::origin( home_url() );
		return array(
			'cart'     => self::observe( wc_get_page_id( 'cart' ), $origin ),
			'checkout' => self::observe( wc_get_page_id( 'checkout' ), $origin ),
		);
	}

	/**
	 * Observe one published same-origin page with a bounded HTTP request.
	 *
	 * @param int        $page_id Configured page ID.
	 * @param array|null $origin Allowed site origin.
	 * @return array
	 */
	private static function observe( $page_id, $origin ) {
		$page = $page_id > 0 ? get_post( $page_id ) : null;
		if ( ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status || '' !== $page->post_password ) {
			return array( 'state' => 'missing' );
		}

		$url = get_permalink( $page );
		if ( ! $origin || ! $url || self::origin( $url ) !== $origin ) {
			return array( 'state' => 'outside' );
		}

		$query = wp_parse_url( $url, PHP_URL_QUERY );
		if ( $query && 'page_id=' . $page_id !== $query ) {
			return array( 'state' => 'query' );
		}

		$start = hrtime( true );
		$reply = wp_safe_remote_head(
			$url,
			array(
				'timeout'             => 3,
				'redirection'         => 0,
				'cookies'             => array(),
				'sslverify'           => true,
				'limit_response_size' => 1024,
			)
		);

		$duration = (int) round( ( hrtime( true ) - $start ) / 1000000 );
		$code     = (int) wp_remote_retrieve_response_code( $reply );
		if ( $code < 100 || $code > 599 ) {
			return array(
				'state'       => 'unavailable',
				'duration_ms' => $duration,
			);
		}
		return array(
			'state'       => 'observed',
			'http_code'   => $code,
			'duration_ms' => $duration,
			'cache_hint'  => self::cache_hint( $reply ),
		);
	}

	/**
	 * Normalize scheme, host and port without retaining credentials.
	 *
	 * @param string $url Configured URL or page permalink.
	 * @return array|null
	 */
	private static function origin( $url ) {
		$parsed = wp_parse_url( $url );
		$scheme = strtolower( $parsed['scheme'] ?? '' );
		if ( empty( $parsed['host'] ) || isset( $parsed['user'] ) || isset( $parsed['pass'] ) || ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return null;
		}
		return array( $scheme, strtolower( $parsed['host'] ), $parsed['port'] ?? ( 'https' === $scheme ? 443 : 80 ) );
	}

	/**
	 * Reduce cache headers to a predefined hint without collecting raw values.
	 *
	 * @param array $reply WordPress HTTP response.
	 * @return string
	 */
	private static function cache_hint( $reply ) {
		$age     = wp_remote_retrieve_header( $reply, 'age' );
		$cache   = wp_remote_retrieve_header( $reply, 'x-cache' );
		$cf      = wp_remote_retrieve_header( $reply, 'cf-cache-status' );
		$control = wp_remote_retrieve_header( $reply, 'cache-control' );
		if ( ( is_string( $age ) && ctype_digit( $age ) && (int) $age > 0 ) || ( is_string( $cache ) && preg_match( '/\bhit\b/i', $cache ) ) || ( is_string( $cf ) && 'hit' === strtolower( trim( $cf ) ) ) ) {
			return 'cache-hit';
		}
		if ( is_string( $control ) && preg_match( '/(?:^|,)\s*(?:public|s-maxage\s*=\s*[1-9][0-9]*)\s*(?:,|$)/i', $control ) ) {
			return 'shared-cache';
		}
		if ( is_string( $control ) && preg_match( '/(?:^|,)\s*(?:private|no-store)\s*(?:,|$)/i', $control ) ) {
			return 'private';
		}
		return 'unknown';
	}
}
