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
import { limitZoom, PAPER, scrollAfterZoom } from './chart-geometry';
import { printPoster } from './poster';

const STEP = 1.25;

// These charts are diagrams. The others are lists, and are easier to read when the page scrolls.
const DIAGRAMS = '.wt-chart-pedigree, .wt-chart-hourglass, .wt-chart-compact, .wt-chart-fan';

/**
 * @param {TouchList} touches
 * @returns {{distance: number, x: number, y: number}}
 */
function pinch(touches) {
  const [a, b] = touches;

  return {
    distance: Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY),
    x: (a.clientX + b.clientX) / 2,
    y: (a.clientY + b.clientY) / 2,
  };
}

/**
 * Zoom and move a chart with the mouse, the fingers, the keyboard or buttons.
 *
 * The frame stays on the page when the chart is replaced with another one.
 *
 * @param {HTMLElement} chart
 */
function addFrame(chart) {
  const frame = document.createElement('div');
  const wrapper = document.createElement('div');
  const buttons = document.createElement('div');
  let zoom = 1;

  wrapper.className = 'wt-chart-zoom wt-fullscreen-container';
  frame.className = 'wt-chart-frame';
  frame.classList.toggle('wt-chart-frame-diagram', chart.matches(DIAGRAMS));
  frame.tabIndex = 0;
  frame.setAttribute('role', 'region');
  frame.setAttribute('aria-label', document.querySelector('.wt-page-title')?.textContent.trim() ?? '');
  buttons.className = 'wt-chart-zoom-buttons btn-group d-print-none';

  /**
   * @param {number} new_zoom
   * @param {number|null} x - Zoom at this position on the screen, or at the center of the frame.
   * @param {number|null} y
   */
  const setZoom = (new_zoom, x = null, y = null) => {
    const rect = frame.getBoundingClientRect();
    const ratio = limitZoom(new_zoom) / zoom;
    const left = scrollAfterZoom(frame.scrollLeft, x === null ? rect.width / 2 : x - rect.left, ratio);
    const top = scrollAfterZoom(frame.scrollTop, y === null ? rect.height / 2 : y - rect.top, ratio);

    zoom = limitZoom(new_zoom);
    frame.style.setProperty('--wt-chart-zoom', String(zoom));
    frame.scrollTo({ left, top, behavior: 'instant' });
  };

  /** Show the whole chart. */
  const fit = () => {
    const width = frame.scrollWidth / frame.clientWidth;
    const height = frame.classList.contains('wt-chart-frame-diagram') ? frame.scrollHeight / frame.clientHeight : 1;

    // There is no scrollbar if the chart is smaller than the frame.
    setZoom(Math.min(1, zoom / Math.max(width, height)));
  };

  /** Scroll to the individual who was selected in the options. */
  const center = () => {
    const xref = document.querySelector('form[data-wt-update-chart] [name="xref"]')?.value;
    const box = [...frame.querySelectorAll('[data-wt-chart-xref]')].find((element) => element.dataset.wtChartXref === xref);

    if (box !== undefined) {
      const box_rect = box.getBoundingClientRect();
      const frame_rect = frame.getBoundingClientRect();

      box.classList.add('wt-chart-box-selected');
      frame.scrollLeft += box_rect.left + box_rect.width / 2 - frame_rect.left - frame_rect.width / 2;
      frame.scrollTop += box_rect.top + box_rect.height / 2 - frame_rect.top - frame_rect.height / 2;
    }
  };

  [
    ['fa-search-plus', i18n.gettext('Zoom in'), () => setZoom(zoom * STEP)],
    ['fa-search-minus', i18n.gettext('Zoom out'), () => setZoom(zoom / STEP)],
    ['fa-compress', i18n.gettext('Show the whole chart'), fit],
  ].forEach(([icon, label, callback]) => {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-secondary';
    button.title = label;
    button.setAttribute('aria-label', label);
    button.innerHTML = '<i class="fa-solid ' + icon + '" aria-hidden="true"></i>';
    button.addEventListener('click', callback);
    buttons.append(button);
  });

  const print_label = i18n.gettext('Print a poster, or save it as a PDF file');
  const print_menu = document.createElement('div');
  print_menu.className = 'btn-group dropup';
  print_menu.innerHTML = '<button type="button" class="btn btn-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="fa-solid fa-print" aria-hidden="true"></i></button><ul class="dropdown-menu dropdown-menu-end"><li><h6 class="dropdown-header"></h6></li></ul>';
  print_menu.firstElementChild.title = print_label;
  print_menu.firstElementChild.setAttribute('aria-label', print_label);
  print_menu.querySelector('.dropdown-header').textContent = print_label;
  buttons.append(print_menu);

  Object.keys(PAPER).forEach((paper) => {
    const item = document.createElement('li');
    item.innerHTML = '<button type="button" class="dropdown-item"></button>';
    item.firstElementChild.textContent = paper;
    item.firstElementChild.addEventListener('click', () => printPoster(frame.querySelector('.wt-chart'), paper));
    print_menu.lastElementChild.append(item);
  });

  // Browsers also send these events for a pinch gesture on a touchpad.
  frame.addEventListener('wheel', (event) => {
    if (event.ctrlKey) {
      event.preventDefault();
      setZoom(zoom * Math.exp(-event.deltaY / 300), event.clientX, event.clientY);
    }
  }, { passive: false });

  let last_pinch = null;

  frame.addEventListener('touchstart', (event) => {
    last_pinch = event.touches.length === 2 ? pinch(event.touches) : null;
  }, { passive: true });

  frame.addEventListener('touchmove', (event) => {
    if (last_pinch !== null && event.touches.length === 2) {
      event.preventDefault();
      const next = pinch(event.touches);
      setZoom(zoom * next.distance / last_pinch.distance, next.x, next.y);
      last_pinch = next;
    }
  }, { passive: false });

  // Fingers can already move the chart.
  frame.addEventListener('pointerdown', (event) => {
    if (event.pointerType !== 'mouse' || event.button !== 0 || event.target.closest('a, button, input, .dropdown-menu, area')) {
      return;
    }

    // The scrollbars are part of the frame.
    const rect = frame.getBoundingClientRect();

    if (event.clientX - rect.left > frame.clientWidth || event.clientY - rect.top > frame.clientHeight) {
      return;
    }

    let { clientX: x, clientY: y } = event;
    const controller = new AbortController();

    const move = (move_event) => {
      frame.classList.add('wt-chart-frame-moving');
      frame.scrollLeft -= move_event.clientX - x;
      frame.scrollTop -= move_event.clientY - y;
      x = move_event.clientX;
      y = move_event.clientY;
    };

    const stop = () => {
      frame.classList.remove('wt-chart-frame-moving');
      controller.abort();
    };

    window.addEventListener('pointermove', move, { signal: controller.signal });
    window.addEventListener('pointerup', stop, { signal: controller.signal });
    window.addEventListener('pointercancel', stop, { signal: controller.signal });
  });

  frame.addEventListener('webtrees:load', (event) => {
    // Parts of a chart can be loaded later.
    if (event.target.matches('.wt-chart')) {
      center();
    }
  });

  chart.replaceWith(wrapper);
  wrapper.append(frame, buttons);
  frame.append(chart);
}

/**
 * @param {ParentNode} root
 */
export function initializeChartZoom(root) {
  if (root.querySelector('form[data-wt-update-chart]') !== null) {
    root.querySelectorAll('.wt-chart[data-wt-ajax-url]').forEach(addFrame);
  }
}
