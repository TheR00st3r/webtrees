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
import { httpPost } from '../http';
import { i18n } from '../i18n';

/**
 * @param {HTMLFormElement} form
 * @returns {Promise<{problems: string[], similar: string}>}
 */
function checkEntry(form) {
  // If we cannot check the data, then we do not need to tell the user.
  return httpPost(requireDatasetValue(form, 'wtCheckUrl', 'check URL'), new FormData(form))
    .then((response) => response.ok ? response.json() : { problems: [], similar: '' })
    .catch(() => ({ problems: [], similar: '' }));
}

/**
 * Show existing individuals with the same name while the user adds a new one.
 *
 * @param {HTMLFormElement} form
 */
function initializeSimilarIndividuals(form) {
  const container = form.querySelector('[data-wt-similar-individuals]');
  let request = 0;

  if (container !== null) {
    form.addEventListener('change', async (event) => {
      if (event.target.matches('[id$="-NAME-GIVN"], [id$="-NAME-SURN"], [id$="-BIRT-DATE"]')) {
        const current = ++request;
        const { similar } = await checkEntry(form);

        // Ignore the results for a previous name.
        if (current === request) {
          container.innerHTML = similar;
        }
      }
    });
  }
}

/**
 * Ask for confirmation before saving implausible data, such as a child that is older than its parents.
 *
 * @param {ParentNode} root
 */
export function initializeCheckEntryForms(root) {
  root.querySelectorAll('form[data-wt-check-url]').forEach((form) => {
    if (!(form instanceof HTMLFormElement)) {
      throw new Error('Check-entry container must be a form element.');
    }

    initializeSimilarIndividuals(form);

    let checked = false;
    let checking = false;

    form.addEventListener('submit', async (event) => {
      if (checked || event.defaultPrevented) {
        return;
      }

      event.preventDefault();

      if (checking) {
        return;
      }

      checking = true;

      const { problems } = await checkEntry(form);
      const message = i18n.gettext('Is this correct?') + '\n\n' + problems.map((problem) => '• ' + problem).join('\n');

      if (problems.length === 0 || await confirmDialog(message, i18n.gettext('save'))) {
        checked = true;
        form.requestSubmit(event.submitter);
        // The browser may stay on this page, e.g. if a field is invalid.
        checked = false;
      }

      checking = false;
    });
  });
}
