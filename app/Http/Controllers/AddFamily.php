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

namespace Fisharebest\Webtrees\Http\Controllers;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Enums\Sex;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\Http\ViewResponseTrait;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\GedcomEditService;
use Fisharebest\Webtrees\Services\ResearchService;
use Fisharebest\Webtrees\Services\SuggestionService;
use Fisharebest\Webtrees\Source;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use function array_column;
use function array_filter;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function e;
use function implode;
use function preg_match;
use function redirect;
use function response;
use function route;
use function strip_tags;
use function trim;

use const ARRAY_FILTER_USE_KEY;

/**
 * Add the parents and children of a family in one step, e.g. to transcribe a parish register.
 */
final class AddFamily
{
    use ViewResponseTrait;

    // The columns of the table.
    private const array FIELDS = ['xref', 'sex', 'given', 'surname', 'birth_date', 'birth_place', 'death_date', 'death_place'];

    // The first two rows are for the parents.
    private const int PARENTS = 2;

    public function __construct(
        private readonly GedcomEditService $gedcom_edit_service,
        private readonly ResearchService $research_service,
        private readonly SuggestionService $suggestion_service,
    ) {
    }

    public function get(ServerRequestInterface $request, Tree $tree): ResponseInterface
    {
        // The place fields ask for suggestions. We do not know the family yet.
        if (Validator::queryParams($request)->boolean('check', false)) {
            return response([]);
        }

        // When we transcribe several families, they usually have the same source.
        $source = Registry::sourceFactory()->make(trim(Validator::queryParams($request)->string('source', ''), '@'), $tree);

        return $this->viewResponse('edit/add-family', [
            'page'   => Validator::queryParams($request)->string('page', ''),
            'source' => $source instanceof Source && $source->canShow() ? $source : null,
            'title'  => I18N::translate('Add a family'),
            'tree'   => $tree,
        ]);
    }

    public function post(ServerRequestInterface $request, Tree $tree): ResponseInterface
    {
        $citation = [
            'source' => Validator::parsedBody($request)->string('source', ''),
            'page'   => Validator::parsedBody($request)->string('page', ''),
        ];
        $rows     = $this->rows($request);
        $marriage = $this->gedcom(Family::RECORD_TYPE, $this->event(
            'MARR',
            Validator::parsedBody($request)->string('marriage_date', ''),
            Validator::parsedBody($request)->string('marriage_place', ''),
            $citation
        ));

        if (Validator::queryParams($request)->boolean('check', false)) {
            return response($this->check($tree, $rows, $marriage, $citation));
        }

        if ($rows === []) {
            FlashMessages::addMessage(I18N::translate('Enter the name of at least one individual.'), 'danger');

            return redirect(route(self::class, ['tree' => $tree->name(), ...$citation]));
        }

        $family = $this->save($tree, $rows, $marriage, $citation);

        if (Validator::parsedBody($request)->boolean('next', false)) {
            // Existing individuals also send their names.
            $names = array_map(static fn (array $row): string => trim($row['given'] . ' ' . $row['surname']), array_slice($rows, 0, self::PARENTS));
            $link  = '<a class="alert-link" href="' . e($family->url()) . '">' . e(implode(' + ', $names)) . '</a>';
            FlashMessages::addMessage(I18N::translate('The family has been added: %s', $link), 'success');

            return redirect(route(self::class, ['tree' => $tree->name(), ...$citation]));
        }

        return redirect($family->url());
    }

    /**
     * The rows of the table which are not empty.
     *
     * @return array<int,array<string,string>>
     */
    private function rows(ServerRequestInterface $request): array
    {
        $columns = [];

        foreach (self::FIELDS as $field) {
            $columns[$field] = array_map(trim(...), Validator::parsedBody($request)->list($field));
        }

        $rows = [];

        foreach ($columns['xref'] as $n => $xref) {
            $row = array_map(static fn (array $column): string => $column[$n] ?? '', $columns);

            // The sex does not identify an individual.
            if (implode('', ['sex' => ''] + $row) !== '') {
                $rows[$n] = $row;
            }
        }

        return $rows;
    }

    /**
     * Find implausible data, and existing individuals with the same names. Do not save anything.
     *
     * @param array<int,array<string,string>> $rows
     * @param array<string,string>            $citation
     *
     * @return array{problems:list<string>,similar:array<int,list<array{xref:string,label:string}>>}
     */
    private function check(Tree $tree, array $rows, string $marriage, array $citation): array
    {
        $parents  = [];
        $children = [];
        $similar  = [];
        $problems = [];

        foreach ($rows as $n => $row) {
            if ($row['xref'] === '') {
                $individual  = Registry::individualFactory()->new('', '0 @@ INDI' . $this->individualGedcom($tree, $row, $citation, $parents[0] ?? null, $parents[1] ?? null), null, $tree);
                $similar[$n] = $this->suggestion_service->similarIndividuals($individual)
                    ->map(static fn (Individual $match): array => ['xref' => $match->xref(), 'label' => strip_tags($match->fullName() . ' ' . $match->lifespan())])
                    ->array();
            } else {
                $individual = $this->existing($row['xref'], $tree);
            }

            if ($n < self::PARENTS) {
                $parents[$n] = $individual;
            } else {
                $children[] = $individual;
            }
        }

        foreach ($children as $child) {
            $problems = [...$problems, ...$this->research_service->problems($child, parents: array_values($parents))];
        }

        foreach ($parents as $n => $parent) {
            // Do not complain about existing individuals.
            if ($rows[$n]['xref'] === '') {
                $problems = [...$problems, ...$this->research_service->problems($parent)];
            }
        }

        if ($marriage !== '') {
            $problems = [...$problems, ...$this->research_service->marriageProblems(Registry::familyFactory()->new('', '0 @@ FAM' . $marriage, null, $tree), $parents)];
        }

        return ['problems' => $problems, 'similar' => $similar];
    }

    /**
     * @param array<int,array<string,string>> $rows
     * @param array<string,string>            $citation
     */
    private function save(Tree $tree, array $rows, string $marriage, array $citation): Family
    {
        // Check the permissions before we save anything.
        $individuals = array_map(fn (array $row): Individual|null => $row['xref'] === '' ? null : $this->existing($row['xref'], $tree), $rows);

        foreach ($rows as $n => $row) {
            $individuals[$n] ??= $tree->createIndividual('0 @@ INDI' . $this->individualGedcom($tree, $row, $citation, $individuals[0] ?? null, $individuals[1] ?? null));
        }

        $parents  = array_filter($individuals, static fn (int $n): bool => $n < self::PARENTS, ARRAY_FILTER_USE_KEY);
        $children = array_filter($individuals, static fn (int $n): bool => $n >= self::PARENTS, ARRAY_FILTER_USE_KEY);
        $family   = $this->existingFamily($parents);

        if ($family === null) {
            $gedcom = '0 @@ FAM';

            foreach ($parents as $n => $parent) {
                $gedcom .= "\n1 " . ($n === 0 ? 'HUSB' : 'WIFE') . ' @' . $parent->xref() . '@';
            }

            foreach ($children as $child) {
                $gedcom .= "\n1 CHIL @" . $child->xref() . '@';
            }

            $family = $tree->createFamily($gedcom . $marriage);

            foreach ($parents as $parent) {
                $parent->createFact('1 FAMS @' . $family->xref() . '@', false);
            }
        } else {
            foreach ($children as $child) {
                if (!$family->children()->contains($child)) {
                    $family->createFact('1 CHIL @' . $child->xref() . '@', true);
                }
            }

            if ($marriage !== '' && $family->facts(['MARR'])->isEmpty()) {
                $family->createFact(trim($marriage), true);
            }
        }

        foreach ($children as $child) {
            if (!$child->childFamilies()->contains($family)) {
                $child->createFact('1 FAMC @' . $family->xref() . '@', false);
            }
        }

        return $family;
    }

    private function existing(string $xref, Tree $tree): Individual
    {
        $individual = Registry::individualFactory()->make($xref, $tree);

        Auth::checkEditAccess($individual);

        return $individual;
    }

    /**
     * Do not create a second family for the same parents.
     *
     * @param array<int,Individual> $parents
     */
    private function existingFamily(array $parents): Family|null
    {
        if (count($parents) !== self::PARENTS) {
            return null;
        }

        return $parents[0]->spouseFamilies()->first(static fn (Family $family): bool => $family->spouse($parents[0]) === $parents[1] && $family->canEdit());
    }

    /**
     * @param array<string,string> $row
     * @param array<string,string> $citation
     */
    private function individualGedcom(Tree $tree, array $row, array $citation, Individual|null $father, Individual|null $mother): string
    {
        $sex     = Sex::tryFrom($row['sex']) ?? Sex::Unknown;
        $surname = $row['surname'];

        // The children usually have the surname of their father, but this depends on the country.
        if ($surname === '' && ($father !== null || $mother !== null)) {
            $names = Registry::surnameTraditionFactory()->make($tree->getPreference('SURNAME_TRADITION'))->newChildNames($father, $mother, $sex);

            if (preg_match('/^1 NAME .*\/(.+)\//', $names[0] ?? '', $match) === 1) {
                $surname = $match[1];
            }
        }

        // e.g. "von Berg"
        preg_match('/^((?:\p{Ll}\S*\s+)*)(.*)$/u', $surname, $match);

        $birth = $this->event('BIRT', $row['birth_date'], $row['birth_place'], $citation);
        $death = $this->event('DEAT', $row['death_date'], $row['death_place'], $citation);

        return $this->gedcom(Individual::RECORD_TYPE, [
            ['1', 'SEX', $sex->value],
            ['1', 'NAME', trim($row['given'] . ' /' . $surname . '/')],
            ['2', 'TYPE', 'BIRTH'],
            ['2', 'GIVN', $row['given']],
            ['2', 'SPFX', trim($match[1] ?? '')],
            ['2', 'SURN', $match[2] ?? $surname],
            ...$birth,
            ...$death,
            // There is no event for the source.
            ...($birth === [] && $death === [] ? [['1', 'SOUR', $citation['source']], ['2', 'PAGE', $citation['page']]] : []),
        ]);
    }

    /**
     * @param array<string,string> $citation
     *
     * @return list<array{string,string,string}>
     */
    private function event(string $tag, string $date, string $place, array $citation): array
    {
        if ($date === '' && $place === '') {
            return [];
        }

        return [
            ['1', $tag, ''],
            ['2', 'DATE', $date],
            ['2', 'PLAC', $place],
            ['2', 'SOUR', $citation['source']],
            ['3', 'PAGE', $citation['page']],
        ];
    }

    /**
     * @param list<array{string,string,string}> $lines
     */
    private function gedcom(string $record_type, array $lines): string
    {
        return $this->gedcom_edit_service->editLinesToGedcom($record_type, array_column($lines, 0), array_column($lines, 1), array_column($lines, 2));
    }
}
