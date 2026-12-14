<?php
/**
 * The journey behind a form fill: every touch, oldest first, each with its
 * credit under every attribution model. Same shape as the journey the
 * backend returns from /v1/identify (JOURNEY_FIELDS in backend/src/index.js);
 * the field list is pinned by shared/attribution-cases.json.
 *
 * A "how did you hear about us" answer is the last-resort recovery for
 * Direct touches nothing else explained.
 *
 * @package LeadStream
 */

namespace LeadStream;

defined( 'ABSPATH' ) || exit;

final class Journey {

	/**
	 * Entry meta key, webhook key and events column content.
	 */
	public const KEY = 'leadstream_journey';

	public const FIELDS = array(
		'created_at',
		'utm_source',
		'utm_medium',
		'utm_campaign',
		'utm_term',
		'utm_content',
		'click_id',
		'click_id_type',
		'referrer',
		'page_url',
		'recovered_source',
		'recovered_medium',
		'recovered_campaign',
		'recovery_confidence',
		'recovery_reason',
		'recovery_detail',
		'credit',
	);

	private const REASONS = array(
		'tracking_param' => 'email or ad link',
		'return_visit'   => 'return visit',
		'in_app_browser' => 'in-app browser',
		'campaign_page'  => 'campaign page',
		'self_reported'  => 'self-reported',
	);

	/**
	 * The journey of the visitor behind the current request.
	 *
	 * @param string $self_reported The form's "how did you hear" answer.
	 */
	public static function for_current_visitor( string $self_reported = '' ): array {
		$visitor_id = Visitor::current();
		if ( '' === $visitor_id ) {
			return array();
		}
		return self::from_touches( Touches::for_visitor( $visitor_id, 200 ), $self_reported );
	}

	/**
	 * Build the journey from stored touches. Pure, no database.
	 *
	 * @param array  $touches       Touch rows, oldest first.
	 * @param string $self_reported The form's "how did you hear" answer.
	 */
	public static function from_touches( array $touches, string $self_reported = '' ): array {
		$said = mb_substr( $self_reported, 0, 500 );

		foreach ( $touches as $i => $touch ) {
			if ( Classifier::is_direct( $touch ) && empty( $touch['recovered_source'] ) ) {
				$touches[ $i ] = array_merge( $touch, Recovery::recover( $touch, array( 'selfReported' => $said ) ) );
			}
		}

		$journey = array();
		foreach ( Attribution::journey_credits( $touches ) as $touch ) {
			$ts = Attribution::timestamp_of( $touch );
			if ( $ts > 0 ) {
				$touch['created_at'] = gmdate( 'Y-m-d\TH:i:s\Z', $ts );
			}
			$row = array();
			foreach ( self::FIELDS as $field ) {
				if ( isset( $touch[ $field ] ) && '' !== $touch[ $field ] ) {
					$row[ $field ] = $touch[ $field ];
				}
			}
			$journey[] = $row;
		}
		return $journey;
	}

	/**
	 * Whether a form field holds the "how did you hear about us" answer:
	 * named self_reported (ls_ and leadstream_ prefixes allowed), or
	 * labelled with the question.
	 *
	 * @param string $name  Field name or ID.
	 * @param string $label Field label.
	 */
	public static function is_self_reported_field( string $name, string $label ): bool {
		$name = preg_replace( '/^(leadstream_|ls_)/', '', strtolower( $name ) );
		return 'self_reported' === $name || 1 === preg_match( '/how did you (hear|find)/i', $label );
	}

	/**
	 * One readable line per touch, for entry screens. The raw source always
	 * shows: "google / cpc", "direct, recovered as google / cpc (return
	 * visit, medium confidence)" or "direct (unknown)".
	 *
	 * @param array $journey Output of from_touches().
	 * @return string[]
	 */
	public static function lines( array $journey ): array {
		$lines = array();
		foreach ( $journey as $touch ) {
			$credit = array();
			foreach ( Attribution::MODELS as $model ) {
				$credit[] = $model . ' ' . round( 100 * (float) ( $touch['credit'][ $model ] ?? 0 ) ) . '%';
			}
			$campaign = (string) ( $touch['utm_campaign'] ?? $touch['recovered_campaign'] ?? '' );
			$lines[]  = implode(
				' | ',
				array_filter(
					array(
						str_replace( array( 'T', 'Z' ), array( ' ', ' UTC' ), (string) ( $touch['created_at'] ?? '' ) ),
						self::source_label( $touch ),
						'' !== $campaign ? 'campaign ' . $campaign : '',
						(string) ( $touch['page_url'] ?? '' ),
						'credit: ' . implode( ', ', $credit ),
					)
				)
			);
		}
		return $lines;
	}

	private static function source_label( array $touch ): string {
		$raw = ( $touch['utm_source'] ?? '' ) . ' / ' . ( $touch['utm_medium'] ?? '' );
		if ( ! Classifier::is_direct( $touch ) ) {
			return $raw;
		}
		if ( empty( $touch['recovered_source'] ) ) {
			return 'direct (unknown)';
		}
		$reason = (string) ( $touch['recovery_reason'] ?? '' );
		return sprintf(
			'direct, recovered as %s / %s (%s, %s confidence)',
			$touch['recovered_source'],
			$touch['recovered_medium'] ?? '',
			self::REASONS[ $reason ] ?? $reason,
			$touch['recovery_confidence'] ?? ''
		);
	}
}
