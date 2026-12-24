import assert from 'node:assert/strict';
import { test } from 'node:test';
import { fitToPaper, limitZoom, scrollAfterZoom } from '../../resources/js/webtrees/pages/chart-geometry.js';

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

test('a poster uses the whole sheet of paper', () => {
  const pixels = (millimeters) => millimeters * 96 / 25.4;

  // A wide chart is printed in landscape format.
  const wide = fitToPaper(pixels(800), pixels(100), 'A3');
  assert.deepEqual([wide.width, wide.height], [420, 297]);
  assert.equal(wide.zoom.toFixed(6), '0.500000');

  const high = fitToPaper(pixels(100), pixels(1169), 'A0');
  assert.deepEqual([high.width, high.height], [841, 1189]);
  assert.equal(high.zoom.toFixed(6), '1.000000');
});
