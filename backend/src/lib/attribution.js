/**
 * Attribution models. Pure logic, no I/O. weights() is a port of
 * plugin/includes/class-attribution.php; both must pass the cases in
 * shared/attribution-cases.json, so change them together.
 *
 * journeyCredits() adds the Direct credit rule on top: a Direct touch with
 * no recovered source stays in the journey but takes no credit, unless the
 * journey has nothing else.
 */

'use strict';

const { isDirect } = require('./classifier');

const MODELS = ['last', 'first', 'linear', 'position', 'time'];

const POSITION_FIRST_LAST = 0.4;
const POSITION_MIDDLE = 0.2;
const TIME_DECAY_HALF_LIFE_SECONDS = 604800; // 7 days

// Accepts MySQL 'Y-m-d H:i:s' (UTC, as the plugin stores it) or ISO 8601.
function timestampOf(touch) {
  const raw = touch && touch.created_at;
  if (!raw) return 0;
  const text = String(raw);
  const ms = Date.parse(text.includes('T') ? text : text.replace(' ', 'T') + 'Z');
  return Number.isNaN(ms) ? 0 : Math.floor(ms / 1000);
}

function positionWeights(count) {
  if (count === 2) return [0.5, 0.5];
  const w = new Array(count).fill(POSITION_MIDDLE / (count - 2));
  w[0] = POSITION_FIRST_LAST;
  w[count - 1] = POSITION_FIRST_LAST;
  return w;
}

function timeDecayWeights(touches) {
  const lastTs = timestampOf(touches[touches.length - 1]);
  const raw = touches.map((t) => {
    const age = Math.max(0, lastTs - timestampOf(t));
    return Math.pow(0.5, age / TIME_DECAY_HALF_LIFE_SECONDS);
  });
  const sum = raw.reduce((a, b) => a + b, 0);
  return raw.map((w) => w / sum);
}

/** Touches are oldest first. Returns one weight per touch, summing to 1. */
function weights(touches, model = 'last') {
  const count = touches.length;
  if (count === 0) return [];
  if (count === 1) return [1];

  switch (model) {
    case 'first': {
      const w = new Array(count).fill(0);
      w[0] = 1;
      return w;
    }
    case 'linear':
      return new Array(count).fill(1 / count);
    case 'position':
      return positionWeights(count);
    case 'time':
      return timeDecayWeights(touches);
    case 'last':
    default: {
      const w = new Array(count).fill(0);
      w[count - 1] = 1;
      return w;
    }
  }
}

function round6(n) {
  return Math.round(n * 1e6) / 1e6;
}

function takesCredit(touch) {
  return !(isDirect(touch) && !touch.recovered_source);
}

/**
 * Returns the touches with a `credit` object holding each model's share,
 * e.g. { last: 1, first: 0, linear: 0.5, position: 0.5, time: 0.61 }.
 */
function journeyCredits(touches) {
  const creditable = touches.filter(takesCredit);
  const pool = creditable.length > 0 ? creditable : touches;
  const credits = new Map(pool.map((t) => [t, {}]));

  for (const model of MODELS) {
    const w = weights(pool, model);
    pool.forEach((t, i) => {
      credits.get(t)[model] = round6(w[i]);
    });
  }

  const zero = Object.fromEntries(MODELS.map((m) => [m, 0]));
  return touches.map((t) => ({ ...t, credit: credits.get(t) || { ...zero } }));
}

module.exports = { MODELS, weights, journeyCredits, round6 };
