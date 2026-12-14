/**
 * Journey rows for BigQuery: one row per touch of every identified form fill,
 * so a report can sum credit by source under any model.
 *
 * The table is `<dataset>.journey_touches` (schema in bigquery/journey_touches.json,
 * created once per project; see README, "BigQuery"). Firestore stays the
 * record: a failed insert is logged and the lead is still stored there.
 */

'use strict';

const TABLE = 'journey_touches';

const MODELS = ['first', 'last', 'linear', 'position', 'time'];

function journeyRows(siteKey, lead) {
  const journey = lead.journey || [];
  return journey.map((touch, i) => {
    const row = {
      site_key: siteKey,
      lead_id: lead.lead_id,
      visitor_id: lead.visitor_id,
      email_sha256: lead.email_sha256 || null,
      form: lead.form || null,
      self_reported: lead.self_reported || null,
      lead_created_at: lead.created_at,
      touch_number: i + 1,
      touch_count: journey.length,
      touch_at: touch.created_at,
      source: touch.utm_source || null,
      medium: touch.utm_medium || null,
      campaign: touch.utm_campaign || null,
      term: touch.utm_term || null,
      content: touch.utm_content || null,
      click_id: touch.click_id || null,
      click_id_type: touch.click_id_type || null,
      referrer: touch.referrer || null,
      page_url: touch.page_url || null,
      recovered_source: touch.recovered_source || null,
      recovered_medium: touch.recovered_medium || null,
      recovered_campaign: touch.recovered_campaign || null,
      recovery_confidence: touch.recovery_confidence || null,
      recovery_reason: touch.recovery_reason || null,
      recovery_detail: touch.recovery_detail || null,
    };
    for (const model of MODELS) {
      row['credit_' + model] = touch.credit ? touch.credit[model] : null;
    }
    return row;
  });
}

/**
 * `table` is a @google-cloud/bigquery Table. writeLead never throws: the form
 * handler is waiting on the journey, and a reporting copy must not cost it.
 */
function bigqueryWarehouse(table) {
  return {
    async writeLead(siteKey, lead) {
      const rows = journeyRows(siteKey, lead);
      if (rows.length === 0) return;
      try {
        // insertId lets BigQuery drop a retried row.
        await table.insert(
          rows.map((row) => ({ insertId: `${row.lead_id}:${row.touch_number}`, json: row })),
          { raw: true }
        );
      } catch (err) {
        const rowError = err.errors && err.errors[0] && err.errors[0].errors && err.errors[0].errors[0];
        console.error('bigquery_insert_failed', {
          lead_id: lead.lead_id,
          error: err.message,
          detail: rowError ? rowError.message : undefined,
        });
      }
    },
  };
}

module.exports = { TABLE, journeyRows, bigqueryWarehouse };
