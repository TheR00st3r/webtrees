import assert from 'node:assert/strict';
import { test } from 'node:test';
import { certainResult } from '../../resources/js/webtrees/pages/place-match.js';

const places = (...texts) => texts.map((text) => ({ text }));

test('the name and the country are the same', () => {
  const results = places('Neustadt, Sachsen, Deutschland', 'Neustadt, Bern, Schweiz');

  assert.equal(certainResult('Neustadt, Bern, Schweiz', results), 1);
  assert.equal(certainResult('Schönau (Kreis X), DEUTSCHLAND', places('Schonau, Bayern, Deutschland')), 0);
});

test('do not guess when the place is in another country, or has another name', () => {
  assert.equal(certainResult('Neustadt, Polen', places('Neustadt, Sachsen, Deutschland')), -1);
  assert.equal(certainResult('Heinrichsdorf, Deutschland', places('Heinrichsdorfer Weg, Berlin, Deutschland')), -1);
  assert.equal(certainResult('', places('Berlin, Deutschland')), -1);
});

test('a name without a region must be unique', () => {
  assert.equal(certainResult('Berlin', places('Berlin, Deutschland')), 0);
  assert.equal(certainResult('Neustadt', places('Neustadt, Sachsen, Deutschland', 'Neustadt, Bern, Schweiz')), -1);
});
