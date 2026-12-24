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

namespace Fisharebest\Webtrees\Module;

use Fisharebest\Collection\Collection;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Enums\AccessLevel;
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\Http\Exceptions\HttpForbiddenException;
use Fisharebest\Webtrees\Http\RequestHandlers\ModuleAction;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\PlaceLocation;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\ModuleService;
use Fisharebest\Webtrees\Services\PlaceCleanupService;
use Fisharebest\Webtrees\Services\ResearchService;
use Fisharebest\Webtrees\Services\TimeoutService;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use function array_column;
use function array_filter;
use function array_map;
use function array_merge;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function max;
use function md5;
use function min;
use function preg_match;
use function redirect;
use function response;
use function round;
use function route;
use function strtr;
use function usort;

use const PHP_INT_MAX;

/**
 * A work list for editors: implausible data, possible duplicates and missing data.
 */
class ResearchModule extends AbstractModule implements ModuleListInterface
{
    use ModuleListTrait;

    private const int PAGE_SIZE = 50;

    // Update records in small steps, to avoid timeouts.
    private const float TIME_LIMIT = 10.0;

    protected AccessLevel $access_level = AccessLevel::Member;

    public function __construct(
        private readonly ModuleService $module_service,
        private readonly PlaceCleanupService $place_cleanup_service,
        private readonly ResearchService $research_service,
        private readonly TimeoutService $timeout_service,
    ) {
    }

    public function title(): string
    {
        /* I18N: Name of a module/list */
        return I18N::translate('Research overview');
    }

    public function description(): string
    {
        /* I18N: Description of the “Research overview” module */
        return I18N::translate('A work list for editors, with implausible data, possible duplicates and missing data.');
    }

    public function listMenuClass(): string
    {
        return 'menu-list-note';
    }

    public function listIsEmpty(Tree $tree): bool
    {
        return !Auth::isEditor($tree);
    }

    public function getListAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree    = $this->checkAccess($request);
        $checks  = $this->research_service->checks();
        $check   = Validator::queryParams($request)->isInArrayKeys(array_merge(...array_values($checks)))->string('check', 'death-before-birth');
        $done    = Validator::queryParams($request)->boolean('done', false);
        $offset  = max(0, Validator::queryParams($request)->integer('offset', 0));
        $settled = $this->settled();

        // Keep the issues that match the filter.
        $issues = [];

        foreach ($this->research_service->issues($tree) as $name => $list) {
            $issues[$name] = (new Collection($list))
                ->filter(fn (array $issue): bool => $done === in_array($this->settingName($tree, $name, $issue['xrefs']), $settled, true));
        }

        $my_xref   = $tree->getUserPreference(Auth::user(), UserInterface::PREF_TREE_ACCOUNT_XREF);
        $distances = $my_xref === '' ? [] : $this->research_service->distances($tree, $my_xref);
        $distance  = static fn (array $issue): int => min(array_map(static fn (string $xref): int => $distances[$xref] ?? PHP_INT_MAX, $issue['xrefs']));

        $rows = $issues[$check]
            ->sort(static fn (array $x, array $y): int => $distance($x) <=> $distance($y))
            ->values()
            ->slice($offset, self::PAGE_SIZE)
            ->map(static fn (array $issue): array => $issue + [
                'records' => array_map(static fn (string $xref): GedcomRecord|null => Registry::gedcomRecordFactory()->make($xref, $tree), $issue['xrefs']),
            ])
            ->filter(static fn (array $issue): bool => (new Collection($issue['records']))->filter(static fn (GedcomRecord|null $record): bool => $record?->canShow() !== true)->isEmpty());

        return $this->viewResponse('modules/research/page', [
            'check'     => $check,
            'checks'    => $checks,
            'counts'    => array_map(static fn (Collection $list): int => $list->count(), $issues),
            'done'      => $done,
            'module'    => $this,
            'offset'    => $offset,
            'page_size' => self::PAGE_SIZE,
            'rows'      => $rows,
            'title'     => $this->title(),
            'tree'      => $tree,
        ]);
    }

    /**
     * Hide an issue that was checked, or show it again.
     */
    public function postListAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree  = $this->checkAccess($request);
        $check = Validator::parsedBody($request)->isInArrayKeys(['places' => ''] + array_merge(...array_values($this->research_service->checks())))->string('check');
        $xrefs = explode('|', Validator::parsedBody($request)->string('xrefs'));
        $done  = Validator::parsedBody($request)->boolean('done');
        $url   = Validator::parsedBody($request)->isLocalUrl()->string('url');
        $name  = $this->settingName($tree, $check, $xrefs);

        if ($done) {
            $this->setPreference($name, implode('|', [$tree->id(), $check, ...$xrefs]));
        } else {
            DB::query(table: 'module_setting')
                ->whereEqual('module_name', $this->name())
                ->whereEqual('setting_name', $name)
                ->delete();
        }

        return redirect($url);
    }

    /**
     * Places with different spellings.
     */
    public function getPlacesAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree    = $this->checkAccess($request, true);
        $offset  = max(0, Validator::queryParams($request)->integer('offset', 0));
        $done    = Validator::queryParams($request)->boolean('done', false);
        $settled = $this->settled();
        $groups  = (new Collection($this->place_cleanup_service->similarPlaces($tree)))
            ->filter(fn (array $group): bool => $done === in_array($this->settingName($tree, 'places', array_column($group, 'name')), $settled, true));

        return $this->viewResponse('modules/research/places', [
            'checks'    => $this->research_service->checks(),
            'count'     => $groups->count(),
            'done'      => $done,
            'groups'    => $groups->slice($offset, self::PAGE_SIZE),
            'module'    => $this,
            'offset'    => $offset,
            'page_size' => self::PAGE_SIZE,
            'title'     => I18N::translate('Different spellings of places'),
            'tree'      => $tree,
        ]);
    }

    /**
     * Preview the new names of places, and then update them.
     */
    public function postPlacesAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree      = $this->checkAccess($request, true);
        $names     = Validator::parsedBody($request)->list('names');
        $confirmed = Validator::parsedBody($request)->boolean('confirmed', false);
        $new_name  = (new PlaceLocation(strtr(Validator::parsedBody($request)->string('new_name'), "\r\n", '  ')))->fullName();
        $names     = array_values(array_filter($names, static fn (string $name): bool => $name !== $new_name && $name !== ''));
        $url       = $this->actionUrl('Places', $tree);

        if ($names === [] || $new_name === '') {
            FlashMessages::addMessage(I18N::translate('Select at least one place, and enter its new name.'), 'warning');

            return redirect($url);
        }

        $xrefs = [];

        foreach ($names as $name) {
            $xrefs[$name] = $this->place_cleanup_service->affectedRecords($tree, $name);
        }

        if (!$confirmed) {
            return $this->viewResponse('modules/research/places-preview', [
                'module'   => $this,
                'new_name' => $new_name,
                'records'  => array_map(static fn (array $list): Collection => (new Collection($list))
                    ->map(static fn (string $xref): GedcomRecord|null => Registry::gedcomRecordFactory()->make($xref, $tree))
                    ->filter(static fn (GedcomRecord|null $record): bool => $record?->canShow() === true), $xrefs),
                'title'    => I18N::translate('Different spellings of places'),
                'tree'     => $tree,
                'url'      => $url,
            ]);
        }

        $updated = 0;

        foreach ($xrefs as $name => $list) {
            foreach ($list as $xref) {
                if ($this->timeout_service->isTimeLimitUp(self::TIME_LIMIT)) {
                    FlashMessages::addMessage(I18N::translate('There are more records to update. Please repeat this step.'), 'warning');
                    break 2;
                }

                $record = Registry::gedcomRecordFactory()->make($xref, $tree);

                if ($record?->canEdit() === true) {
                    $this->place_cleanup_service->renameInRecord($record, $name, $new_name);
                    $updated++;
                }
            }
        }

        FlashMessages::addMessage(I18N::plural('%s record has been updated.', '%s records have been updated.', $updated, I18N::number($updated)), 'success');

        return redirect($url);
    }

    /**
     * Places without coordinates.  These are shared by all trees, so only administrators can edit them.
     */
    public function getCoordinatesAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree   = $this->checkAccess($request, true);
        $offset = max(0, Validator::queryParams($request)->integer('offset', 0));
        $places = $this->place_cleanup_service->placesWithoutCoordinates($tree);

        return $this->viewResponse('modules/research/coordinates', [
            'checks'     => $this->research_service->checks(),
            'count'      => count($places),
            'module'     => $this,
            'offset'     => $offset,
            'page_size'  => self::PAGE_SIZE,
            'places'     => array_slice($places, $offset, self::PAGE_SIZE),
            'search'     => Validator::queryParams($request)->boolean('search', false),
            'searchable' => $this->module_service->findByInterface(ModuleMapGeoLocationInterface::class)->isNotEmpty(),
            'title'      => I18N::translate('Places without coordinates'),
            'tree'       => $tree,
        ]);
    }

    /**
     * Enable the search with OpenStreetMap, without a detour to the control panel.
     */
    public function postEnableSearchAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree   = $this->checkAccess($request, true);
        $module = $this->module_service->findByInterface(MapGeoLocationNominatim::class, true)->first();

        if ($module instanceof MapGeoLocationNominatim) {
            DB::query(table: 'module')->whereEqual('module_name', $module->name())->update(['status' => 'enabled']);
            FlashMessages::addMessage(I18N::translate('The module "%s" has been enabled.', $module->title()), 'success');
        }

        return redirect($this->actionUrl('CoordinatesAdmin', $tree));
    }

    /**
     * Search for a place, using an external service.
     */
    public function getLocateAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $name   = Validator::queryParams($request)->string('name');
        $places = [];

        foreach ($this->module_service->findByInterface(ModuleMapGeoLocationInterface::class) as $module) {
            foreach ($this->place_cleanup_service->searchTerms($name) as $term) {
                if ($places === []) {
                    $places = $module->searchPlaceNames($term);
                }
            }
        }

        // The service prefers an exact name, e.g. it finds the village “Italy” in Texas before the country.
        usort($places, static fn (object $x, object $y): int => ($y->importance ?? 0) <=> ($x->importance ?? 0));

        return response(array_map(static fn (object $place): array => [
            'value' => round((float) $place->lat, 5) . ' ' . round((float) $place->lon, 5),
            'text'  => $place->display_name,
        ], array_slice($places, 0, 10)));
    }

    public function postCoordinatesAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree   = $this->checkAccess($request, true);
        $offset = Validator::parsedBody($request)->integer('offset');
        $names  = Validator::parsedBody($request)->list('names');
        $points = Validator::parsedBody($request)->list('points');
        $count  = 0;

        foreach ($names as $n => $name) {
            if (preg_match('/^(-?\d+(?:\.\d+)?) (-?\d+(?:\.\d+)?)$/', $points[$n] ?? '', $match) === 1) {
                $count++;

                DB::query(table: 'place_location')
                    ->whereEqual('id', (new PlaceLocation($name))->id())
                    ->update(['latitude' => (float) $match[1], 'longitude' => (float) $match[2]]);
            }
        }

        FlashMessages::addMessage(I18N::plural('The coordinates of %s place have been saved.', 'The coordinates of %s places have been saved.', $count, I18N::number($count)), 'success');

        // The places with coordinates are no longer in the list.  Continue after the ones that we skipped.
        return redirect($this->actionUrl('CoordinatesAdmin', $tree, [
            'offset' => $offset + count($names) - $count,
            'search' => Validator::parsedBody($request)->boolean('search', false),
        ]));
    }

    /**
     * @param array<string,bool|int|string> $parameters
     */
    public function actionUrl(string $action, Tree $tree, array $parameters = []): string
    {
        return route(ModuleAction::class, ['module' => $this->name(), 'action' => $action, 'tree' => $tree->name()] + $parameters);
    }

    private function checkAccess(ServerRequestInterface $request, bool $manager = false): Tree
    {
        $tree = Validator::attributes($request)->tree();
        $user = Validator::attributes($request)->user();

        Auth::checkComponentAccess($this, ModuleListInterface::class, $tree, $user);

        if (!Auth::isEditor($tree, $user) || $manager && !Auth::isManager($tree, $user)) {
            throw new HttpForbiddenException();
        }

        return $tree;
    }

    /**
     * There is one setting for each issue.  Names of settings are limited to 32 characters.
     *
     * @param array<string> $xrefs
     */
    private function settingName(Tree $tree, string $check, array $xrefs): string
    {
        return md5(implode('|', [$tree->id(), $check, ...$xrefs]));
    }

    /**
     * @return array<string>
     */
    private function settled(): array
    {
        return DB::query()
            ->from('module_setting')
            ->whereEqual('module_name', $this->name())
            ->pluck('setting_name');
    }
}
