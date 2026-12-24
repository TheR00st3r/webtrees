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

// A move is easy to see when it happens, and then becomes paler.
const FADE_YEARS = 60;
const MINIMUM_OPACITY = 0.2;

/**
 * What was the state of this path in a given year?
 *
 * @param {{dead: boolean, points: Array<{year: number, lat: number, lng: number}>}} path
 * @param {number} year
 * @returns {{home: object|null, legs: Array<{from: object, to: object, opacity: number}>}}
 */
export function pathInYear(path, year) {
  const points = path.points.filter((point) => point.year <= year);
  const legs = [];

  points.forEach((point, index) => {
    const from = points[index - 1];

    if (from !== undefined && (from.lat !== point.lat || from.lng !== point.lng)) {
      legs.push({ from, to: point, opacity: Math.max(MINIMUM_OPACITY, 1 - (year - point.year) / FADE_YEARS) });
    }
  });

  // We know nothing about the life after the last event.
  const alive = points.length > 0 && (!path.dead || year <= path.points[path.points.length - 1].year);

  return { home: alive ? points[points.length - 1] : null, legs };
}
