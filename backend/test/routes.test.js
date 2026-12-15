'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');

const SITE = 'site_test_0001';
const SECRET = 'test-secret-not-real';
const ORIGIN = 'https://www.mysite.com';
const ADS_SITE = 'site_test_ads1';
const TASKS_SECRET = 'tasks-secret-not-real';
const MC_SITE = 'site_test_mc01';

// No GOOGLE_CLOUD_PROJECT, so the service uses the in-memory store.
delete process.env.GOOGLE_CLOUD_PROJECT;
process.env.LEADSTREAM_SITES = JSON.stringify({
  [SITE]: {
    domains: ['mysite.com'],
    secret_sha256: crypto.createHash('sha256').update(SECRET).digest('hex'),
  },
  [ADS_SITE]: {
    domains: ['adsite.com'],
    secret_sha256: crypto.createHash('sha256').update(SECRET).digest('hex'),
    google_ads: { customer_id: '123-456-7890', conversion_actions: { 'Quote request': '111' } },
  },
  [MC_SITE]: {
    domains: ['mcsite.com'],
    secret_sha256: crypto.createHash('sha256').update(SECRET).digest('hex'),
    mailchimp: { audience_id: 'abc123def4' },
  },
});
process.env.LEADSTREAM_MAILCHIMP_KEYS = JSON.stringify({ [MC_SITE]: 'not-a-real-key-us21' });
process.env.LEADSTREAM_TASKS_SECRET_SHA256 = crypto.createHash('sha256').update(TASKS_SECRET).digest('hex');

const { app } = require('../src/index');

let server;
let base;

test.before(async () => {
  server = app.listen(0);
  await new Promise((resolve) => server.once('listening', resolve));
  base = `http://127.0.0.1:${server.address().port}`;
});

test.after(() => server.close());

function collect(body, { origin = ORIGIN, cookie, userAgent } = {}) {
  const headers = { 'Content-Type': 'application/json' };
  if (origin) headers.Origin = origin;
  if (cookie) headers.Cookie = cookie;
  if (userAgent) headers['User-Agent'] = userAgent;
  return fetch(base + '/v1/collect', { method: 'POST', headers, body: JSON.stringify({ site_key: SITE, ...body }) });
}

function identify(body, secret = SECRET) {
  return fetch(base + '/v1/identify', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + secret },
    body: JSON.stringify({ site_key: SITE, ...body }),
  });
}

function setCookies(res) {
  return Object.fromEntries(res.headers.getSetCookie().map((c) => {
    const [pair] = c.split(';');
    const eq = pair.indexOf('=');
    return [pair.slice(0, eq), { value: decodeURIComponent(pair.slice(eq + 1)), raw: c }];
  }));
}

test('collect rejects an unknown site key', async () => {
  const res = await collect({ site_key: 'site_nope_0001', url: 'https://www.mysite.com/' });
  assert.equal(res.status, 401);
});

test('collect rejects a request from another origin', async () => {
  const res = await collect({ url: 'https://www.mysite.com/' }, { origin: 'https://evil.example' });
  assert.equal(res.status, 403);
});

test('collect rejects a page URL on another domain', async () => {
  const res = await collect({ url: 'https://evil.example/' });
  assert.equal(res.status, 400);
});

test('internal navigation records nothing but still sets the visitor cookie', async () => {
  const res = await collect({ url: 'https://www.mysite.com/services/', referrer: 'https://www.mysite.com/' });
  const body = await res.json();
  assert.equal(body.captured, false);
  assert.match(setCookies(res).leadstream_visitor.raw, /Domain=\.mysite\.com; Path=\/; Max-Age=31536000; Secure; SameSite=Lax/);
});

test('ad click, then a direct return visit, then a form fill', async () => {
  // 1. Google Ads click.
  const first = await collect({ url: 'https://www.mysite.com/lp/?gclid=g-123&utm_campaign=brand', referrer: 'https://www.google.com/' });
  const firstBody = await first.json();
  const firstCookies = setCookies(first);
  assert.equal(firstBody.captured, true);
  assert.equal(firstBody.source, 'google');
  assert.equal(firstCookies.leadstream_utm_source.value, 'google');
  assert.equal(firstCookies.leadstream_click_id.value, 'g-123');
  assert.equal(firstCookies.leadstream_first_page.value, 'https://www.mysite.com/lp/?gclid=g-123&utm_campaign=brand');
  assert.equal(firstCookies.leadstream_visitor.value, firstBody.visitor_id);

  // 2. Same visitor comes back by typing the address.
  const cookie = Object.entries(firstCookies).map(([name, c]) => `${name}=${encodeURIComponent(c.value)}`).join('; ');
  const second = await collect({ url: 'https://www.mysite.com/apply/', referrer: '' }, { cookie });
  const secondBody = await second.json();
  const secondCookies = setCookies(second);
  assert.equal(secondBody.visitor_id, firstBody.visitor_id);
  assert.equal(secondBody.source, 'google', 'direct return visit is recovered to the earlier source');
  assert.equal(secondCookies.leadstream_utm_source, undefined, 'a direct visit never replaces the attribution cookies');

  // 3. The site's form handler asks for the journey.
  const res = await identify({ visitor_id: firstBody.visitor_id, email: 'Pat@Example.com', form: 'Application' });
  const { journey, lead_id: leadId } = await res.json();
  assert.equal(res.status, 200);
  assert.match(leadId, /^[0-9a-f-]{36}$/);
  assert.equal(journey.length, 2);

  assert.equal(journey[0].utm_source, 'google');
  assert.equal(journey[0].utm_campaign, 'brand');
  assert.equal(journey[0].click_id, 'g-123');
  assert.deepEqual(journey[0].credit, { last: 0, first: 1, linear: 0.5, position: 0.5, time: 0.5 });

  assert.equal(journey[1].utm_source, 'direct', 'the raw source is kept');
  assert.equal(journey[1].recovered_source, 'google');
  assert.equal(journey[1].recovered_campaign, 'brand');
  assert.equal(journey[1].recovery_reason, 'return_visit');
  assert.equal(journey[1].recovery_confidence, 'medium');
  assert.equal(journey[1].user_agent, undefined, 'internal fields are not returned');
});

test('direct-only visitor: unknown until the form says how they heard', async () => {
  const visit = await collect({ url: 'https://www.mysite.com/', referrer: '' });
  const { visitor_id: visitorId, source } = await visit.json();
  assert.equal(source, 'direct');

  const plain = await (await identify({ visitor_id: visitorId })).json();
  assert.equal(plain.journey[0].recovery_reason, 'unknown');
  assert.equal(plain.journey[0].credit.last, 1, 'Direct takes the credit when it is all there is');

  const told = await (await identify({ visitor_id: visitorId, self_reported: 'Saw you on LinkedIn' })).json();
  assert.equal(told.journey[0].recovered_source, 'linkedin');
  assert.equal(told.journey[0].recovery_reason, 'self_reported');
  assert.equal(told.journey[0].recovery_confidence, 'low');
});

test('two devices, one email: the second form fill carries both journeys', async () => {
  // Phone: clicks an ad and fills a form.
  const phone = await (await collect({ url: 'https://www.mysite.com/lp/?gclid=g-phone&utm_campaign=spring', referrer: 'https://www.google.com/' })).json();
  const first = await (await identify({ visitor_id: phone.visitor_id, email: 'two.devices@example.com' })).json();
  assert.deepEqual(first.visitor_ids, [phone.visitor_id]);
  assert.equal(first.journey.length, 1);

  // Laptop: a new browser, so a new visitor ID, typing the address.
  const laptop = await (await collect({ url: 'https://www.mysite.com/apply/', referrer: '' })).json();
  assert.notEqual(laptop.visitor_id, phone.visitor_id);
  assert.equal(laptop.source, 'direct', 'at visit time nothing ties the laptop to the phone');

  // Same person, same email, different capitalisation.
  const second = await (await identify({ visitor_id: laptop.visitor_id, email: ' Two.Devices@Example.com ' })).json();
  assert.deepEqual(second.visitor_ids, [laptop.visitor_id, phone.visitor_id]);
  assert.equal(second.visitor_id, laptop.visitor_id);
  assert.equal(second.journey.length, 2);
  assert.equal(second.journey[0].click_id, 'g-phone');
  assert.equal(second.journey[1].utm_source, 'direct', 'the raw source is kept');
  assert.equal(second.journey[1].recovered_source, 'google');
  assert.equal(second.journey[1].recovered_campaign, 'spring');
  assert.equal(second.journey[1].recovery_reason, 'return_visit');
  assert.deepEqual(second.journey[1].credit, { last: 1, first: 0, linear: 0.5, position: 0.5, time: 0.5 }, 'credited as its recovered source, like a same-device return visit');
  assert.equal(second.journey[0].credit.first, 1);
});

test('another email, or none, never pulls in someone else\'s journey', async () => {
  const a = await (await collect({ url: 'https://www.mysite.com/?gclid=g-a', referrer: 'https://www.google.com/' })).json();
  await identify({ visitor_id: a.visitor_id, email: 'person.a@example.com' });

  const b = await (await collect({ url: 'https://www.mysite.com/', referrer: '' })).json();
  const other = await (await identify({ visitor_id: b.visitor_id, email: 'person.b@example.com' })).json();
  assert.deepEqual(other.visitor_ids, [b.visitor_id]);
  assert.equal(other.journey.length, 1);
  assert.equal(other.journey[0].recovery_reason, 'unknown');

  const none = await (await identify({ visitor_id: b.visitor_id })).json();
  assert.deepEqual(none.visitor_ids, [b.visitor_id]);

  const bad = await (await identify({ visitor_id: b.visitor_id, email: 'not-an-email' })).json();
  assert.deepEqual(bad.visitor_ids, [b.visitor_id]);
});

test('a form fill after a Google ad click is uploaded once', async () => {
  const sent = [];
  app.locals.sendConversion = async (upload) => { sent.push(upload); return { ok: true, request_id: 'req-1' }; };
  const tasks = (secret) => fetch(base + '/v1/tasks/uploads', { method: 'POST', headers: { Authorization: 'Bearer ' + secret } });

  const origin = 'https://www.adsite.com';
  const visit = await (await collect({ site_key: ADS_SITE, url: 'https://www.adsite.com/?gclid=g-777', referrer: 'https://www.google.com/' }, { origin })).json();
  const fill = await (await identify({ site_key: ADS_SITE, visitor_id: visit.visitor_id, form: 'Quote request' })).json();

  // A form with no conversion action mapped, and a fill with no ad click, queue nothing.
  await identify({ site_key: ADS_SITE, visitor_id: visit.visitor_id, form: 'Newsletter' });
  const organic = await (await collect({ site_key: ADS_SITE, url: 'https://www.adsite.com/', referrer: 'https://www.bing.com/' }, { origin })).json();
  await identify({ site_key: ADS_SITE, visitor_id: organic.visitor_id, form: 'Quote request' });

  assert.equal((await tasks('wrong-secret')).status, 401);
  assert.equal(sent.length, 0);

  assert.deepEqual(await (await tasks(TASKS_SECRET)).json(), { sent: 1, retrying: 0, failed: 0 });
  assert.equal(sent.length, 1);
  assert.equal(sent[0].lead_id, fill.lead_id);
  assert.equal(sent[0].click_id, 'g-777');
  assert.equal(sent[0].conversion_action_id, '111');

  assert.deepEqual(await (await tasks(TASKS_SECRET)).json(), { sent: 0, retrying: 0, failed: 0 }, 'a second run sends nothing again');
  assert.equal(sent.length, 1);
  delete app.locals.sendConversion;
});

test('the Mailchimp link joins the device that clicked the email and adds a click the cookie never saw', async () => {
  const asked = [];
  const clickedAt = new Date(Date.now() - 3 * 86400000).toISOString();
  app.locals.mailchimpLookup = async (config, email) => {
    asked.push([config.audienceId, email]);
    return {
      member: true,
      unique_email_id: 'eid-77',
      clicks: [{ created_at: clickedAt, campaign: 'December news', url: 'https://www.mcsite.com/pricing' }],
    };
  };
  const origin = 'https://www.mcsite.com';

  // Phone: opened from the email, never filled a form.
  const phone = await (await collect({ site_key: MC_SITE, url: 'https://www.mcsite.com/?mc_cid=c1&mc_eid=eid-77', referrer: '' }, { origin })).json();
  // Laptop: typed the address in and filled the form.
  const laptop = await (await collect({ site_key: MC_SITE, url: 'https://www.mcsite.com/', referrer: '' }, { origin })).json();
  const fill = await (await identify({ site_key: MC_SITE, visitor_id: laptop.visitor_id, email: ' Jane@Example.com ' })).json();

  assert.deepEqual(asked, [['abc123def4', 'jane@example.com']]);
  assert.deepEqual(fill.visitor_ids, [laptop.visitor_id, phone.visitor_id]);
  assert.deepEqual(
    fill.journey.map((t) => [t.utm_source, t.utm_campaign || null, t.recovered_source || null, t.recovery_reason || null]),
    [
      ['mailchimp', 'December news', null, null],
      ['direct', null, 'mailchimp', 'tracking_param'],
      ['direct', null, 'mailchimp', 'return_visit'],
    ]
  );
  assert.equal(fill.journey[0].created_at, clickedAt);

  // A fill with no email, and a site with no Mailchimp config, never ask Mailchimp.
  await identify({ site_key: MC_SITE, visitor_id: laptop.visitor_id });
  const other = await (await collect({ url: 'https://www.mysite.com/', referrer: '' })).json();
  await identify({ visitor_id: other.visitor_id, email: 'jane@example.com' });
  assert.equal(asked.length, 1);
  delete app.locals.mailchimpLookup;
});

test('same visit twice in a minute is one touch; a differently explained Direct visit is its own', async () => {
  const first = await collect({ url: 'https://www.mysite.com/', referrer: '' });
  const { visitor_id: visitorId } = await first.json();
  const cookie = 'leadstream_visitor=' + visitorId;

  await collect({ url: 'https://www.mysite.com/', referrer: '' }, { cookie });
  await collect({ url: 'https://www.mysite.com/?mc_cid=abc', referrer: '' }, { cookie });

  const { journey } = await (await identify({ visitor_id: visitorId })).json();
  assert.deepEqual(
    journey.map((t) => [t.recovered_source || null, t.recovery_reason]),
    [[null, 'unknown'], ['mailchimp', 'tracking_param']]
  );
});

test('in-app browser visit is recovered at collect time', async () => {
  const res = await collect(
    { url: 'https://www.mysite.com/', referrer: '' },
    { userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 [LinkedInApp]/9.30' }
  );
  assert.equal((await res.json()).source, 'linkedin');
});

test('identify needs the site secret', async () => {
  const res = await identify({ visitor_id: crypto.randomUUID() }, 'wrong-secret');
  assert.equal(res.status, 401);
});

test('identify rejects a malformed visitor ID', async () => {
  const res = await identify({ visitor_id: 'abc' });
  assert.equal(res.status, 400);
});

test('the standalone script is served as cacheable JavaScript that parses', async () => {
  const res = await fetch(base + '/ls.js');
  assert.equal(res.status, 200);
  assert.match(res.headers.get('content-type'), /^application\/javascript/);
  assert.equal(res.headers.get('cache-control'), 'public, max-age=3600');
  const source = await res.text();
  assert.doesNotThrow(() => new (require('node:vm').Script)(source));
});

test('a bot visit is not stored and sets no cookies', async () => {
  const googlebot = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

  const bot = await collect({ url: 'https://www.mysite.com/?gclid=g-bot', referrer: '' }, { userAgent: googlebot });
  assert.equal(bot.status, 200);
  assert.deepEqual(await bot.json(), { captured: false, bot: true });
  assert.deepEqual(bot.headers.getSetCookie(), []);
  assert.equal(bot.headers.get('access-control-allow-origin'), ORIGIN);

  // Even with a real visitor's cookie, a bot request adds nothing to the journey.
  const person = await collect({ url: 'https://www.mysite.com/?gclid=g-person', referrer: '' });
  const visitorId = (await person.json()).visitor_id;
  await collect(
    { url: 'https://www.mysite.com/?gclid=g-bot-2', referrer: '' },
    { userAgent: googlebot, cookie: `leadstream_visitor=${visitorId}` }
  );
  const lead = await (await identify({ visitor_id: visitorId, email: 'bot-check@example.com' })).json();
  assert.equal(lead.journey.length, 1);
});

test('preflight for collect allows credentials from the calling origin', async () => {
  const res = await fetch(base + '/v1/collect', { method: 'OPTIONS', headers: { Origin: ORIGIN } });
  assert.equal(res.status, 204);
  assert.equal(res.headers.get('access-control-allow-origin'), ORIGIN);
  assert.equal(res.headers.get('access-control-allow-credentials'), 'true');
});
