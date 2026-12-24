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
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\Http\Exceptions\HttpForbiddenException;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\ResearchService;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use function array_map;
use function array_merge;
use function array_values;
use function explode;
use function implode;
use function in_array;
use function max;
use function md5;
use function min;
use function redirect;

use const PHP_INT_MAX;

/**
 * A work list for editors: implausible data, possible duplicates and missing data.
 */
class ResearchModule extends AbstractModule implements ModuleListInterface
{
    use ModuleListTrait;

    private const int PAGE_SIZE = 50;

    protected AccessLevel $access_level = AccessLevel::Member;

    public function __construct(
        private readonly ResearchService $research_service,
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
        $check = Validator::parsedBody($request)->isInArrayKeys(array_merge(...array_values($this->research_service->checks())))->string('check');
        $xrefs = explode(',', Validator::parsedBody($request)->string('xrefs'));
        $done  = Validator::parsedBody($request)->boolean('done');
        $url   = Validator::parsedBody($request)->isLocalUrl()->string('url');
        $name  = $this->settingName($tree, $check, $xrefs);

        if ($done) {
            $this->setPreference($name, implode(' ', [$tree->id(), $check, ...$xrefs]));
        } else {
            DB::query(table: 'module_setting')
                ->whereEqual('module_name', $this->name())
                ->whereEqual('setting_name', $name)
                ->delete();
        }

        return redirect($url);
    }

    private function checkAccess(ServerRequestInterface $request): Tree
    {
        $tree = Validator::attributes($request)->tree();
        $user = Validator::attributes($request)->user();

        Auth::checkComponentAccess($this, ModuleListInterface::class, $tree, $user);

        if (!Auth::isEditor($tree, $user)) {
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
        return md5(implode(' ', [$tree->id(), $check, ...$xrefs]));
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
