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

import { notifyContentLoaded } from '../dom';
import { i18n } from '../i18n';

let panel = null;

/**
 * A panel at the side of the page. The page stays visible and usable.
 */
function createPanel() {
  const container = document.createElement('div');

  container.innerHTML = `
    <div class="offcanvas offcanvas-end wt-edit-panel" tabindex="-1" data-bs-backdrop="false" data-bs-scroll="true" aria-labelledby="wt-edit-panel-title">
      <div class="offcanvas-header">
        <h2 class="offcanvas-title h5" id="wt-edit-panel-title"></h2>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button>
      </div>
      <div class="offcanvas-body"></div>
    </div>
    <div data-wt-edit-panel-dialogs></div>`;
  document.body.append(container);

  const element = container.firstElementChild;
  const body = element.querySelector('.offcanvas-body');
  const title = element.querySelector('.offcanvas-title');
  const dialogs = container.lastElementChild;
  let chart = null;

  element.querySelector('.btn-close').setAttribute('aria-label', i18n.gettext('close'));

  /** Load the chart again, and stay at the same position. */
  const updateChart = async () => {
    if (chart === null || !chart.isConnected) {
      return;
    }

    const frame = chart.closest('.wt-chart-frame');
    const { scrollLeft, scrollTop } = frame ?? {};

    await window.webtrees.load(chart, chart.dataset.wtAjaxUrl);
    frame?.scrollTo({ left: scrollLeft, top: scrollTop, behavior: 'instant' });
  };

  /**
   * Show the content of another page in the panel.
   *
   * @param {string} url
   * @param {FormData|null} data
   */
  const show = async (url, data = null) => {
    body.setAttribute('aria-busy', 'true');

    const response = await fetch(url, { method: data === null ? 'GET' : 'POST', body: data });
    const page = new DOMParser().parseFromString(await response.text(), 'text/html');
    const content = page.querySelector('.wt-main-container');

    // We saved the data, and then want to go to another page.
    if (!response.ok || content === null || (data !== null && page.querySelector('[data-wt-edit-panel-home]') === null)) {
      window.location.assign(data === null ? url : response.url);
      return;
    }

    content.querySelectorAll('script').forEach((script) => script.remove());
    title.replaceChildren(...content.querySelector('.wt-page-title')?.childNodes ?? []);
    content.querySelector('.wt-page-title')?.remove();
    // The panel moves, so it cannot contain elements with a fixed position.
    dialogs.replaceChildren(...content.querySelectorAll('.modal, .wt-osk'));
    body.replaceChildren(...content.childNodes);
    body.removeAttribute('aria-busy');
    body.scrollTop = 0;
    notifyContentLoaded(container);
    title.closest('.offcanvas').focus();

    if (data !== null) {
      await updateChart();
    }
  };

  body.addEventListener('click', (event) => {
    const link = event.target.closest('a[href]');

    if (link === null || link.target !== '' || link.getAttribute('href').startsWith('#') || link.origin !== window.location.origin || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey) {
      return;
    }

    event.preventDefault();
    show(link.href);
  });

  body.addEventListener('submit', (event) => {
    // Other scripts may need to ask the user a question first.
    if (!event.defaultPrevented) {
      event.preventDefault();

      // Prevent form re-submission via accidental double-click.
      if (body.hasAttribute('aria-busy')) {
        return;
      }

      show(event.target.action, new FormData(event.target, event.submitter));
    }
  });

  return (url, new_chart) => {
    chart = new_chart;

    // The panel is not part of the chart, so it would be invisible.
    if (document.fullscreenElement !== null) {
      document.exitFullscreen();
    }

    window.bootstrap.Offcanvas.getOrCreateInstance(element).show();
    show(url);
  };
}

/**
 * Edit the individuals on a chart, without leaving the chart.
 *
 * @param {ParentNode} root
 */
export function initializeEditPanel(root) {
  root.querySelectorAll('[data-wt-edit-panel]').forEach((link) => {
    link.addEventListener('click', (event) => {
      if (event.ctrlKey || event.metaKey || event.shiftKey) {
        return;
      }

      event.preventDefault();
      panel ??= createPanel();
      panel(link.href, link.closest('[data-wt-ajax-url]'));
    });
  });
}
