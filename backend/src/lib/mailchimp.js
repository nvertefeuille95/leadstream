/**
 * Mailchimp link for stitching.
 *
 * A form fill gives us an email. Mailchimp knows two things about that
 * address that the visitor cookie may not:
 *
 *   1. Its unique_email_id, which is the mc_eid Mailchimp adds to campaign
 *      links. Any visitor whose touch carries that mc_eid is the same person,
 *      even on a device that never filled a form.
 *   2. The campaign links it clicked. A click to the site the cookie never
 *      saw becomes a touch; a click just before an unexplained Direct visit
 *      explains that visit.
 *
 * Off for a site until its config has `mailchimp.audience_id` and
 * LEADSTREAM_MAILCHIMP_KEYS (JSON keyed by site key) holds its API key.
 * The form handler is waiting on the journey, so a slow or failed lookup is
 * dropped and the journey is built without it.
 */

'use strict';

const crypto = require('node:crypto');
const { isDirect } = require('./classifier');

const TIMEOUT_MS = 1200;
// A click and the visit it caused are seconds apart. Allow a minute of clock
// difference before the click and five minutes for the page to load after it.
const BEFORE_CLICK_MS = 60 * 1000;
const AFTER_CLICK_MS = 5 * 60 * 1000;

function apiKeyFor(siteKey) {
  try {
    const key = JSON.parse(process.env.LEADSTREAM_MAILCHIMP_KEYS || '{}')[siteKey];
    return typeof key === 'string' && key !== '' ? key : null;
  } catch {
    return null;
  }
}

/** { audienceId, apiKey } when the link is set up for this site, else null. */
function configFor(siteKey, site) {
  const audienceId = site && site.mailchimp && site.mailchimp.audience_id;
  const apiKey = apiKeyFor(siteKey);
  if (typeof audienceId !== 'string' || !/^[a-z0-9]{6,20}$/i.test(audienceId) || !apiKey) return null;
  return { audienceId, apiKey };
}

/**
 * What Mailchimp knows about one address.
 *
 * Returns { member, unique_email_id, clicks: [{ created_at, campaign, url }] }.
 * Never throws: an address that is not in the audience, a refusal or a
 * timeout all come back as { member: false, unique_email_id: null, clicks: [] }.
 */
async function lookup({ audienceId, apiKey }, email, { fetchImpl = fetch } = {}) {
  const none = { member: false, unique_email_id: null, clicks: [] };
  // The data center is the part of the key after the dash, e.g. "us21".
  const dc = apiKey.split('-').pop();
  if (!/^[a-z]{2,4}\d{1,3}$/.test(dc)) return none;

  const hash = crypto.createHash('md5').update(email).digest('hex');
  const member = `https://${dc}.api.mailchimp.com/3.0/lists/${audienceId}/members/${hash}`;
  const signal = AbortSignal.timeout(TIMEOUT_MS);
  const get = async (url) => {
    const res = await fetchImpl(url, { headers: { Authorization: 'Bearer ' + apiKey }, signal });
    if (!res.ok) throw Object.assign(new Error('mailchimp returned ' + res.status), { status: res.status });
    return res.json();
  };

  // The member's last 50 click events. This call answers about four times
  // faster than the newer activity-feed one, which matters to a waiting form.
  const [info, feed] = await Promise.allSettled([
    get(member + '?fields=unique_email_id'),
    get(member + '/activity?action=click'),
  ]);
  for (const [call, result] of [['member', info], ['activity', feed]]) {
    // 404 is an address that is not in the audience, which is not a fault.
    if (result.status === 'rejected' && result.reason.status !== 404) {
      console.warn('mailchimp_lookup_failed', { call, error: result.reason.message });
    }
  }
  if (info.status === 'rejected' && feed.status === 'rejected') return none;

  const clicks = (feed.status === 'fulfilled' && Array.isArray(feed.value.activity) ? feed.value.activity : [])
    .filter((a) => a && a.action === 'click' && !Number.isNaN(Date.parse(a.timestamp)))
    .map((a) => ({
      created_at: new Date(a.timestamp).toISOString(),
      campaign: typeof a.title === 'string' ? a.title.slice(0, 256) : '',
      url: typeof a.url === 'string' ? a.url.slice(0, 1024) : '',
    }));
  const id = info.status === 'fulfilled' ? info.value.unique_email_id : null;
  return { member: true, unique_email_id: typeof id === 'string' && id !== '' ? id : null, clicks };
}

function onSite(url, domains) {
  let host;
  try {
    host = new URL(url).hostname.toLowerCase();
  } catch {
    return false;
  }
  return (domains || []).some((d) => host === d.toLowerCase() || host.endsWith('.' + d.toLowerCase()));
}

/**
 * Merge Mailchimp's clicks into a journey. Pure.
 *
 * touches: the stitched touches, oldest first.
 * clicks:  from lookup().
 * context: { domains, lookbackDays, now (ms) }
 *
 * Only clicks to the site, inside the lookback window, count. For each one:
 *   - a touch right after it that already has a source: the cookie saw the
 *     visit, nothing to add
 *   - a touch right after it that is unexplained Direct: that visit was the
 *     click, so it is recovered as mailchimp / email (reason "email_click")
 *   - no touch near it: the cookie never saw the visit, so the click joins
 *     the journey as a mailchimp / email touch
 *
 * Returns { touches (oldest first), added, recovered }.
 */
function mergeEmailClicks(touches, clicks, { domains, lookbackDays, now }) {
  const out = touches.map((t) => ({ ...t }));
  const oldest = now - lookbackDays * 86400000;
  const usable = (clicks || [])
    .map((c) => ({ ...c, at: Date.parse(c.created_at) }))
    .filter((c) => c.at <= now && c.at >= oldest && onSite(c.url, domains))
    .sort((a, b) => a.at - b.at);

  let added = 0;
  let recovered = 0;
  for (const click of usable) {
    const near = out.find((t) => {
      const at = Date.parse(t.created_at);
      return at >= click.at - BEFORE_CLICK_MS && at <= click.at + AFTER_CLICK_MS;
    });
    if (near && !(isDirect(near) && !near.recovered_source)) continue;
    if (near) {
      Object.assign(near, {
        recovered_source: 'mailchimp',
        recovered_medium: 'email',
        recovery_confidence: 'medium',
        recovery_reason: 'email_click',
        recovery_detail: click.campaign || 'Mailchimp campaign click',
      });
      if (click.campaign) near.recovered_campaign = click.campaign;
      recovered++;
      continue;
    }
    out.push({
      utm_source: 'mailchimp',
      utm_medium: 'email',
      utm_campaign: click.campaign,
      page_url: click.url,
      created_at: click.created_at,
    });
    added++;
  }
  out.sort((a, b) => String(a.created_at).localeCompare(String(b.created_at)));
  return { touches: out, added, recovered };
}

module.exports = { configFor, lookup, mergeEmailClicks, TIMEOUT_MS };
