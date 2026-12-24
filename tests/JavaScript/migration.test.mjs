import assert from 'node:assert/strict';
import { test } from 'node:test';
import { pathInYear } from '../../resources/js/webtrees/pages/migration.js';

const path = {
  dead: true,
  points: [
    { year: 1800, lat: 1, lng: 1 },
    { year: 1830, lat: 2, lng: 2 },
    { year: 1840, lat: 2, lng: 2 },
    { year: 1860, lat: 3, lng: 3 },
  ],
};

test('nobody is on the map before the birth or after the death', () => {
  assert.deepEqual(pathInYear(path, 1799), { home: null, legs: [] });
  assert.equal(pathInYear(path, 1861).home, null);
  assert.equal(pathInYear({ ...path, dead: false }, 1861).home.lat, 3);
});

test('a move becomes paler, and does not disappear', () => {
  assert.deepEqual(pathInYear(path, 1830).legs.map((leg) => leg.opacity), [1]);
  assert.deepEqual(pathInYear(path, 1860).legs.map((leg) => leg.opacity), [0.5, 1]);
  assert.deepEqual(pathInYear(path, 2000).legs.map((leg) => leg.opacity), [0.2, 0.2]);
});

test('events at the same place are not a move', () => {
  assert.equal(pathInYear(path, 1845).legs.length, 1);
  assert.equal(pathInYear(path, 1845).home.lat, 2);
});
