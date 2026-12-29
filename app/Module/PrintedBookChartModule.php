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
use Fisharebest\Webtrees\Comparators\GedcomRecordComparator;
use Fisharebest\Webtrees\Enums\AccessLevel;
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\Http\Middleware\AuthNotRobot;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\ChartService;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use function array_filter;
use function array_slice;
use function count;
use function e;
use function preg_replace_callback;
use function redirect;
use function response;
use function route;
use function view;

/**
 * The life stories, pictures and a chart of one branch of the family, as a book. The browser prints it, or saves it as a PDF file.
 */
class PrintedBookChartModule extends AbstractModule implements ModuleChartInterface
{
    use ModuleChartTrait;

    protected const string ROUTE_URL = '/tree/{tree}/book-{scope}-{generations}/{xref}';

    private const int DEFAULT_GENERATIONS = 4;
    private const int MINIMUM_GENERATIONS = 2;
    private const int MAXIMUM_GENERATIONS = ChartService::MAXIMUM_GENERATIONS;

    // shortcut: a longer book is cut off (with a message), create it in the background if anybody needs one.
    private const int MAXIMUM_INDIVIDUALS = 5000;

    // The page creates many life stories, so do not offer it to visitors.
    protected AccessLevel $access_level = AccessLevel::Member;

    public function __construct(
        private readonly ChartService $chart_service,
        private readonly FanChartModule $fan_chart_module,
        private readonly LifeStoryModule $life_story_module,
    ) {
    }

    public function boot(): void
    {
        Registry::routeFactory()->routeMap()->add(static::ROUTE_URL, static::class, [AuthNotRobot::class]);
    }

    public function title(): string
    {
        /* I18N: Name of a module/chart */
        return I18N::translate('Family book to print');
    }

    public function description(): string
    {
        /* I18N: Description of the “Family book to print” module */
        return I18N::translate('Life stories, pictures and a chart of one branch of the family, to print or to save as a PDF file.');
    }

    public function chartMenuClass(): string
    {
        return 'menu-chart-familybook';
    }

    /**
     * @param array<bool|int|string|array<string>|null> $parameters
     */
    public function chartUrl(Individual $individual, array $parameters = []): string
    {
        return route(static::class, [
            'xref' => $individual->xref(),
            'tree' => $individual->tree()->name(),
        ] + $parameters + [
            'scope'       => 'descendants',
            'generations' => self::DEFAULT_GENERATIONS,
        ]);
    }

    public function get(ServerRequestInterface $request): ResponseInterface
    {
        $tree        = Validator::attributes($request)->tree();
        $user        = Validator::attributes($request)->user();
        $xref        = Validator::attributes($request)->isXref()->string('xref');
        $scope       = Validator::attributes($request)->isInArrayKeys($this->scopes())->string('scope');
        $generations = Validator::attributes($request)->isBetween(self::MINIMUM_GENERATIONS, self::MAXIMUM_GENERATIONS)->integer('generations');

        Auth::checkComponentAccess($this, ModuleChartInterface::class, $tree, $user);

        $individual = Registry::individualFactory()->make($xref, $tree);
        $individual = Auth::checkIndividualAccess($individual, false, true);
        $title      = $scope === 'ancestors' ?
            I18N::translate('Ancestors of %s', $individual->fullName()) :
            I18N::translate('Descendants of %s', $individual->fullName());

        if (Validator::queryParams($request)->boolean('ajax', false)) {
            return response($this->book($individual, $scope, $generations, $title));
        }

        return $this->viewResponse('modules/printed-book/page', [
            'ajax_url'            => $this->chartUrl($individual, ['ajax' => true, 'scope' => $scope, 'generations' => $generations]),
            'generations'         => $generations,
            'individual'          => $individual,
            'maximum_generations' => self::MAXIMUM_GENERATIONS,
            'minimum_generations' => self::MINIMUM_GENERATIONS,
            'scope'               => $scope,
            'scopes'              => $this->scopes(),
            'title'               => $this->title(),
            'tree'                => $tree,
        ]);
    }

    public function post(ServerRequestInterface $request, Tree $tree): ResponseInterface
    {
        return redirect(route(static::class, [
            'tree'        => $tree->name(),
            'xref'        => Validator::parsedBody($request)->isXref()->string('xref'),
            'scope'       => Validator::parsedBody($request)->isInArrayKeys($this->scopes())->string('scope'),
            'generations' => Validator::parsedBody($request)->isBetween(self::MINIMUM_GENERATIONS, self::MAXIMUM_GENERATIONS)->integer('generations'),
        ]));
    }

    /**
     * @return array<string,string>
     */
    private function scopes(): array
    {
        return [
            'descendants' => I18N::translate('Descendants and their spouses'),
            'ancestors'   => I18N::translate('Ancestors'),
        ];
    }

    private function book(Individual $individual, string $scope, int $generations, string $title): string
    {
        $chapters = $scope === 'ancestors' ? $this->ancestors($individual, $generations) : $this->descendants($individual, $generations);
        $numbers  = [];
        $people   = [];
        $limited  = false;

        foreach ($chapters as $generation => $individuals) {
            $free                  = self::MAXIMUM_INDIVIDUALS - count($people);
            $limited               = $limited || count($individuals) > $free;
            $chapters[$generation] = array_slice($individuals, 0, $free);

            foreach ($chapters[$generation] as $person) {
                $people[]                        = $person;
                $numbers[$person->xref()]        = count($people);
                $numbers[e($person->url())]      = count($people);
            }
        }

        $stories = [];

        foreach ($people as $person) {
            $stories[$person->xref()] = $this->linkToChapters($this->life_story_module->story($person), $numbers);
        }

        $fan = '';

        if ($individual->childFamilies()->isNotEmpty()) {
            $fan = (string) $this->fan_chart_module->chart($individual, FanChartModule::DEFAULT_STYLE, FanChartModule::DEFAULT_COLORS, FanChartModule::DEFAULT_GENERATIONS)->getBody();
            $fan = (string) preg_replace_callback(
                '/data-wt-chart-xref="([^"]*)" href="[^"]*"/',
                static fn (array $match): string => isset($numbers[$match[1]]) ? 'href="#book-' . $numbers[$match[1]] . '"' : '',
                $fan
            );
        }

        return view('modules/printed-book/book', [
            'chapters'   => array_filter($chapters),
            'fan'        => $fan,
            'individual' => $individual,
            'limited'    => $limited,
            'names'      => (new Collection($people))->sort(GedcomRecordComparator::byName(...)),
            'numbers'    => $numbers,
            'stories'    => $stories,
            'title'      => $title,
        ]);
    }

    /**
     * Links do not work on paper, so add the number of the individual in this book.
     *
     * @param array<string,int> $numbers
     */
    private function linkToChapters(string $html, array $numbers): string
    {
        return (string) preg_replace_callback(
            '/<a href="([^"]+)">(.*?)<\/a>/s',
            static fn (array $match): string => isset($numbers[$match[1]]) ?
                '<a href="#book-' . $numbers[$match[1]] . '">' . $match[2] . '</a>&nbsp;<small>(' . I18N::number($numbers[$match[1]]) . ')</small>' :
                $match[0],
            $html
        );
    }

    /**
     * @return array<int,list<Individual>>
     */
    private function ancestors(Individual $individual, int $generations): array
    {
        $chapters = [];
        $found    = [];

        foreach ($this->chart_service->sosaStradonitzAncestors($individual, $generations) as $sosa => $ancestor) {
            if (!isset($found[$ancestor->xref()]) && $ancestor->canShow()) {
                $found[$ancestor->xref()]                      = true;
                $chapters[ChartService::sosaGeneration($sosa)][] = $ancestor;
            }
        }

        return $chapters;
    }

    /**
     * The spouses are in the same generation as the descendants.
     *
     * @return array<int,list<Individual>>
     */
    private function descendants(Individual $individual, int $generations): array
    {
        $chapters = [];
        $found    = [$individual->xref() => true];
        $parents  = [$individual];

        for ($generation = 1; $generation <= $generations && $parents !== []; $generation++) {
            $children = [];
            $people   = [];

            foreach ($parents as $parent) {
                $people[] = $parent;

                foreach ($parent->spouseFamilies() as $family) {
                    $spouse = $family->spouse($parent);

                    if ($spouse instanceof Individual && !isset($found[$spouse->xref()])) {
                        $found[$spouse->xref()] = true;
                        $people[]               = $spouse;
                    }

                    foreach ($family->children() as $child) {
                        if (!isset($found[$child->xref()])) {
                            $found[$child->xref()] = true;
                            $children[]            = $child;
                        }
                    }
                }
            }

            $chapters[$generation] = (new Collection($people))->filter(GedcomRecord::accessFilter())->values()->array();
            $parents               = $children;
        }

        return $chapters;
    }
}
