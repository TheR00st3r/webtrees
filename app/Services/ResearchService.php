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

use Closure;
use Fisharebest\Collection\Collection;
use Fisharebest\Webtrees\Date;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Enums\DateType;
use Fisharebest\Webtrees\Enums\Sex;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;

use function array_chunk;
use function array_diff;
use function array_filter;
use function array_map;
use function array_merge;
use function array_push;
use function array_unique;
use function array_values;
use function count;
use function html_entity_decode;
use function intdiv;
use function max;
use function min;
use function preg_match;
use function strip_tags;

use const ENT_QUOTES;
use const PHP_INT_MAX;

/**
 * Find implausible data, possible duplicates and missing data.
 *
 * Every issue is a list of XREFs, starting with the record that needs attention, and an explanation.
 *
 * @phpstan-type Issue array{xrefs:list<string>,detail:string}
 */
class ResearchService
{
    private const float DAYS_PER_YEAR = 365.25;

    private const int MAXIMUM_AGE        = 105;
    private const int MINIMUM_PARENT_AGE = 14;
    private const int MAXIMUM_MOTHER_AGE = 52;
    private const int MAXIMUM_FATHER_AGE = 80;

    // How many days after the death of the father can a child be born?
    private const int PREGNANCY = 300;

    // Approximate dates can be wrong by this number of years.
    private const int TOLERANCE = 5;

    public function __construct(
        private readonly AdminService $admin_service,
    ) {
    }

    /**
     * @return array<string,array<string,string>> The checks, in groups.
     */
    public function checks(): array
    {
        return [
            I18N::translate('Implausible data') => [
                'death-before-birth' => I18N::translate('Death before birth'),
                'marriage'           => I18N::translate('Marriage before birth or after death'),
                'birth-after-death'  => I18N::translate('Birth after the death of a parent'),
                'mother-age'         => I18N::translate('Unusual age of the mother'),
                'father-age'         => I18N::translate('Unusual age of the father'),
                'old-age'            => I18N::translate('Unusually old'),
            ],
            I18N::translate('Possible duplicates') => [
                'duplicates' => I18N::translate('Same name and same date'),
            ],
            I18N::translate('Missing data') => [
                'no-death'     => I18N::translate('Death is missing'),
                'no-birth'     => I18N::translate('Date of birth is missing'),
                'no-parents'   => I18N::translate('Parents are missing'),
                'no-source'    => I18N::translate('Source is missing'),
                'unused-media' => I18N::translate('Media object is not linked'),
            ],
        ];
    }

    /**
     * @return array<string,list<Issue>>
     */
    public function issues(Tree $tree): array
    {
        $births    = $this->dates($tree, 'BIRT');
        $deaths    = $this->dates($tree, 'DEAT');
        $marriages = $this->dates($tree, 'MARR');
        $issues    = [
            'death-before-birth' => [],
            'marriage'           => [],
            'birth-after-death'  => [],
            'mother-age'         => [],
            'father-age'         => [],
            'old-age'            => [],
        ];

        // The database does not know if a date is approximate.  Use it to find candidates, and then check their records.
        $individuals = [];
        $candidate   = static function (Closure $check, string ...$xrefs) use (&$individuals): Closure {
            array_push($individuals, ...$xrefs);

            return $check;
        };

        foreach ($deaths as $xref => [$death_min, $death_max]) {
            [$birth_min, $birth_max] = $births[$xref] ?? [0, PHP_INT_MAX];

            if ($death_max < $birth_min) {
                $issues['death-before-birth'][] = $candidate(fn (): array|null => $this->checkAge((string) $xref, $tree, null, 0), (string) $xref);
            } elseif ($this->years($death_min - $birth_max) > self::MAXIMUM_AGE) {
                $issues['old-age'][] = $candidate(fn (): array|null => $this->checkAge((string) $xref, $tree, self::MAXIMUM_AGE, null), (string) $xref);
            }
        }

        $families = DB::query()
            ->select('f_id', 'f_husb', 'f_wife')
            ->from('families')
            ->whereEqual('f_file', $tree->id())
            ->get();

        $children = [];

        foreach (DB::query()->select('l_from', 'l_to')->from('link')->whereEqual('l_file', $tree->id())->whereEqual('l_type', 'FAMC')->get() as $row) {
            $children[$row->l_to][] = $row->l_from;
        }

        foreach ($families as $family) {
            foreach (['father-age' => $family->f_husb, 'mother-age' => $family->f_wife] as $check => $parent) {
                [$birth_min, $birth_max] = $births[$parent] ?? [null, null];
                [$death_min, $death_max] = $deaths[$parent] ?? [null, null];
                [$marriage_min, $marriage_max] = $marriages[$family->f_id] ?? [null, null];

                if (
                    $marriage_max !== null && $birth_min !== null && $marriage_max < $birth_min ||
                    $marriage_min !== null && $death_max !== null && $marriage_min > $death_max
                ) {
                    $issues['marriage'][] = $candidate(fn (): array|null => $this->checkMarriage($parent, $family->f_id, $tree), $parent);
                }

                $maximum = $check === 'father-age' ? self::MAXIMUM_FATHER_AGE : self::MAXIMUM_MOTHER_AGE;
                $delay   = $check === 'father-age' ? self::PREGNANCY : 0;

                foreach ($children[$family->f_id] ?? [] as $child) {
                    [$child_min, $child_max] = $births[$child] ?? [null, null];

                    if ($child_min === null) {
                        continue;
                    }

                    if ($death_max !== null && $child_min > $death_max + $delay) {
                        $issues['birth-after-death'][] = $candidate(fn (): array|null => $this->checkParent($child, $parent, $family->f_id, $tree, $delay, null), $child, $parent);
                    }

                    if (
                        $birth_min !== null &&
                        ($this->years($child_max - $birth_min) < self::MINIMUM_PARENT_AGE || $this->years($child_min - $birth_max) > $maximum)
                    ) {
                        $issues[$check][] = $candidate(fn (): array|null => $this->checkParent($child, $parent, $family->f_id, $tree, 0, $maximum), $child, $parent);
                    }
                }
            }
        }

        $this->loadIndividuals($tree, array_unique($individuals));

        // Ignore the candidates that are correct.
        foreach ($issues as $check => $candidates) {
            $issues[$check] = array_values(array_filter(
                array_map(static fn (Closure $candidate): array|null => $candidate(), $candidates),
                static fn (array|null $issue): bool => $issue !== null
            ));
        }

        $issues['duplicates'] = [];

        foreach ($this->admin_service->duplicateIndividuals($tree) as $individuals) {
            $issues['duplicates'][] = [
                'xrefs'  => array_map(static fn (Individual $individual): string => $individual->xref(), $individuals),
                'detail' => '',
            ];
        }

        return $issues + array_map(
            static fn (array $xrefs): array => array_map(static fn (string $xref): array => ['xrefs' => [$xref], 'detail' => ''], $xrefs),
            $this->missingData($tree)
        );
    }

    /**
     * Implausible data of one individual, which may not have been saved yet.
     *
     * @param list<Individual> $parents  In addition to the parents in the record
     * @param list<Individual> $children In addition to the children in the record
     *
     * @return list<string>
     */
    public function problems(Individual $individual, array $parents = [], array $children = []): array
    {
        $labels   = array_merge(...array_values($this->checks()));
        $problems = [];
        $add      = static function (string $check, Individual|null $relative, string $detail) use (&$problems, $labels): void {
            if ($detail !== '') {
                $name       = $relative instanceof Individual ? ' (' . $relative->fullName() . ')' : '';
                $problems[] = html_entity_decode(strip_tags($labels[$check] . $name . ' – ' . $detail), ENT_QUOTES);
            }
        };

        $add('death-before-birth', null, $this->ageProblem($individual, null, 0));
        $add('old-age', null, $this->ageProblem($individual, self::MAXIMUM_AGE, null));

        $pairs = [];

        foreach ($parents as $parent) {
            $pairs[] = [$individual, $parent, $parent, ''];
        }

        foreach ($children as $child) {
            $pairs[] = [$child, $individual, $child, ''];
        }

        foreach ($individual->childFamilies() as $family) {
            foreach ($family->spouses() as $parent) {
                $pairs[] = [$individual, $parent, $parent, $family->xref()];
            }
        }

        foreach ($individual->spouseFamilies() as $family) {
            $add('marriage', null, $this->marriageProblem($individual, $family));

            foreach ($family->children() as $child) {
                $pairs[] = [$child, $individual, $child, $family->xref()];
            }
        }

        foreach ($pairs as [$child, $parent, $relative, $family_xref]) {
            if ($relative->canShow()) {
                $is_mother = $parent->sex() === Sex::Female;
                $add('birth-after-death', $relative, $this->parentProblem($child, $parent, $family_xref, $is_mother ? 0 : self::PREGNANCY, null));
                $add($is_mother ? 'mother-age' : 'father-age', $relative, $this->parentProblem($child, $parent, $family_xref, 0, $is_mother ? self::MAXIMUM_MOTHER_AGE : self::MAXIMUM_FATHER_AGE));
            }
        }

        return $problems;
    }

    /**
     * Was the marriage before the birth or after the death of one of the spouses?
     *
     * @param iterable<Individual> $spouses
     *
     * @return list<string>
     */
    public function marriageProblems(Family $family, iterable $spouses): array
    {
        $problems = [];

        foreach ($spouses as $spouse) {
            $detail = $spouse->canShow() ? $this->marriageProblem($spouse, $family) : '';

            if ($detail !== '') {
                $problems[] = html_entity_decode(strip_tags($spouse->fullName() . ' – ' . $detail), ENT_QUOTES);
            }
        }

        return $problems;
    }

    /**
     * How many steps from one individual to each of their relatives?
     *
     * @return array<int|string,int>
     */
    public function distances(Tree $tree, string $xref): array
    {
        $links = [];

        foreach (DB::query()->select('l_from', 'l_to')->from('link')->whereEqual('l_file', $tree->id())->whereIn('l_type', ['FAMS', 'FAMC'])->get() as $row) {
            $links[$row->l_from][] = $row->l_to;
            $links[$row->l_to][]   = $row->l_from;
        }

        $distances = [$xref => 0];
        $queue     = [$xref];

        for ($n = 0; $n < count($queue); $n++) {
            foreach ($links[$queue[$n]] ?? [] as $next) {
                if (!isset($distances[$next])) {
                    $distances[$next] = $distances[$queue[$n]] + 1;
                    $queue[]          = $next;
                }
            }
        }

        // An individual and a family are one step.
        return array_map(static fn (int $distance): int => intdiv($distance, 2), $distances);
    }

    /**
     * @return array<string,list<string>>
     */
    private function missingData(Tree $tree): array
    {
        $xrefs = DB::query()
            ->from('individuals')
            ->whereEqual('i_file', $tree->id())
            ->orderBy(DB::ascending('i_id'))
            ->pluck('i_id');

        $linked = static fn (string $type): array => DB::query()
            ->from('link')
            ->whereEqual('l_file', $tree->id())
            ->whereEqual('l_type', $type)
            ->groupBy('l_from')
            ->pluck('l_from');

        $birth_dates = DB::query()
            ->from('dates')
            ->whereEqual('d_file', $tree->id())
            ->whereIn('d_fact', Gedcom::BIRTH_EVENTS)
            ->groupBy('d_gid')
            ->pluck('d_gid');

        $no_death = DB::query()
            ->from('individuals')
            ->join('dates', ['i_file' => 'd_file', 'i_id' => 'd_gid'])
            ->whereEqual('i_file', $tree->id())
            ->whereIn('d_fact', Gedcom::BIRTH_EVENTS)
            ->whereGreaterThan('d_julianday2', 0)
            ->whereLessThan('d_julianday2', Registry::timestampFactory()->todayJulianDay() - (int) (self::MAXIMUM_AGE * self::DAYS_PER_YEAR));

        foreach (Gedcom::DEATH_EVENTS as $event) {
            $no_death = $no_death->whereRaw('i_gedcom NOT LIKE ?', ["%\n1 " . $event . '%']);
        }

        $unused_media = DB::query()
            ->from('media')
            ->leftJoin('link', ['l_file' => 'm_file', 'l_to' => 'm_id'])
            ->whereEqual('m_file', $tree->id())
            ->whereNull('l_from')
            ->orderBy(DB::ascending('m_id'))
            ->pluck('m_id');

        return [
            'no-death'     => $no_death->groupBy('i_id')->pluck('i_id'),
            'no-birth'     => array_values(array_diff($xrefs, $birth_dates)),
            'no-parents'   => array_values(array_diff($xrefs, $linked('FAMC'))),
            'no-source'    => array_values(array_diff($xrefs, $linked('SOUR'))),
            'unused-media' => $unused_media,
        ];
    }

    /**
     * Fetch many records at once.  The factory remembers them.
     *
     * @param array<string> $xrefs
     */
    private function loadIndividuals(Tree $tree, array $xrefs): void
    {
        foreach (array_chunk($xrefs, 1000) as $chunk) {
            DB::query()
                ->select('i_id', 'i_gedcom')
                ->from('individuals')
                ->whereEqual('i_file', $tree->id())
                ->whereIn('i_id', $chunk)
                ->get(in: Collection::class)
                ->map(Registry::individualFactory()->mapper($tree));
        }
    }

    /**
     * The first and last possible day of an event.
     *
     * @return array<int|string,array{0:int,1:int}>
     */
    private function dates(Tree $tree, string $fact): array
    {
        $rows = DB::query()
            ->select('d_gid', 'd_julianday1', 'd_julianday2')
            ->from('dates')
            ->whereEqual('d_file', $tree->id())
            ->whereEqual('d_fact', $fact)
            ->whereGreaterThan('d_julianday1', 0)
            ->get();

        $dates = [];

        foreach ($rows as $row) {
            [$min, $max] = $dates[$row->d_gid] ?? [PHP_INT_MAX, 0];

            $dates[$row->d_gid] = [min($min, (int) $row->d_julianday1), max($max, (int) $row->d_julianday2)];
        }

        return $dates;
    }

    /**
     * The first and last possible day, allowing for approximate dates.
     *
     * @return array{0:int,1:int}
     */
    private function range(Date $date): array
    {
        if (!$date->isOK()) {
            return [0, PHP_INT_MAX];
        }

        $tolerance = (int) (self::TOLERANCE * self::DAYS_PER_YEAR);

        return match ($date->type) {
            DateType::Before, DateType::To                             => [0, $date->maximumJulianDay()],
            DateType::After, DateType::From                            => [$date->minimumJulianDay(), PHP_INT_MAX],
            DateType::About, DateType::Calculated, DateType::Estimated => [$date->minimumJulianDay() - $tolerance, $date->maximumJulianDay() + $tolerance],
            default                                                    => [$date->minimumJulianDay(), $date->maximumJulianDay()],
        };
    }

    /**
     * @return Issue|null
     */
    private function checkAge(string $xref, Tree $tree, int|null $maximum, int|null $minimum): array|null
    {
        $individual = Registry::individualFactory()->make($xref, $tree);
        $detail     = $individual === null ? '' : $this->ageProblem($individual, $maximum, $minimum);

        return $detail === '' ? null : ['xrefs' => [$xref], 'detail' => $detail];
    }

    private function ageProblem(Individual $individual, int|null $maximum, int|null $minimum): string
    {
        [$birth_min, $birth_max] = $this->range($individual->getBirthDate());
        [$death_min, $death_max] = $this->range($individual->getDeathDate());

        if (
            $minimum !== null && $death_max >= $birth_min + $minimum ||
            $maximum !== null && $this->years($death_min - $birth_max) <= $maximum
        ) {
            return '';
        }

        return $this->event(I18N::translate('Birth'), $individual->getBirthDate()) . ', ' . $this->event(I18N::translate('Death'), $individual->getDeathDate());
    }

    /**
     * @return Issue|null
     */
    private function checkMarriage(string $xref, string $family_xref, Tree $tree): array|null
    {
        $individual = Registry::individualFactory()->make($xref, $tree);
        $family     = Registry::familyFactory()->make($family_xref, $tree);

        $detail = $individual === null || $family === null ? '' : $this->marriageProblem($individual, $family);

        return $detail === '' ? null : ['xrefs' => [$xref, $family_xref], 'detail' => $detail];
    }

    private function marriageProblem(Individual $individual, Family $family): string
    {
        [$birth_min]                   = $this->range($individual->getBirthDate());
        [, $death_max]                 = $this->range($individual->getDeathDate());
        [$marriage_min, $marriage_max] = $this->range($family->getMarriageDate());

        if ($marriage_max >= $birth_min && $marriage_min <= $death_max) {
            return '';
        }

        $detail = $this->event(I18N::translate('Marriage'), $family->getMarriageDate()) . ', ';
        $detail .= $marriage_max < $birth_min ?
            $this->event(I18N::translate('Birth'), $individual->getBirthDate()) :
            $this->event(I18N::translate('Death'), $individual->getDeathDate());

        return $detail;
    }

    /**
     * @return Issue|null
     */
    private function checkParent(string $child_xref, string $parent_xref, string $family_xref, Tree $tree, int $delay, int|null $maximum): array|null
    {
        $child  = Registry::individualFactory()->make($child_xref, $tree);
        $parent = Registry::individualFactory()->make($parent_xref, $tree);

        $detail = $child === null || $parent === null ? '' : $this->parentProblem($child, $parent, $family_xref, $delay, $maximum);

        return $detail === '' ? null : ['xrefs' => [$child_xref, $parent_xref], 'detail' => $detail];
    }

    /**
     * Was a child born after the death of a parent, or at an unusual age of the parent?
     */
    private function parentProblem(Individual $child, Individual $parent, string $family_xref, int $delay, int|null $maximum): string
    {
        // Adopted and foster children can have parents of any age.
        if (preg_match('/\n1 FAMC @' . $family_xref . '@(?:\n[2-9].*)*\n2 PEDI (?!birth)/i', $child->gedcom()) === 1) {
            return '';
        }

        [$child_min, $child_max] = $this->range($child->getBirthDate());

        if ($maximum === null) {
            [, $death_max] = $this->range($parent->getDeathDate());

            // Avoid an overflow.
            if ($child_min - $delay <= $death_max) {
                return '';
            }

            return $this->event(I18N::translate('Birth'), $child->getBirthDate()) . ', ' . $this->event(I18N::translate('Death of a parent'), $parent->getDeathDate());
        }

        [$birth_min, $birth_max] = $this->range($parent->getBirthDate());

        if ($this->years($child_max - $birth_min) >= self::MINIMUM_PARENT_AGE && $this->years($child_min - $birth_max) <= $maximum) {
            return '';
        }

        $age = (int) $this->years($child->getBirthDate()->julianDay() - $parent->getBirthDate()->julianDay());

        return $age < 0 ? I18N::translate('The child is older than the parent.') : I18N::translate('Age of the parent: %s', I18N::number($age));
    }

    private function event(string $label, Date $date): string
    {
        return $label . ' ' . $date->display();
    }

    private function years(int $days): float
    {
        return $days / self::DAYS_PER_YEAR;
    }
}
