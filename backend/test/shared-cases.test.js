'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');

const cases = require(path.join(__dirname, '..', '..', 'shared', 'attribution-cases.json'));
const { classify } = require('../src/lib/classifier');
const { weights, journeyCredits, round6 } = require('../src/lib/attribution');
const { recover } = require('../src/lib/recovery');
const { isBot } = require('../src/lib/bots');
const { JOURNEY_FIELDS } = require('../src/index');

for (const c of cases.classify) {
  test(`classify: ${c.name}`, () => {
    assert.deepEqual(classify(c.params, c.referrer, c.host), c.expect);
  });
}

for (const c of cases.weights) {
  test(`weights: ${c.name}`, () => {
    assert.deepEqual(weights(c.touches, c.model).map(round6), c.expect);
  });
}

for (const c of cases.recover) {
  test(`recover: ${c.name}`, () => {
    assert.deepEqual(recover(c.touch, c.context), c.expect);
  });
}

for (const c of cases.journey_credits) {
  test(`journey credits: ${c.name}`, () => {
    assert.deepEqual(journeyCredits(c.touches).map((t) => t.credit), c.expect);
  });
}

for (const c of cases.bots) {
  test(`bot: ${c.name}`, () => {
    assert.equal(isBot(c.user_agent), c.expect);
  });
}

test('journey fields', () => {
  assert.deepEqual(JOURNEY_FIELDS, cases.journey_fields);
});
