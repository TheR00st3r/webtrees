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
use Fisharebest\Webtrees\Enums\Sex;
use Fisharebest\Webtrees\Http\Middleware\AuthNotRobot;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Menu;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\ChartService;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use function abs;
use function array_column;
use function array_count_values;
use function array_diff;
use function array_fill_keys;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_reverse;
use function array_slice;
use function array_sum;
use function array_unique;
use function arsort;
use function ceil;
use function cos;
use function count;
use function deg2rad;
use function explode;
use function html_entity_decode;
use function implode;
use function in_array;
use function intval;
use function max;
use function mb_strwidth;
use function min;
use function redirect;
use function response;
use function round;
use function route;
use function sin;
use function sprintf;
use function sqrt;
use function strip_tags;
use function strval;
use function view;

use const ENT_QUOTES;
use const M_PI;

class FanChartModule extends AbstractModule implements ModuleChartInterface
{
    use ModuleChartTrait;

    protected const string ROUTE_URL = '/tree/{tree}/fan-chart-{style}-{generations}-{colors}/{xref}';

    // Chart styles
    private const int STYLE_HALF_CIRCLE          = 2;
    private const int STYLE_THREE_QUARTER_CIRCLE = 3;
    private const int STYLE_FULL_CIRCLE          = 4;

    // What do the colors mean?
    private const string COLORS_SEX     = 'sex';
    private const string COLORS_PLACE   = 'place';
    private const string COLORS_MISSING = 'missing';

    // Defaults
    public const    int DEFAULT_STYLE       = self::STYLE_THREE_QUARTER_CIRCLE;
    public const    int DEFAULT_GENERATIONS = 4;
    public const string DEFAULT_COLORS      = self::COLORS_SEX;
    protected const array DEFAULT_PARAMETERS      = [
        'style'       => self::DEFAULT_STYLE,
        'generations' => self::DEFAULT_GENERATIONS,
        'colors'      => self::DEFAULT_COLORS,
    ];

    // Limits
    private const int MINIMUM_GENERATIONS = 2;
    private const int MAXIMUM_GENERATIONS = ChartService::MAXIMUM_GENERATIONS;

    // There is not enough space for all possible ancestors in larger charts, so we only draw the known ones.
    private const int MAXIMUM_GENERATIONS_WITH_GAPS = 9;

    // Chart layout parameters. The browser scales the chart, so these are not pixels on the screen.
    private const int   RING_ALONG  = 64;
    private const int   RING_ACROSS = 130;
    private const float TEXT_SIZE   = 12.0;
    private const float LINE_HEIGHT = 1.2;
    // The average width of a character. This is a generous estimate, as we do not know the font.
    private const float CHARACTER_WIDTH = 0.6;

    // Colors which are easy to tell apart, and which are readable with black text.
    private const array  PLACE_COLORS = ['#a6cee3', '#fdbf6f', '#b2df8a', '#fb9a99', '#cab2d6', '#ffff99', '#8dd3c7', '#e5c494'];
    private const string NO_COLOR     = '#eeeeee';

    private ChartService $chart_service;

    public function __construct(ChartService $chart_service)
    {
        $this->chart_service = $chart_service;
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
        return I18N::translate('Fan chart');
    }

    public function description(): string
    {
        /* I18N: Description of the “Fan Chart” module */
        return I18N::translate('A fan chart of an individual’s ancestors.');
    }

    /**
     * CSS class for the URL.
     */
    public function chartMenuClass(): string
    {
        return 'menu-chart-fanchart';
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
        /* I18N: https://en.wikipedia.org/wiki/Family_tree#Fan_chart - %s is an individual’s name */
        return I18N::translate('Fan chart of %s', $individual->fullName());
    }

    /**
     * A form to request the chart parameters.
     *
     * @param array<bool|int|string|array<string>|null> $parameters
     */
    public function chartUrl(Individual $individual, array $parameters = []): string
    {
        return route(static::class, [
                'xref' => $individual->xref(),
                'tree' => $individual->tree()->name(),
            ] + $parameters + self::DEFAULT_PARAMETERS);
    }

    public function get(ServerRequestInterface $request): ResponseInterface
    {
        $tree        = Validator::attributes($request)->tree();
        $user        = Validator::attributes($request)->user();
        $xref        = Validator::attributes($request)->isXref()->string('xref');
        $style       = Validator::attributes($request)->isInArrayKeys($this->styles())->integer('style');
        $generations = Validator::attributes($request)->isBetween(self::MINIMUM_GENERATIONS, self::MAXIMUM_GENERATIONS)->integer('generations');
        // This part of the URL used to be the size of the image.
        $colors      = Validator::attributes($request)->string('colors');
        $colors      = array_key_exists($colors, $this->colors()) ? $colors : self::DEFAULT_COLORS;
        $ajax        = Validator::queryParams($request)->boolean('ajax', false);

        Auth::checkComponentAccess($this, ModuleChartInterface::class, $tree, $user);

        $individual  = Registry::individualFactory()->make($xref, $tree);
        $individual  = Auth::checkIndividualAccess($individual, false, true);

        if ($ajax) {
            return $this->chart($individual, $style, $colors, $generations);
        }

        $ajax_url = $this->chartUrl($individual, [
            'ajax'        => true,
            'generations' => $generations,
            'style'       => $style,
            'colors'      => $colors,
        ]);

        return $this->viewResponse('modules/fanchart/page', [
            'ajax_url'            => $ajax_url,
            'colors'              => $colors,
            'color_options'       => $this->colors(),
            'generations'         => $generations,
            'individual'          => $individual,
            'maximum_generations' => self::MAXIMUM_GENERATIONS,
            'minimum_generations' => self::MINIMUM_GENERATIONS,
            'module'              => $this->name(),
            'style'               => $style,
            'styles'              => $this->styles(),
            'title'               => $this->chartTitle($individual),
            'tree'                => $tree,
        ]);
    }

    /**
     * Generate the fan chart as an SVG image, which is sharp at any size.
     */
    public function chart(Individual $individual, int $style, string $colors, int $generations): ResponseInterface
    {
        $ancestors = $this->chart_service->sosaStradonitzAncestors($individual, $generations);

        // Angles are measured clockwise from the right.
        [$chart_start_angle, $chart_angle] = match ($style) {
            self::STYLE_HALF_CIRCLE          => [180, 180],
            self::STYLE_THREE_QUARTER_CIRCLE => [135, 270],
            default                          => [90, 360],
        };

        [$categories, $legend] = $this->categories($ancestors->array(), $colors);

        $cells  = [];
        $radius = 0;

        foreach ($this->rings($ancestors->array(), $generations, $chart_start_angle, $chart_angle) as $generation => $ring) {
            $inner_radius = $radius;

            // Write along the ring if there is enough space for a name. Otherwise, write from the inside to the outside.
            $arc_lengths = array_map(static fn (array $slot): float => deg2rad($slot[1]) * ($inner_radius + self::RING_ALONG / 2), $ring);
            $radius      = $inner_radius + ($generation === 1 || min($arc_lengths) > self::RING_ACROSS ? self::RING_ALONG : self::RING_ACROSS);

            foreach ($ring as $sosa => [$start_angle, $angle]) {
                $ancestor = $ancestors->get($sosa);
                $along    = $arc_lengths[$sosa] > self::RING_ACROSS;

                $cells[] = [
                    'individual' => $ancestor,
                    'path'       => $this->cellPath($inner_radius, $radius, $start_angle, $angle),
                    'color'      => $legend[$categories[$sosa] ?? '']['color'] ?? null,
                    'note'       => $legend[$categories[$sosa] ?? '']['label'] ?? '',
                    'lines'      => $ancestor instanceof Individual ? $this->cellText($ancestor, $generation === 1, $along, $inner_radius, $radius, $start_angle, $angle) : [],
                    'url'        => match (true) {
                        !$ancestor instanceof Individual || !$ancestor->canShow() => null,
                        $generation === 1                                         => $ancestor->url(),
                        default                                                   => $this->chartUrl($ancestor, ['style' => $style, 'colors' => $colors, 'generations' => $generations]),
                    },
                ];
            }
        }

        // The individual in the center is always a full circle.
        $height = match ($style) {
            self::STYLE_HALF_CIRCLE          => $radius + self::RING_ALONG,
            self::STYLE_THREE_QUARTER_CIRCLE => $radius + (int) ceil(max(self::RING_ALONG, $radius * sin(deg2rad(45)))),
            default                          => 2 * $radius,
        };

        return response(view('modules/fanchart/chart', [
            'cells'  => $cells,
            'height' => $height,
            'legend' => array_filter($legend, static fn (array $item): bool => $item['count'] > 0),
            'radius' => $radius,
            'title'  => $this->chartTitle($individual),
        ]));
    }

    /**
     * The start and the size of the angle of each ancestor.
     *
     * @param array<int|string,Individual> $ancestors
     *
     * @return array<int,non-empty-array<int|string,array{0:float,1:float}>> Indexed by generation and sosa number
     */
    private function rings(array $ancestors, int $generations, float $chart_start_angle, float $chart_angle): array
    {
        $rings = [1 => [1 => [0.0, 360.0]]];

        // All ancestors in a generation have the same size, and there are gaps for unknown ancestors.
        if ($generations <= self::MAXIMUM_GENERATIONS_WITH_GAPS) {
            for ($generation = 2; $generation <= $generations; $generation++) {
                $first_sosa = 2 ** ($generation - 1);
                $angle      = $chart_angle / $first_sosa;

                for ($n = 0; $n < $first_sosa; $n++) {
                    $rings[$generation][$first_sosa + $n] = [$chart_start_angle + $n * $angle, $angle];
                }
            }

            return $rings;
        }

        // The number of gaps doubles with every generation. Without them, there is space for everybody. The size of
        // each ancestor depends on the number of lines that end in this branch. The square root leaves some space for
        // the small branches.
        $lines = [];

        foreach (array_reverse(array_keys($ancestors)) as $sosa) {
            $lines[$sosa] ??= 1;
            $child          = ChartService::sosaChild($sosa);
            $lines[$child]  = ($lines[$child] ?? 0) + $lines[$sosa];
        }

        $angles = [1 => [$chart_start_angle, $chart_angle]];

        foreach (array_keys($ancestors) as $sosa) {
            [$start_angle, $angle] = $angles[$sosa];

            $parents = array_filter([ChartService::sosaParent($sosa, false), ChartService::sosaParent($sosa, true)], static fn (int|string $parent): bool => isset($ancestors[$parent]));
            $total   = array_sum(array_map(static fn (int|string $parent): float => sqrt($lines[$parent]), $parents));

            foreach ($parents as $parent) {
                // A ring cannot be drawn as one arc.
                $parent_angle    = min(359.9, $angle * sqrt($lines[$parent]) / $total);
                $angles[$parent] = [$start_angle, $parent_angle];
                $start_angle    += $parent_angle;

                $rings[ChartService::sosaGeneration($parent)][$parent] = $angles[$parent];
            }
        }

        return $rings;
    }

    /**
     * Put each ancestor into a category, which has a color and an entry in the legend.
     *
     * @param array<int|string,Individual> $ancestors
     *
     * @return array{0:array<int|string,string>,1:array<string,array{label:string,color:string,count:int}>}
     */
    private function categories(array $ancestors, string $colors): array
    {
        $visible = array_filter($ancestors, static fn (Individual $individual): bool => $individual->canShow());

        if ($colors === self::COLORS_MISSING) {
            $legend     = [
                'complete'   => ['label' => I18N::translate('Nothing is missing'), 'color' => '#b2df8a'],
                'incomplete' => ['label' => I18N::translate('Some dates or places are missing'), 'color' => '#ffff99'],
                'empty'      => ['label' => I18N::translate('All dates and places are missing'), 'color' => '#fb9a99'],
            ];
            $categories = array_map(static function (Individual $individual): string {
                $known = [$individual->getBirthDate()->isOK(), $individual->getBirthPlace()->gedcomName() !== ''];

                if ($individual->isDead()) {
                    $known[] = $individual->getDeathDate()->isOK();
                    $known[] = $individual->getDeathPlace()->gedcomName() !== '';
                }

                return match (array_sum(array_map(intval(...), $known))) {
                    count($known) => 'complete',
                    0             => 'empty',
                    default       => 'incomplete',
                };
            }, $visible);
        } elseif ($colors === self::COLORS_PLACE) {
            $categories = $this->regions(array_map(static fn (Individual $individual): string => $individual->getBirthPlace()->gedcomName(), $visible));
            $counts     = array_count_values($categories);
            unset($counts['']);
            arsort($counts);

            $legend = [];

            // PHP converts numeric keys to integers.
            foreach (array_map(strval(...), array_keys($counts)) as $n => $region) {
                $legend[$region] = ['label' => $region, 'color' => self::PLACE_COLORS[$n] ?? ''];
            }

            // There are not enough colors for all the regions.
            $others     = array_slice(array_column($legend, 'label'), count(self::PLACE_COLORS));
            $legend     = array_slice($legend, 0, count(self::PLACE_COLORS), true);
            $categories = array_map(static fn (string $category): string => in_array($category, $others, true) ? '*' : $category, $categories);

            $legend['*'] = ['label' => I18N::translate('Other places'), 'color' => '#bdbdbd'];
            $legend['']  = ['label' => I18N::translate('The place of birth is unknown'), 'color' => self::NO_COLOR];
        } else {
            $legend     = [
                Sex::Male->value   => ['label' => '', 'color' => '#b1cff0'],
                Sex::Female->value => ['label' => '', 'color' => '#e9daf1'],
            ];
            $categories = array_map(static fn (Individual $individual): string => $individual->sex()->value, $ancestors);
        }

        $counts = array_count_values($categories) + array_fill_keys(array_keys($legend), 0);

        foreach ($legend as $category => $item) {
            // Everybody knows which color is used for which sex.
            $legend[$category]['count'] = $item['label'] === '' ? 0 : $counts[$category];
        }

        return [$categories, $legend];
    }

    /**
     * The country of each place. If they are all in the same country, then use the state, etc.
     *
     * @param array<int|string,string> $places
     *
     * @return array<int|string,string>
     */
    private function regions(array $places): array
    {
        $parts   = array_map(static fn (string $place): array => array_reverse(explode(', ', $place)), $places);
        $regions = $places;

        foreach ([1, 2, 3, 4] as $level) {
            $regions = array_map(static fn (array $part): string => implode(', ', array_reverse(array_slice($part, 0, $level))), $parts);

            if (count(array_diff(array_unique($regions), [''])) > 1) {
                break;
            }
        }

        return $regions;
    }

    /**
     * The outline of one individual.
     */
    private function cellPath(int $inner_radius, int $outer_radius, float $start_angle, float $angle): string
    {
        if ($angle >= 360) {
            return $this->arc($outer_radius, 0, 180) . $this->arc($outer_radius, 180, 360, 'L') . 'Z';
        }

        return
            $this->arc($outer_radius, $start_angle, $start_angle + $angle) .
            $this->arc($inner_radius, $start_angle + $angle, $start_angle, 'L') . 'Z';
    }

    private function arc(float $radius, float $start_angle, float $end_angle, string $command = 'M'): string
    {
        return sprintf(
            '%s%s A%s %s 0 %d %d %s',
            $command,
            $this->point($radius, $start_angle),
            round($radius, 2),
            round($radius, 2),
            abs($end_angle - $start_angle) > 180 ? 1 : 0,
            $end_angle > $start_angle ? 1 : 0,
            $this->point($radius, $end_angle)
        );
    }

    private function point(float $radius, float $angle): string
    {
        return round($radius * cos(deg2rad($angle)), 2) . ' ' . round($radius * sin(deg2rad($angle)), 2);
    }

    /**
     * The name and dates of one individual. Each line has its own path.
     *
     * @return array<array{text:string,path:string,size:float}>
     */
    private function cellText(Individual $individual, bool $center, bool $along, int $inner_radius, int $outer_radius, float $start_angle, float $angle): array
    {
        $names = array_filter([
            $this->plainText($individual->fullName()),
            $this->plainText($individual->alternateName() ?? ''),
        ], static fn (string $name): bool => $name !== '');
        $dates = $this->plainText($individual->lifespan());

        $middle_radius = ($inner_radius + $outer_radius) / 2;
        $middle_angle  = $start_angle + $angle / 2;

        if ($center) {
            $width  = $outer_radius * 1.6;
            $height = $outer_radius * 1.2;
        } elseif ($along) {
            // The inner lines are shorter than the outer lines.
            $width  = deg2rad($angle) * ($inner_radius + $outer_radius * 0.15) - 8;
            $height = $outer_radius - $inner_radius - 8;
        } else {
            $width  = $outer_radius - $inner_radius - 10;
            $height = 2 * M_PI * $inner_radius * $angle / 360 - 1;
        }

        [$lines, $size] = $this->fitText($names, $dates, $width, $height);

        // The text must not be upside down.
        $vertical = sin(deg2rad($middle_angle));
        $flip     = $along ? $vertical > 0.01 : cos(deg2rad($middle_angle)) < 0;
        $result   = [];

        foreach ($lines as $n => $line) {
            // The distance from the middle of the cell to the baseline of this line.
            $offset = ($n - (count($lines) - 1) / 2) * $size * self::LINE_HEIGHT + $size * 0.35;

            if ($center) {
                $path = sprintf('M%s %s H%s', -$outer_radius, round($offset, 2), $outer_radius);
            } elseif ($along && $flip) {
                $path = $this->arc($middle_radius + $offset, $start_angle + $angle, $start_angle);
            } elseif ($along) {
                $path = $this->arc($middle_radius - $offset, $start_angle, $start_angle + $angle);
            } else {
                // Move the line sideways.
                $side = $flip ? -$offset : $offset;
                $dx   = -$side * sin(deg2rad($middle_angle));
                $dy   = $side * cos(deg2rad($middle_angle));
                $from = $flip ? $outer_radius : $inner_radius;
                $to   = $flip ? $inner_radius : $outer_radius;
                $path = sprintf(
                    'M%s %s L%s %s',
                    round($from * cos(deg2rad($middle_angle)) + $dx, 2),
                    round($from * sin(deg2rad($middle_angle)) + $dy, 2),
                    round($to * cos(deg2rad($middle_angle)) + $dx, 2),
                    round($to * sin(deg2rad($middle_angle)) + $dy, 2)
                );
            }

            $result[] = ['text' => $line, 'path' => $path, 'size' => round($size, 2)];
        }

        return $result;
    }

    private function plainText(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES);
    }

    /**
     * Never cut off a name. Use several lines or a smaller font.
     *
     * @param array<string> $names
     *
     * @return array{0:array<string>,1:float}
     */
    private function fitText(array $names, string $dates, float $width, float $height): array
    {
        $best = [[], 0.0];

        foreach ([1, 2, 3] as $maximum_lines) {
            $lines = [];

            foreach ($names as $name) {
                $lines = [...$lines, ...$this->splitText($name, $maximum_lines)];
            }

            foreach ([[...$lines, $dates], $lines] as $with_dates => $all_lines) {
                $longest = max(1, ...array_map(mb_strwidth(...), $all_lines));
                $size    = min(self::TEXT_SIZE, $width / $longest / self::CHARACTER_WIDTH, $height / count($all_lines) / self::LINE_HEIGHT);

                // In very narrow cells, a readable name is more important than the dates.
                if ($size > $best[1] && ($with_dates === 0 || $best[1] < self::TEXT_SIZE / 2)) {
                    $best = [$all_lines, $size];
                }
            }
        }

        return $best;
    }

    /**
     * Split a name into lines of similar length.
     *
     * @return array<string>
     */
    private function splitText(string $text, int $maximum_lines): array
    {
        $target = mb_strwidth($text) / $maximum_lines;
        $lines  = [''];

        foreach (explode(' ', $text) as $word) {
            $line = $lines[count($lines) - 1];

            if ($line !== '' && count($lines) < $maximum_lines && mb_strwidth($line) + mb_strwidth($word) / 2 > $target) {
                $lines[] = $word;
            } else {
                $lines[count($lines) - 1] = $line === '' ? $word : $line . ' ' . $word;
            }
        }

        return $lines;
    }

    /**
     * The meaning of the colors.
     *
     * @return array<string,string>
     */
    protected function colors(): array
    {
        return [
            self::COLORS_SEX     => I18N::translate('Sex'),
            self::COLORS_PLACE   => I18N::translate('Place of birth'),
            self::COLORS_MISSING => I18N::translate('Missing information'),
        ];
    }

    /**
     * This chart can display its output in a number of styles
     *
     * @return array<string>
     */
    protected function styles(): array
    {
        return [
            /* I18N: layout option for the fan chart */
            self::STYLE_HALF_CIRCLE          => I18N::translate('half circle'),
            /* I18N: layout option for the fan chart */
            self::STYLE_THREE_QUARTER_CIRCLE => I18N::translate('three-quarter circle'),
            /* I18N: layout option for the fan chart */
            self::STYLE_FULL_CIRCLE          => I18N::translate('full circle'),
        ];
    }

    public function post(ServerRequestInterface $request, Tree $tree): ResponseInterface
    {
        return redirect(route(static::class, [
            'tree'        => $tree->name(),
            'generations' => Validator::parsedBody($request)->isBetween(self::MINIMUM_GENERATIONS, self::MAXIMUM_GENERATIONS)->integer('generations'),
            'style'       => Validator::parsedBody($request)->isInArrayKeys($this->styles())->integer('style'),
            'colors'      => Validator::parsedBody($request)->isInArrayKeys($this->colors())->string('colors'),
            'xref'        => Validator::parsedBody($request)->isXref()->string('xref'),
         ]));
    }
}
