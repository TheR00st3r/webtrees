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

import { confirmDialog } from '../confirm';
import { requireDatasetValue } from '../dom';

/**
 * The values of all the controls in a form.
 *
 * @param {HTMLFormElement} form
 * @param {string} ignore - Selector for controls that are not interesting.
 * @returns {string}
 */
function formState(form, ignore = ':not(*)') {
  return JSON.stringify([...form.elements]
    .filter((element) => element.name && !element.matches(ignore))
    .map((element) => {
      if (element instanceof HTMLSelectElement) {
        return [element.name, ...Array.from(element.selectedOptions, (option) => option.value)];
      }

      return [element.name, element.type === 'checkbox' || element.type === 'radio' ? element.checked : element.value];
    }));
}

/**
 * Remember the state of a form, just before the user starts to use it. Other scripts may update it when the page loads.
 *
 * @param {HTMLFormElement} form
 * @param {() => void} callback
 */
function beforeFirstUse(form, callback) {
  const controller = new AbortController();

  ['focusin', 'pointerdown', 'submit'].forEach((type) => {
    form.addEventListener(type, () => {
      controller.abort();
      callback();
    }, { capture: true, signal: controller.signal });
  });
}

/**
 * Warn the user before they leave a page with unsaved changes.
 *
 * @param {ParentNode} root
 */
export function initializeUnsavedChanges(root) {
  root.querySelectorAll('form[data-wt-warn-unsaved]').forEach((form) => {
    if (!(form instanceof HTMLFormElement)) {
      throw new Error('Unsaved-changes container must be a form element.');
    }

    let original = null;
    let cancelled = false;

    beforeFirstUse(form, () => {
      original = formState(form);
    });

    // The "cancel" button discards the changes. Other links in the form do not.
    form.querySelectorAll('a.btn-secondary').forEach((link) => {
      link.addEventListener('click', () => {
        cancelled = true;
      });
    });

    window.addEventListener('beforeunload', (event) => {
      if (original !== null && !cancelled && form.isConnected && !form.classList.contains('form-is-submitting') && formState(form) !== original) {
        event.preventDefault();
      }
    });
  });
}

/**
 * Ask for confirmation before saving a new individual with no details.
 *
 * @param {ParentNode} root
 */
export function initializeConfirmEmptyForms(root) {
  root.querySelectorAll('form[data-wt-confirm-empty]').forEach((form) => {
    if (!(form instanceof HTMLFormElement)) {
      throw new Error('Confirm-empty container must be a form element.');
    }

    // The only radio buttons are for the sex. On its own, this does not identify an individual.
    const ignore = '[type="radio"]';
    let original = null;
    let confirmed = false;

    beforeFirstUse(form, () => {
      original = formState(form, ignore);
    });

    form.addEventListener('submit', async (event) => {
      if (confirmed || formState(form, ignore) !== original) {
        return;
      }

      event.preventDefault();

      if (await confirmDialog(requireDatasetValue(form, 'wtConfirmEmpty', 'empty form confirmation'))) {
        confirmed = true;
        form.requestSubmit(event.submitter);
      }
    });
  });
}
