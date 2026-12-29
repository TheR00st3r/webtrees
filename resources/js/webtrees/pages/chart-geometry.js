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

// Charts of many generations are very large.
const MINIMUM = 0.02;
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

/** The width and height of a sheet of paper, in millimeters. */
export const PAPER = {
  A4: [210, 297],
  A3: [297, 420],
  A2: [420, 594],
  A1: [594, 841],
  A0: [841, 1189],
};

export const PAPER_MARGIN = 10;

const PIXELS_PER_MILLIMETER = 96 / 25.4;

/**
 * Print something as large as possible on one sheet of paper.
 *
 * @param {number} width - in pixels
 * @param {number} height - in pixels
 * @param {string} paper
 * @returns {{width: number, height: number, zoom: number}} The size of the paper in millimeters
 */
export function fitToPaper(width, height, paper) {
  const [short, long] = PAPER[paper];
  const [paper_width, paper_height] = width > height ? [long, short] : [short, long];

  return {
    width: paper_width,
    height: paper_height,
    zoom: PIXELS_PER_MILLIMETER * Math.min((paper_width - 2 * PAPER_MARGIN) / width, (paper_height - 2 * PAPER_MARGIN) / height),
  };
}
