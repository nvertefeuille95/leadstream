'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const { journeyRows, bigqueryWarehouse } = require('../src/lib/warehouse');

const LEAD = {
  lead_id: '11111111-1111-4111-8111-111111111111',
  visitor_id: '22222222-2222-4222-8222-222222222222',
  email_sha256: 'abc123',
  form: 'audit',
  self_reported: null,
  created_at: '2026-12-14T20:26:50.113Z',
  journey: [
    {
      created_at: '2026-12-14T20:26:24.467Z',
      utm_source: 'google',
      utm_medium: 'cpc',
      utm_campaign: 'spring',
      click_id: 'abc',
      click_id_type: 'gclid',
      page_url: 'https://www.mysite.com/?gclid=abc',
      credit: { first: 1, last: 0, linear: 0.5, position: 0.5, time: 0.499999 },
    },
    {
      created_at: '2026-12-14T20:26:29.733Z',
      utm_source: 'direct',
      utm_medium: 'direct',
      page_url: 'https://www.mysite.com/contact/',
      recovered_source: 'google',
      recovered_medium: 'cpc',
      recovered_campaign: 'spring',
      recovery_confidence: 'medium',
      recovery_reason: 'return_visit',
      recovery_detail: 'google/cpc earlier today',
      credit: { first: 0, last: 1, linear: 0.5, position: 0.5, time: 0.500001 },
    },
  ],
};

test('journeyRows gives one row per touch, with the lead on each', () => {
  const rows = journeyRows('site_test_0001', LEAD);
  assert.equal(rows.length, 2);

  assert.equal(rows[0].site_key, 'site_test_0001');
  assert.equal(rows[0].lead_id, LEAD.lead_id);
  assert.equal(rows[0].lead_created_at, LEAD.created_at);
  assert.equal(rows[0].touch_number, 1);
  assert.equal(rows[0].touch_count, 2);
  assert.equal(rows[0].source, 'google');
  assert.equal(rows[0].click_id_type, 'gclid');
  assert.equal(rows[0].recovered_source, null);
  assert.equal(rows[0].credit_first, 1);
  assert.equal(rows[0].credit_time, 0.499999);

  assert.equal(rows[1].touch_number, 2);
  assert.equal(rows[1].source, 'direct');
  assert.equal(rows[1].recovered_source, 'google');
  assert.equal(rows[1].recovery_reason, 'return_visit');
  assert.equal(rows[1].credit_last, 1);
});

test('every row column is in the table schema, and the other way round', () => {
  const schema = JSON.parse(
    fs.readFileSync(path.join(__dirname, '..', 'bigquery', 'journey_touches.json'), 'utf8')
  ).map((column) => column.name);
  assert.deepEqual(Object.keys(journeyRows('site_test_0001', LEAD)[0]).sort(), schema.sort());
});

test('writeLead inserts the rows with an id BigQuery can dedupe on', async () => {
  const calls = [];
  const table = { insert: async (rows, options) => calls.push({ rows, options }) };

  await bigqueryWarehouse(table).writeLead('site_test_0001', LEAD);

  assert.equal(calls.length, 1);
  assert.deepEqual(calls[0].options, { raw: true });
  assert.deepEqual(calls[0].rows.map((r) => r.insertId), [LEAD.lead_id + ':1', LEAD.lead_id + ':2']);
  assert.equal(calls[0].rows[1].json.recovered_source, 'google');
});

test('writeLead skips a lead with no touches', async () => {
  let called = false;
  const table = { insert: async () => { called = true; } };

  await bigqueryWarehouse(table).writeLead('site_test_0001', { ...LEAD, journey: [] });

  assert.equal(called, false);
});

test('writeLead does not throw when BigQuery fails', async (t) => {
  const logged = t.mock.method(console, 'error', () => {});
  const table = { insert: async () => { throw new Error('boom'); } };

  await bigqueryWarehouse(table).writeLead('site_test_0001', LEAD);

  assert.equal(logged.mock.callCount(), 1);
  assert.equal(logged.mock.calls[0].arguments[0], 'bigquery_insert_failed');
});
