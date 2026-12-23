import assert from 'node:assert/strict';
import { test } from 'node:test';
import { highlightMatches } from '../../resources/js/webtrees/autocomplete.js';

test('matches are highlighted and HTML is escaped', () => {
  assert.equal(highlightMatches('muster, emil', 'Emil Muster (1900–)'), '<mark>Emil</mark> <mark>Muster</mark> (1900–)');
  assert.equal(highlightMatches('a+(', '<img src=x onerror="a+(">'), '&#60;img src=x onerror=&#34;<mark>a+(</mark>&#34;&#62;');
  assert.equal(highlightMatches(' ', 'A & B'), 'A &#38; B');
});
