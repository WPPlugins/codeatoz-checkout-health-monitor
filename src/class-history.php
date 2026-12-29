<?php
/**
 * Site-local diagnostic history.
 *
 * @package CodeAtoZ\CheckoutHealth
 */

namespace CodeAtoZ\CheckoutHealth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records fixed diagnostic statuses without storing raw responses or customer data.
 */
final class History {
	/**
	 * Private WordPress post type.
	 */
	const TYPE = 'cazchm_run';

	/**
	 * Maximum number of reports retained.
	 */
	const LIMIT = 200;

	/**
	 * Reports older than this number of days are excluded and pruned.
	 */
	const RETENTION_DAYS = 30;

	/**
	 * Available local history retention windows.
	 */
	const RETENTION_CHOICES = array( 7, 30, 90 );
	const RETENTION_OPTION  = 'cazchm_history_days';

	/**
	 * Read a validated retention preference.
	 *
	 * @return int
	 */
	public static function retention_days() {
		$days = (int) get_option( self::RETENTION_OPTION, self::RETENTION_DAYS );
		return in_array( $days, self::RETENTION_CHOICES, true ) ? $days : self::RETENTION_DAYS;
	}

	/**
	 * Known diagnostic sources.
	 */
	const SOURCES = array( 'admin', 'cli', 'schedule', 'rest' );

	/**
	 * Supported finding statuses.
	 */
	const STATUSES = array( 'pass', 'fail', 'warn', 'unknown', 'skipped' );

	/**
	 * Register storage without public URLs, REST exposure or a generic editor.
	 *
	 * @return void
	 */
	public static function register() {
		register_post_type(
			self::TYPE,
			array(
				'label'               => __( 'Checkout diagnostic runs', 'codeatoz-checkout-health-monitor' ),
				'public'              => false,
				'publicly_queryable'  => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'query_var'           => false,
				'rewrite'             => false,
				'supports'            => false,
			)
		);
	}

	/**
	 * Record the outcome of one diagnostic scan.
	 *
	 * @param array  $findings Findings keyed by stable check ID.
	 * @param string $source Origin of the scan.
	 * @return int|\WP_Error
	 */
	public static function record( $findings, $source ) {
		$statuses = array();

		foreach ( $findings as $key => $finding ) {
			$status = $finding['status'] ?? '';
			if ( in_array( $status, self::STATUSES, true ) && preg_match( '/^[a-z_]{1,40}$/D', $key ) ) {
				$statuses[ $key ] = $status;
			}
		}

		if ( ! $statuses || ! in_array( $source, self::SOURCES, true ) ) {
			return new \WP_Error( 'cazchm_history_invalid', __( 'No valid diagnostic report was available to save.', 'codeatoz-checkout-health-monitor' ) );
		}

		$id = wp_insert_post(
			array(
				'post_type'    => self::TYPE,
				'post_status'  => 'private',
				'post_author'  => 0,
				'post_title'   => 'Checkout diagnostic',
				'post_content' => wp_slash(
					wp_json_encode(
						array(
							'source' => $source,
							'checks' => $statuses,
						)
					)
				),
			),
			true
		);

		if ( ! is_wp_error( $id ) ) {
			self::prune();
		}

		return $id;
	}

	/**
	 * Read recent reports within the retention window.
	 *
	 * @param int $limit Maximum reports to fetch.
	 * @return array
	 */
	public static function recent( $limit = 25 ) {
		$posts = get_posts(
			array(
				'post_type'      => self::TYPE,
				'post_status'    => 'private',
				'posts_per_page' => min( self::LIMIT, max( 1, (int) $limit ) ),
				'orderby'        => array(
					'date' => 'DESC',
					'ID'   => 'DESC',
				),
				'date_query'     => array(
					array(
						'column'    => 'post_date_gmt',
						'after'     => self::cutoff(),
						'inclusive' => true,
					),
				),
			)
		);

		return array_values( array_filter( array_map( array( self::class, 'from_post' ), $posts ) ) );
	}

	/**
	 * Read one private report within the site's retention window.
	 *
	 * @param int $id Requested report.
	 * @return array|null
	 */
	public static function report( $id ) {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || self::TYPE !== $post->post_type || 'private' !== $post->post_status ||
			get_post_time( 'U', true, $post ) < time() - self::retention_days() * DAY_IN_SECONDS ) {
			return null;
		}
		return self::from_post( $post );
	}

	/**
	 * Normalize a report to its safe fields.
	 *
	 * @param \WP_Post $post Stored report post.
	 * @return array|null
	 */
	private static function from_post( $post ) {
		$data = json_decode( $post->post_content, true );
		if ( ! in_array( $data['source'] ?? '', self::SOURCES, true ) || ! is_array( $data['checks'] ?? null ) ) {
			return null;
		}

		$checks = array_filter(
			$data['checks'],
			static function ( $status, $key ) {
				return in_array( $status, self::STATUSES, true ) && preg_match( '/^[a-z_]{1,40}$/D', $key );
			},
			ARRAY_FILTER_USE_BOTH
		);

		return array(
			'id'       => $post->ID,
			'date_utc' => get_post_time( 'c', true, $post ),
			'source'   => $data['source'],
			'counts'   => array_replace( array_fill_keys( self::STATUSES, 0 ), array_count_values( $checks ) ),
			'checks'   => $checks,
		);
	}

	/**
	 * Remove expired or excess reports in bounded batches.
	 *
	 * @return void
	 */
	private static function prune() {
		$query = array(
			'post_type'      => self::TYPE,
			'post_status'    => 'private',
			'fields'         => 'ids',
			'posts_per_page' => 25,
			'orderby'        => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
		);

		$expired = get_posts(
			$query + array(
				'date_query' => array(
					array(
						'column' => 'post_date_gmt',
						'before' => self::cutoff(),
					),
				),
			)
		);
		$excess  = get_posts( $query + array( 'offset' => self::LIMIT ) );

		foreach ( array_unique( array_merge( $expired, $excess ) ) as $id ) {
			if ( self::TYPE === get_post_type( $id ) ) {
				wp_delete_post( $id, true );
			}
		}
	}

	/**
	 * Return the UTC cutoff used for expiration.
	 *
	 * @return string
	 */
	private static function cutoff() {
		return gmdate( 'Y-m-d H:i:s', time() - self::retention_days() * DAY_IN_SECONDS );
	}
}
