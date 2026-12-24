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

import { notifyContentLoaded, requireDatasetValue, requireElement } from '../dom';
import { httpPost } from '../http';
import { i18n } from '../i18n';

/**
 * Offer the existing individuals with the same name, so that we do not create them again.
 *
 * @param {HTMLElement} row
 * @param {Array<{xref: string, label: string}>} similar
 */
function showSimilar(row, similar) {
  const container = requireElement(row, '[data-wt-similar]', HTMLElement, 'similar individuals');
  const xref = requireElement(row, '[name="xref[]"]', HTMLInputElement, 'existing individual');

  // Do not change the list after the user has selected an individual.
  if (xref.value !== '') {
    return;
  }

  container.replaceChildren();

  if (similar.length > 0) {
    const label = document.createElement('label');
    const select = document.createElement('select');

    label.className = 'form-text';
    select.className = 'form-select form-select-sm';
    label.append(i18n.gettext('Does this individual already exist?'), select);
    select.append(new Option(i18n.gettext('No, add a new individual'), ''), ...similar.map((match) => new Option(match.label, match.xref)));
    select.addEventListener('change', () => {
      xref.value = select.value;
      // We use the data of the existing individual.
      row.classList.toggle('wt-add-family-existing', select.value !== '');
      row.querySelectorAll('input[type="text"]').forEach((input) => {
        input.readOnly = select.value !== '';
      });
    });
    container.append(label);
  }
}

/**
 * Enter the parents and children of a family in one table.
 *
 * @param {ParentNode} root
 */
export function initializeAddFamily(root) {
  root.querySelectorAll('form[data-wt-add-family]').forEach((form) => {
    const body = requireElement(form, 'tbody', HTMLElement, 'family table');
    const template = requireElement(form, '[data-wt-family-template]', HTMLTemplateElement, 'family template');
    let request = 0;

    requireElement(form, '[data-wt-add-child]', HTMLButtonElement, 'add child button').addEventListener('click', () => {
      const row = template.content.firstElementChild.cloneNode(true);
      const number = body.children.length;

      // The icons refer to the ID of the input fields.
      row.innerHTML = row.innerHTML.replaceAll('-999', '-' + number);
      body.append(row);
      notifyContentLoaded(row);
      row.querySelector('[name="given[]"]').focus();
    });

    body.addEventListener('change', async (event) => {
      if (!event.target.matches('[name="given[]"], [name="surname[]"], [name="birth_date[]"]')) {
        return;
      }

      const current = ++request;
      const response = await httpPost(requireDatasetValue(form, 'wtCheckUrl', 'check URL'), new FormData(form)).catch(() => null);

      // Ignore the results for previous names.
      if (response?.ok && current === request) {
        const { similar } = await response.json();
        body.querySelectorAll('[data-wt-family-row]').forEach((row, index) => showSimilar(row, similar[index] ?? []));
      }
    });
  });
}
