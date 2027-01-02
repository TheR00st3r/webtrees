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
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Place;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\GedcomEditService;
use Fisharebest\Webtrees\Services\PlaceCleanupService;
use Fisharebest\Webtrees\Services\ResearchService;
use Fisharebest\Webtrees\Services\SuggestionService;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use function array_diff;
use function array_map;
use function array_values;
use function count;
use function response;
use function str_replace;
use function view;

/**
 * Help users to enter data: look for implausible data and duplicates before a form is saved, and suggest places.
 */
final class CheckEntry
{
    // How is a new individual related to an existing record?
    public const string CHILD_OF_FAMILY      = 'child-of-family';
    public const string SPOUSE_OF_FAMILY     = 'spouse-of-family';
    public const string CHILD_OF_INDIVIDUAL  = 'child';
    public const string PARENT_OF_INDIVIDUAL = 'parent';
    public const string SPOUSE_OF_INDIVIDUAL = 'spouse';
    public const string UNRELATED            = 'unrelated';

    public function __construct(
        private readonly GedcomEditService $gedcom_edit_service,
        private readonly PlaceCleanupService $place_cleanup_service,
        private readonly ResearchService $research_service,
        private readonly SuggestionService $suggestion_service,
    ) {
    }

    /**
     * Suggest places, in the format of an autocomplete field.
     */
    public function get(ServerRequestInterface $request, Tree $tree): ResponseInterface
    {
        $xref   = Validator::queryParams($request)->string('xref', '');
        $places = [];

        if ($xref !== '') {
            $record = Registry::gedcomRecordFactory()->make($xref, $tree);
            Auth::checkRecordAccess($record);
            $places = $this->suggestion_service->places($record);
        }

        return response(array_map(static fn (string $place): array => ['value' => $place], $places));
    }

    public function post(ServerRequestInterface $request, Tree $tree): ResponseInterface
    {
        $relation = Validator::queryParams($request)->string('relation', '');

        if ($relation === '') {
            $result = ['problems' => $this->checkFact($request, $tree), 'similar' => ''];
        } else {
            $result = $this->checkNewIndividual($request, $tree, $relation);
        }

        $result['problems'] = [...$result['problems'], ...$this->checkPlaces($request, $tree)];

        return response($result);
    }

    /**
     * New places that are probably different spellings of an existing place.
     *
     * @return list<string>
     */
    private function checkPlaces(ServerRequestInterface $request, Tree $tree): array
    {
        $problems = [];

        // The fields of a fact, an individual and a family.
        foreach (['', 'i', 'f'] as $prefix) {
            $values = Validator::parsedBody($request)->list($prefix . 'values');

            foreach (Validator::parsedBody($request)->list($prefix . 'tags') as $n => $tag) {
                $place   = $tag === 'PLAC' ? (new Place($values[$n] ?? '', $tree))->gedcomName() : '';
                $similar = $place === '' ? null : $this->place_cleanup_service->similarPlace($tree, $place);

                if ($similar !== null) {
                    $problems[$place] = I18N::translate('The place “%1$s” is new. This tree already contains “%2$s”.', $place, $similar);
                }
            }
        }

        return array_values($problems);
    }

    /**
     * @return array{problems:list<string>,similar:string}
     */
    private function checkNewIndividual(ServerRequestInterface $request, Tree $tree, string $relation): array
    {
        $xref   = Validator::queryParams($request)->string('xref', '');
        $gedcom = $this->gedcom($request, 'i', Individual::RECORD_TYPE, true);

        if ($relation === self::CHILD_OF_FAMILY || $relation === self::SPOUSE_OF_FAMILY) {
            $family = Registry::familyFactory()->make($xref, $tree);
            Auth::checkEditAccess($family);
            $gedcom = "\n1 " . ($relation === self::CHILD_OF_FAMILY ? 'FAMC' : 'FAMS') . ' @' . $family->xref() . '@' . $gedcom;
        }

        $individual = Registry::individualFactory()->new('', '0 @@ INDI' . $gedcom, null, $tree);
        $relatives  = [];

        if ($relation !== self::UNRELATED && !isset($family)) {
            $relative = Registry::individualFactory()->make($xref, $tree);
            Auth::checkEditAccess($relative);
            $relatives = [$relative];
        }

        $problems   = $this->research_service->problems(
            $individual,
            parents: $relation === self::CHILD_OF_INDIVIDUAL ? $relatives : [],
            children: $relation === self::PARENT_OF_INDIVIDUAL ? $relatives : [],
        );

        // The marriage is in the same form as a new spouse.
        $marriage = $this->gedcom($request, 'f', Family::RECORD_TYPE, true);

        if ($marriage !== '') {
            $spouses  = isset($family) ? $family->spouses()->array() : $relatives;
            $family   = Registry::familyFactory()->new('', '0 @@ FAM' . $marriage, null, $tree);
            $problems = [...$problems, ...$this->research_service->marriageProblems($family, [$individual, ...$spouses])];
        }

        return [
            'problems' => $problems,
            'similar'  => view('edit/similar-individuals', ['individuals' => $this->suggestion_service->similarIndividuals($individual)]),
        ];
    }

    /**
     * @return list<string>
     */
    private function checkFact(ServerRequestInterface $request, Tree $tree): array
    {
        $xref    = Validator::queryParams($request)->isXref()->string('xref');
        $fact_id = Validator::queryParams($request)->string('fact_id');
        $record  = Registry::gedcomRecordFactory()->make($xref, $tree);

        Auth::checkEditAccess($record);

        $gedcom  = $this->gedcom($request, '', $record::RECORD_TYPE, false);
        $fact    = $record->facts()->first(static fn (Fact $fact): bool => $fact->id() === $fact_id);
        $updated = $fact instanceof Fact ?
            str_replace("\n" . $fact->gedcom() . "\n", "\n" . $gedcom . "\n", $record->gedcom() . "\n") :
            $record->gedcom() . "\n" . $gedcom;

        // Do not complain about existing problems when the user changes something else.
        if ($record instanceof Individual) {
            $new = Registry::individualFactory()->new($xref, $updated, null, $tree);

            return array_values(array_diff($this->research_service->problems($new), $this->research_service->problems($record)));
        }

        if ($record instanceof Family) {
            $new     = Registry::familyFactory()->new($xref, $updated, null, $tree);
            $spouses = $record->spouses();

            return array_values(array_diff($this->research_service->marriageProblems($new, $spouses), $this->research_service->marriageProblems($record, $spouses)));
        }

        return [];
    }

    private function gedcom(ServerRequestInterface $request, string $prefix, string $record_type, bool $append): string
    {
        $levels = Validator::parsedBody($request)->list($prefix . 'levels');
        $tags   = Validator::parsedBody($request)->list($prefix . 'tags');
        $values = Validator::parsedBody($request)->list($prefix . 'values');

        if ($levels === [] || count($levels) !== count($tags) || count($levels) !== count($values)) {
            return '';
        }

        return $this->gedcom_edit_service->editLinesToGedcom($record_type, $levels, $tags, $values, $append);
    }
}
