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
 * Select all births, all deaths, etc.
 *
 * @param {Document|Element} root
 * @returns {void}
 */
export function initializeAssignSource(root) {
  root.querySelectorAll('form[data-wt-assign-source]').forEach((form) => {
    const boxes = (button) => Array.from(form.querySelectorAll('[data-wt-tag]:not(:disabled)'))
      .filter((box) => box.dataset.wtTag === button.dataset.wtSelectTag);
    const buttons = form.querySelectorAll('[data-wt-select-tag]');

    const update = () => buttons.forEach((button) => {
      const pressed = boxes(button).every((box) => box.checked);

      button.classList.toggle('active', pressed);
      button.setAttribute('aria-pressed', String(pressed));
    });

    buttons.forEach((button) => button.addEventListener('click', () => {
      const checked = button.getAttribute('aria-pressed') !== 'true';

      boxes(button).forEach((box) => {
        box.checked = checked;
      });
      update();
    }));

    // The first button of the form shows other individuals, and would discard the selection.
    form.querySelector('[name=page]').addEventListener('keydown', (event) => {
      if (event.key === 'Enter') {
        event.preventDefault();
      }
    });

    form.addEventListener('change', update);
    update();
  });
}
