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

/**
 * On small screens, only show the individual until the user asks for the other options.
 *
 * @param {HTMLFormElement} form
 */
function addToggle(form) {
  if (form.querySelector('.row:not(:has(select.tom-select, [type="submit"]))') === null) {
    return;
  }

  const button = document.createElement('button');
  button.type = 'button';
  button.className = 'btn btn-link wt-chart-options-toggle';
  button.textContent = i18n.gettext('More options');
  button.setAttribute('aria-expanded', 'false');
  button.addEventListener('click', () => {
    button.setAttribute('aria-expanded', String(form.classList.toggle('wt-chart-options-open')));
  });

  form.append(button);
}

/**
 * Update the chart as soon as an option is changed, without reloading the page - so the user stays in the same place.
 *
 * @param {ParentNode} root
 */
export function initializeUpdateCharts(root) {
  root.querySelectorAll('form[data-wt-update-chart]').forEach((form) => {
    if (!(form instanceof HTMLFormElement)) {
      throw new Error('Update-chart container must be a form element.');
    }

    addToggle(form);

    let controller = null;

    form.addEventListener('change', async () => {
      controller?.abort();
      controller = new AbortController();

      // e.g. the second individual on the relationships chart.
      if ([...form.elements].some((element) => element instanceof HTMLSelectElement && element.value === '')) {
        return;
      }

      const old_chart = document.querySelector('.wt-chart');

      if (old_chart === null) {
        form.requestSubmit();
        return;
      }

      try {
        const response = await fetch(form.action, { method: 'POST', body: new FormData(form), signal: controller.signal });
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const chart = page.querySelector('.wt-chart[data-wt-ajax-url]');

        if (!response.ok || chart === null) {
          form.requestSubmit();
          return;
        }

        history.replaceState(null, '', response.url);
        document.title = page.title;
        document.querySelector('.wt-page-title')?.replaceChildren(...page.querySelector('.wt-page-title').childNodes);
        old_chart.replaceWith(chart);
        await window.webtrees.load(chart, chart.dataset.wtAjaxUrl);
      } catch (error) {
        if (error.name !== 'AbortError') {
          throw error;
        }
      }
    });
  });
}
