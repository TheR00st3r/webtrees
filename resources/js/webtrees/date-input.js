/**
 * webtrees: online genealogy
 * Copyright (C) 2026 webtrees development team
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

const GREGORIAN_MONTHS = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];

const OTHER_MONTHS = [
  'TSH', 'CSH', 'KSL', 'TVT', 'SHV', 'ADR', 'ADS', 'NSN', 'IYR', 'SVN', 'TMZ', 'AAV', 'ELL',
  'VEND', 'BRUM', 'FRIM', 'NIVO', 'PLUV', 'VENT', 'GERM', 'FLOR', 'PRAI', 'MESS', 'THER', 'FRUC', 'COMP',
  'MUHAR', 'SAFAR', 'RABIA', 'RABIT', 'JUMAA', 'JUMAT', 'RAJAB', 'SHAAB', 'RAMAD', 'SHAWW', 'DHUAQ', 'DHUAH',
  'FARVA', 'ORDIB', 'KHORD', 'TIR', 'MORDA', 'SHAHR', 'MEHR', 'ABAN', 'AZAR', 'DEY', 'BAHMA', 'ESFAN',
];

const KEYWORDS = ['ABT', 'AFT', 'AND', 'BEF', 'BET', 'CAL', 'EST', 'FROM', 'INT', 'TO', 'B', 'C'];

const GEDCOM_WORDS = new Set([...GREGORIAN_MONTHS, ...OTHER_MONTHS, ...KEYWORDS]);

const MONTH = '(?:' + [...GREGORIAN_MONTHS, ...OTHER_MONTHS].join('|') + ')';
const YEAR = '(?:\\d{4}/\\d{2}|\\d{1,4}(?: B\\.C\\.)?)';
const DAY = '(?:0?[1-9]|[12]\\d|3[01])';
const DATE = '(?:@#D(?:GREGORIAN|JULIAN|HEBREW|HIJRI|JALALI|FRENCH R|ROMAN)@ ?)?(?:(?:' + DAY + ' )?' + MONTH + '(?: ' + YEAR + ')?|' + YEAR + ')';
const DATE_VALUE = new RegExp('^(?:(?:(?:ABT|AFT|BEF|CAL|EST|FROM|INT|TO) )?' + DATE + '|BET ' + DATE + ' AND ' + DATE + '|FROM ' + DATE + ' TO ' + DATE + ')?(?: ?\\(.*\\))?$');

// The names of the months and phrases such as "about 1900", in the user's language.
let digits = '0123456789';
let month_names = [];
let filler_words = new Set();
let phrases = [];

/**
 * @param {string} text
 * @returns {string}
 */
function escapeRegExp(text) {
  return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

/**
 * Teach the parser how dates are written in the user's language.
 *
 * @param {{
 *   digits: string,
 *   filler_words: string[],
 *   months: string[][],
 *   phrases: Record<string, string>,
 * }} language - The phrases are indexed by GEDCOM syntax, for example {"ABT 1111": "about 1111"}.
 */
export function localizeDateInput(language) {
  digits = language.digits;
  month_names = language.months.map((names) => names.map((name) => name.toUpperCase()));
  filler_words = new Set(language.filler_words.map((word) => word.toUpperCase()));

  phrases = Object.entries(language.phrases)
    // A phrase with no words of its own would match every date.
    .filter(([, phrase]) => /\p{L}/u.test(phrase))
    .map(([gedcom, phrase]) => ({
      gedcom,
      regex: new RegExp('^' + escapeRegExp(phrase.toUpperCase()).replace('1111', '(.+)').replace('2222', '(.+)') + '$', 'u'),
    }))
    // Look for "from X to Y" before "from X".
    .sort((a, b) => Number(b.gedcom.includes('2222')) - Number(a.gedcom.includes('2222')));
}

/**
 * @param {string} word
 * @returns {string} - A GEDCOM month, or an empty string.
 */
function findMonth(word) {
  const exact = month_names.findIndex((names) => names.includes(word));

  if (exact !== -1) {
    return GREGORIAN_MONTHS[exact];
  }

  // Abbreviations, such as "Okt" - but only if there is just one possible month.
  if (word.length >= 3) {
    const matches = GREGORIAN_MONTHS.filter((month, index) => month_names[index]?.some((name) => name.startsWith(word)));

    if (matches.length === 1) {
      return matches[0];
    }
  }

  return '';
}

/**
 * Convert a date from the user's language to GEDCOM, e.g. "UM 13. MÄRZ 1955" => "ABT 13 MAR 1955".
 *
 * @param {string} date - Upper case, without repeated whitespace.
 * @returns {string}
 */
export function translateDate(date) {
  date = date
    .replace(/\p{Nd}/gu, (digit) => digits.includes(digit) ? String([...digits].indexOf(digit)) : digit)
    // Chinese, Japanese and Korean months are written with numbers.
    .replace(/(\d{1,2})[月월]/g, (match, month) => GREGORIAN_MONTHS[month - 1] === undefined ? match : ' ' + GREGORIAN_MONTHS[month - 1] + ' ')
    .replace(/ {2,}/g, ' ')
    .trim();

  for (const phrase of phrases) {
    const match = phrase.regex.exec(date);

    if (match !== null) {
      date = phrase.gedcom.replace('1111', () => match[1]).replace('2222', () => match[2]);
      break;
    }
  }

  return date
    .replace(/^(?:CA|CIRCA)\.? (?=.)/, 'ABT ')
    .replace(/(@#D[A-Z ]+@)|(\p{L}[\p{L}\p{M}]*)(\.?)/gu, (match, escape, word, dot) => {
      if (escape !== undefined || GEDCOM_WORDS.has(word)) {
        return GREGORIAN_MONTHS.includes(word) ? word : match;
      }

      if (filler_words.has(word)) {
        return '';
      }

      return findMonth(word) || word + dot;
    })
    // e.g. "1955. MAR 13"
    .replace(new RegExp('\\b(\\d{3,4})[ .]+(' + GREGORIAN_MONTHS.join('|') + ')\\b(?: (\\d{1,2})\\b(?!\\d))?', 'g'), (match, year, month, day) => {
      return (day === undefined ? '' : day + ' ') + month + ' ' + year;
    })
    // e.g. "13. MAR 1955" or "13-MAR-1955"
    .replace(new RegExp('\\b(\\d{1,2})[ ./-]*(' + GREGORIAN_MONTHS.join('|') + ')\\b(?:[ ./-]*(\\d{3,4})\\b)?', 'g'), (match, day, month, year) => {
      return day + ' ' + month + (year === undefined ? '' : ' ' + year);
    })
    .replace(/ {2,}/g, ' ')
    .trim();
}

/**
 * Can webtrees understand this date?
 *
 * @param {string} date
 * @returns {boolean}
 */
export function isGedcomDate(date) {
  return DATE_VALUE.test(date);
}
