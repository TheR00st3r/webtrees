import assert from 'node:assert/strict';
import { test } from 'node:test';
import { frameBetween } from '../../resources/js/webtrees/pages/faces.js';

const image = { left: 100, top: 50, width: 200, height: 100 };

test('a frame can be drawn in any direction', () => {
  const expected = { left: 0.25, top: 0.5, width: 0.5, height: 0.25 };

  assert.deepEqual(frameBetween({ x: 150, y: 100 }, { x: 250, y: 125 }, image), expected);
  assert.deepEqual(frameBetween({ x: 250, y: 125 }, { x: 150, y: 100 }, image), expected);
});

test('a frame ends at the edge of the image', () => {
  assert.deepEqual(frameBetween({ x: 200, y: 100 }, { x: 999, y: 999 }, image), { left: 0.5, top: 0.5, width: 0.5, height: 0.5 });
});
