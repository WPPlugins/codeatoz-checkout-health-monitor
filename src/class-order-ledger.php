<?php
/**
 * Persistent ownership and idempotency for test orders.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- This plugin-owned ledger requires fresh reads and atomic conditional writes.
/**
 * Keeps run ownership independent of WooCommerce's order storage engine.
 */
final class Order_Ledger {
	/**
	 * Ledger schema version option.
	 */
	const SCHEMA = 'cazchm_order_ledger_schema';

	/**
	 * Install the schema when an operator first opts in to an order run.
	 *
	 * @return void
	 */
	public static function ensure() {
		if ( '2' === get_option( self::SCHEMA ) ) {
			return;
		}

		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE $table (
				run_id char(36) NOT NULL,
				proof char(36) NOT NULL,
				order_id bigint(20) unsigned DEFAULT NULL,
				refunded_minor bigint(20) unsigned NOT NULL DEFAULT 0,
				outcome varchar(16) NOT NULL,
				state varchar(16) NOT NULL,
				created_gmt datetime NOT NULL,
				PRIMARY KEY  (run_id),
				UNIQUE KEY order_id (order_id),
				KEY created_gmt (created_gmt)
			) $collate;"
		);
		if ( 'refunded_minor' === $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'refunded_minor' ) ) ) {
			update_option( self::SCHEMA, '2', false );
		}
	}

	/**
	 * Claim a signed run before creating anything in WooCommerce.
	 *
	 * @param string $run Run ID.
	 * @param string $proof Ownership proof.
	 * @param string $outcome Selected simulated outcome.
	 * @return bool
	 */
	public static function claim( $run, $proof, $outcome ) {
		global $wpdb;
		self::ensure();

		if ( ! self::ready() ) {
			return false;
		}

		return 1 === $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (run_id, proof, outcome, state, created_gmt) VALUES (%s, %s, %s, %s, %s)',
				self::table(),
				$run,
				$proof,
				$outcome,
				'running',
				current_time( 'mysql', true )
			)
		);
	}

	/**
	 * Give back a claim that created no order.
	 *
	 * @param string $run Run ID.
	 * @return void
	 */
	public static function unclaim( $run ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE run_id = %s AND state = %s AND order_id IS NULL', self::table(), $run, 'running' ) );
	}

	/**
	 * Commit the exact order ID to the ledger.
	 *
	 * @param string $run Run ID.
	 * @param string $proof Ownership proof.
	 * @param int    $order_id WooCommerce order ID.
	 * @param string $state State after binding.
	 * @return bool
	 */
	public static function bind( $run, $proof, $order_id, $state = 'recorded' ) {
		global $wpdb;

		return 1 === $wpdb->update(
			self::table(),
			array(
				'order_id' => $order_id,
				'state'    => $state,
			),
			array(
				'run_id' => $run,
				'proof'  => $proof,
				'state'  => 'running',
			),
			array( '%d', '%s' ),
			array( '%s', '%s', '%s' )
		);
	}

	/**
	 * Look up a claimed run by its server-side identifier.
	 *
	 * @param string $run Run ID.
	 * @return array|null
	 */
	public static function find( $run ) {
		if ( ! wp_is_uuid( $run, 4 ) || ! self::ready() ) {
			return null;
		}

		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT run_id, proof, order_id, outcome, state, created_gmt, refunded_minor FROM %i WHERE run_id = %s', self::table(), $run ), ARRAY_A );
	}

	/**
	 * List one page of recent runs. Ownership proofs stay in the ledger.
	 *
	 * @param int $page One-based page.
	 * @return array
	 */
	public static function recent( $page = 1 ) {
		if ( ! self::ready() ) {
			return array();
		}

		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare( 'SELECT run_id, order_id, outcome, state, created_gmt, refunded_minor FROM %i ORDER BY created_gmt DESC, run_id DESC LIMIT 50 OFFSET %d', self::table(), ( max( 1, (int) $page ) - 1 ) * 50 ),
			ARRAY_A
		);
	}

	/**
	 * Move a run from an expected state to a new state.
	 *
	 * @param string $run Run ID.
	 * @param string $expected Expected state.
	 * @param string $state New state.
	 * @return bool
	 */
	public static function transition( $run, $expected, $state ) {
		global $wpdb;
		return 1 === $wpdb->update(
			self::table(),
			array( 'state' => $state ),
			array(
				'run_id' => $run,
				'state'  => $expected,
			),
			array( '%s' ),
			array( '%s', '%s' )
		);
	}

	/**
	 * Atomically apply a mock refund to the current balance.
	 *
	 * @param string $run Run ID.
	 * @param int    $expected Prior simulated refund amount in cents.
	 * @param int    $total New simulated refund amount in cents.
	 * @return bool
	 */
	public static function record_refund( $run, $expected, $total ) {
		global $wpdb;

		return 1 === $wpdb->update(
			self::table(),
			array( 'refunded_minor' => $total ),
			array(
				'run_id'         => $run,
				'state'          => 'recorded',
				'outcome'        => 'success',
				'refunded_minor' => $expected,
			),
			array( '%d' ),
			array( '%s', '%s', '%s', '%d' )
		);
	}

	/**
	 * Upgrade an existing ledger on first use and avoid creating one for read-only sites.
	 *
	 * @return bool
	 */
	private static function ready() {
		if ( '1' === get_option( self::SCHEMA ) ) {
			self::ensure();
		}
		return '2' === get_option( self::SCHEMA );
	}

	/**
	 * Return the per-site ledger table name.
	 *
	 * @return string
	 */
	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'cazchm_order_ledger';
	}
}
