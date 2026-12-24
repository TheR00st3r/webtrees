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

import { requireDatasetValue, requireElement } from '../dom';
import { buildLeafletJsMap } from '../map';
import { parseJsonDataset } from '../map-sidebar';
import { pathInYear } from './migration';

// Show the whole story in this time.
const DURATION = 20000;

const color = (generation) => 'var(--wt-pedigree-map-gen-' + generation + ')';

/**
 * Leaflet tooltips contain HTML.
 *
 * @param {string[]} lines
 * @returns {HTMLElement}
 */
function tooltip(lines) {
  const element = document.createElement('div');
  lines.forEach((line) => {
    const div = document.createElement('div');
    // The names and places are already encoded.
    div.innerHTML = line;
    element.append(div);
  });

  return element;
}

/**
 * @param {ParentNode} root
 */
export function initializeMigrationMaps(root) {
  root.querySelectorAll('[data-wt-migration-map]').forEach((container) => {
    const canvas = requireElement(container, '[data-wt-map-canvas]', HTMLElement, 'migration map canvas');
    const sidebar = requireElement(container, '[data-wt-map-sidebar]', HTMLElement, 'migration map sidebar');
    const slider = requireElement(container, 'input[type="range"]', HTMLInputElement, 'migration map slider');
    const output = requireElement(container, 'output', HTMLElement, 'migration map year');
    const play = requireElement(container, '[data-wt-migration-play]', HTMLButtonElement, 'migration map play button');
    const config = parseJsonDataset(requireDatasetValue(container, 'wtLeafletConfig', 'migration map leaflet config'), 'migration map leaflet config');
    const paths = parseJsonDataset(requireDatasetValue(container, 'wtMapData', 'migration map data'), 'migration map data');

    const bounds = L.latLngBounds(paths.flatMap((path) => path.points.map((point) => [point.lat, point.lng])));
    const fit = () => map.fitBounds(bounds, { padding: [30, 30], maxZoom: 12 });
    const map = buildLeafletJsMap(canvas.id, config, fit);
    const layer = L.layerGroup().addTo(map);

    fit();

    const draw = () => {
      const year = Number(slider.value);
      const homes = new Map();

      layer.clearLayers();
      output.textContent = slider.value;

      paths.forEach((path) => {
        const { home, legs } = pathInYear(path, year);

        legs.forEach(({ from, to, opacity }) => {
          L.polyline([[from.lat, from.lng], [to.lat, to.lng]], { color: color(path.generation), opacity, weight: 4 })
            .bindTooltip(tooltip([path.name, to.year + ': ' + from.place + ' → ' + to.place]), { sticky: true })
            .addTo(layer);
        });

        if (home !== null) {
          const key = home.lat + ',' + home.lng;
          homes.set(key, [...homes.get(key) ?? [], { home, path }]);
        }
      });

      homes.forEach((people) => {
        const { home, path } = people[0];
        L.circleMarker([home.lat, home.lng], { radius: 6 + 2 * Math.sqrt(people.length), color: '#000', weight: 1, fillColor: color(path.generation), fillOpacity: 0.9 })
          .bindTooltip(tooltip([home.place, ...people.map((person) => person.path.name)]))
          .addTo(layer);
      });

      let latest = null;

      sidebar.querySelectorAll('[data-wt-year]').forEach((button) => {
        const future = Number(button.dataset.wtYear) > year;
        button.parentElement.classList.toggle('wt-migration-map-future', future);
        latest = future ? latest : button.parentElement;
      });

      // Do not use scrollIntoView(), as this would also scroll the page.
      sidebar.scrollTop = latest === null ? 0 : latest.offsetTop + latest.offsetHeight - sidebar.offsetTop - sidebar.clientHeight / 2;
    };

    let timer = null;
    const play_label = play.title;

    // FontAwesome replaces the <i> element with an image.
    const setIcon = (icon) => {
      play.innerHTML = '<i class="fa-solid ' + icon + '" aria-hidden="true"></i>';
    };

    const stop = () => {
      clearInterval(timer);
      timer = null;
      play.title = play_label;
      play.setAttribute('aria-label', play.title);
      setIcon('fa-play');
    };

    play.addEventListener('click', () => {
      if (timer !== null) {
        stop();
        return;
      }

      if (slider.value === slider.max) {
        slider.value = slider.min;
      }

      play.title = play.dataset.wtPause;
      play.setAttribute('aria-label', play.title);
      setIcon('fa-pause');
      draw();

      timer = setInterval(() => {
        slider.stepUp();
        draw();

        if (slider.value === slider.max) {
          stop();
        }
      }, Math.max(50, DURATION / Math.max(1, slider.max - slider.min)));
    });

    slider.addEventListener('input', () => {
      stop();
      draw();
    });

    sidebar.addEventListener('click', (event) => {
      const button = event.target.closest('[data-wt-year]');

      if (button !== null) {
        stop();
        slider.value = button.dataset.wtYear;
        draw();
      }
    });

    draw();
  });
}
