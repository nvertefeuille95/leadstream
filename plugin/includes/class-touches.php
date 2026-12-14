<?php
/**
 * Multi-touch attribution storage. Every visit that arrives from outside
 * the site (a UTM-tagged, click-ID-tagged or external-referrer URL, or a
 * Direct visit with no referrer at all) writes a row to the touches table,
 * keyed by a long-lived visitor UUID. Submissions JOIN touches by
 * visitor_id at conversion time to apply the configured attribution model.
 *
 * A Direct visit keeps its raw direct/direct source. Where Recovery can say
 * where it really came from, the recovered_* and recovery_* columns hold
 * that answer.
 *
 * Dedup strategy: touch_id is a deterministic hash of
 * (visitor_id, source, medium, campaign, click_id, recovered source,
 * minute_bucket) so a page refresh or a quick second pageview within the
 * same minute does not write a duplicate row.
 *
 * @package LeadStream
 */

namespace LeadStream;

defined( 'ABSPATH' ) || exit;

final class Touches {

	public const TABLE_SUFFIX         = 'leadstream_touches';
	public const DEDUP_BUCKET_SECONDS = 60;

	public const RECOVERY_COLUMNS = array(
		'recovered_source',
		'recovered_medium',
		'recovered_campaign',
		'recovery_confidence',
		'recovery_reason',
		'recovery_detail',
	);

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_SUFFIX;
	}

	/**
	 * Decide if the classified attribution counts as a touch. Same-host
	 * navigation is the only thing left out (Classifier returns an empty
	 * array for it). A Direct visit is a touch.
	 */
	public static function is_meaningful( array $data ): bool {
		return ! empty( $data );
	}

	public static function deterministic_touch_id( string $visitor_id, array $data, ?int $bucket = null ): string {
		if ( null === $bucket ) {
			$bucket = (int) floor( time() / self::DEDUP_BUCKET_SECONDS );
		}
		$signature = implode(
			'|',
			array(
				$visitor_id,
				$data['utm_source'] ?? '',
				$data['utm_medium'] ?? '',
				$data['utm_campaign'] ?? '',
				$data['click_id'] ?? '',
				$data['click_id_type'] ?? '',
				// Part of the identity, so a Direct visit explained by a
				// Mailchimp param and an unexplained one stay two touches.
				$data['recovered_source'] ?? '',
				(string) $bucket,
			)
		);
		return hash( 'sha256', $signature );
	}

	public static function record( string $visitor_id, array $data, array $context = array() ): int {
		global $wpdb;

		if ( '' === $visitor_id || ! Visitor::is_valid( $visitor_id ) ) {
			return 0;
		}
		if ( ! self::is_meaningful( $data ) ) {
			return 0;
		}

		// Stamped here in UTC rather than by the column default, which follows
		// the database server's time zone.
		$now  = gmdate( 'Y-m-d H:i:s' );
		$data = array_merge( $data, self::recovery_for( $visitor_id, $data, $context, $now ) );

		$row = array(
			'visitor_id'    => $visitor_id,
			'touch_id'      => self::deterministic_touch_id( $visitor_id, $data ),
			'utm_source'    => isset( $data['utm_source'] ) ? (string) $data['utm_source'] : null,
			'utm_medium'    => isset( $data['utm_medium'] ) ? (string) $data['utm_medium'] : null,
			'utm_campaign'  => isset( $data['utm_campaign'] ) ? (string) $data['utm_campaign'] : null,
			'utm_term'      => isset( $data['utm_term'] ) ? (string) $data['utm_term'] : null,
			'utm_content'   => isset( $data['utm_content'] ) ? (string) $data['utm_content'] : null,
			'click_id'      => isset( $data['click_id'] ) ? (string) $data['click_id'] : null,
			'click_id_type' => isset( $data['click_id_type'] ) ? (string) $data['click_id_type'] : null,
			'referrer'      => isset( $context['referrer'] ) ? (string) $context['referrer'] : null,
			'page_url'      => isset( $context['page_url'] ) ? (string) $context['page_url'] : null,
			'ip_hash'       => isset( $context['ip_hash'] ) ? (string) $context['ip_hash'] : null,
			'user_agent'    => isset( $context['user_agent'] ) ? (string) $context['user_agent'] : null,
			'created_at'    => $now,
		);
		foreach ( self::RECOVERY_COLUMNS as $column ) {
			$row[ $column ] = isset( $data[ $column ] ) ? substr( (string) $data[ $column ], 0, 255 ) : null;
		}

		$filtered = array_filter(
			$row,
			static function ( $v ) {
				return null !== $v && '' !== $v;
			}
		);
		$formats  = array_fill( 0, count( $filtered ), '%s' );

		// INSERT IGNORE so dedup does not surface as an error.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$columns      = '`' . implode( '`, `', array_keys( $filtered ) ) . '`';
		$placeholders = implode( ', ', $formats );
		$values       = array_values( $filtered );
		$table        = self::table();
		$sql          = "INSERT IGNORE INTO {$table} ({$columns}) VALUES ({$placeholders})";
		$prepared     = $wpdb->prepare( $sql, $values );
		$wpdb->query( $prepared );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $wpdb->insert_id ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Recovery fields for a new Direct touch; empty for any other touch.
	 *
	 * Two filters stand in for the backend's per-site config:
	 * leadstream_lookback_days (how far back an earlier touch can explain a
	 * Direct visit, default 30) and leadstream_campaign_pages (rows of path,
	 * source, medium, campaign for landing pages that only live in an email
	 * or an ad).
	 *
	 * @param string $visitor_id Visitor UUID.
	 * @param array  $data       Classifier::classify() output.
	 * @param array  $context    params (query string), page_url, user_agent.
	 * @param string $now        The touch's created_at.
	 */
	private static function recovery_for( string $visitor_id, array $data, array $context, string $now ): array {
		if ( ! Classifier::is_direct( $data ) ) {
			return array();
		}
		$touch = array_merge(
			$data,
			array(
				'params'     => isset( $context['params'] ) && is_array( $context['params'] ) ? $context['params'] : array(),
				'page_url'   => isset( $context['page_url'] ) ? (string) $context['page_url'] : '',
				'user_agent' => isset( $context['user_agent'] ) ? (string) $context['user_agent'] : '',
				'created_at' => $now,
			)
		);
		return Recovery::recover(
			$touch,
			array(
				'priorTouches'  => self::for_visitor( $visitor_id, 200 ),
				'lookbackDays'  => (int) apply_filters( 'leadstream_lookback_days', Recovery::DEFAULT_LOOKBACK_DAYS ),
				'campaignPages' => (array) apply_filters( 'leadstream_campaign_pages', array() ),
			)
		);
	}

	public static function for_visitor( string $visitor_id, int $limit = 50 ): array {
		global $wpdb;
		if ( '' === $visitor_id || ! Visitor::is_valid( $visitor_id ) ) {
			return array();
		}
		$table = self::table();
		$limit = max( 1, min( 200, $limit ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE visitor_id = %s ORDER BY created_at ASC LIMIT %d",
				$visitor_id,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : array();
	}

	public static function prune( int $retention_days ): int {
		global $wpdb;
		$retention_days = max( 1, min( 3650, $retention_days ) );
		$cutoff         = gmdate( 'Y-m-d H:i:s', time() - ( $retention_days * DAY_IN_SECONDS ) );
		$table          = self::table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $wpdb->query(
			$wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return false === $deleted ? 0 : (int) $deleted;
	}

	public static function count_all(): int {
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $count;
	}
}
