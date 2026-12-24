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

import { fitToPaper, PAPER_MARGIN } from './chart-geometry';

// The browser may use slightly different sizes when it prints.
const SAFETY = 0.95;

/**
 * Print a chart on one sheet of paper. The browser can also save it as a PDF file.
 *
 * @param {HTMLElement} chart
 * @param {string} paper
 */
export function printPoster(chart, paper) {
  const poster = document.createElement('div');
  const title = document.createElement('h1');
  const style = document.createElement('style');
  const placeholder = document.createComment('');

  poster.className = 'wt-poster';
  // Do not print the dark colors.
  poster.dataset.bsTheme = 'light';
  title.innerHTML = document.querySelector('.wt-page-title')?.innerHTML ?? '';

  chart.replaceWith(placeholder);
  poster.append(title, chart);
  document.body.append(poster);

  const { width, height, zoom } = fitToPaper(poster.scrollWidth, poster.scrollHeight, paper);

  poster.style.zoom = String(zoom * SAFETY);
  style.textContent = `@page { size: ${width}mm ${height}mm; margin: ${PAPER_MARGIN}mm; }`;
  document.head.append(style);
  document.body.classList.add('wt-poster-print');

  // Some browsers continue while the print dialog is open.
  window.addEventListener('afterprint', () => {
    document.body.classList.remove('wt-poster-print');
    placeholder.replaceWith(chart);
    style.remove();
    poster.remove();
  }, { once: true });

  window.print();
}
