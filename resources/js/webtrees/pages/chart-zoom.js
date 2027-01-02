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

// Smaller boxes are not readable, so only show the part of the chart around the selected individual.
const READABLE = 0.5;

// Smaller text on a fan chart is not readable, in pixels. Large charts are much faster without it.
const READABLE_TEXT = 3;

// A mouse can move this many pixels during a click.
const CLICK_DISTANCE = 4;

// Space for the buttons below the chart, in pixels.
const BUTTONS = 64;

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

/** The individual who was selected in the options. */
function selectedXref() {
  return document.querySelector('form[data-wt-update-chart] :is([name="xref"], [name="individual"])')?.value;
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
  const canvas = chart.matches(DIAGRAMS) ? document.createElement('div') : null;
  // The empty space around a diagram. A point of the chart can then stay under the mouse at any zoom.
  let margin = { x: 0, y: 0 };
  let zoom = 1;
  let shown = null;
  let shown_key = '';
  let is_fitted = false;
  let zoom_timer = 0;

  wrapper.className = 'wt-chart-zoom wt-fullscreen-container';
  frame.className = 'wt-chart-frame';
  frame.classList.toggle('wt-chart-frame-diagram', canvas !== null);
  frame.tabIndex = 0;
  frame.setAttribute('role', 'region');
  frame.setAttribute('aria-label', document.querySelector('.wt-page-title')?.textContent.trim() ?? '');
  buttons.className = 'wt-chart-zoom-buttons btn-group d-print-none';

  const hideSmallText = () => {
    shown?.querySelectorAll('.wt-chart-fan-cell text').forEach((text) => {
      text.classList.toggle('wt-chart-fan-small', text.getAttribute('font-size') * zoom < READABLE_TEXT);
    });
  };

  /** Apply the zoom to a diagram. This does not change the layout of the chart, so it is fast. */
  const draw = () => {
    if (shown === null || !canvas.contains(shown)) {
      return;
    }

    margin = { x: frame.clientWidth, y: frame.clientHeight };
    canvas.style.width = shown.offsetWidth * zoom + 2 * margin.x + 'px';
    canvas.style.height = shown.offsetHeight * zoom + 2 * margin.y + 'px';
    shown.style.left = margin.x + 'px';
    shown.style.top = margin.y + 'px';
    shown.style.transform = 'scale(' + zoom + ')';
  };

  /**
   * @param {number} new_zoom
   * @param {number|null} x - Zoom at this position on the screen, or at the center of the frame.
   * @param {number|null} y
   */
  const setZoom = (new_zoom, x = null, y = null) => {
    const rect = frame.getBoundingClientRect();
    const ratio = limitZoom(new_zoom) / zoom;
    const left = margin.x + scrollAfterZoom(frame.scrollLeft - margin.x, x === null ? rect.width / 2 : x - rect.left, ratio);
    const top = margin.y + scrollAfterZoom(frame.scrollTop - margin.y, y === null ? rect.height / 2 : y - rect.top, ratio);

    zoom = limitZoom(new_zoom);
    is_fitted = false;

    if (canvas === null) {
      frame.style.setProperty('--wt-chart-zoom', String(zoom));
    } else {
      frame.classList.add('wt-chart-frame-zooming');
      clearTimeout(zoom_timer);
      zoom_timer = setTimeout(() => {
        frame.classList.remove('wt-chart-frame-zooming');
        hideSmallText();
      }, 200);

      draw();
    }

    frame.scrollTo({ left, top, behavior: 'instant' });
  };

  /** Show the whole chart. */
  const fit = () => {
    if (canvas === null) {
      // There is no scrollbar if the chart is smaller than the frame.
      setZoom(Math.min(1, zoom * frame.clientWidth / frame.scrollWidth));
      return;
    }

    if (shown === null) {
      return;
    }

    const maximum = document.fullscreenElement === wrapper ? 2 : 1;
    const height = frame.clientHeight - BUTTONS;

    setZoom(Math.min(maximum, frame.clientWidth / shown.offsetWidth, height / shown.offsetHeight));
    frame.scrollTo({
      left: margin.x + (shown.offsetWidth * zoom - frame.clientWidth) / 2,
      top: margin.y + (shown.offsetHeight * zoom - height) / 2,
      behavior: 'instant',
    });
    is_fitted = true;
  };

  /** Highlight the individual who was selected in the options. */
  const select = () => {
    const xref = selectedXref();
    const box = [...frame.querySelectorAll('[data-wt-chart-xref]')].find((element) => element.dataset.wtChartXref === xref);

    box?.classList.add('wt-chart-box-selected');

    return box;
  };

  /** Scroll to the individual who was selected in the options. */
  const center = () => {
    const box = select();

    if (box !== undefined) {
      const box_rect = box.getBoundingClientRect();
      const frame_rect = frame.getBoundingClientRect();

      frame.scrollLeft += box_rect.left + box_rect.width / 2 - frame_rect.left - frame_rect.width / 2;
      frame.scrollTop += box_rect.top + box_rect.height / 2 - frame_rect.top - frame_rect.height / 2;
    }
  };

  let chart_observer = null;

  /** The whole frame should be visible without scrolling the page. */
  const setHeight = () => {
    if (document.fullscreenElement === wrapper) {
      frame.style.height = '100vh';
    } else if (shown !== null) {
      const space = window.innerHeight - wrapper.getBoundingClientRect().top - window.scrollY - 16;
      frame.style.height = Math.min(Math.max(shown.offsetHeight + BUTTONS, 320), Math.max(space, window.innerHeight * 0.6)) + 'px';
    }
  };

  /** @param {HTMLElement} new_chart */
  const showDiagram = (new_chart) => {
    // The same chart was loaded again, for example after an edit or with other colors.
    const key = selectedXref() + ' ' + new_chart.offsetWidth;
    const is_same = shown === new_chart || shown_key === key;

    shown = new_chart;
    shown_key = key;
    chart_observer.disconnect();
    chart_observer.observe(shown);

    if (is_same && !is_fitted) {
      select();
      draw();
      hideSmallText();
      return;
    }

    setHeight();
    draw();
    center();
    fit();

    if (zoom < READABLE && !shown.matches('.wt-chart-fan')) {
      setZoom(1);
      center();

      // Do not start with more empty space than necessary.
      const right = margin.x + Math.max(0, shown.offsetWidth - frame.clientWidth);
      const bottom = margin.y + Math.max(0, shown.offsetHeight - frame.clientHeight);
      frame.scrollTo({
        left: Math.min(right, Math.max(margin.x, frame.scrollLeft)),
        top: Math.min(bottom, Math.max(margin.y, frame.scrollTop)),
        behavior: 'instant',
      });
    }

    // Do not wait for the end of the zoom, because the names would disappear again.
    hideSmallText();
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

  if (document.fullscreenEnabled) {
    const label = i18n.gettext('Enter fullscreen');
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-secondary';
    button.title = label;
    button.setAttribute('aria-label', label);
    button.dataset.wtFullscreen = '.wt-fullscreen-container';
    button.innerHTML = '<i class="fa-solid fa-expand" aria-hidden="true"></i>';
    buttons.append(button);
  }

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

  // Browsers also send these events, with the ctrl key, for a pinch gesture on a touchpad.
  frame.addEventListener('wheel', (event) => {
    if (event.ctrlKey || (canvas !== null && !event.shiftKey && !event.target.closest('.dropdown-menu'))) {
      event.preventDefault();
      // Some browsers count lines instead of pixels.
      const delta = event.deltaMode === WheelEvent.DOM_DELTA_LINE ? event.deltaY * 33 : event.deltaY;
      setZoom(zoom * Math.exp(-delta / 300), event.clientX, event.clientY);
    }
  }, { passive: false });

  let last_pinch = null;

  frame.addEventListener('touchstart', (event) => {
    is_fitted = false;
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
    if (event.pointerType !== 'mouse' || event.button !== 0 || event.target.closest('a:not(.wt-chart-fan-cell), button, input, .dropdown-menu, area')) {
      return;
    }

    // The scrollbars are part of the frame.
    const rect = frame.getBoundingClientRect();

    if (event.clientX - rect.left > frame.clientWidth || event.clientY - rect.top > frame.clientHeight) {
      return;
    }

    const { clientX: x, clientY: y } = event;
    const { scrollLeft, scrollTop } = frame;
    let is_moving = false;
    const controller = new AbortController();

    const move = (move_event) => {
      if (!is_moving && Math.hypot(move_event.clientX - x, move_event.clientY - y) < CLICK_DISTANCE) {
        return;
      }

      is_moving = true;
      is_fitted = false;
      frame.classList.add('wt-chart-frame-moving');
      frame.scrollLeft = scrollLeft - move_event.clientX + x;
      frame.scrollTop = scrollTop - move_event.clientY + y;
    };

    const stop = () => {
      frame.classList.remove('wt-chart-frame-moving');
      controller.abort();

      // The mouse was moved, so do not follow the link under it.
      if (is_moving) {
        const click = new AbortController();
        window.addEventListener('click', (click_event) => {
          click_event.preventDefault();
          click_event.stopPropagation();
        }, { capture: true, signal: click.signal });
        setTimeout(() => click.abort());
      }
    };

    window.addEventListener('pointermove', move, { signal: controller.signal });
    window.addEventListener('pointerup', stop, { signal: controller.signal });
    window.addEventListener('pointercancel', stop, { signal: controller.signal });
  });

  frame.addEventListener('webtrees:load', (event) => {
    // Parts of a chart can be loaded later.
    if (!event.target.matches('.wt-chart')) {
      return;
    }

    if (canvas === null) {
      center();
    } else {
      showDiagram(event.target);
    }
  });

  if (canvas !== null) {
    // Otherwise, the browser drags the link instead of the chart.
    frame.addEventListener('dragstart', (event) => {
      if (event.target.closest?.('.wt-chart-fan-cell')) {
        event.preventDefault();
      }
    });

    new ResizeObserver(() => {
      const { x, y } = margin;

      if (is_fitted) {
        fit();
      } else if (shown !== null && (x !== frame.clientWidth || y !== frame.clientHeight)) {
        // The same part of the chart stays in the center. The margin is as large as the frame.
        const left = frame.scrollLeft + (frame.clientWidth - x) / 2;
        const top = frame.scrollTop + (frame.clientHeight - y) / 2;
        draw();
        frame.scrollTo({ left, top, behavior: 'instant' });
      }
    }).observe(frame);

    // Pictures and other parts of a chart can be loaded later.
    chart_observer = new ResizeObserver(draw);
    document.addEventListener('fullscreenchange', setHeight);
    window.addEventListener('resize', setHeight);
  }

  chart.replaceWith(wrapper);
  wrapper.append(frame, buttons);

  if (canvas === null) {
    frame.append(chart);
  } else {
    canvas.className = 'wt-chart-canvas';
    canvas.append(chart);
    frame.append(canvas);
  }
}

/**
 * @param {ParentNode} root
 */
export function initializeChartZoom(root) {
  if (root.querySelector('form[data-wt-update-chart]') !== null) {
    root.querySelectorAll('.wt-chart[data-wt-ajax-url]').forEach(addFrame);
  }
}
