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

/**
 * Filter the rows of a table that contains form fields.
 *
 * The filter of DataTables removes the other rows from the page, so their form fields would not be submitted.
 */
export function initializeFilterRows() {
  document.querySelectorAll('input[data-wt-filter-rows]').forEach((input) => {
    input.addEventListener('input', () => {
      const words = input.value.toLowerCase().split(/\s+/);

      document.querySelectorAll(input.dataset.wtFilterRows + ' tbody tr').forEach((row) => {
        const text = row.textContent.toLowerCase();

        row.hidden = !words.every((word) => text.includes(word));
      });
    });
  });
}
