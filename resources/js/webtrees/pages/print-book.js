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
 * Print a book. The browser only loads the pictures that are on the screen, so load the others first.
 *
 * @param {Document|Element} root
 * @returns {void}
 */
export function initializePrintBook(root) {
  root.querySelectorAll('[data-wt-print-book]').forEach((button) => button.addEventListener('click', async () => {
    button.disabled = true;

    await Promise.all([...document.querySelectorAll('.wt-book img')].map((image) => {
      image.loading = 'eager';

      // Print the book, even if a picture is broken.
      return image.decode().catch(() => null);
    }));

    button.disabled = false;
    window.print();
  }));
}
