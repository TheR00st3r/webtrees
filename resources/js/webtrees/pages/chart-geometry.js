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

const MINIMUM = 0.25;
const MAXIMUM = 3;

/**
 * @param {number} zoom
 * @returns {number}
 */
export function limitZoom(zoom) {
  return Math.min(MAXIMUM, Math.max(MINIMUM, zoom));
}

/**
 * Where must we scroll, so that the same part of the chart stays under the mouse or the fingers?
 *
 * @param {number} scroll - The current position
 * @param {number} point - The position of the mouse, relative to the frame
 * @param {number} ratio - The new zoom, divided by the old zoom
 * @returns {number}
 */
export function scrollAfterZoom(scroll, point, ratio) {
  return (scroll + point) * ratio - point;
}
