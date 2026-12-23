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

import { isGedcomDate, localizeDateInput } from '../date-input';
import { requireDatasetValue } from '../dom';
import { i18n } from '../i18n';

/**
 * Initialize localized labels for legacy calendar popup controls.
 *
 * @param {ParentNode} root
 */
export function initializeCalendarLocalization(root) {
  root.querySelectorAll('[data-wt-calendar-localization]').forEach((element) => {
    if (!(element instanceof HTMLElement)) {
      return;
    }

    const months = JSON.parse(requireDatasetValue(element, 'wtCalendarMonths', 'calendar month labels'));
    const days = JSON.parse(requireDatasetValue(element, 'wtCalendarDays', 'calendar day labels'));
    const firstDay = parseInt(requireDatasetValue(element, 'wtCalendarFirstDay', 'calendar first day'), 10);

    if (!Array.isArray(months) || months.length !== 12 || !months.every((value) => typeof value === 'string')) {
      throw new Error('Expected 12 calendar month labels.');
    }

    if (!Array.isArray(days) || days.length !== 7 || !days.every((value) => typeof value === 'string')) {
      throw new Error('Expected 7 calendar day labels.');
    }

    if (!Number.isInteger(firstDay) || firstDay < 0 || firstDay > 6) {
      throw new Error('Calendar first day must be an integer between 0 and 6.');
    }

    window.webtrees.calLocalize(...months, ...days, firstDay);
    localizeDateInput(JSON.parse(requireDatasetValue(element, 'wtDateLanguage', 'date language')));
  });
}

/**
 * Initialize buttons/links that open calendar widgets.
 *
 * @param {ParentNode} root
 */
export function initializeCalendarWidgetButtons(root) {
  root.querySelectorAll('[data-wt-calendar-widget-button]').forEach((element) => {
    if (!(element instanceof HTMLElement)) {
      throw new Error('Calendar widget control must be an HTML element.');
    }

    element.addEventListener('click', (event) => {
      event.preventDefault();

      const dateDivId = requireDatasetValue(element, 'wtCalendarDivId', 'calendar widget div ID');
      const dateFieldId = requireDatasetValue(element, 'wtCalendarInputId', 'calendar widget input ID');

      window.webtrees.calendarWidget(dateDivId, dateFieldId);
    });
  });
}

/**
 * Initialize date inputs that should be normalized on change.
 *
 * @param {ParentNode} root
 */
export function initializeDateReformatInputs(root) {
  root.querySelectorAll('input[data-wt-reformat-date-order]').forEach((element) => {
    if (!(element instanceof HTMLInputElement)) {
      throw new Error('Date reformat control must be an input element.');
    }

    element.addEventListener('change', () => {
      window.webtrees.reformatDate(element, requireDatasetValue(element, 'wtReformatDateOrder', 'date reformat order'));

      if (element.hasAttribute('data-wt-validate-date')) {
        validateDate(element);
      }
    });
  });
}

/**
 * Do not save dates that webtrees cannot understand. Existing dates are only checked when they are changed.
 *
 * @param {HTMLInputElement} element
 */
function validateDate(element) {
  const message = isGedcomDate(element.value) ? '' : i18n.gettext('This date was not recognized. If you want to enter a text instead of a date, write it in parentheses.');
  const group = element.closest('.input-group');

  element.setCustomValidity(message);
  element.classList.toggle('is-invalid', message !== '');
  group?.classList.toggle('has-validation', message !== '');

  let feedback = group?.querySelector('.invalid-feedback');

  if (message !== '' && group !== null && !feedback) {
    feedback = document.createElement('div');
    feedback.className = 'invalid-feedback';
    feedback.id = element.id + '-feedback';
    feedback.setAttribute('role', 'alert');
    group.append(feedback);
    element.setAttribute('aria-describedby', feedback.id);
  }

  if (feedback) {
    feedback.textContent = message;
  }
}
