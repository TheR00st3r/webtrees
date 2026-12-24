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
 * Search for the coordinates of places.
 *
 * @param {Document|Element} root
 * @returns {void}
 */
export function initializeLocatePlaces(root) {
  root.querySelectorAll('form[data-wt-locate-places]').forEach((form) => {
    const locate = async (select) => {
      const response = await fetch(select.dataset.wtLocateUrl);
      const places = response.ok ? await response.json() : [];
      const none = new Option(places.length === 0 ? form.dataset.wtNothingFound : '—', '');

      select.replaceChildren(none, ...places.map((place) => new Option(place.text, place.value)));
      select.selectedIndex = places.length === 0 ? 0 : 1;
    };

    form.querySelectorAll('[data-wt-locate]').forEach((button) => {
      button.addEventListener('click', () => locate(button.parentElement.querySelector('select')));
    });

    form.querySelector('[data-wt-locate-all]')?.addEventListener('click', async (event) => {
      event.currentTarget.disabled = true;

      for (const select of form.querySelectorAll('select[data-wt-locate-url]')) {
        if (select.options.length === 1) {
          await locate(select);
          // The external service allows one request per second.
          await new Promise((resolve) => { setTimeout(resolve, 1000); });
        }
      }
    });
  });
}
