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

use Fisharebest\Collection\Collection;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\Http\ViewResponseTrait;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\ChartService;
use Fisharebest\Webtrees\Services\CitationService;
use Fisharebest\Webtrees\Source;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use function array_shift;
use function count;
use function explode;
use function redirect;
use function route;
use function trim;

/**
 * Add one source to the facts of several individuals and families.
 */
final class AssignSource
{
    use ViewResponseTrait;

    // PHP accepts 1,000 fields in a form.
    private const int MAX_INDIVIDUALS = 100;

    public function __construct(
        private readonly ChartService $chart_service,
        private readonly CitationService $citation_service,
    ) {
    }

    public function get(ServerRequestInterface $request, Tree $tree): ResponseInterface
    {
        $scopes     = $this->scopes();
        $scope      = Validator::queryParams($request)->isInArrayKeys($scopes)->string('scope', 'family');
        $individual = Registry::individualFactory()->make(Validator::queryParams($request)->string('individual', ''), $tree);
        $individual = $individual?->canShow() === true ? $individual : null;
        $source     = $this->source(Validator::queryParams($request)->string('source', ''), $tree);
        $people     = $individual instanceof Individual ? $this->individuals($individual, $scope) : new Collection();
        $facts      = [];

        foreach ([...$people->array(), ...$this->families($people)->values()->array()] as $record) {
            $list = $record->facts([], true)->filter(fn (Fact $fact): bool => $this->citation_service->canCite($fact));

            if ($list->isNotEmpty()) {
                $facts[] = ['record' => $record, 'facts' => $list];
            }
        }

        return $this->viewResponse('edit/assign-source', [
            'citation_service' => $this->citation_service,
            'facts'            => $facts,
            'individual'       => $individual,
            'limited'          => $people->count() === self::MAX_INDIVIDUALS,
            'page'             => Validator::queryParams($request)->string('page', ''),
            'scope'            => $scope,
            'scopes'           => $scopes,
            'selected'         => Validator::queryParams($request)->string('fact', ''),
            'source'           => $source,
            'title'            => I18N::translate('Assign a source'),
            'tree'             => $tree,
        ]);
    }

    public function post(ServerRequestInterface $request, Tree $tree): ResponseInterface
    {
        $source  = $this->source(Validator::parsedBody($request)->string('source', ''), $tree);
        $page    = Validator::parsedBody($request)->string('page', '');
        $ids     = Validator::parsedBody($request)->list('facts');
        $updated = 0;

        // The other button only shows the facts of another individual.
        if (!Validator::parsedBody($request)->boolean('show', false)) {
            if ($source === null || $ids === []) {
                FlashMessages::addMessage(I18N::translate('Select a source, and at least one entry.'), 'warning');
            } else {
                foreach ($ids as $id) {
                    $updated += $this->assign($id, $source, $page, $tree) ? 1 : 0;
                }

                FlashMessages::addMessage(I18N::plural('The source has been added to %s entry.', 'The source has been added to %s entries.', $updated, I18N::number($updated)), $updated > 0 ? 'success' : 'info');

                // Somebody else may have changed the record.
                if ($updated < count($ids)) {
                    FlashMessages::addMessage(I18N::translate('Some entries were not changed. They already have this source, or somebody else has changed them.'), 'warning');
                }
            }
        }

        return redirect(route(self::class, [
            'tree'       => $tree->name(),
            'individual' => Validator::parsedBody($request)->string('individual', ''),
            'page'       => $page,
            'scope'      => Validator::parsedBody($request)->isInArrayKeys($this->scopes())->string('scope', 'family'),
            'source'     => $source?->xref() ?? '',
        ]));
    }

    /**
     * @param string $id The XREF of a record, and the ID of a fact
     */
    private function assign(string $id, Source $source, string $page, Tree $tree): bool
    {
        [$xref, $fact_id] = explode(':', $id . ':');

        $record = Registry::gedcomRecordFactory()->make($xref, $tree);
        $fact   = $record?->facts()->first(static fn (Fact $fact): bool => $fact->id() === $fact_id);

        return $fact instanceof Fact && $this->citation_service->cite($fact, $source, $page);
    }

    private function source(string $xref, Tree $tree): Source|null
    {
        $source = Registry::sourceFactory()->make(trim($xref, '@'), $tree);

        return $source?->canShow() === true ? $source : null;
    }

    /**
     * @return array<string,string>
     */
    private function scopes(): array
    {
        return [
            'family'      => I18N::translate('Close family'),
            'ancestors'   => I18N::translate('Ancestors'),
            'descendants' => I18N::translate('Descendants and their spouses'),
        ];
    }

    /**
     * @return Collection<Individual>
     */
    private function individuals(Individual $individual, string $scope): Collection
    {
        if ($scope === 'family') {
            return $this->chart_service->closeFamily($individual)->values()->slice(0, self::MAX_INDIVIDUALS);
        }

        $found = [$individual->xref() => $individual];
        $queue = [$individual];

        while ($queue !== []) {
            $next     = array_shift($queue);
            $families = $scope === 'ancestors' ? $next->childFamilies() : $next->spouseFamilies();

            foreach ($families as $family) {
                foreach ($family->spouses() as $spouse) {
                    if (!isset($found[$spouse->xref()])) {
                        $found[$spouse->xref()] = $spouse;

                        if ($scope === 'ancestors') {
                            $queue[] = $spouse;
                        }
                    }
                }

                if ($scope === 'descendants') {
                    foreach ($family->children() as $child) {
                        if (!isset($found[$child->xref()])) {
                            $found[$child->xref()] = $child;
                            $queue[]               = $child;
                        }
                    }
                }
            }

            if (count($found) >= self::MAX_INDIVIDUALS) {
                break;
            }
        }

        return (new Collection($found))->filter(GedcomRecord::accessFilter())->values()->slice(0, self::MAX_INDIVIDUALS);
    }

    /**
     * The families where both spouses are in the list.
     *
     * @param Collection<Individual> $individuals
     *
     * @return Collection<Family>
     */
    private function families(Collection $individuals): Collection
    {
        $xrefs    = $individuals->map(static fn (Individual $individual): string => $individual->xref());
        $families = [];

        foreach ($individuals as $individual) {
            foreach ($individual->spouseFamilies() as $family) {
                if ($family->spouses()->filter(static fn (Individual $spouse): bool => !$xrefs->contains($spouse->xref()))->isEmpty()) {
                    $families[$family->xref()] = $family;
                }
            }
        }

        return new Collection($families);
    }
}
