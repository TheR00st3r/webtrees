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

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Date\GregorianDate;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\Http\Middleware\AuthNotRobot;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Menu;
use Fisharebest\Webtrees\PlaceLocation;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\ChartService;
use Fisharebest\Webtrees\Services\LeafletJsService;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use function array_key_exists;
use function array_unique;
use function count;
use function in_array;
use function redirect;
use function route;
use function strip_tags;
use function usort;

/**
 * Show where the members of a family lived, and how they moved over the years.
 */
class MigrationMapModule extends AbstractModule implements ModuleChartInterface
{
    use ModuleChartTrait;

    protected const string ROUTE_URL = '/tree/{tree}/migration-map-{direction}-{generations}/{xref}';

    private const string ANCESTORS   = 'ancestors';
    private const string DESCENDANTS = 'descendants';

    // Defaults
    private const array DEFAULT_PARAMETERS = [
        'direction'   => self::ANCESTORS,
        'generations' => 5,
    ];

    // Limits
    private const int MINIMUM_GENERATIONS = 1;
    private const int MAXIMUM_GENERATIONS = ChartService::MAXIMUM_GENERATIONS;

    // These events happen after the death, or are not connected with a place of residence.
    private const array EXCLUDE_FACTS = ['INDI:PROB', 'INDI:WILL', 'INDI:BAPL', 'INDI:ENDL', 'INDI:SLGC', 'FAM:SLGS'];

    public function __construct(
        private readonly ChartService $chart_service,
        private readonly LeafletJsService $leaflet_js_service,
    ) {
    }

    /**
     * Initialization.
     */
    public function boot(): void
    {
        Registry::routeFactory()->routeMap()->add(static::ROUTE_URL, static::class, [AuthNotRobot::class]);
    }

    public function title(): string
    {
        /* I18N: Name of a module/chart */
        return I18N::translate('Migration map');
    }

    public function description(): string
    {
        /* I18N: Description of the “Migration map” module */
        return I18N::translate('Show how a family moved over the years on a map.');
    }

    /**
     * CSS class for the URL.
     */
    public function chartMenuClass(): string
    {
        return 'menu-chart-pedigreemap';
    }

    /**
     * Return a menu item for this chart - for use in individual boxes.
     */
    public function chartBoxMenu(Individual $individual): Menu|null
    {
        return $this->chartMenu($individual);
    }

    /**
     * The title for a specific instance of this chart.
     */
    public function chartTitle(Individual $individual): string
    {
        /* I18N: %s is an individual’s name */
        return I18N::translate('Migration map of %s', $individual->fullName());
    }

    /**
     * The URL for a page showing chart options.
     *
     * @param array<bool|int|string|array<string>|null> $parameters
     */
    public function chartUrl(Individual $individual, array $parameters = []): string
    {
        return route(static::class, [
                'tree' => $individual->tree()->name(),
                'xref' => $individual->xref(),
            ] + $parameters + self::DEFAULT_PARAMETERS);
    }

    public function get(ServerRequestInterface $request): ResponseInterface
    {
        $tree        = Validator::attributes($request)->tree();
        $user        = Validator::attributes($request)->user();
        $direction   = Validator::attributes($request)->isInArrayKeys($this->directions())->string('direction');
        $generations = Validator::attributes($request)->isBetween(self::MINIMUM_GENERATIONS, self::MAXIMUM_GENERATIONS)->integer('generations');
        $xref        = Validator::attributes($request)->isXref()->string('xref');

        Auth::checkComponentAccess($this, ModuleChartInterface::class, $tree, $user);

        $individual = Registry::individualFactory()->make($xref, $tree);
        $individual = Auth::checkIndividualAccess($individual, false, true);

        [$paths, $missing] = $this->paths($individual, $direction, $generations);

        return $this->viewResponse('modules/migration-map/page', [
            'direction'      => $direction,
            'directions'     => $this->directions(),
            'generations'    => $generations,
            'individual'     => $individual,
            'leaflet_config' => $this->leaflet_js_service->config(),
            'maximum'        => self::MAXIMUM_GENERATIONS,
            'minimum'        => self::MINIMUM_GENERATIONS,
            'missing'        => $missing,
            'module'         => $this->name(),
            'moves'          => $this->moves($paths),
            'paths'          => $paths,
            'title'          => $this->chartTitle($individual),
            'tree'           => $tree,
        ]);
    }

    public function post(ServerRequestInterface $request, Tree $tree): ResponseInterface
    {
        return redirect(route(static::class, [
            'tree'        => $tree->name(),
            'xref'        => Validator::parsedBody($request)->isXref()->string('xref'),
            'direction'   => Validator::parsedBody($request)->isInArrayKeys($this->directions())->string('direction'),
            'generations' => Validator::parsedBody($request)->isBetween(self::MINIMUM_GENERATIONS, self::MAXIMUM_GENERATIONS)->integer('generations'),
        ]));
    }

    /**
     * @return array<string,string>
     */
    private function directions(): array
    {
        return [
            self::ANCESTORS   => I18N::translate('Ancestors'),
            self::DESCENDANTS => I18N::translate('Descendants'),
        ];
    }

    /**
     * Where did each member of the family live, in chronological order?
     *
     * @return array{0:list<array{name:string,url:string,generation:int,dead:bool,points:non-empty-list<array{year:int,lat:float,lng:float,place:string}>}>,1:int}
     */
    protected function paths(Individual $individual, string $direction, int $generations): array
    {
        $paths     = [];
        $missing   = [];
        $locations = [];

        foreach ($this->family($individual, $direction, $generations) as [$member, $generation]) {
            $points = [];

            foreach ($this->events($member) as $fact) {
                $place     = $fact->place()->gedcomName();
                $latitude  = $fact->latitude();
                $longitude = $fact->longitude();

                // Use the co-ordinates from the location if the fact does not have any.
                if ($latitude === null || $longitude === null) {
                    if (!array_key_exists($place, $locations)) {
                        $location          = new PlaceLocation($place);
                        $locations[$place] = [$location->latitude(), $location->longitude()];
                    }

                    [$latitude, $longitude] = $locations[$place];
                }

                if ($latitude === null || $longitude === null) {
                    $missing[] = $place;
                } else {
                    $points[] = [
                        'year'  => (new GregorianDate($fact->date()->minimumJulianDay()))->year(),
                        'lat'   => $latitude,
                        'lng'   => $longitude,
                        'place' => strip_tags($fact->place()->shortName()),
                    ];
                }
            }

            if ($points !== []) {
                $paths[] = [
                    'name'       => strip_tags($member->fullName()),
                    'url'        => $member->url(),
                    'generation' => $generation,
                    'dead'       => $member->isDead(),
                    'points'     => $points,
                ];
            }
        }

        return [$paths, count(array_unique($missing))];
    }

    /**
     * @return array<string,array{0:Individual,1:int}>
     */
    private function family(Individual $individual, string $direction, int $generations): array
    {
        $family = [];

        if ($direction === self::ANCESTORS) {
            foreach ($this->chart_service->sosaStradonitzAncestors($individual, $generations) as $sosa => $ancestor) {
                $family[$ancestor->xref()] ??= [$ancestor, ChartService::sosaGeneration($sosa) - 1];
            }
        } else {
            $next = [$individual];

            for ($generation = 0; $generation < $generations; $generation++) {
                $children = [];

                foreach ($next as $member) {
                    if (!array_key_exists($member->xref(), $family)) {
                        $family[$member->xref()] = [$member, $generation];

                        foreach ($member->spouseFamilies() as $spouse_family) {
                            $children = [...$children, ...$spouse_family->children()->array()];
                        }
                    }
                }

                $next = $children;
            }
        }

        return $family;
    }

    /**
     * The births of the children tell us where the parents lived.
     *
     * @return array<Fact>
     */
    private function events(Individual $individual): array
    {
        $facts = $individual->facts();

        foreach ($individual->spouseFamilies() as $family) {
            $facts = $facts->concat($family->facts());

            foreach ($family->children() as $child) {
                $facts = $facts->concat($child->facts(Gedcom::BIRTH_EVENTS));
            }
        }

        $facts = $facts
            ->filter(static fn (Fact $fact): bool => $fact->canShow() && $fact->place()->gedcomName() !== '' && $fact->date()->isOK())
            ->filter(static fn (Fact $fact): bool => !in_array($fact->tag(), self::EXCLUDE_FACTS, true))
            ->array();

        usort($facts, static fn (Fact $x, Fact $y): int => $x->date()->minimumJulianDay() <=> $y->date()->minimumJulianDay());

        return $facts;
    }

    /**
     * The moves of the whole family, in chronological order.
     *
     * @param list<array{name:string,url:string,generation:int,dead:bool,points:non-empty-list<array{year:int,lat:float,lng:float,place:string}>}> $paths
     *
     * @return list<array{year:int,name:string,generation:int,from:string,to:string}>
     */
    private function moves(array $paths): array
    {
        $moves = [];

        foreach ($paths as $path) {
            foreach ($path['points'] as $n => $point) {
                $previous = $path['points'][$n - 1] ?? $point;

                if ($previous['place'] !== $point['place']) {
                    $moves[] = [
                        'year'       => $point['year'],
                        'name'       => $path['name'],
                        'generation' => $path['generation'],
                        'from'       => $previous['place'],
                        'to'         => $point['place'],
                    ];
                }
            }
        }

        usort($moves, static fn (array $x, array $y): int => $x['year'] <=> $y['year']);

        return $moves;
    }
}
