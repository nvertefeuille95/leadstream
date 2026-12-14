/**
 * Direct recovery. Pure logic, no I/O.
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
 */

'use strict';

const { isDirect } = require('./classifier');

const DEFAULT_LOOKBACK_DAYS = 30;

const HSA_NETWORKS = { adwords: 'google', facebook: 'facebook', linkedin: 'linkedin' };

const IN_APP_BROWSERS = [
  { match: /Instagram/i, source: 'instagram' },
  { match: /FBAN|FBAV|FB_IAB/, source: 'facebook' },
  { match: /LinkedInApp/i, source: 'linkedin' },
  { match: /musical_ly|BytedanceWebview|TikTok/i, source: 'tiktok' },
];

const SELF_REPORTED = [
  { match: /google|search/i, source: 'google', medium: 'self_reported' },
  { match: /facebook|\bfb\b/i, source: 'facebook', medium: 'self_reported' },
  { match: /instagram|\binsta\b/i, source: 'instagram', medium: 'self_reported' },
  { match: /linkedin/i, source: 'linkedin', medium: 'self_reported' },
  { match: /youtube/i, source: 'youtube', medium: 'self_reported' },
  { match: /email|newsletter/i, source: 'email', medium: 'self_reported' },
  { match: /podcast/i, source: 'podcast', medium: 'self_reported' },
  { match: /event|conference|trade ?show|webinar/i, source: 'event', medium: 'self_reported' },
  { match: /referr|friend|colleague|word of mouth|client|customer/i, source: 'referral', medium: 'self_reported' },
];

function has(params, key) {
  return !!params && typeof params[key] === 'string' && params[key] !== '';
}

function fromTrackingParams(params) {
  if (has(params, 'mc_cid') || has(params, 'mc_eid')) {
    return { source: 'mailchimp', medium: 'email', confidence: 'high', detail: has(params, 'mc_cid') ? 'mc_cid' : 'mc_eid' };
  }
  if (has(params, '_hsenc') || has(params, '_hsmi')) {
    return { source: 'hubspot', medium: 'email', confidence: 'high', detail: has(params, '_hsenc') ? '_hsenc' : '_hsmi' };
  }
  const hsaKey = Object.keys(params || {}).find((k) => k.startsWith('hsa_') && has(params, k));
  if (hsaKey) {
    const network = has(params, 'hsa_net') ? params.hsa_net.toLowerCase() : '';
    return { source: HSA_NETWORKS[network] || network || 'hubspot_ads', medium: 'cpc', confidence: 'high', detail: hsaKey };
  }
  if (has(params, 'srsltid')) {
    // Google adds srsltid to Merchant Center listings. The source is certain,
    // the medium (free listing vs. paid Shopping) is not.
    return { source: 'google', medium: 'organic', confidence: 'medium', detail: 'srsltid' };
  }
  return null;
}

function effective(touch) {
  return {
    source: touch.recovered_source || touch.utm_source,
    medium: touch.recovered_source ? touch.recovered_medium : touch.utm_medium,
    campaign: touch.recovered_source ? touch.recovered_campaign : touch.utm_campaign,
  };
}

function fromEarlierTouch(touch, priorTouches, lookbackDays) {
  const now = Date.parse(touch.created_at);
  const windowMs = lookbackDays * 86400000;
  for (let i = priorTouches.length - 1; i >= 0; i--) {
    const prior = priorTouches[i];
    // A touch that was itself recovered as a return visit points back at the
    // same original source, so following it is fine.
    if (isDirect(prior) && !prior.recovered_source) continue;
    const age = now - Date.parse(prior.created_at);
    if (Number.isNaN(age) || age < 0 || age > windowMs) continue;
    const e = effective(prior);
    const days = Math.floor(age / 86400000);
    return {
      source: e.source,
      medium: e.medium,
      campaign: e.campaign,
      confidence: 'medium',
      detail: `${e.source}/${e.medium} ${days === 0 ? 'earlier today' : days + (days === 1 ? ' day' : ' days') + ' earlier'}`,
    };
  }
  return null;
}

function fromInAppBrowser(userAgent) {
  for (const app of IN_APP_BROWSERS) {
    if (app.match.test(userAgent || '')) {
      return { source: app.source, medium: 'social', confidence: 'medium', detail: app.source + ' app' };
    }
  }
  return null;
}

function pathOf(pageUrl) {
  try {
    return new URL(pageUrl).pathname.replace(/\/+$/, '') || '/';
  } catch {
    return '';
  }
}

/** campaignPages: [{ path: '/lp/fall-webinar', source, medium, campaign }] */
function fromCampaignPage(pageUrl, campaignPages) {
  const path = pathOf(pageUrl);
  if (path === '') return null;
  const hit = (campaignPages || []).find((p) => (p.path || '').replace(/\/+$/, '') === path);
  if (!hit) return null;
  return { source: hit.source, medium: hit.medium, campaign: hit.campaign, confidence: 'medium', detail: path };
}

/** Maps a free-text "how did you hear about us" answer to a source, or null. */
function mapSelfReported(text) {
  if (typeof text !== 'string' || text.trim() === '') return null;
  const hit = SELF_REPORTED.find((s) => s.match.test(text));
  return hit ? { source: hit.source, medium: hit.medium } : null;
}

function fromSelfReported(text) {
  const mapped = mapSelfReported(text);
  if (!mapped) return null;
  return { ...mapped, confidence: 'low', detail: text.trim().slice(0, 120) };
}

const UNKNOWN = { recovered_source: null, recovered_medium: null, recovery_confidence: null, recovery_reason: 'unknown' };

/**
 * touch:   { utm_source, utm_medium, click_id, params, page_url, user_agent, created_at }
 * context: { priorTouches (oldest first), lookbackDays, campaignPages, selfReported }
 *
 * Returns {} for a touch that is not Direct, otherwise the recovery fields.
 */
function recover(touch, context = {}) {
  if (!isDirect(touch)) return {};

  const signals = [
    ['tracking_param', () => fromTrackingParams(touch.params)],
    ['return_visit', () => fromEarlierTouch(touch, context.priorTouches || [], context.lookbackDays || DEFAULT_LOOKBACK_DAYS)],
    ['in_app_browser', () => fromInAppBrowser(touch.user_agent)],
    ['campaign_page', () => fromCampaignPage(touch.page_url, context.campaignPages)],
    ['self_reported', () => fromSelfReported(context.selfReported)],
  ];

  for (const [reason, find] of signals) {
    const hit = find();
    if (!hit) continue;
    const out = {
      recovered_source: hit.source,
      recovered_medium: hit.medium,
      recovery_confidence: hit.confidence,
      recovery_reason: reason,
      recovery_detail: hit.detail,
    };
    if (hit.campaign) out.recovered_campaign = hit.campaign;
    return out;
  }
  return { ...UNKNOWN };
}

module.exports = { recover, mapSelfReported, DEFAULT_LOOKBACK_DAYS };
