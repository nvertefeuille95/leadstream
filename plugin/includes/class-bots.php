<?php
/**
 * Bot check for capture. A port of backend/src/lib/bots.js; both must pass
 * the cases in shared/attribution-cases.json, so change them together.
 *
 * Catches crawlers and testing tools that say what they are in the
 * User-Agent. A bot that copies a normal browser's User-Agent still gets
 * through.
 *
 * @package LeadStream
 */

namespace LeadStream;

defined( 'ABSPATH' ) || exit;

final class Bots {

	// "(?<!cu)bot" keeps Cubot phones (a real handset brand) out of the match.
	private const BOT_UA = '/(?<!cu)bot|crawl|spider|slurp|headless|lighthouse|pagespeed|gtmetrix|pingdom|ptst\/|mediapartners|google-ads|google-inspectiontool|googleother|google-read-aloud|facebookexternalhit/i';

	public static function is_bot( string $user_agent ): bool {
		return '' === $user_agent || 1 === preg_match( self::BOT_UA, $user_agent );
	}
}
