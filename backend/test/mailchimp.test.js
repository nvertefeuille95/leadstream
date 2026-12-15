'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');

const { configFor, lookup, mergeEmailClicks } = require('../src/lib/mailchimp');

const CONFIG = { audienceId: 'abc123def4', apiKey: 'not-a-real-key-us21' };
const EMAIL = 'jane@example.com';
const HASH = crypto.createHash('md5').update(EMAIL).digest('hex');
const MEMBER = `https://us21.api.mailchimp.com/3.0/lists/abc123def4/members/${HASH}`;

function fakeFetch(answers) {
  const calls = [];
  const fetchImpl = async (url, options) => {
    calls.push({ url, options });
    const hit = Object.entries(answers).find(([part]) => url.includes(part));
    if (!hit) throw new Error('network down');
    const [, { status = 200, body = {} }] = hit;
    return { ok: status >= 200 && status < 300, status, json: async () => body };
  };
  return { fetchImpl, calls };
}

test('configFor needs both an audience on the site and a key for that site', () => {
  process.env.LEADSTREAM_MAILCHIMP_KEYS = JSON.stringify({ site_a: 'not-a-real-key-us21' });
  assert.deepEqual(configFor('site_a', { mailchimp: { audience_id: 'abc123def4' } }), CONFIG);
  assert.equal(configFor('site_a', {}), null, 'no audience on the site');
  assert.equal(configFor('site_b', { mailchimp: { audience_id: 'abc123def4' } }), null, 'no key for the site');
  assert.equal(configFor('site_a', { mailchimp: { audience_id: '../members' } }), null, 'an audience ID is letters and digits');
  process.env.LEADSTREAM_MAILCHIMP_KEYS = 'not json';
  assert.equal(configFor('site_a', { mailchimp: { audience_id: 'abc123def4' } }), null);
  delete process.env.LEADSTREAM_MAILCHIMP_KEYS;
});

test('lookup asks for the member and its clicks, with the key as the bearer token', async () => {
  const { fetchImpl, calls } = fakeFetch({
    'fields=unique_email_id': { body: { unique_email_id: 'eid-9' } },
    '/activity': {
      body: {
        activity: [
          { action: 'click', timestamp: '2026-12-10T14:00:00+00:00', title: 'December news', url: 'https://www.mysite.com/pricing', type: 'regular', campaign_id: 'c1' },
          { action: 'open', timestamp: '2026-12-10T13:59:00+00:00', title: 'December news' },
          { action: 'click', timestamp: 'not a date', url: 'https://www.mysite.com/' },
        ],
      },
    },
  });

  const known = await lookup(CONFIG, EMAIL, { fetchImpl });

  assert.deepEqual(known, {
    member: true,
    unique_email_id: 'eid-9',
    clicks: [{ created_at: '2026-12-10T14:00:00.000Z', campaign: 'December news', url: 'https://www.mysite.com/pricing' }],
  });
  assert.deepEqual(calls.map((c) => c.url).sort(), [
    MEMBER + '/activity?action=click',
    MEMBER + '?fields=unique_email_id',
  ]);
  assert.ok(calls.every((c) => c.options.headers.Authorization === 'Bearer ' + CONFIG.apiKey));
});

test('lookup comes back empty, and never throws, when Mailchimp does not know the address or is down', async () => {
  const none = { member: false, unique_email_id: null, clicks: [] };

  const notFound = fakeFetch({ members: { status: 404 } });
  assert.deepEqual(await lookup(CONFIG, EMAIL, { fetchImpl: notFound.fetchImpl }), none);

  const down = fakeFetch({});
  assert.deepEqual(await lookup(CONFIG, EMAIL, { fetchImpl: down.fetchImpl }), none);

  const badKey = fakeFetch({ members: { body: {} } });
  assert.deepEqual(await lookup({ ...CONFIG, apiKey: 'key-evil.example.com/x' }, EMAIL, { fetchImpl: badKey.fetchImpl }), none);
  assert.equal(badKey.calls.length, 0, 'a key with no data center never becomes a request');
});

test('lookup keeps the member ID when only the click feed fails', async () => {
  const { fetchImpl } = fakeFetch({
    'fields=unique_email_id': { body: { unique_email_id: 'eid-9' } },
    '/activity': { status: 500 },
  });
  const warned = [];
  const warn = console.warn;
  console.warn = (...args) => warned.push(args);
  try {
    assert.deepEqual(await lookup(CONFIG, EMAIL, { fetchImpl }), { member: true, unique_email_id: 'eid-9', clicks: [] });
  } finally {
    console.warn = warn;
  }
  assert.deepEqual(warned, [['mailchimp_lookup_failed', { call: 'activity', error: 'mailchimp returned 500' }]], 'the failure is logged, without the address');
});

const NOW = Date.parse('2026-12-15T15:00:00.000Z');
const CONTEXT = { domains: ['mysite.com'], lookbackDays: 30, now: NOW };

function click(createdAt, overrides = {}) {
  return { created_at: createdAt, campaign: 'December news', url: 'https://www.mysite.com/pricing', ...overrides };
}

test('a click the cookie never saw becomes a mailchimp / email touch, in time order', () => {
  const touches = [{ utm_source: 'direct', utm_medium: 'direct', created_at: '2026-12-15T14:59:00.000Z' }];

  const merged = mergeEmailClicks(touches, [click('2026-12-12T10:00:00.000Z')], CONTEXT);

  assert.equal(merged.added, 1);
  assert.equal(merged.recovered, 0);
  assert.deepEqual(merged.touches, [
    { utm_source: 'mailchimp', utm_medium: 'email', utm_campaign: 'December news', page_url: 'https://www.mysite.com/pricing', created_at: '2026-12-12T10:00:00.000Z' },
    touches[0],
  ]);
});

test('a click just before an unexplained Direct visit explains that visit instead of adding a touch', () => {
  const touches = [{ utm_source: 'direct', utm_medium: 'direct', recovery_reason: 'unknown', created_at: '2026-12-15T14:00:05.000Z' }];

  const merged = mergeEmailClicks(touches, [click('2026-12-15T14:00:00.000Z')], CONTEXT);

  assert.equal(merged.added, 0);
  assert.equal(merged.recovered, 1);
  assert.equal(merged.touches.length, 1);
  assert.deepEqual(merged.touches[0], {
    utm_source: 'direct',
    utm_medium: 'direct',
    created_at: '2026-12-15T14:00:05.000Z',
    recovered_source: 'mailchimp',
    recovered_medium: 'email',
    recovered_campaign: 'December news',
    recovery_confidence: 'medium',
    recovery_reason: 'email_click',
    recovery_detail: 'December news',
  });
  assert.equal(touches[0].recovered_source, undefined, 'the stored touch is not changed');
});

test('a click the cookie already saw adds nothing', () => {
  const sourced = [{ utm_source: 'newsletter', utm_medium: 'email', created_at: '2026-12-15T14:00:03.000Z' }];
  const recoveredAlready = [{
    utm_source: 'direct', utm_medium: 'direct', recovered_source: 'mailchimp', recovered_medium: 'email',
    recovery_reason: 'tracking_param', created_at: '2026-12-15T14:00:03.000Z',
  }];

  for (const touches of [sourced, recoveredAlready]) {
    const merged = mergeEmailClicks(touches, [click('2026-12-15T14:00:00.000Z')], CONTEXT);
    assert.deepEqual(merged, { touches, added: 0, recovered: 0 });
  }
});

test('clicks to another site, older than the lookback, or after the fill are ignored', () => {
  const merged = mergeEmailClicks([], [
    click('2026-12-14T10:00:00.000Z', { url: 'https://www.youtube.com/watch?v=1' }),
    click('2026-12-14T10:00:00.000Z', { url: 'https://notmysite.com/' }),
    click('2026-12-14T10:00:00.000Z', { url: '' }),
    click('2026-10-01T10:00:00.000Z'),
    click('2026-12-15T15:00:01.000Z'),
  ], CONTEXT);

  assert.deepEqual(merged, { touches: [], added: 0, recovered: 0 });
});

test('two clicks from one read of an email are one touch', () => {
  const merged = mergeEmailClicks([], [
    click('2026-12-14T10:00:30.000Z', { url: 'https://www.mysite.com/contact' }),
    click('2026-12-14T10:00:00.000Z'),
    click('2026-12-10T09:00:00.000Z'),
  ], CONTEXT);

  assert.equal(merged.added, 2);
  assert.deepEqual(merged.touches.map((t) => [t.created_at, t.page_url]), [
    ['2026-12-10T09:00:00.000Z', 'https://www.mysite.com/pricing'],
    ['2026-12-14T10:00:00.000Z', 'https://www.mysite.com/pricing'],
  ]);
});
