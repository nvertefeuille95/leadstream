'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');

const { googleClick, uploadFor, ingestBody, sendUpload, drain, MAX_ATTEMPTS, INGEST_URL } = require('../src/lib/conversions');
const { memoryStore } = require('../src/lib/store');

const SITE = {
  google_ads: {
    customer_id: '123-456-7890',
    conversion_actions: { 'Quote request': '111', default: '999' },
  },
};

function lead(overrides = {}) {
  return {
    lead_id: '0b0e6a52-6d1c-4c59-9b35-2f1f6b1a7c11',
    form: 'Quote request',
    created_at: '2026-12-15T15:00:00.000Z',
    journey: [
      { utm_source: 'google', click_id: 'g-old', click_id_type: 'gclid' },
      { utm_source: 'facebook', click_id: 'fb-1', click_id_type: 'fbclid' },
      { utm_source: 'google', click_id: 'g-new', click_id_type: 'gclid' },
      { utm_source: 'direct' },
    ],
    ...overrides,
  };
}

function reply(status, body) {
  return async () => ({ ok: status >= 200 && status < 300, status, text: async () => (typeof body === 'string' ? body : JSON.stringify(body)) });
}

test('googleClick takes the newest Google click and ignores other platforms', () => {
  assert.deepEqual(googleClick(lead().journey), { type: 'gclid', id: 'g-new' });
  assert.deepEqual(googleClick([{ click_id: 'w-1', click_id_type: 'wbraid' }]), { type: 'wbraid', id: 'w-1' });
  assert.equal(googleClick([{ click_id: 'fb-1', click_id_type: 'fbclid' }, { utm_source: 'direct' }]), null);
});

test('uploadFor maps the form to its conversion action', () => {
  const upload = uploadFor('site_a', SITE, lead());
  assert.equal(upload.upload_id, 'site_a_0b0e6a52-6d1c-4c59-9b35-2f1f6b1a7c11');
  assert.equal(upload.status, 'pending');
  assert.equal(upload.customer_id, '1234567890', 'hyphens are dropped');
  assert.equal(upload.conversion_action_id, '111');
  assert.equal(upload.click_id, 'g-new');
  assert.equal(upload.event_time, '2026-12-15T15:00:00.000Z');
  assert.equal(upload.value, undefined);
  assert.equal(upload.email_sha256, undefined, 'no email, hashed or not, is queued');
});

test('uploadFor falls back to the default action, and to nothing without one', () => {
  assert.equal(uploadFor('site_a', SITE, lead({ form: 'Newsletter' })).conversion_action_id, '999');
  assert.equal(uploadFor('site_a', SITE, lead({ form: null })).conversion_action_id, '999');
  assert.equal(uploadFor('site_a', SITE, lead({ form: 'constructor' })).conversion_action_id, '999');

  const noDefault = { google_ads: { customer_id: '1234567890', conversion_actions: { 'Quote request': '111' } } };
  assert.equal(uploadFor('site_a', noDefault, lead({ form: 'Newsletter' })), null);
});

test('uploadFor queues nothing without config or without a Google click', () => {
  assert.equal(uploadFor('site_a', {}, lead()), null);
  assert.equal(uploadFor('site_a', { google_ads: { conversion_actions: { default: '999' } } }, lead()), null);
  assert.equal(uploadFor('site_a', SITE, lead({ journey: [{ utm_source: 'direct' }] })), null);
});

test('ingestBody is the Data Manager request for one click conversion', () => {
  const site = { google_ads: { ...SITE.google_ads, login_customer_id: '555-000-1111', value: 50, currency: 'usd' } };
  assert.deepEqual(ingestBody(uploadFor('site_a', site, lead())), {
    destinations: [{
      operatingAccount: { accountType: 'GOOGLE_ADS', accountId: '1234567890' },
      productDestinationId: '111',
      loginAccount: { accountType: 'GOOGLE_ADS', accountId: '5550001111' },
    }],
    events: [{
      adIdentifiers: { gclid: 'g-new' },
      eventTimestamp: '2026-12-15T15:00:00.000Z',
      transactionId: '0b0e6a52-6d1c-4c59-9b35-2f1f6b1a7c11',
      eventSource: 'WEB',
      conversionValue: 50,
      currency: 'USD',
    }],
    validateOnly: false,
  });

  const plain = ingestBody(uploadFor('site_a', { google_ads: { ...SITE.google_ads, validate_only: true } }, lead()));
  assert.equal(plain.destinations[0].loginAccount, undefined);
  assert.equal(plain.events[0].conversionValue, undefined);
  assert.equal(plain.validateOnly, true);
});

test('sendUpload posts with the token and reads the request ID', async () => {
  const calls = [];
  const fetchImpl = async (url, options) => {
    calls.push({ url, options });
    return reply(200, { requestId: 'req-1' })();
  };
  const result = await sendUpload(uploadFor('site_a', SITE, lead()), { fetchImpl, getToken: async () => 'token-abc' });

  assert.deepEqual(result, { ok: true, request_id: 'req-1' });
  assert.equal(calls[0].url, INGEST_URL);
  assert.equal(calls[0].options.headers.Authorization, 'Bearer token-abc');
  assert.equal(JSON.parse(calls[0].options.body).events[0].transactionId, '0b0e6a52-6d1c-4c59-9b35-2f1f6b1a7c11');
});

test('sendUpload retries a server error or a network failure, not a bad request', async () => {
  const upload = uploadFor('site_a', SITE, lead());
  const getToken = async () => 't';

  const bad = await sendUpload(upload, { fetchImpl: reply(400, 'INVALID_ARGUMENT'), getToken });
  assert.equal(bad.ok, false);
  assert.equal(bad.retry, false);
  assert.match(bad.error, /^400 INVALID_ARGUMENT/);

  assert.equal((await sendUpload(upload, { fetchImpl: reply(503, 'down'), getToken })).retry, true);
  assert.equal((await sendUpload(upload, { fetchImpl: reply(429, 'slow down'), getToken })).retry, true);

  const offline = await sendUpload(upload, { fetchImpl: async () => { throw new Error('socket hang up'); }, getToken });
  assert.deepEqual(offline, { ok: false, retry: true, error: 'socket hang up' });

  const noToken = await sendUpload(upload, { fetchImpl: reply(200, {}), getToken: async () => { throw new Error('no credentials'); } });
  assert.equal(noToken.retry, true);
});

test('drain sends each pending upload once', async () => {
  const store = memoryStore({});
  await store.saveUpload(uploadFor('site_a', SITE, lead()));
  await store.saveUpload(uploadFor('site_a', SITE, lead()), 'a second queue of the same lead is ignored');

  const sent = [];
  const send = async (upload) => { sent.push(upload.lead_id); return { ok: true, request_id: 'req-9' }; };

  assert.deepEqual(await drain(store, send), { sent: 1, retrying: 0, failed: 0 });
  assert.deepEqual(await drain(store, send), { sent: 0, retrying: 0, failed: 0 }, 'nothing is left to send');
  assert.equal(sent.length, 1);
});

test('drain keeps retrying a temporary failure, then gives up', async () => {
  const store = memoryStore({});
  await store.saveUpload(uploadFor('site_a', SITE, lead()));
  const send = async () => ({ ok: false, retry: true, error: '503 down' });

  for (let i = 1; i < MAX_ATTEMPTS; i++) {
    assert.deepEqual(await drain(store, send), { sent: 0, retrying: 1, failed: 0 });
  }
  assert.deepEqual(await drain(store, send), { sent: 0, retrying: 0, failed: 1 });
  assert.deepEqual(await drain(store, send), { sent: 0, retrying: 0, failed: 0 });
});

test('drain fails a rejected request at once and marks a validate-only one as validated', async () => {
  const store = memoryStore({});
  await store.saveUpload(uploadFor('site_a', SITE, lead()));
  assert.deepEqual(await drain(store, async () => ({ ok: false, retry: false, error: '400 bad' })), { sent: 0, retrying: 0, failed: 1 });

  const patches = [];
  const spy = {
    pendingUploads: async () => [uploadFor('site_b', { google_ads: { ...SITE.google_ads, validate_only: true } }, lead())],
    updateUpload: async (id, patch) => patches.push({ id, patch }),
  };
  await drain(spy, async () => ({ ok: true, request_id: null }));
  assert.equal(patches[0].patch.status, 'validated');
  assert.equal(patches[0].patch.attempts, 1);
});
