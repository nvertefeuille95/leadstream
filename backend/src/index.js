/**
 * LeadStream backend service.
 *
 * Two routes that justify the service:
 *
 *   POST /v1/cookie  Issues a Set-Cookie HTTP header on the parent domain
 *                    (e.g. .timberbrookmarketing.com) so cookies dodge Safari
 *                    ITP's 7-day creation cap on DOM-set cookies. Requires
 *                    the service to be reachable on a CNAMEd subdomain of
 *                    the WP site (relay.<site>) — without that, browsers
 *                    will not accept the Set-Cookie cross-domain.
 *
 *   POST /v1/events  Receives attribution events from the plugin's
 *                    `/leadstream/v1/relay` proxy. Stores in Firestore
 *                    keyed by license_key + event_id. Provides cross-site
 *                    aggregation for the agency tier.
 *
 * License auth is currently a stub: any non-empty key is accepted. Real
 * Freemius integration lands in v0.13.x.
 */

'use strict';

const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const express = require('express');
const { Firestore } = require('@google-cloud/firestore');
const { BigQuery } = require('@google-cloud/bigquery');
const { classify, isDirect } = require('./lib/classifier');
const { recover, DEFAULT_LOOKBACK_DAYS } = require('./lib/recovery');
const { journeyCredits } = require('./lib/attribution');
const { memoryStore, firestoreStore } = require('./lib/store');
const { isBot } = require('./lib/bots');
const { TABLE, bigqueryWarehouse } = require('./lib/warehouse');
const { uploadFor, googleSender, drain } = require('./lib/conversions');
const mailchimp = require('./lib/mailchimp');

const app = express();

app.set('trust proxy', true);
app.disable('x-powered-by');
app.use(express.json({ limit: '64kb' }));

// Firestore client. Cloud Run picks up the project + ADC automatically.
const firestore = process.env.GOOGLE_CLOUD_PROJECT
  ? new Firestore({ projectId: process.env.GOOGLE_CLOUD_PROJECT })
  : null;

const store = firestore ? firestoreStore(firestore) : memoryStore();

// Journey rows for reports. Off unless LEADSTREAM_BQ_DATASET names a dataset.
const warehouse = firestore && process.env.LEADSTREAM_BQ_DATASET
  ? bigqueryWarehouse(
      new BigQuery({ projectId: process.env.GOOGLE_CLOUD_PROJECT })
        .dataset(process.env.LEADSTREAM_BQ_DATASET)
        .table(TABLE)
    )
  : null;

// --- Middleware ---------------------------------------------------------

/**
 * License key gate. Reads `Authorization: Bearer <key>` or `X-License-Key`
 * header. v0.11.0 stub: any non-empty key passes. Real validation lands
 * in v0.13.x with Freemius.
 */
function requireLicense(req, res, next) {
  const auth = req.get('authorization') || '';
  const headerKey = req.get('x-license-key') || '';
  const bearerMatch = auth.match(/^Bearer\s+(.+)$/i);
  const key = bearerMatch ? bearerMatch[1] : headerKey;

  if (!key || key.trim() === '') {
    return res.status(401).json({ error: 'license_key_required' });
  }

  req.licenseKey = key.trim();
  next();
}

/**
 * Validate that the request is from a domain we expect. Caller passes the
 * `domain` parameter we should set the cookie on; we cross-check it
 * against the Origin header so a stolen license key cannot set cookies
 * for an arbitrary third-party domain.
 */
function validateDomain(claimed, originHeader) {
  if (!claimed || typeof claimed !== 'string') return null;
  const lower = claimed.toLowerCase().trim();
  if (!/^[a-z0-9-]+(\.[a-z0-9-]+)+$/.test(lower)) return null;
  if (lower.length > 253) return null;
  if (!originHeader) return lower; // permissive when origin missing (server-to-server)
  try {
    const origin = new URL(originHeader);
    const host = origin.hostname.toLowerCase();
    // Origin must equal claimed domain or be a subdomain of it.
    if (host === lower || host.endsWith('.' + lower)) return lower;
  } catch {
    return null;
  }
  return null;
}

// --- Routes -------------------------------------------------------------

// Note: /healthz is intercepted by Cloud Run's GFE before reaching the
// container, so we expose /health instead.
app.get('/health', (_req, res) => {
  res.status(200).json({ status: 'ok', version: '0.1.0' });
});

/**
 * Issue HTTP-set cookies on the parent domain.
 *
 * Body: {
 *   domain: 'timberbrookmarketing.com',
 *   cookies: { utm_source: 'google', click_id: 'abc', ... },
 *   max_age_days: 365
 * }
 *
 * Returns 204 No Content with one Set-Cookie header per attribution
 * field. The browser accepts these as first-party because the request
 * went to relay.<domain>, which shares the registrable domain.
 */
app.post('/v1/cookie', requireLicense, (req, res) => {
  const { domain, cookies, max_age_days } = req.body || {};

  const sanitizedDomain = validateDomain(domain, req.get('origin'));
  if (!sanitizedDomain) {
    return res.status(400).json({ error: 'invalid_domain' });
  }
  if (!cookies || typeof cookies !== 'object') {
    return res.status(400).json({ error: 'cookies_required' });
  }

  const maxAge = Math.max(1, Math.min(365, parseInt(max_age_days, 10) || 365)) * 86400;
  const allowedKeys = [
    'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
    'click_id', 'click_id_type', 'first_page', 'referrer', 'visitor'
  ];

  const setCookies = [];
  for (const [key, value] of Object.entries(cookies)) {
    if (!allowedKeys.includes(key)) continue;
    if (typeof value !== 'string' || value.length === 0 || value.length > 1024) continue;
    const cookieName = 'leadstream_' + key;
    const encodedValue = encodeURIComponent(value);
    setCookies.push(
      `${cookieName}=${encodedValue}; Domain=.${sanitizedDomain}; Path=/; ` +
      `Max-Age=${maxAge}; Secure; SameSite=Lax`
    );
  }

  if (setCookies.length === 0) {
    return res.status(400).json({ error: 'no_valid_cookies' });
  }

  res.set('Set-Cookie', setCookies);
  res.set('Access-Control-Allow-Origin', req.get('origin') || '*');
  res.set('Access-Control-Allow-Credentials', 'true');
  res.status(204).send();
});

/**
 * Ingest attribution events.
 *
 * Body: { event_id, visitor_id, type, ...payload }
 *
 * Stores under `tenants/{license_key}/events/{event_id}` so multiple
 * sites under one license stay in the same partition. Idempotent on
 * event_id (duplicate writes are no-ops).
 */
app.post('/v1/events', requireLicense, async (req, res) => {
  const event = req.body || {};
  const eventId = typeof event.event_id === 'string' ? event.event_id : null;

  if (!eventId || !/^[0-9a-f-]{16,128}$/i.test(eventId)) {
    return res.status(400).json({ error: 'event_id_required' });
  }

  const record = {
    ...event,
    received_at: new Date().toISOString(),
    license_key: req.licenseKey,
  };

  if (firestore) {
    try {
      const ref = firestore
        .collection('tenants')
        .doc(req.licenseKey)
        .collection('events')
        .doc(eventId);
      await ref.set(record, { merge: true });
    } catch (err) {
      console.error('firestore_write_failed', { eventId, error: err.message });
      return res.status(500).json({ error: 'storage_failed' });
    }
  } else {
    // Local dev: just log so we can verify the contract without GCP creds.
    console.log('event_received', { eventId, license: req.licenseKey, record });
  }

  res.status(202).json({ ok: true, event_id: eventId });
});

// --- Standalone install (no WordPress) -----------------------------------

const UUID_V4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const SITE_KEY = /^[A-Za-z0-9_-]{8,64}$/;
const VISITOR_DAYS = 365;
const DEDUP_BUCKET_SECONDS = 60;
// One email can tie this many visitor IDs into a journey. A shared mailbox
// (info@) filling forms from many browsers must not grow without limit.
const MAX_STITCHED_VISITORS = 10;

// Attribution cookies a touch can write. first_page is set once, separately.
const TOUCH_COOKIE_KEYS = [
  'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
  'click_id', 'click_id_type', 'referrer'
];

// Query params kept on a touch because Direct recovery reads them.
function recoveryParams(params) {
  const out = {};
  for (const [key, value] of Object.entries(params)) {
    if (['mc_cid', 'mc_eid', '_hsenc', '_hsmi', 'srsltid'].includes(key) || key.startsWith('hsa_')) {
      out[key] = String(value).slice(0, 256);
    }
  }
  return out;
}

async function loadSite(siteKey) {
  if (typeof siteKey !== 'string' || !SITE_KEY.test(siteKey)) return null;
  return store.getSite(siteKey);
}

function hostWithin(host, domain) {
  return host === domain || host.endsWith('.' + domain);
}

/** The site domain the Origin header belongs to, or null. */
function originDomain(site, originHeader) {
  let host;
  try {
    host = new URL(originHeader).hostname.toLowerCase();
  } catch {
    return null;
  }
  return (site.domains || []).find((d) => hostWithin(host, d.toLowerCase())) || null;
}

function readCookies(header) {
  const out = {};
  for (const part of String(header || '').split(';')) {
    const eq = part.indexOf('=');
    if (eq === -1) continue;
    const name = part.slice(0, eq).trim();
    if (!name.startsWith('leadstream_')) continue;
    try {
      out[name.slice('leadstream_'.length)] = decodeURIComponent(part.slice(eq + 1).trim());
    } catch {
      // Malformed value; treat the cookie as absent.
    }
  }
  return out;
}

function cookieHeader(key, value, domain, days) {
  return `leadstream_${key}=${encodeURIComponent(value)}; Domain=.${domain}; Path=/; ` +
    `Max-Age=${value === '' ? 0 : days * 86400}; Secure; SameSite=Lax`;
}

/**
 * Port of Cookies::touch_updates in the plugin: once a visitor has
 * attribution, a direct visit never replaces it (last non-direct click) and
 * the first-click model never replaces it at all. '' clears a stale field.
 */
function touchCookieUpdates(data, referrer, existing, model) {
  if (existing.utm_source && (model === 'first' || isDirect(data))) return {};
  const merged = { ...data, referrer };
  const out = {};
  for (const key of TOUCH_COOKIE_KEYS) {
    const value = String(merged[key] || '').slice(0, 1024);
    if (value === '' && !existing[key]) continue;
    out[key] = value;
  }
  return out;
}

/**
 * Same idea as Touches::deterministic_touch_id in the plugin: a refresh or a
 * second pageview from the same source inside a minute is one touch. The
 * recovered source is part of the identity, so a Direct visit explained by a
 * Mailchimp param and an unexplained one stay two touches.
 */
function touchId(visitorId, touch, createdAtMs) {
  const bucket = Math.floor(createdAtMs / 1000 / DEDUP_BUCKET_SECONDS);
  const signature = [
    visitorId, touch.utm_source || '', touch.utm_medium || '', touch.utm_campaign || '',
    touch.click_id || '', touch.click_id_type || '', touch.recovered_source || '', String(bucket)
  ].join('|');
  return crypto.createHash('sha256').update(signature).digest('hex');
}

function sha256(text) {
  return crypto.createHash('sha256').update(text).digest('hex');
}

function secretMatches(site, presented) {
  if (!site.secret_sha256 || !presented) return false;
  const a = Buffer.from(sha256(presented));
  const b = Buffer.from(String(site.secret_sha256).toLowerCase());
  return a.length === b.length && crypto.timingSafeEqual(a, b);
}

// Express 4 does not catch a rejected async handler; hand it to the error
// middleware at the bottom of this file.
const route = (handler) => (req, res, next) => handler(req, res).catch(next);

function bearer(req) {
  const match = (req.get('authorization') || '').match(/^Bearer\s+(.+)$/i);
  return match ? match[1].trim() : '';
}

/**
 * The standalone script. A site installs LeadStream with one tag:
 *   <script async src="https://relay.<site>/ls.js" data-site="<site key>"></script>
 * Cached for an hour so a fix reaches every site the same day.
 */
const STANDALONE_SCRIPT = fs.readFileSync(path.join(__dirname, 'public', 'ls.js'));

app.get('/ls.js', (_req, res) => {
  res.set('Content-Type', 'application/javascript; charset=utf-8');
  res.set('Cache-Control', 'public, max-age=3600');
  res.set('X-Content-Type-Options', 'nosniff');
  res.send(STANDALONE_SCRIPT);
});

/**
 * Record a page visit from the standalone script.
 *
 * Body: { site_key, url, referrer }
 *
 * The site key is public, so the request must also come from one of the
 * site's own domains (Origin check). Classifies the visit, recovers the real
 * source behind Direct where it can, stores the touch, and sets the visitor
 * and attribution cookies on the parent domain via Set-Cookie.
 */
app.post('/v1/collect', route(async (req, res) => {
  const { site_key: siteKey, url, referrer } = req.body || {};

  const site = await loadSite(siteKey);
  if (!site) return res.status(401).json({ error: 'unknown_site' });

  const domain = originDomain(site, req.get('origin'));
  if (!domain) return res.status(403).json({ error: 'origin_not_allowed' });

  let page;
  try {
    page = new URL(String(url).slice(0, 2048));
  } catch {
    return res.status(400).json({ error: 'invalid_url' });
  }
  if (!hostWithin(page.hostname.toLowerCase(), domain)) {
    return res.status(400).json({ error: 'invalid_url' });
  }

  res.set('Access-Control-Allow-Origin', req.get('origin'));
  res.set('Access-Control-Allow-Credentials', 'true');

  // Crawlers and testing tools are not visitors: store nothing, set no cookies.
  if (isBot(req.get('user-agent'))) return res.json({ captured: false, bot: true });

  const existing = readCookies(req.get('cookie'));
  const visitorId = UUID_V4.test(existing.visitor || '') ? existing.visitor : crypto.randomUUID();
  const setCookies = [cookieHeader('visitor', visitorId, domain, VISITOR_DAYS)];

  const ref = typeof referrer === 'string' ? referrer.slice(0, 2048) : '';
  const params = Object.fromEntries(page.searchParams);
  const data = classify(params, ref, page.hostname);

  if (Object.keys(data).length === 0) {
    // Internal navigation: nothing to record, but keep the visitor cookie alive.
    res.set('Set-Cookie', setCookies);
    return res.json({ captured: false, visitor_id: visitorId });
  }

  const now = Date.now();
  const touch = {
    ...data,
    visitor_id: visitorId,
    referrer: ref,
    page_url: page.href,
    user_agent: (req.get('user-agent') || '').slice(0, 500),
    params: recoveryParams(params),
    created_at: new Date(now).toISOString(),
  };

  if (isDirect(touch)) {
    Object.assign(touch, recover(touch, {
      priorTouches: await store.touchesFor(siteKey, visitorId),
      lookbackDays: site.lookback_days,
      campaignPages: site.campaign_pages,
    }));
  }
  touch.touch_id = touchId(visitorId, touch, now);
  await store.addTouch(siteKey, touch);

  const cookieDays = Math.max(1, Math.min(365, parseInt(site.cookie_days, 10) || 30));
  const updates = touchCookieUpdates(data, ref, existing, site.attribution_model || 'last');
  for (const [key, value] of Object.entries(updates)) {
    setCookies.push(cookieHeader(key, value, domain, cookieDays));
  }
  if (!existing.first_page) {
    setCookies.push(cookieHeader('first_page', page.href.slice(0, 1024), domain, cookieDays));
  }

  res.set('Set-Cookie', setCookies);
  res.json({
    captured: true,
    visitor_id: visitorId,
    source: touch.recovered_source || touch.utm_source,
    medium: touch.recovered_source ? touch.recovered_medium : touch.utm_medium,
  });
}));

const JOURNEY_FIELDS = [
  'created_at', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
  'click_id', 'click_id_type', 'referrer', 'page_url',
  'recovered_source', 'recovered_medium', 'recovered_campaign',
  'recovery_confidence', 'recovery_reason', 'recovery_detail', 'credit'
];

/**
 * Return the journey behind a form fill. Called server to server by the
 * site's form handler, with the site's secret as the bearer token.
 *
 * Body: { site_key, visitor_id, email?, self_reported?, form? }
 *
 * Returns every touch, oldest first, each with its credit under every model.
 * A "how did you hear about us" answer is used as the last-resort recovery
 * for Direct touches nothing else explained.
 *
 * Cross-device stitching: every visitor ID the same email has filled a form
 * from is one person, so their touches join this journey. A Direct visit on
 * one device can then be recovered as a return visit from a source seen on
 * another.
 *
 * Mailchimp link (sites with `mailchimp` config, see lib/mailchimp.js): a
 * visitor whose touch carries this address's mc_eid joins too, and campaign
 * clicks the cookie never saw are added to the journey.
 */
app.post('/v1/identify', route(async (req, res) => {
  const { site_key: siteKey, visitor_id: visitorId, email, self_reported: selfReported, form } = req.body || {};

  const site = await loadSite(siteKey);
  if (!site || !secretMatches(site, bearer(req))) {
    return res.status(401).json({ error: 'unauthorized' });
  }
  if (typeof visitorId !== 'string' || !UUID_V4.test(visitorId)) {
    return res.status(400).json({ error: 'invalid_visitor_id' });
  }

  const said = typeof selfReported === 'string' ? selfReported.slice(0, 500) : '';
  const cleanEmail = typeof email === 'string' ? email.trim().toLowerCase() : '';

  const emailSha256 = /^[^@\s]+@[^@\s]+$/.test(cleanEmail) ? sha256(cleanEmail) : null;

  const mcConfig = emailSha256 ? mailchimp.configFor(siteKey, site) : null;
  // app.locals.mailchimpLookup lets tests stand in for Mailchimp.
  const mcLookup = app.locals.mailchimpLookup || mailchimp.lookup;
  const [linked, known] = await Promise.all([
    emailSha256 ? store.visitorsForEmail(siteKey, emailSha256) : [],
    mcConfig ? mcLookup(mcConfig, cleanEmail) : null,
  ]);
  const viaEmailLink = known && known.unique_email_id
    ? await store.visitorsForMcEid(siteKey, known.unique_email_id)
    : [];
  const visitorIds = [...new Set([visitorId, ...linked, ...viaEmailLink])].slice(0, MAX_STITCHED_VISITORS);
  const seen = (await Promise.all(visitorIds.map((id) => store.touchesFor(siteKey, id))))
    .flat()
    .sort((a, b) => String(a.created_at).localeCompare(String(b.created_at)));
  const merged = known
    ? mailchimp.mergeEmailClicks(seen, known.clicks, {
      domains: site.domains,
      lookbackDays: site.lookback_days || DEFAULT_LOOKBACK_DAYS,
      now: Date.now(),
    })
    : { touches: seen, added: 0, recovered: 0 };
  const stored = merged.touches;

  // Earlier touches are passed as stored, not as recovered here, so a
  // self-reported answer never turns into a "return visit" for later touches.
  const touches = stored.map((t, i) =>
    isDirect(t) && !t.recovered_source
      ? { ...t, ...recover(t, { priorTouches: stored.slice(0, i), lookbackDays: site.lookback_days, selfReported: said }) }
      : t
  );
  const journey = journeyCredits(touches).map((t) =>
    Object.fromEntries(JOURNEY_FIELDS.filter((k) => t[k] != null && t[k] !== '').map((k) => [k, t[k]]))
  );

  const lead = {
    lead_id: crypto.randomUUID(),
    visitor_id: visitorId,
    // Every visitor ID whose touches are in the journey, this fill's first.
    visitor_ids: visitorIds,
    // Hashed: stitching matches on the hash and never needs the address.
    email_sha256: emailSha256,
    form: typeof form === 'string' ? form.slice(0, 120) : null,
    self_reported: said || null,
    journey,
    created_at: new Date().toISOString(),
  };
  if (known) {
    // What the Mailchimp link changed, for reading a journey back later.
    lead.mailchimp = {
      member: known.member,
      visitors_linked: visitorIds.filter((id) => id !== visitorId && !linked.includes(id)).length,
      clicks_added: merged.added,
      directs_recovered: merged.recovered,
    };
  }
  await store.saveLead(siteKey, lead);
  if (warehouse) await warehouse.writeLead(siteKey, lead);

  // Queued here, sent by POST /v1/tasks/uploads, so the form never waits on Google.
  const upload = uploadFor(siteKey, site, lead);
  if (upload) await store.saveUpload(upload);

  res.json({ lead_id: lead.lead_id, visitor_id: visitorId, visitor_ids: visitorIds, journey });
}));

/**
 * Send the queued ad-platform conversion uploads. Meant for a scheduler job
 * every few minutes, with the tasks secret as the bearer token. The route
 * answers 401 to everyone until LEADSTREAM_TASKS_SECRET_SHA256 is set.
 */
let conversionSender;

app.post('/v1/tasks/uploads', route(async (req, res) => {
  const tasks = { secret_sha256: process.env.LEADSTREAM_TASKS_SECRET_SHA256 };
  if (!secretMatches(tasks, bearer(req))) {
    return res.status(401).json({ error: 'unauthorized' });
  }
  // app.locals.sendConversion lets tests stand in for Google.
  const send = app.locals.sendConversion || (conversionSender = conversionSender || googleSender());
  res.json(await drain(store, send));
}));

// CORS preflight for the POST routes the browser hits cross-origin.
app.options(['/v1/cookie', '/v1/collect'], (req, res) => {
  res.set('Access-Control-Allow-Origin', req.get('origin') || '*');
  res.set('Access-Control-Allow-Methods', 'POST, OPTIONS');
  res.set('Access-Control-Allow-Headers', 'Authorization, X-License-Key, Content-Type');
  res.set('Access-Control-Allow-Credentials', 'true');
  res.set('Access-Control-Max-Age', '86400');
  res.status(204).send();
});

app.use((err, _req, res, _next) => {
  console.error('unhandled_error', { error: err.message, stack: err.stack });
  res.status(500).json({ error: 'internal' });
});

if (require.main === module) {
  const PORT = process.env.PORT || 8080;
  app.listen(PORT, () => {
    console.log(`leadstream-backend listening on :${PORT}`);
  });
}

module.exports = { app, JOURNEY_FIELDS };
