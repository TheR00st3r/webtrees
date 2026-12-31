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

namespace Fisharebest\Webtrees\Tests\Unit\Module;

use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Module\RelationshipsChartModule;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionMethod;
use ReflectionProperty;

use function count;
use function current;
use function view;

#[CoversClass(RelationshipsChartModule::class)]
class RelationshipsChartModuleTest extends TestCase
{
    public function testClassExists(): void
    {
        self::assertTrue(class_exists(RelationshipsChartModule::class));
    }

    public function testConnectorDirections(): void
    {
        $directions = ['right', 'up', 'down', 'diagonal-up', 'diagonal-down'];

        foreach ($directions as $direction) {
            $html = view('modules/relationships-chart/connector', [
                'direction' => $direction,
                'label'     => 'mother',
            ]);

            self::assertStringContainsString('wt-relationship-connector-' . $direction, $html);
            self::assertStringContainsString('wt-relationship-connector-label">mother</span>', $html);
            self::assertStringContainsString('wt-relationship-connector-arrow" aria-hidden="true"></span>', $html);
            self::assertStringNotContainsString('fa-arrow-', $html);
            self::assertStringNotContainsString('background:', $html);
        }
    }

    /**
     * There can be millions of relationships, so only show the closest ones.
     */
    public function testLimitNumberOfRelationships(): void
    {
        self::createDatabase();

        $tree  = $this->importTree('demo.ged');
        $links = [];

        // Between each two individuals, there is one short and one long connection.
        for ($n = 0; $n < 5; ++$n) {
            $links[] = ['P' . $n, 'F' . $n];
            $links[] = ['P' . ($n + 1), 'F' . $n];
            $links[] = ['P' . $n, 'G' . $n];
            $links[] = ['Q' . $n, 'G' . $n];
            $links[] = ['Q' . $n, 'H' . $n];
            $links[] = ['P' . ($n + 1), 'H' . $n];
        }

        foreach ($links as [$from, $to]) {
            DB::query(table: 'link')->insert(['l_file' => $tree->id(), 'l_from' => $from, 'l_type' => 'FAMS', 'l_to' => $to]);
        }

        $module      = Registry::container()->get(RelationshipsChartModule::class);
        $individual1 = new Individual('P0', '0 @P0@ INDI', null, $tree);
        $individual2 = new Individual('P5', '0 @P5@ INDI', null, $tree);

        $calculate  = new ReflectionMethod($module, 'calculateRelationships');
        $incomplete = new ReflectionProperty($module, 'is_incomplete');

        $closest = $calculate->invoke($module, $individual1, $individual2, 0);
        self::assertFalse($incomplete->getValue($module));

        $all = $calculate->invoke($module, $individual1, $individual2, 99);
        self::assertTrue($incomplete->getValue($module));

        self::assertCount(1, $closest);
        self::assertSame(current($closest), current($all));
        self::assertGreaterThan(5, count($all));
        self::assertLessThan(20, count($all));
    }
}
