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
 * The frame between two points, as fractions of the size of the image.
 *
 * @param {{x: number, y: number}} start
 * @param {{x: number, y: number}} end
 * @param {{left: number, top: number, width: number, height: number}} image
 * @returns {{left: number, top: number, width: number, height: number}}
 */
export function frameBetween(start, end, image) {
  const fraction = (value, offset, size) => Math.min(1, Math.max(0, (value - offset) / size));
  const x = [start.x, end.x].map((value) => fraction(value, image.left, image.width));
  const y = [start.y, end.y].map((value) => fraction(value, image.top, image.height));

  return {
    left: Math.min(...x),
    top: Math.min(...y),
    width: Math.abs(x[0] - x[1]),
    height: Math.abs(y[0] - y[1]),
  };
}

/**
 * Mark individuals on an image.
 *
 * @param {Document|Element} root
 * @returns {void}
 */
export function initializeFaces(root) {
  root.querySelectorAll('[data-wt-faces]').forEach((container) => {
    const form = container.querySelector('[data-wt-faces-form]');

    if (!(form instanceof HTMLFormElement)) {
      return;
    }

    const image = container.querySelector('[data-wt-faces-image]');
    const frame = container.querySelector('[data-wt-face-new]');
    const startButton = container.querySelector('[data-wt-faces-start]');
    const save = form.querySelector('[type=submit]');
    let start = null;

    const mark = (active) => {
      form.hidden = !active;
      startButton.hidden = active;
      frame.hidden = true;
      save.disabled = true;
      image.classList.toggle('wt-faces-marking', active);
    };

    startButton.addEventListener('click', () => mark(true));
    form.querySelector('[data-wt-faces-stop]').addEventListener('click', () => mark(false));

    if (window.location.hash === '#mark') {
      mark(true);
    }

    image.addEventListener('pointerdown', (event) => {
      if (!form.hidden && event.isPrimary) {
        event.preventDefault();
        image.setPointerCapture(event.pointerId);
        start = { x: event.clientX, y: event.clientY };
      }
    });

    image.addEventListener('pointermove', (event) => {
      if (start === null) {
        return;
      }

      const box = frameBetween(start, { x: event.clientX, y: event.clientY }, image.getBoundingClientRect());

      Object.entries(box).forEach(([name, value]) => {
        form.elements.namedItem(name).value = value.toFixed(5);
        frame.style[name] = `${value * 100}%`;
      });

      frame.hidden = false;
      // A click is not a frame.
      save.disabled = box.width < 0.005 || box.height < 0.005;
    });

    ['pointerup', 'pointercancel'].forEach((type) => image.addEventListener(type, () => { start = null; }));
  });
}
