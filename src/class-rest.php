<?php
/**
 * Authenticated checkout diagnostics API.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exposes reports and diagnostic runs to signed-in store managers.
 */
final class Rest {
	/**
	 * Versioned namespace for Free diagnostic routes.
	 */
	const NS = 'cazchm/v1';

	/**
	 * Register explicit permissions and validators for the diagnostic endpoints.
	 *
	 * @return void
	 */
	public static function register() {
		$read = array( self::class, 'can_read' );
		register_rest_route(
			self::NS,
			'/health',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $read,
				'callback'            => array( self::class, 'health' ),
			)
		);
		register_rest_route(
			self::NS,
			'/checks',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $read,
				'callback'            => array( self::class, 'checks' ),
			)
		);
		register_rest_route(
			self::NS,
			'/runs',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => $read,
					'callback'            => array( self::class, 'runs' ),
					'args'                => array(
						'limit' => array(
							'type'    => 'integer',
							'default' => 25,
							'minimum' => 1,
							'maximum' => History::LIMIT,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => array( self::class, 'can_run' ),
					'callback'            => array( self::class, 'run' ),
					'args'                => array(
						'mode' => array(
							'type'    => 'string',
							'default' => 'diagnostic',
							'enum'    => array( 'diagnostic' ),
						),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/runs/(?P<id>[1-9][0-9]*)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $read,
				'callback'            => array( self::class, 'report' ),
				'args'                => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/cleanup/preview',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => array( self::class, 'can_cleanup' ),
				'callback'            => array( self::class, 'cleanup_preview' ),
				'args'                => array(
					'page' => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
						'maximum' => 10000,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/cleanup/execute',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => array( self::class, 'can_cleanup' ),
				'callback'            => array( self::class, 'cleanup_execute' ),
				'args'                => array(
					'run_id'  => array(
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => static function ( $value ) {
							return is_string( $value ) && wp_is_uuid( $value, 4 );
						},
					),
					'confirm' => array(
						'type'     => 'boolean',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Limit access to store managers.
	 *
	 * @return bool
	 */
	public static function can_read() {
		return current_user_can( Admin::CAPABILITY );
	}

	/**
	 * Require a WordPress REST nonce for writes through this route.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return bool
	 */
	public static function can_run( $request ) {
		return self::can_read() && (bool) wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ), 'wp_rest' );
	}

	/**
	 * Require order-management permission and a WordPress REST nonce.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return bool
	 */
	public static function can_cleanup( $request ) {
		return Test_Orders::can_manage() && (bool) wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ), 'wp_rest' );
	}

	/**
	 * Read the latest stored report and current environment information.
	 *
	 * @return \WP_REST_Response
	 */
	public static function health() {
		$history = History::recent( 1 );
		return rest_ensure_response(
			array(
				'environment' => wp_get_environment_type(),
				'latest'      => $history[0] ?? null,
				'scheduler'   => Schedule::frequency(),
			)
		);
	}

	/**
	 * Return the currently supported local checks.
	 *
	 * @return \WP_REST_Response
	 */
	public static function checks() {
		$labels = array();
		foreach ( Diagnostics::scan() as $id => $finding ) {
			$labels[ $id ] = $finding['label'];
		}
		return rest_ensure_response( $labels );
	}

	/**
	 * Read diagnostic history and enforce a site-local record limit.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return \WP_REST_Response
	 */
	public static function runs( $request ) {
		return rest_ensure_response( History::recent( $request['limit'] ) );
	}

	/**
	 * Return a single diagnostic report inside the configured retention window.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function report( $request ) {
		$report = History::report( $request['id'] );
		return $report ? rest_ensure_response( $report ) : new WP_Error( 'cazchm_missing_report', __( 'Diagnostic report not found.', 'codeatoz-checkout-health-monitor' ), array( 'status' => 404 ) );
	}

	/**
	 * Perform a no-order scan and save its local report.
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function run() {
		$findings = Diagnostics::scan();
		$id       = History::record( $findings, 'rest' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$response = rest_ensure_response(
			array(
				'id'       => $id,
				'findings' => $findings,
			)
		);
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Preview verified test orders without exposing ownership proofs.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function cleanup_preview( $request ) {
		$preview = Test_Orders::cleanup_preview( $request['page'] );
		return is_wp_error( $preview ) ? $preview : rest_ensure_response( $preview );
	}

	/**
	 * Permanently remove one exact, verified test order after confirmation.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function cleanup_execute( $request ) {
		if ( true !== $request['confirm'] ) {
			return new WP_Error( 'cazchm_cleanup_confirmation', __( 'Explicit cleanup confirmation is required.', 'codeatoz-checkout-health-monitor' ), array( 'status' => 400 ) );
		}

		$result = Test_Orders::remove( $request['run_id'], true );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 409 ) );
			return $result;
		}
		return rest_ensure_response(
			array(
				'run_id'  => $request['run_id'],
				'removed' => true,
			)
		);
	}
}
