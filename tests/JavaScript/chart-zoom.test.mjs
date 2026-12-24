import assert from 'node:assert/strict';
import { test } from 'node:test';
import { limitZoom, scrollAfterZoom } from '../../resources/js/webtrees/pages/chart-geometry.js';

test('the point under the mouse does not move', () => {
  // A point at 300 + 100 is at 800 after we double the size, and still 100 from the edge of the frame.
  assert.equal(scrollAfterZoom(300, 100, 2), 700);
  assert.equal(scrollAfterZoom(700, 100, 0.5), 300);
});

test('the zoom has limits', () => {
  assert.equal(limitZoom(100), 3);
  assert.equal(limitZoom(0), 0.25);
  assert.equal(limitZoom(1.5), 1.5);
});
