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

use Fisharebest\Database\Query\QueryBuilder;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Enums\ChangeStatus;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;

use function array_fill_keys;
use function array_keys;
use function array_map;
use function array_pop;
use function strval;

/**
 * Some users can only see a part of a tree: the relatives or the descendants of one individual.
 * Everything else is private, including names and dead individuals.  Managers can always see everything.
 */
class TreeAccessService
{
    public const string RELATIVES   = 'relatives';
    public const string DESCENDANTS = 'descendants';

    // Records that belong to an individual, a family or another one of these records.
    private const array DETAILS = ['OBJE', 'NOTE', 'SNOTE', 'SOUR', 'REPO', '_LOC'];

    public function isRestricted(Tree $tree, UserInterface $user): bool
    {
        return $tree->getUserPreference($user, UserInterface::PREF_TREE_PART_SCOPE) !== '' && !Auth::isManager($tree, $user);
    }

    public function canShow(Tree $tree, UserInterface $user, string $xref): bool
    {
        // New records do not have an XREF.
        return $xref === '' || !$this->isRestricted($tree, $user) || isset($this->visibleXrefs($tree, $user)[$xref]);
    }

    /**
     * Use this for queries that do not create records, such as lists of names.
     */
    public function whereVisible(Tree $tree, UserInterface $user, QueryBuilder $query, string $column): QueryBuilder
    {
        if (!$this->isRestricted($tree, $user)) {
            return $query;
        }

        // shortcut: SQL Server allows 2,100 parameters and SQLite 32,766. Use a temporary table for larger parts.
        // Numeric XREFs become integers when they are used as keys.
        return $query->whereIn($column, array_map(strval(...), array_keys($this->visibleXrefs($tree, $user))));
    }

    /**
     * @return array<string,true> The keys are the XREFs of all records that a restricted user can see.
     */
    public function visibleXrefs(Tree $tree, UserInterface $user): array
    {
        return Registry::cache()->array()->remember(
            'visible-xrefs-' . $tree->id() . '-' . $user->id(),
            fn (): array => $this->calculate(
                $tree,
                $user,
                $tree->getUserPreference($user, UserInterface::PREF_TREE_PART_XREF),
                $tree->getUserPreference($user, UserInterface::PREF_TREE_PART_SCOPE),
            ),
        );
    }

    /**
     * @return array<string,true>
     */
    private function calculate(Tree $tree, UserInterface $user, string $xref, string $scope): array
    {
        $links = [];

        foreach (DB::query()->select('l_from', 'l_to', 'l_type')->from('link')->whereEqual('l_file', $tree->id())->whereIn('l_type', ['FAMC', 'FAMS', 'CHIL', 'HUSB', 'WIFE', ...self::DETAILS])->get() as $row) {
            $links[$row->l_type][$row->l_from][$row->l_to] = true;
        }

        // Both records must contain the link.  Otherwise, editors could get access to a family by linking to it.
        $parent_families = [];
        $spouse_families = [];
        $parents         = [];
        $children        = [];

        foreach ($links['CHIL'] ?? [] as $family => $individuals) {
            foreach ($individuals as $individual => $true) {
                if (isset($links['FAMC'][$individual][$family])) {
                    $children[$family][]            = (string) $individual;
                    $parent_families[$individual][] = (string) $family;
                }
            }
        }

        foreach (['HUSB', 'WIFE'] as $type) {
            foreach ($links[$type] ?? [] as $family => $individuals) {
                foreach ($individuals as $individual => $true) {
                    if (isset($links['FAMS'][$individual][$family])) {
                        $parents[$family][]             = (string) $individual;
                        $spouse_families[$individual][] = (string) $family;
                    }
                }
            }
        }

        // An invalid individual gives access to nothing.
        $visible = [];
        $related = [];
        $queue   = $xref === '' ? [] : [$xref];

        // Ancestors, and all of their children
        if ($scope === self::RELATIVES) {
            $ancestors = $queue;
            $done      = [];

            while ($ancestors !== []) {
                $individual = array_pop($ancestors);

                foreach ($parent_families[$individual] ?? [] as $family) {
                    if (!isset($done[$family])) {
                        $done[$family]    = true;
                        $visible[$family] = true;

                        $ancestors = [...$ancestors, ...$parents[$family] ?? []];
                        $queue     = [...$queue, ...$parents[$family] ?? [], ...$children[$family] ?? []];
                    }
                }
            }
        }

        // Descendants, and their spouses
        while ($queue !== []) {
            $individual = array_pop($queue);

            if (isset($related[$individual])) {
                continue;
            }

            $related[$individual] = true;
            $visible[$individual] = true;

            foreach ($spouse_families[$individual] ?? [] as $family) {
                $visible[$family] = true;
                $visible         += array_fill_keys($parents[$family] ?? [], true);
                $queue            = [...$queue, ...$children[$family] ?? []];
            }
        }

        // The links are updated when changes are accepted.  Until then, editors need to see their own changes.
        $visible += array_fill_keys(DB::query()
            ->from('change')
            ->whereEqual('gedcom_id', $tree->id())
            ->whereEqual('user_id', $user->id())
            ->whereEqual('status', ChangeStatus::Pending->value)
            ->pluck('xref'), true);

        $queue = array_keys($visible);

        while ($queue !== []) {
            $record = array_pop($queue);

            foreach (self::DETAILS as $type) {
                foreach ($links[$type][$record] ?? [] as $detail => $true) {
                    if (!isset($visible[$detail])) {
                        $visible[$detail] = true;
                        $queue[]          = $detail;
                    }
                }
            }
        }

        return $visible;
    }
}
