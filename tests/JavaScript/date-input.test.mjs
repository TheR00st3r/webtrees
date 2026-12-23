import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isGedcomDate, localizeDateInput, translateDate } from '../../resources/js/webtrees/date-input.js';

const german = {
  digits: '0123456789',
  filler_words: [],
  months: ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'].map((name) => [name]),
  phrases: {
    'ABT 1111': 'um 1111',
    'BEF 1111': 'vor 1111',
    'FROM 1111': 'von 1111',
    'BET 1111 AND 2222': 'zwischen 1111 und 2222',
    'FROM 1111 TO 2222': 'von 1111 bis 2222',
  },
};

test('dates are translated from the language of the user', () => {
  localizeDateInput(german);

  for (const [input, expected] of [
    ['13. MÄRZ 1955', '13 MAR 1955'],
    ['13.MÄRZ 1955', '13 MAR 1955'],
    ['13. OKT. 1955', '13 OCT 1955'],
    ['DEZEMBER 1955', 'DEC 1955'],
    ['MAI 1955', 'MAY 1955'],
    ['UM 1900', 'ABT 1900'],
    ['CA. 1900', 'ABT 1900'],
    ['VOR 3. MAI 1900', 'BEF 3 MAY 1900'],
    ['VON 1900 BIS MÄRZ 1910', 'FROM 1900 TO MAR 1910'],
    ['ZWISCHEN 1900 UND 1910', 'BET 1900 AND 1910'],
    ['13-MAR-1955', '13 MAR 1955'],
  ]) {
    assert.equal(translateDate(input), expected);
    assert.ok(isGedcomDate(expected), expected);
  }

  localizeDateInput({ digits: '0123456789', filler_words: ['de'], months: [['enero'], ['febrero'], ['marzo']], phrases: {} });
  assert.equal(translateDate('15 DE MARZO DE 1955'), '15 MAR 1955');

  localizeDateInput({ digits: '٠١٢٣٤٥٦٧٨٩', filler_words: [], months: [['يناير'], ['فبراير'], ['مارس']], phrases: {} });
  assert.equal(translateDate('١٣ مارس ١٩٥٥'), '13 MAR 1955');

  localizeDateInput({ digits: '0123456789', filler_words: ['年', '月', '日'], months: [], phrases: {} });
  assert.equal(translateDate('1955年3月13日'), '13 MAR 1955');
});

test('GEDCOM dates are not changed', () => {
  localizeDateInput(german);

  for (const date of ['', '1900', '13 MAR 1955', 'BET JAN 1900 AND 1 FEB 1901', '@#DFRENCH R@ 1 VEND 12', '@#DJULIAN@ 44 B.C.', '4 FEB 1750/51', '13.3.1955', '1900-1910', '13 TSH 5700']) {
    assert.equal(translateDate(date), date);
  }
});

test('only valid dates are accepted', () => {
  for (const date of ['', '1900', '13 MAR 1955', '13 MAR', 'INT 1900 (ABOUT EASTER)', '(UNKNOWN)', '@#DHEBREW@ 13 TSH 5700', '44 B.C.', 'FROM 1900', '4 FEB 1750/51']) {
    assert.ok(isGedcomDate(date), date);
  }

  for (const date of ['ABC', '32.13.1955', '32 MAR 1955', '13. MÄRZ 1955', 'BET 1900', 'UM 1900', '1900 1901']) {
    assert.ok(!isGedcomDate(date), date);
  }
});
