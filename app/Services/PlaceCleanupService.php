<?php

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
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace Fisharebest\Webtrees\Services;

use Fisharebest\Collection\Collection;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\PlaceLocation;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use Locale;
use Normalizer;

use function array_column;
use function array_diff;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_slice;
use function array_sum;
use function count;
use function explode;
use function implode;
use function in_array;
use function levenshtein;
use function mb_strtolower;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function preg_replace;
use function range;
use function strlen;
use function strtr;
use function strval;
use function trim;
use function uasort;
use function usort;

/**
 * Find different spellings of the same place, merge them, and find places with no coordinates.
 *
 * @phpstan-type Spelling array{id:int,name:string,records:int,sure:bool}
 */
class PlaceCleanupService
{
    // Country names in these languages are recognized as the same country.
    private const array LANGUAGES = ['cs', 'da', 'de', 'en', 'es', 'fi', 'fr', 'hu', 'it', 'la', 'nb', 'nl', 'pl', 'pt', 'ru', 'sv', 'tr'];

    // Short names are often similar, but different.
    private const int MINIMUM_LENGTH = 6;

    /**
     * All places that are used in a tree.
     *
     * @return array<int,array{parent:int,place:string,name:string,records:int}>
     */
    public function places(Tree $tree): array
    {
        $rows = DB::query()
            ->select('p_id', 'p_parent_id', 'p_place', DB::alias(DB::count('pl_gid'), 'records'))
            ->from('places')
            ->join('placelinks', ['pl_file' => 'p_file', 'pl_p_id' => 'p_id'])
            ->whereEqual('p_file', $tree->id())
            ->groupBy('p_id', 'p_parent_id', 'p_place')
            ->get();

        $places = [];

        foreach ($rows as $row) {
            $places[(int) $row->p_id] = [
                'parent'  => (int) $row->p_parent_id,
                'place'   => $row->p_place,
                'name'    => '',
                'records' => (int) $row->records,
            ];
        }

        foreach (array_keys($places) as $id) {
            $parts = [];

            for ($parent = $id; isset($places[$parent]); $parent = $places[$parent]['parent']) {
                $parts[] = $places[$parent]['place'];
            }

            $places[$id]['name'] = implode(Gedcom::PLACE_SEPARATOR, $parts);
        }

        return $places;
    }

    /**
     * Groups of names that probably refer to the same place.  The suggested name is first.
     *
     * @return list<list<Spelling>>
     */
    public function similarPlaces(Tree $tree): array
    {
        $places    = $this->places($tree);
        $countries = $this->countries();
        $children  = [];
        $complete  = [];

        foreach ($places as $id => $place) {
            $children[$place['parent']][] = $id;

            if ($place['parent'] !== 0) {
                $complete[$this->key($place['place'])][] = $id;
            }
        }

        $groups = [];

        foreach ($children as $parent => $ids) {
            $keys = [];

            foreach ($ids as $id) {
                $key = $this->key($places[$id]['place']);

                $keys[$parent === 0 ? $countries[$key] ?? $key : $key][] = $id;
            }

            // Start with the most frequent names.
            uasort($keys, static fn (array $x, array $y): int => self::sum($places, $y) <=> self::sum($places, $x));

            // Ignore comments, such as “Germany (Prussia)”, and find misspelled names.  Somebody needs to check these.
            $similar   = [];
            $spellings = [];

            foreach (array_map(strval(...), array_keys($keys)) as $key) {
                $short = $this->key(preg_replace('/\(.*?\)/', '', $places[$keys[$key][0]]['place']) ?? '');
                $short = $parent === 0 ? $countries[$short] ?? $short : $short;
                $match = $short === '' ? $key : $short;
                $names = array_map(fn (int $id): string => $this->key($places[$id]['place']), $keys[$key]);

                if (!isset($similar[$match])) {
                    foreach ($spellings as $other => $other_names) {
                        if ($this->isMisspelled($names, $other_names)) {
                            $match = $other;
                            break;
                        }
                    }
                }

                $similar[$match][] = $keys[$key];
                $spellings[$match] = [...$spellings[$match] ?? [], ...$names];
            }

            foreach ($similar as $match => $lists) {
                usort($lists, static fn (array $x, array $y): int => self::sum($places, $y) <=> self::sum($places, $x));

                $group = [];

                foreach ($lists as $n => $list) {
                    foreach ($list as $id) {
                        $group[] = ['id' => $id, 'name' => $places[$id]['name'], 'records' => $places[$id]['records'], 'sure' => $n === 0];
                    }
                }

                if (count($group) > 1) {
                    // Prefer the name of a country in the language of the user.
                    $country = $this->key((string) Locale::getDisplayRegion('-' . $match, I18N::languageTag()));
                    $weight  = fn (array $place): array => [$place['sure'], $this->key($place['name']) === $country, $place['records']];

                    usort($group, static fn (array $x, array $y): int => $weight($y) <=> $weight($x));

                    $groups[] = $group;
                }
            }
        }

        // Places without a region or country, that exist somewhere else with a complete name.
        foreach ($children[0] ?? [] as $id) {
            $matches = isset($children[$id]) ? [] : $complete[$this->key($places[$id]['place'])] ?? [];

            if ($matches !== []) {
                $group = array_map(static fn (int $match): array => ['id' => $match, 'name' => $places[$match]['name'], 'records' => $places[$match]['records'], 'sure' => false], $matches);

                usort($group, static fn (array $x, array $y): int => $y['records'] <=> $x['records']);

                $groups[] = [
                    $group[0],
                    ['id' => $id, 'name' => $places[$id]['name'], 'records' => $places[$id]['records'], 'sure' => count($matches) === 1],
                ];
            }
        }

        // Start with the groups that have the most records to update.
        $records = static fn (array $group): int => array_sum(array_column(array_slice($group, 1), 'records'));

        usort($groups, static fn (array $x, array $y): int => $records($y) <=> $records($x));

        return $groups;
    }

    /**
     * Does the tree already contain a new place with a different spelling, or with more or fewer levels?
     *
     * @return string|null The existing name, or null if the place is not new or there is no similar place.
     */
    public function similarPlace(Tree $tree, string $name): string|null
    {
        $places    = $this->places($tree);
        $countries = $this->countries();
        $keys      = function (string $name) use ($countries): array {
            $keys    = array_map($this->key(...), explode(Gedcom::PLACE_SEPARATOR, $name));
            $last    = array_key_last($keys);
            $country = $countries[$keys[$last]] ?? $keys[$last];

            return [...array_slice($keys, 0, $last), $country];
        };

        if (in_array($name, array_column($places, 'name'), true)) {
            return null;
        }

        $new     = $keys($name);
        $similar = null;
        $records = 0;

        foreach ($places as $place) {
            if ($place['records'] > $records) {
                $old = $keys($place['name']);

                // “York”, “York, England” and “York, Yorkshire, England” may be the same.  “York, Canada” is a different place.
                $same_levels = $new[0] === $old[0] && (array_diff($new, $old) === [] || array_diff($old, $new) === []);

                if ($same_levels || $this->isMisspelled([implode(' ', $new)], [implode(' ', $old)])) {
                    $similar = $place['name'];
                    $records = $place['records'];
                }
            }
        }

        return $similar;
    }

    /**
     * The records that would be changed.
     *
     * @return list<string>
     */
    public function affectedRecords(Tree $tree, string $old_name): array
    {
        return DB::query()
            ->from('placelinks')
            ->whereEqual('pl_file', $tree->id())
            ->whereIn('pl_p_id', array_keys((new Collection($this->places($tree)))->filter(static fn (array $place): bool => $place['name'] === $old_name)->array()))
            ->orderBy(DB::ascending('pl_gid'))
            ->pluck('pl_gid');
    }

    /**
     * Rename a place, and all the places inside it.
     *
     * @return string|null The new GEDCOM, or null if the record does not contain the place.
     */
    public function rename(string $gedcom, string $old_name, string $new_name): string|null
    {
        $regex  = '/(\n2 PLAC (?:.*, )?)' . preg_quote($old_name, '/') . '(?=\n|$)/';
        $gedcom = preg_replace($regex, '${1}' . strtr($new_name, ['\\' => '\\\\', '$' => '\\$']), $gedcom, -1, $count);

        return $count > 0 ? $gedcom : null;
    }

    public function renameInRecord(GedcomRecord $record, string $old_name, string $new_name): void
    {
        $old_gedcom = $record->gedcom();
        $new_gedcom = $this->rename($old_gedcom, $old_name, $new_name);

        if ($new_gedcom === null) {
            return;
        }

        preg_match_all('/\n2 PLAC (.+)/', $old_gedcom, $old_places);
        preg_match_all('/\n2 PLAC (.+)/', $new_gedcom, $new_places);

        // Keep the coordinates.
        foreach ($old_places[1] as $n => $old_place) {
            if ($old_place !== $new_places[1][$n]) {
                $this->copyCoordinates($old_place, $new_places[1][$n]);
            }
        }

        $record->updateRecord($new_gedcom, true);
    }

    private function copyCoordinates(string $old_place, string $new_place): void
    {
        $old_location = new PlaceLocation($old_place);

        if ($old_location->exists() && $old_location->latitude() !== null && $old_location->longitude() !== null) {
            DB::query(table: 'place_location')
                ->whereEqual('id', (new PlaceLocation($new_place))->id())
                ->whereNull('latitude')
                ->update(['latitude' => $old_location->latitude(), 'longitude' => $old_location->longitude()]);
        }
    }

    /**
     * Places with no coordinates, starting with the ones that are used by most records.
     *
     * @return list<array{name:string,records:int}>
     */
    public function placesWithoutCoordinates(Tree $tree): array
    {
        $rows = [];

        foreach (DB::query()->select('id', 'parent_id', 'place', 'latitude')->from('place_location')->get() as $row) {
            $rows[(int) $row->id] = $row;
        }

        $known = [];

        foreach ($rows as $row) {
            if ($row->latitude !== null) {
                $parts = [];

                for ($part = $row; $part !== null; $part = $rows[(int) $part->parent_id] ?? null) {
                    $parts[] = $part->place;
                }

                $known[mb_strtolower(implode(Gedcom::PLACE_SEPARATOR, $parts))] = true;
            }
        }

        $places = [];

        foreach ($this->places($tree) as $place) {
            if (!isset($known[mb_strtolower($place['name'])])) {
                $places[] = ['name' => $place['name'], 'records' => $place['records']];
            }
        }

        usort($places, static fn (array $x, array $y): int => $y['records'] <=> $x['records']);

        return $places;
    }

    /**
     * Search for the full name, and then for just the first and last part of it.
     *
     * @return list<string>
     */
    public function searchTerms(string $name): array
    {
        $parts = array_map(static fn (string $part): string => trim(preg_replace('/\(.*?\)/', '', $part) ?? ''), explode(Gedcom::PLACE_SEPARATOR, $name));
        $terms = [implode(Gedcom::PLACE_SEPARATOR, $parts)];

        if (count($parts) > 2) {
            $terms[] = $parts[0] . Gedcom::PLACE_SEPARATOR . $parts[array_key_last($parts)];
        }

        return $terms;
    }

    /**
     * Compare names without upper-case, accents, spaces and punctuation.
     */
    private function key(string $place): string
    {
        $place = Normalizer::normalize(mb_strtolower($place), Normalizer::FORM_D);
        $place = $place === false ? '' : $place;

        return preg_replace('/[^\p{L}\p{N}()]+/u', '', strtr($place, ['ß' => 'ss'])) ?? '';
    }

    /**
     * The names of all countries.
     *
     * @return array<string,string>
     */
    private function countries(): array
    {
        return Registry::cache()->array()->remember('country-names', function (): array {
            $countries = [];

            foreach (range('A', 'Z') as $x) {
                foreach (range('A', 'Z') as $y) {
                    foreach (self::LANGUAGES as $language) {
                        $name = Locale::getDisplayRegion('-' . $x . $y, $language);

                        // Codes that do not exist have no name.
                        if ($name !== false && $name !== '' && $name !== $x . $y) {
                            $countries[$this->key($name)] ??= $x . $y;
                        }
                    }
                }
            }

            return $countries;
        });
    }

    /**
     * Do two lists of names contain names with just one different letter?
     *
     * @param array<string> $names1
     * @param array<string> $names2
     */
    private function isMisspelled(array $names1, array $names2): bool
    {
        foreach ($names1 as $name1) {
            foreach ($names2 as $name2) {
                if (
                    strlen($name1) >= self::MINIMUM_LENGTH &&
                    strlen($name2) >= self::MINIMUM_LENGTH &&
                    preg_match('/\d/', $name1) !== 1 &&
                    levenshtein($name1, $name2) === 1
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<int,array{parent:int,place:string,name:string,records:int}> $places
     * @param list<int>                                                         $ids
     */
    private static function sum(array $places, array $ids): int
    {
        $sum = 0;

        foreach ($ids as $id) {
            $sum += $places[$id]['records'];
        }

        return $sum;
    }
}
