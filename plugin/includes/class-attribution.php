<?php
/**
 * Attribution model logic. Given an ordered list of touches (oldest first)
 * and a model name, returns the same list with a 'credit' float on each
 * touch that sums to 1.0. The journey detail UI uses this to highlight
 * which touch(es) "win" the conversion.
 *
 * The Direct credit rule sits on top of every model: a Direct touch with no
 * recovered source stays in the journey but takes no credit, unless the
 * journey has nothing else. backend/src/lib/attribution.js is a port of this
 * file; both must pass the cases in shared/attribution-cases.json, so change
 * them together.
 *
 * @package LeadStream
 */

namespace LeadStream;

defined( 'ABSPATH' ) || exit;

final class Attribution {

	public const MODEL_LAST     = 'last';
	public const MODEL_FIRST    = 'first';
	public const MODEL_LINEAR   = 'linear';
	public const MODEL_POSITION = 'position';
	public const MODEL_TIME     = 'time';

	public const MODELS = array(
		self::MODEL_LAST,
		self::MODEL_FIRST,
		self::MODEL_LINEAR,
		self::MODEL_POSITION,
		self::MODEL_TIME,
	);

	/**
	 * Position-based weights. First and last touch each get 40%, middle
	 * touches share the remaining 20%.
	 */
	private const POSITION_FIRST_LAST = 0.4;
	private const POSITION_MIDDLE     = 0.2;

	/**
	 * Time-decay half-life in seconds. Default 7 days; touches twice as old
	 * as the most recent get half the weight, and so on.
	 */
	private const TIME_DECAY_HALF_LIFE_SECONDS = 604800;

	public static function apply( array $touches, string $model = self::MODEL_LAST ): array {
		$touches = array_values( $touches );
		if ( empty( $touches ) ) {
			return array();
		}

		$pool    = self::credit_pool( $touches );
		$weights = self::weights( count( $pool ), self::pick( $touches, $pool ), $model );

		foreach ( $touches as $i => $touch ) {
			$touches[ $i ]['credit'] = 0.0;
		}
		foreach ( $pool as $n => $i ) {
			$touches[ $i ]['credit'] = round( $weights[ $n ], 6 );
		}
		return $touches;
	}

	/**
	 * The touches with a 'credit' array holding each model's share, e.g.
	 * last 1, first 0, linear 0.5, position 0.5, time 0.61.
	 *
	 * @param array $touches Touches, oldest first.
	 */
	public static function journey_credits( array $touches ): array {
		$touches = array_values( $touches );
		$pool    = self::credit_pool( $touches );
		$picked  = self::pick( $touches, $pool );

		foreach ( $touches as $i => $touch ) {
			$touches[ $i ]['credit'] = array_fill_keys( self::MODELS, 0 );
		}
		foreach ( self::MODELS as $model ) {
			$weights = self::weights( count( $pool ), $picked, $model );
			foreach ( $pool as $n => $i ) {
				$share = round( $weights[ $n ], 6 );
				// Whole shares as integers, so the JSON reads 1 and not 1.0.
				$touches[ $i ]['credit'][ $model ] = (float) (int) $share === $share ? (int) $share : $share;
			}
		}
		return $touches;
	}

	/**
	 * Whether a touch can take credit. A Direct touch nothing explained
	 * cannot, unless it is all there is (see credit_pool).
	 *
	 * @param array $touch Touch row.
	 */
	public static function takes_credit( array $touch ): bool {
		return ! ( Classifier::is_direct( $touch ) && empty( $touch['recovered_source'] ) );
	}

	/**
	 * Indexes of the touches that share the credit: every touch that takes
	 * credit, or all of them when none does.
	 *
	 * @param array $touches Touches as a list, oldest first.
	 * @return int[]
	 */
	private static function credit_pool( array $touches ): array {
		$pool = array();
		foreach ( $touches as $i => $touch ) {
			if ( self::takes_credit( (array) $touch ) ) {
				$pool[] = $i;
			}
		}
		return empty( $pool ) ? array_keys( $touches ) : $pool;
	}

	private static function pick( array $touches, array $indexes ): array {
		$out = array();
		foreach ( $indexes as $i ) {
			$out[] = $touches[ $i ];
		}
		return $out;
	}

	public static function weights( int $count, array $touches, string $model ): array {
		if ( 0 === $count ) {
			return array();
		}
		if ( 1 === $count ) {
			return array( 1.0 );
		}

		switch ( $model ) {
			case self::MODEL_FIRST:
				$w    = array_fill( 0, $count, 0.0 );
				$w[0] = 1.0;
				return $w;

			case self::MODEL_LINEAR:
				return array_fill( 0, $count, 1.0 / $count );

			case self::MODEL_POSITION:
				return self::position_weights( $count );

			case self::MODEL_TIME:
				return self::time_decay_weights( $touches );

			case self::MODEL_LAST:
			default:
				$w               = array_fill( 0, $count, 0.0 );
				$w[ $count - 1 ] = 1.0;
				return $w;
		}
	}

	private static function position_weights( int $count ): array {
		if ( 2 === $count ) {
			// Edge case: only first and last; split 50/50 to avoid 0.4 + 0.4 = 0.8.
			return array( 0.5, 0.5 );
		}
		$w               = array_fill( 0, $count, 0.0 );
		$w[0]            = self::POSITION_FIRST_LAST;
		$w[ $count - 1 ] = self::POSITION_FIRST_LAST;
		$middle_share    = self::POSITION_MIDDLE / ( $count - 2 );
		for ( $i = 1; $i < $count - 1; $i++ ) {
			$w[ $i ] = $middle_share;
		}
		return $w;
	}

	private static function time_decay_weights( array $touches ): array {
		// Anchor the most recent touch to 1.0 and decay backwards by half-life.
		$count = count( $touches );
		if ( 0 === $count ) {
			return array();
		}

		$last_ts = self::timestamp_of( end( $touches ) );
		reset( $touches );

		$raw = array();
		foreach ( $touches as $t ) {
			$ts    = self::timestamp_of( $t );
			$age   = max( 0, $last_ts - $ts );
			$decay = pow( 0.5, $age / self::TIME_DECAY_HALF_LIFE_SECONDS );
			$raw[] = $decay;
		}

		$sum = array_sum( $raw );
		if ( 0.0 === $sum ) {
			return array_fill( 0, $count, 1.0 / $count );
		}
		return array_map(
			static function ( $w ) use ( $sum ) {
				return $w / $sum;
			},
			$raw
		);
	}

	/**
	 * Unix time of a touch, 0 when it has none. Accepts MySQL 'Y-m-d H:i:s'
	 * (UTC, as the touches table stores it) or ISO 8601.
	 *
	 * @param array $touch Touch row.
	 */
	public static function timestamp_of( array $touch ): int {
		if ( empty( $touch['created_at'] ) ) {
			return 0;
		}
		$text = (string) $touch['created_at'];
		$ts   = strtotime( false !== strpos( $text, 'T' ) ? $text : $text . ' UTC' );
		return false === $ts ? 0 : (int) $ts;
	}
}
