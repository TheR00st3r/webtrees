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

const normalize = (text) => text.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/ß/g, 'ss');

/**
 * Which result can we suggest without a warning?  Many places have the same name, so compare the region or country too.
 *
 * @param {string} name e.g. "Köln, Nordrhein-Westfalen, Deutschland"
 * @param {Array<{text:string}>} places
 * @returns {number} The index of the result, or -1.
 */
export function certainResult(name, places) {
  const [first, ...others] = name.replace(/\(.*?\)/g, '').split(',').map((part) => normalize(part.trim())).filter((part) => part !== '');

  if (first === undefined) {
    return -1;
  }

  const matches = places.map(({ text }) => {
    const parts = text.split(',').map((part) => normalize(part.trim()));

    return parts[0] === first && (others.length === 0 || others.some((part) => parts.slice(1).includes(part)));
  });

  // Without a region or country, the name must be unique.
  if (others.length === 0 && matches.filter(Boolean).length !== 1) {
    return -1;
  }

  return matches.indexOf(true);
}
