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

use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Collection\Collection;

use function array_key_last;
use function array_keys;
use function array_reverse;
use function decbin;
use function implode;
use function intdiv;
use function is_int;
use function ltrim;
use function str_replace;
use function str_split;
use function strlen;
use function strrev;

/**
 * Find ancestors, descendants, cousins, etc for drawing charts.
 */
class ChartService
{
    // The largest number of generations in a chart.
    public const int MAXIMUM_GENERATIONS = 99;

    // Up to this generation, repeated ancestors have ancestors of their own. This is at most 1023 individuals.
    private const int REPEATED_GENERATIONS = 10;

    /**
     * Find the ancestors of an individual, indexed by their Sosa-Stradonitz number, closest ancestors first.
     *
     * Distant ancestors are often related to each other in many ways. In the distant generations, we list the
     * ancestors of these individuals only once, as their number would double with every generation.
     *
     * Numbers that are too large for an integer are strings of digits.
     *
     * @param Individual $individual  Start with this individual
     * @param int        $generations Fetch this number of generations
     *
     * @return Collection<Individual>
     */
    public function sosaStradonitzAncestors(Individual $individual, int $generations): Collection
    {
        $ancestors = [1 => $individual];
        $found     = [];
        $next      = [1];

        for ($generation = 1; $generation < $generations && $next !== []; $generation++) {
            $sosas = $next;
            $next  = [];

            foreach ($sosas as $sosa) {
                $xref = $ancestors[$sosa]->xref();

                if (isset($found[$xref]) && $generation >= self::REPEATED_GENERATIONS) {
                    continue;
                }

                $found[$xref] = true;
                $family       = $ancestors[$sosa]->childFamilies()->first();

                foreach ([$family?->husband(), $family?->wife()] as $n => $parent) {
                    if ($parent instanceof Individual) {
                        $parent_sosa             = self::sosaParent($sosa, $n === 1);
                        $ancestors[$parent_sosa] = $parent;
                        $next[]                  = $parent_sosa;
                    }
                }
            }
        }

        return new Collection($ancestors);
    }

    /**
     * The Sosa-Stradonitz number of the father or mother.
     */
    public static function sosaParent(int|string $sosa, bool $mother): int|string
    {
        $carry = $mother ? 1 : 0;

        if (is_int($sosa) && $sosa <= PHP_INT_MAX >> 1) {
            return $sosa * 2 + $carry;
        }

        $result = '';

        foreach (array_reverse(str_split((string) $sosa)) as $digit) {
            $number = 2 * (int) $digit + $carry;
            $result = $number % 10 . $result;
            $carry  = intdiv($number, 10);
        }

        return $carry === 0 ? $result : $carry . $result;
    }

    /**
     * The Sosa-Stradonitz number of the child.
     */
    public static function sosaChild(int|string $sosa): int|string
    {
        if (is_int($sosa)) {
            return intdiv($sosa, 2);
        }

        $result    = '';
        $remainder = 0;

        foreach (str_split($sosa) as $digit) {
            $number    = 10 * $remainder + (int) $digit;
            $result   .= intdiv($number, 2);
            $remainder = $number % 2;
        }

        // Array keys that fit into an integer are always integers.
        $result = ltrim($result, '0');

        return $result === (string) (int) $result ? (int) $result : $result;
    }

    /**
     * The individual is generation 1, the parents are generation 2, etc.
     */
    public static function sosaGeneration(int|string $sosa): int
    {
        // A logarithm is not exact for large numbers.
        return is_int($sosa) ? strlen(decbin($sosa)) : 1 + self::sosaGeneration(self::sosaChild($sosa));
    }

    public static function displaySosa(int|string $sosa): string
    {
        // Larger numbers would be rounded.
        if (is_int($sosa) && $sosa < 2 ** 53) {
            return I18N::number($sosa);
        }

        return I18N::digits(str_replace(' ', "\u{202F}", strrev(implode(' ', str_split(strrev((string) $sosa), 3)))));
    }

    /**
     * Find the ancestors of an individual, indexed by their Sosa-Stradonitz number.
     * Each ancestor contains a path from the starting individual to that ancestor,
     * for use by the relationship-name algorithm.
     *
     * @param Individual $individual  Start with this individual
     * @param int        $generations Fetch this number of generations
     *
     * @return array<int|string,array<int,Individual|Family>>
     */
    public function sosaStradonitzAncestorPaths(Individual $individual, int $generations): array
    {
        $paths = [];

        foreach ($this->sosaStradonitzAncestors($individual, $generations) as $sosa => $ancestor) {
            $child_path = $paths[self::sosaChild($sosa)] ?? [];

            if ($child_path !== []) {
                $child_path[] = $child_path[array_key_last($child_path)]->childFamilies()->first();
            }

            $paths[$sosa] = [...$child_path, $ancestor];
        }

        return $paths;
    }

    /**
     * Find the descendants of an individual, indexed by XREF, closest descendants first.
     *
     * @param Individual $individual  Start with this individual
     * @param int        $generations Fetch this number of generations
     *
     * @return Collection<Individual>
     */
    public function descendants(Individual $individual, int $generations): Collection
    {
        $descendants = [];

        foreach (array_keys($this->descendantGenerations($individual, $generations + 1)) as $xref) {
            // PHP converts numeric keys to integers.
            $descendants[$xref] = Registry::individualFactory()->make((string) $xref, $individual->tree());
        }

        return new Collection($descendants);
    }

    /**
     * How many generations of a chart are left, when we reach each descendant for the first time?
     *
     * An individual who is a descendant in several ways should have only one branch in the chart. Otherwise,
     * the number of branches could double with every generation.
     *
     * @return array<int>
     */
    public function descendantGenerations(Individual $individual, int $generations): array
    {
        $descendants = [$individual->xref() => $generations];
        $next        = [$individual];

        while (--$generations > 0 && $next !== []) {
            $parents = $next;
            $next    = [];

            foreach ($parents as $parent) {
                foreach ($parent->spouseFamilies() as $family) {
                    foreach ($family->children() as $child) {
                        if (!isset($descendants[$child->xref()])) {
                            $descendants[$child->xref()] = $generations;
                            $next[]                      = $child;
                        }
                    }
                }
            }
        }

        return $descendants;
    }

    /**
     * Find the families of the descendants of an individual, indexed by XREF.
     *
     * @param Individual $individual  Start with this individual
     * @param int        $generations Fetch this number of generations
     *
     * @return Collection<Family>
     */
    public function descendantFamilies(Individual $individual, int $generations): Collection
    {
        $families = [];

        foreach ($this->descendants($individual, $generations) as $descendant) {
            foreach ($descendant->spouseFamilies() as $family) {
                $families[$family->xref()] = $family;
            }
        }

        return new Collection($families);
    }

    /**
     * The parents, siblings, spouses and children of an individual.
     *
     * @return Collection<Individual>
     */
    public function closeFamily(Individual $individual): Collection
    {
        $close_family = new Collection([$individual]);

        foreach ([$individual->childFamilies(), $individual->spouseFamilies()] as $families) {
            foreach ($families as $family) {
                $close_family = $close_family->concat($family->spouses())->concat($family->children());
            }
        }

        return $close_family
            ->unique(static fn (Individual $individual): string => $individual->xref())
            ->filter(GedcomRecord::accessFilter());
    }
}
