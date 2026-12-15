/**
 * Offline conversions to Google Ads.
 *
 * A form fill whose journey holds a Google ad click is uploaded as a
 * conversion on that click. Uploads go through Google's Data Manager API
 * (events:ingest): since 2026-06-15 the Google Ads API refuses click
 * conversion uploads from developer tokens that had not used them before.
 *
 * Flow: /v1/identify queues one upload per lead (uploadFor), and
 * POST /v1/tasks/uploads sends whatever is pending (drain). The lead ID is
 * the transaction ID, so a retry can never count a fill twice.
 *
 * Only the click ID is sent. No email, hashed or not, leaves the service.
 */

'use strict';

const INGEST_URL = 'https://datamanager.googleapis.com/v1/events:ingest';
const SCOPE = 'https://www.googleapis.com/auth/datamanager';
const GOOGLE_CLICK_TYPES = ['gclid', 'gbraid', 'wbraid'];
const MAX_ATTEMPTS = 5;

const digits = (value) => String(value == null ? '' : value).replace(/\D/g, '');

/** The newest Google ad click in a journey, or null. */
function googleClick(journey) {
  for (let i = journey.length - 1; i >= 0; i--) {
    const touch = journey[i];
    if (touch.click_id && GOOGLE_CLICK_TYPES.includes(touch.click_id_type)) {
      return { type: touch.click_id_type, id: String(touch.click_id) };
    }
  }
  return null;
}

/**
 * The upload a lead calls for, or null when the site has no Google Ads
 * config, the form maps to no conversion action, or the journey has no
 * Google ad click.
 *
 * site.google_ads: {
 *   customer_id,                      the account that owns the conversion actions
 *   login_customer_id?,               the account the service's Google identity is a user of, if different
 *   conversion_actions: { <form name>: <conversion action ID>, default?: <ID> },
 *   value?, currency?,                sent with every conversion when both are set
 *   validate_only?                    Google checks the request and records nothing
 * }
 */
function uploadFor(siteKey, site, lead) {
  const config = site.google_ads;
  if (!config || digits(config.customer_id) === '') return null;

  const actions = config.conversion_actions || {};
  const mapped = lead.form && Object.hasOwn(actions, lead.form) ? actions[lead.form] : actions.default;
  const actionId = digits(mapped);
  const click = googleClick(lead.journey || []);
  if (actionId === '' || !click) return null;

  const upload = {
    upload_id: `${siteKey}_${lead.lead_id}`,
    site_key: siteKey,
    lead_id: lead.lead_id,
    form: lead.form || null,
    platform: 'google_ads',
    status: 'pending',
    attempts: 0,
    customer_id: digits(config.customer_id),
    conversion_action_id: actionId,
    click_id_type: click.type,
    click_id: click.id,
    event_time: lead.created_at,
    created_at: new Date().toISOString(),
  };
  if (digits(config.login_customer_id) !== '') upload.login_customer_id = digits(config.login_customer_id);
  if (Number(config.value) > 0 && typeof config.currency === 'string' && /^[A-Za-z]{3}$/.test(config.currency)) {
    upload.value = Number(config.value);
    upload.currency = config.currency.toUpperCase();
  }
  if (config.validate_only === true) upload.validate_only = true;
  return upload;
}

/** The events:ingest request body for one queued upload. */
function ingestBody(upload) {
  const account = (id) => ({ accountType: 'GOOGLE_ADS', accountId: id });
  const destination = {
    operatingAccount: account(upload.customer_id),
    productDestinationId: upload.conversion_action_id,
  };
  if (upload.login_customer_id) destination.loginAccount = account(upload.login_customer_id);

  const event = {
    adIdentifiers: { [upload.click_id_type]: upload.click_id },
    eventTimestamp: upload.event_time,
    transactionId: upload.lead_id,
    eventSource: 'WEB',
  };
  if (upload.value) {
    event.conversionValue = upload.value;
    event.currency = upload.currency;
  }

  return { destinations: [destination], events: [event], validateOnly: upload.validate_only === true };
}

/**
 * Sends one upload. Never throws.
 * Returns { ok: true, request_id } or { ok: false, retry, error }: a rate
 * limit, a server error or a network failure is worth another try; any
 * other answer means the request itself is wrong.
 */
async function sendUpload(upload, { fetchImpl = fetch, getToken }) {
  try {
    const res = await fetchImpl(INGEST_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + (await getToken()) },
      body: JSON.stringify(ingestBody(upload)),
      signal: AbortSignal.timeout(15000),
    });
    const text = await res.text();
    if (res.ok) {
      let requestId = null;
      try {
        requestId = JSON.parse(text).requestId || null;
      } catch {
        // A 200 with an unreadable body still counts as accepted.
      }
      return { ok: true, request_id: requestId };
    }
    return { ok: false, retry: res.status === 429 || res.status >= 500, error: `${res.status} ${text}`.slice(0, 1000) };
  } catch (err) {
    return { ok: false, retry: true, error: String(err.message || err).slice(0, 1000) };
  }
}

/** A sender that signs requests as the service's own Google identity. */
function googleSender() {
  // Required here so tests and local runs never load the auth library.
  const { GoogleAuth } = require('google-auth-library');
  const auth = new GoogleAuth({ scopes: [SCOPE] });
  return (upload) => sendUpload(upload, { getToken: () => auth.getAccessToken() });
}

/**
 * Sends every pending upload once and records what happened on each.
 * An upload that keeps failing is given up on after MAX_ATTEMPTS tries.
 */
async function drain(store, send, limit = 50) {
  const counts = { sent: 0, retrying: 0, failed: 0 };
  for (const upload of await store.pendingUploads(limit)) {
    const result = await send(upload);
    const attempts = (upload.attempts || 0) + 1;
    const patch = { attempts, updated_at: new Date().toISOString() };

    if (result.ok) {
      patch.status = upload.validate_only ? 'validated' : 'sent';
      patch.request_id = result.request_id;
      patch.error = null;
      counts.sent++;
    } else if (result.retry && attempts < MAX_ATTEMPTS) {
      patch.error = result.error;
      counts.retrying++;
    } else {
      patch.status = 'failed';
      patch.error = result.error;
      counts.failed++;
      console.error('conversion_upload_failed', { upload_id: upload.upload_id, error: result.error });
    }
    await store.updateUpload(upload.upload_id, patch);
  }
  return counts;
}

module.exports = { googleClick, uploadFor, ingestBody, sendUpload, googleSender, drain, MAX_ATTEMPTS, INGEST_URL };
