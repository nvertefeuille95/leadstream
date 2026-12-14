<?php
/**
 * Direct recovery. Pure logic, no database. A port of
 * backend/src/lib/recovery.js; both must pass the cases in
 * shared/attribution-cases.json, so change them together.
 *
 * A Direct visit is a touch. The raw source is never overwritten; when a
 * signal says where the visit really came from, we add a recovered source
 * with a confidence and a reason. Reports can then split Direct into
 * "recovered" and "truly unknown".
 *
 * Signals, strongest first:
 *   1. tracking_param  ESP or ad-platform params with no UTMs (mc_cid, _hsenc,
 *                      hsa_*, srsltid). Click IDs never reach here: the
 *                      classifier already turns them into a source.
 *   2. return_visit    an earlier non-direct touch inside the lookback window
 *   3. in_app_browser  Facebook, Instagram, LinkedIn and TikTok apps strip
 *                      the referrer
 *   4. campaign_page   a landing page that only lives in an email or an ad
 *                      (per-site list)
 *   5. self_reported   "How did you hear about us?" on the form
 * Anything else stays Direct with reason "unknown".
 *
 * @package LeadStream
 */

namespace LeadStream;

defined( 'ABSPATH' ) || exit;

final class Recovery {

	public const DEFAULT_LOOKBACK_DAYS = 30;

	private const DAY_SECONDS = 86400;

	private const HSA_NETWORKS = array(
		'adwords'  => 'google',
		'facebook' => 'facebook',
		'linkedin' => 'linkedin',
	);

	/**
	 * Pattern => source. First match wins.
	 */
	private const IN_APP_BROWSERS = array(
		'/Instagram/i'                          => 'instagram',
		'/FBAN|FBAV|FB_IAB/'                    => 'facebook',
		'/LinkedInApp/i'                        => 'linkedin',
		'/musical_ly|BytedanceWebview|TikTok/i' => 'tiktok',
	);

	/**
	 * Pattern => source for a free-text answer. First match wins. The medium
	 * is always self_reported.
	 */
	private const SELF_REPORTED = array(
		'/google|search/i'                        => 'google',
		'/facebook|\bfb\b/i'                      => 'facebook',
		'/instagram|\binsta\b/i'                  => 'instagram',
		'/linkedin/i'                             => 'linkedin',
		'/youtube/i'                              => 'youtube',
		'/email|newsletter/i'                     => 'email',
		'/podcast/i'                              => 'podcast',
		'/event|conference|trade ?show|webinar/i' => 'event',
		'/referr|friend|colleague|word of mouth|client|customer/i' => 'referral',
	);

	/**
	 * Recover the source behind a Direct touch.
	 *
	 * @param array $touch   utm_source, utm_medium, click_id, params (query
	 *                       string), page_url, user_agent, created_at.
	 * @param array $context priorTouches (oldest first), lookbackDays,
	 *                       campaignPages, selfReported. Keys match the
	 *                       backend so the shared cases run unchanged.
	 * @return array Empty for a touch that is not Direct, otherwise the
	 *               recovery fields.
	 */
	public static function recover( array $touch, array $context = array() ): array {
		if ( ! Classifier::is_direct( $touch ) ) {
			return array();
		}

		$reason = 'tracking_param';
		$hit    = self::from_tracking_params( isset( $touch['params'] ) && is_array( $touch['params'] ) ? $touch['params'] : array() );

		if ( null === $hit ) {
			$reason = 'return_visit';
			$hit    = self::from_earlier_touch(
				$touch,
				isset( $context['priorTouches'] ) && is_array( $context['priorTouches'] ) ? array_values( $context['priorTouches'] ) : array(),
				! empty( $context['lookbackDays'] ) ? (int) $context['lookbackDays'] : self::DEFAULT_LOOKBACK_DAYS
			);
		}
		if ( null === $hit ) {
			$reason = 'in_app_browser';
			$hit    = self::from_in_app_browser( (string) ( $touch['user_agent'] ?? '' ) );
		}
		if ( null === $hit ) {
			$reason = 'campaign_page';
			$hit    = self::from_campaign_page(
				(string) ( $touch['page_url'] ?? '' ),
				isset( $context['campaignPages'] ) && is_array( $context['campaignPages'] ) ? $context['campaignPages'] : array()
			);
		}
		if ( null === $hit ) {
			$reason = 'self_reported';
			$hit    = self::from_self_reported( $context['selfReported'] ?? '' );
		}

		if ( null === $hit ) {
			return array(
				'recovered_source'    => null,
				'recovered_medium'    => null,
				'recovery_confidence' => null,
				'recovery_reason'     => 'unknown',
			);
		}

		$out = array(
			'recovered_source'    => $hit['source'],
			'recovered_medium'    => $hit['medium'],
			'recovery_confidence' => $hit['confidence'],
			'recovery_reason'     => $reason,
			'recovery_detail'     => $hit['detail'],
		);
		if ( ! empty( $hit['campaign'] ) ) {
			$out['recovered_campaign'] = $hit['campaign'];
		}
		return $out;
	}

	/**
	 * The source a touch counts as: the recovered one when there is one.
	 *
	 * @param array $touch Touch row.
	 * @return array source, medium, campaign (each may be null).
	 */
	public static function effective( array $touch ): array {
		if ( ! empty( $touch['recovered_source'] ) ) {
			return array(
				'source'   => $touch['recovered_source'],
				'medium'   => $touch['recovered_medium'] ?? null,
				'campaign' => $touch['recovered_campaign'] ?? null,
			);
		}
		return array(
			'source'   => $touch['utm_source'] ?? null,
			'medium'   => $touch['utm_medium'] ?? null,
			'campaign' => $touch['utm_campaign'] ?? null,
		);
	}

	/**
	 * Maps a free-text "how did you hear about us" answer to a source.
	 *
	 * @param mixed $text The answer.
	 * @return array|null source and medium, or null when nothing matches.
	 */
	public static function map_self_reported( $text ): ?array {
		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			return null;
		}
		foreach ( self::SELF_REPORTED as $pattern => $source ) {
			if ( 1 === preg_match( $pattern, $text ) ) {
				return array(
					'source' => $source,
					'medium' => 'self_reported',
				);
			}
		}
		return null;
	}

	/**
	 * Query params worth keeping from a page URL because recovery reads them.
	 *
	 * @param array $params Query string as key => value.
	 */
	public static function tracking_params( array $params ): array {
		$out = array();
		foreach ( $params as $key => $value ) {
			$key = (string) $key;
			if ( ! is_string( $value ) ) {
				continue;
			}
			if ( in_array( $key, array( 'mc_cid', 'mc_eid', '_hsenc', '_hsmi', 'srsltid' ), true ) || 0 === strpos( $key, 'hsa_' ) ) {
				$out[ $key ] = substr( $value, 0, 256 );
			}
		}
		return $out;
	}

	private static function has( array $params, string $key ): bool {
		return isset( $params[ $key ] ) && is_string( $params[ $key ] ) && '' !== $params[ $key ];
	}

	private static function from_tracking_params( array $params ): ?array {
		if ( self::has( $params, 'mc_cid' ) || self::has( $params, 'mc_eid' ) ) {
			return array(
				'source'     => 'mailchimp',
				'medium'     => 'email',
				'confidence' => 'high',
				'detail'     => self::has( $params, 'mc_cid' ) ? 'mc_cid' : 'mc_eid',
			);
		}
		if ( self::has( $params, '_hsenc' ) || self::has( $params, '_hsmi' ) ) {
			return array(
				'source'     => 'hubspot',
				'medium'     => 'email',
				'confidence' => 'high',
				'detail'     => self::has( $params, '_hsenc' ) ? '_hsenc' : '_hsmi',
			);
		}
		foreach ( array_keys( $params ) as $key ) {
			$key = (string) $key;
			if ( 0 !== strpos( $key, 'hsa_' ) || ! self::has( $params, $key ) ) {
				continue;
			}
			$network = self::has( $params, 'hsa_net' ) ? strtolower( $params['hsa_net'] ) : '';
			$source  = self::HSA_NETWORKS[ $network ] ?? ( '' !== $network ? $network : 'hubspot_ads' );
			return array(
				'source'     => $source,
				'medium'     => 'cpc',
				'confidence' => 'high',
				'detail'     => $key,
			);
		}
		if ( self::has( $params, 'srsltid' ) ) {
			// Google adds srsltid to Merchant Center listings. The source is
			// certain, the medium (free listing vs. paid Shopping) is not.
			return array(
				'source'     => 'google',
				'medium'     => 'organic',
				'confidence' => 'medium',
				'detail'     => 'srsltid',
			);
		}
		return null;
	}

	private static function from_earlier_touch( array $touch, array $prior_touches, int $lookback_days ): ?array {
		$now = Attribution::timestamp_of( $touch );
		if ( 0 === $now ) {
			return null;
		}
		$window = $lookback_days * self::DAY_SECONDS;

		for ( $i = count( $prior_touches ) - 1; $i >= 0; $i-- ) {
			$prior = $prior_touches[ $i ];
			if ( ! is_array( $prior ) ) {
				continue;
			}
			// A touch that was itself recovered as a return visit points back
			// at the same original source, so following it is fine.
			if ( Classifier::is_direct( $prior ) && empty( $prior['recovered_source'] ) ) {
				continue;
			}
			$then = Attribution::timestamp_of( $prior );
			$age  = $now - $then;
			if ( 0 === $then || $age < 0 || $age > $window ) {
				continue;
			}
			$from = self::effective( $prior );
			$days = (int) floor( $age / self::DAY_SECONDS );
			if ( 0 === $days ) {
				$when = 'earlier today';
			} else {
				$when = $days . ( 1 === $days ? ' day' : ' days' ) . ' earlier';
			}
			return array(
				'source'     => $from['source'],
				'medium'     => $from['medium'],
				'campaign'   => $from['campaign'],
				'confidence' => 'medium',
				'detail'     => $from['source'] . '/' . $from['medium'] . ' ' . $when,
			);
		}
		return null;
	}

	private static function from_in_app_browser( string $user_agent ): ?array {
		foreach ( self::IN_APP_BROWSERS as $pattern => $source ) {
			if ( 1 === preg_match( $pattern, $user_agent ) ) {
				return array(
					'source'     => $source,
					'medium'     => 'social',
					'confidence' => 'medium',
					'detail'     => $source . ' app',
				);
			}
		}
		return null;
	}

	/**
	 * Path of an absolute URL without its trailing slash; '' when the URL
	 * does not parse.
	 */
	private static function path_of( string $page_url ): string {
		$parts = wp_parse_url( $page_url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$path = rtrim( (string) ( $parts['path'] ?? '' ), '/' );
		return '' === $path ? '/' : $path;
	}

	/**
	 * Match the landing page against the site's campaign-only pages.
	 *
	 * @param string $page_url       Landing page URL.
	 * @param array  $campaign_pages Rows of path, source, medium, campaign.
	 */
	private static function from_campaign_page( string $page_url, array $campaign_pages ): ?array {
		$path = self::path_of( $page_url );
		if ( '' === $path ) {
			return null;
		}
		foreach ( $campaign_pages as $page ) {
			if ( ! is_array( $page ) || rtrim( (string) ( $page['path'] ?? '' ), '/' ) !== $path ) {
				continue;
			}
			return array(
				'source'     => $page['source'] ?? null,
				'medium'     => $page['medium'] ?? null,
				'campaign'   => $page['campaign'] ?? null,
				'confidence' => 'medium',
				'detail'     => $path,
			);
		}
		return null;
	}

	/**
	 * Last-resort recovery from the form's own answer.
	 *
	 * @param mixed $text The "how did you hear about us" answer.
	 */
	private static function from_self_reported( $text ): ?array {
		$mapped = self::map_self_reported( $text );
		if ( null === $mapped ) {
			return null;
		}
		$mapped['confidence'] = 'low';
		$mapped['detail']     = mb_substr( trim( $text ), 0, 120 );
		return $mapped;
	}
}
