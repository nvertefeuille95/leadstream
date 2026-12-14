'use strict';

/**
 * Bot check for /v1/collect.
 *
 * Catches crawlers and testing tools that say what they are in the User-Agent.
 * A bot that copies a normal browser's User-Agent still gets through.
 */

// "(?<!cu)bot" keeps Cubot phones (a real handset brand) out of the match.
const BOT_UA = /(?<!cu)bot|crawl|spider|slurp|headless|lighthouse|pagespeed|gtmetrix|pingdom|ptst\/|mediapartners|google-ads|google-inspectiontool|googleother|google-read-aloud|facebookexternalhit/i;

function isBot(userAgent) {
  return !userAgent || BOT_UA.test(userAgent);
}

module.exports = { isBot };
