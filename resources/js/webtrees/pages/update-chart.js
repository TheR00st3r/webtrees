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
import { resetTomSelect } from '../tom-select';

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
    let current_url = window.location.href;
    let is_following_link = false;

    /**
     * @param {string} url
     * @param {FormData|null} data - The new options, or null to follow a link in the chart.
     */
    const update = async (url, data) => {
      controller?.abort();
      controller = new AbortController();

      // e.g. the second individual on the relationships chart.
      if (data !== null && [...form.elements].some((element) => element instanceof HTMLSelectElement && element.value === '')) {
        return;
      }

      const reload = () => data === null ? window.location.assign(url) : form.requestSubmit();
      const old_chart = document.querySelector('.wt-chart');

      if (old_chart === null) {
        reload();
        return;
      }

      try {
        const response = await fetch(url, { method: data === null ? 'GET' : 'POST', body: data, signal: controller.signal });
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const chart = page.querySelector('.wt-chart[data-wt-ajax-url]');

        if (!response.ok || chart === null) {
          reload();
          return;
        }

        if (data === null) {
          const option = page.querySelector('select:is([name="xref"], [name="individual"]) option');
          const select = form.elements.individual ?? form.elements.xref;

          history.pushState(null, '', response.url);
          // This also causes a change event.
          is_following_link = true;
          resetTomSelect(select.tomselect, option.value, option.textContent.trim(), option.dataset.wtHtml);
          is_following_link = false;
        } else {
          history.replaceState(null, '', response.url);
        }

        current_url = window.location.href;
        document.title = page.title;
        document.querySelector('.wt-page-title')?.replaceChildren(...page.querySelector('.wt-page-title').childNodes);

        const canvas = old_chart.closest('.wt-chart-canvas');

        if (canvas === null) {
          old_chart.replaceWith(chart);
        } else {
          // Show the old chart until the new one is complete.
          old_chart.setAttribute('aria-busy', 'true');
          chart.classList.add('wt-chart-next');
          chart.addEventListener('webtrees:load', () => {
            canvas.replaceChildren(chart);
            chart.classList.remove('wt-chart-next');
          }, { once: true });
          canvas.append(chart);
        }

        await window.webtrees.load(chart, chart.dataset.wtAjaxUrl);
      } catch (error) {
        if (error.name !== 'AbortError') {
          throw error;
        }
      }
    };

    form.addEventListener('change', () => {
      if (!is_following_link) {
        update(form.action, new FormData(form));
      }
    });

    document.addEventListener('click', (event) => {
      const link = event.target.closest('[data-wt-update-chart-link][href]');

      if (link !== null && !event.defaultPrevented && !event.ctrlKey && !event.metaKey && !event.shiftKey) {
        event.preventDefault();
        update(link.getAttribute('href'), null);
      }
    });

    // The back button. Links to a part of the page also cause this event.
    window.addEventListener('popstate', () => {
      if (window.location.href.split('#')[0] !== current_url.split('#')[0]) {
        window.location.reload();
      }
    });
  });
}
