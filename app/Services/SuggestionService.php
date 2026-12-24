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
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Source;
use Fisharebest\Webtrees\Tree;

use function abs;
use function array_count_values;
use function array_diff;
use function array_keys;
use function array_slice;
use function arsort;
use function explode;
use function preg_match_all;
use function str_contains;

/**
 * Suggestions for users who enter new data.
 */
class SuggestionService
{
    private const int LIMIT = 5;

    // How many changes do we search for recently used sources?
    private const int CHANGES = 50;

    // The dates of birth of the same individual can be different in different sources.
    private const int YEARS = 2;

    /**
     * Individuals that may be the same as a new one.
     *
     * @return Collection<Individual>
     */
    public function similarIndividuals(Individual $individual): Collection
    {
        $name  = $individual->getAllNames()[0] ?? [];
        $given = explode(' ', $name['givn'] ?? '')[0];
        $surn  = $name['surn'] ?? '';

        if ($given === '' || $surn === '' || str_contains($given . $surn, '@') || str_contains($given, '…')) {
            return new Collection();
        }

        $birth = $individual->getBirthDate();

        return Registry::container()->get(SearchService::class)
            ->searchIndividualNames([$individual->tree()], [$given, $surn])
            ->filter(static function (Individual $match) use ($birth): bool {
                $match_birth = $match->getBirthDate();

                return !$birth->isOK() || !$match_birth->isOK() || abs($birth->gregorianYear() - $match_birth->gregorianYear()) <= self::YEARS;
            })
            ->slice(0, self::LIMIT)
            ->values();
    }

    /**
     * The sources that a user has added most recently.
     *
     * @return Collection<Source>
     */
    public function recentSources(Tree $tree, UserInterface $user): Collection
    {
        $changes = DB::query()
            ->select('old_gedcom', 'new_gedcom')
            ->from('change')
            ->whereEqual('gedcom_id', $tree->id())
            ->whereEqual('user_id', $user->id())
            ->orderBy(DB::descending('change_id'))
            ->limit(self::CHANGES)
            ->get();

        $xrefs = [];

        foreach ($changes as $change) {
            $xrefs = [...$xrefs, ...array_diff($this->sources($change->new_gedcom), $this->sources($change->old_gedcom))];
        }

        return (new Collection($xrefs))
            ->unique()
            ->map(static fn (string $xref): Source|null => Registry::sourceFactory()->make($xref, $tree))
            ->filter(static fn (Source|null $source): bool => $source instanceof Source && $source->canShow())
            ->slice(0, self::LIMIT)
            ->values();
    }

    /**
     * The places where the closest relatives lived, the most frequent ones first.
     *
     * @return list<string>
     */
    public function places(GedcomRecord $record): array
    {
        $records = [$record];

        if ($record instanceof Family) {
            $families = new Collection([$record]);
        } elseif ($record instanceof Individual) {
            $families = $record->childFamilies()->concat($record->spouseFamilies());
        } else {
            $families = new Collection();
        }

        foreach ($families as $family) {
            $records = [...$records, $family, ...$family->spouses()->array(), ...$family->children()->array()];
        }

        $places = [];

        // An individual can be in several families.
        foreach ((new Collection($records))->unique(static fn (GedcomRecord $record): string => $record->xref()) as $relative) {
            foreach ($relative->facts() as $fact) {
                $places[] = $fact->place()->gedcomName();
            }
        }

        $places = array_count_values(array_diff($places, ['']));
        arsort($places);

        return array_slice(array_keys($places), 0, self::LIMIT);
    }

    /**
     * @return list<string>
     */
    private function sources(string $gedcom): array
    {
        preg_match_all('/\n\d SOUR @(' . Gedcom::REGEX_XREF . ')@/', $gedcom, $matches);

        return $matches[1];
    }
}
