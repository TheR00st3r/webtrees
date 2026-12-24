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

import { i18n } from '../i18n';
import { certainResult } from './place-match';

/**
 * Search for the coordinates of places.
 *
 * @param {Document|Element} root
 * @returns {void}
 */
export function initializeLocatePlaces(root) {
  root.querySelectorAll('form[data-wt-locate-places]').forEach((form) => {
    const status = form.querySelector('[data-wt-locate-status]');
    const all = form.querySelector('[data-wt-locate-all]');

    const showMapLink = (select) => {
      const link = select.parentElement.querySelector('[data-wt-locate-map]');
      const [latitude, longitude] = select.value.split(' ');

      link.classList.toggle('d-none', select.value === '');
      link.href = `https://www.openstreetmap.org/?mlat=${latitude}&mlon=${longitude}#map=10/${latitude}/${longitude}`;
    };

    /** @returns {Promise<string>} */
    const locate = async (select) => {
      const response = await fetch(select.dataset.wtLocateUrl);
      const places = response.ok ? await response.json() : [];
      const certain = certainResult(select.dataset.wtLocateName, places);
      let text = '—';

      if (places.length === 0) {
        text = i18n.gettext('Nothing found.');
      } else if (certain === -1) {
        text = i18n.gettext('Not sure – please choose');
      }

      select.replaceChildren(new Option(text, ''), ...places.map((place) => new Option(place.text, place.value)));
      select.selectedIndex = certain + 1;
      select.classList.toggle('border-warning', places.length > 0 && certain === -1);
      showMapLink(select);

      if (places.length === 0) {
        return 'none';
      }

      return certain === -1 ? 'check' : 'found';
    };

    const locateAll = async () => {
      const counts = { found: 0, check: 0, none: 0 };
      const selects = [...form.querySelectorAll('select[data-wt-locate-url]')].filter((select) => select.options.length === 1);

      all.disabled = true;
      // Continue with the next page after saving.
      form.elements.search.value = '1';

      for (const [n, select] of selects.entries()) {
        status.textContent = `${n + 1} / ${selects.length}`;
        counts[await locate(select)]++;

        if (n + 1 < selects.length) {
          // The external service allows one request per second.
          await new Promise((resolve) => { setTimeout(resolve, 1000); });
        }
      }

      status.textContent = [
        `${i18n.gettext('Found')}: ${counts.found}`,
        `${i18n.gettext('Please check')}: ${counts.check}`,
        `${i18n.gettext('Nothing found.')} ${counts.none}`,
      ].join(' · ');
    };

    form.querySelectorAll('select[data-wt-locate-url]').forEach((select) => {
      select.addEventListener('change', () => showMapLink(select));
    });

    form.querySelectorAll('[data-wt-locate]').forEach((button) => {
      button.addEventListener('click', () => locate(button.parentElement.querySelector('select')));
    });

    all?.addEventListener('click', locateAll);

    if (all && form.elements.search.value === '1') {
      locateAll();
    }
  });
}
