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

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Clock\SystemClock;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Module\MigrationMapModule;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\ChartService;
use Fisharebest\Webtrees\Services\GedcomImportService;
use Fisharebest\Webtrees\Services\LeafletJsService;
use Fisharebest\Webtrees\Services\ModuleService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionMethod;

use function array_column;
use function array_map;

#[CoversClass(MigrationMapModule::class)]
class MigrationMapModuleTest extends TestCase
{
    public function testPaths(): void
    {
        self::createDatabase();

        $user = (new UserService(new SystemClock()))->create('admin', 'Admin', 'admin@example.com', 'secret');
        $user->setPreference(UserInterface::PREF_IS_ADMINISTRATOR, '1');
        Auth::login($user);

        $import_service = new GedcomImportService();
        $tree           = (new TreeService($import_service))->create('map', 'Map');
        $leeds          = "2 PLAC Leeds\n3 MAP\n4 LATI N53.8\n4 LONG W1.5";
        $york           = "2 PLAC York\n3 MAP\n4 LATI N53.9\n4 LONG W1.1";
        $berlin         = "2 PLAC Berlin\n3 MAP\n4 LATI N52.5\n4 LONG E13.4";

        foreach (
            [
                // The facts are not in chronological order.
                "0 @I1@ INDI\n1 NAME Father //\n1 DEAT\n2 DATE 1880\n" . $berlin . "\n1 BIRT\n2 DATE 1820\n" . $leeds . "\n1 RESI\n2 DATE 1860\n2 PLAC Unknown\n1 FAMS @F1@",
                "0 @I2@ INDI\n1 NAME Child //\n1 BIRT\n2 DATE 1850\n" . $york . "\n1 FAMC @F1@",
                "0 @F1@ FAM\n1 HUSB @I1@\n1 CHIL @I2@",
            ] as $gedcom
        ) {
            $import_service->importRecord($gedcom, $tree, true);
        }

        $module = new MigrationMapModule(new ChartService(), new LeafletJsService(new ModuleService()));

        $paths = static function (string $xref, string $direction) use ($module, $tree): array {
            $individual = Registry::individualFactory()->make($xref, $tree);
            self::assertInstanceOf(Individual::class, $individual);
            [$paths, $missing] = (new ReflectionMethod($module, 'paths'))->invoke($module, $individual, $direction, 3);

            return [array_map(static fn (array $path): array => [$path['generation'], array_column($path['points'], 'place', 'year')], $paths), $missing];
        };

        // The birth of the child tells us where the father lived.
        $father = [1820 => 'Leeds', 1850 => 'York', 1880 => 'Berlin'];
        $child  = [1850 => 'York'];

        self::assertSame([[[0, $child], [1, $father]], 1], $paths('I2', 'ancestors'));
        self::assertSame([[[0, $father], [1, $child]], 1], $paths('I1', 'descendants'));
    }
}
