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
use Fisharebest\Webtrees\Module\FanChartModule;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\ChartService;
use Fisharebest\Webtrees\Services\GedcomImportService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionMethod;

#[CoversClass(FanChartModule::class)]
class FanChartModuleTest extends TestCase
{
    private function chart(string $colors, int $generations = 3): string
    {
        self::createDatabase();

        $user = (new UserService(new SystemClock()))->create('admin', 'Admin', 'admin@example.com', 'secret');
        $user->setPreference(UserInterface::PREF_IS_ADMINISTRATOR, '1');
        Auth::login($user);

        $import_service = new GedcomImportService();
        $tree           = (new TreeService($import_service))->create('fan', 'Fan');

        foreach (
            [
                "0 @I1@ INDI\n1 NAME Anna \"Annie\" /Hill/\n1 SEX F\n1 BIRT\n2 DATE 1850\n2 PLAC Leeds, England\n1 DEAT\n2 DATE 1900\n2 PLAC York, England\n1 FAMC @F1@",
                "0 @I2@ INDI\n1 NAME Maximilian Alexander Constantin Friedrich /von Hohenzollern-Sigmaringen/\n1 SEX M\n1 BIRT\n2 PLAC Berlin, Germany\n1 FAMS @F1@",
                "0 @I3@ INDI\n1 NAME Mary /Brown/\n1 SEX F\n1 DEAT Y\n1 FAMS @F1@",
                "0 @F1@ FAM\n1 HUSB @I2@\n1 WIFE @I3@\n1 CHIL @I1@",
            ] as $gedcom
        ) {
            $import_service->importRecord($gedcom, $tree, true);
        }

        $individual = Registry::individualFactory()->make('I1', $tree);
        self::assertInstanceOf(Individual::class, $individual);

        $module = new FanChartModule(new ChartService());
        $module->boot();

        return (string) (new ReflectionMethod($module, 'chart'))->invoke($module, $individual, 3, $colors, $generations)->getBody();
    }

    public function testNamesAreComplete(): void
    {
        $html = $this->chart('sex');

        self::assertSame(3, substr_count($html, 'class="wt-chart-fan-cell"'));
        self::assertSame(4, substr_count($html, 'class="wt-chart-fan-empty"'));
        self::assertStringNotContainsString('wt-chart-fan-legend', $html);

        preg_match_all('/<textPath[^>]*>(.*?)</', $html, $matches);
        $text = html_entity_decode(implode(' ', $matches[1]));

        self::assertStringContainsString('Maximilian Alexander Constantin Friedrich von Hohenzollern-Sigmaringen', $text);
        self::assertStringContainsString('Mary Brown', $text);
    }

    public function testColorsByPlace(): void
    {
        $html = strip_tags($this->chart('place'));

        self::assertMatchesRegularExpression('/Germany\s+\(1\)/', $html);
        self::assertMatchesRegularExpression('/England\s+\(1\)/', $html);
        self::assertMatchesRegularExpression('/The place of birth is unknown\s+\(1\)/', $html);
        self::assertStringNotContainsString('Other places', $html);
    }

    public function testColorsByMissingInformation(): void
    {
        $html = strip_tags($this->chart('missing'));

        self::assertMatchesRegularExpression('/Nothing is missing\s+\(1\)/', $html);
        self::assertMatchesRegularExpression('/Some dates or places are missing\s+\(1\)/', $html);
        self::assertMatchesRegularExpression('/All dates and places are missing\s+\(1\)/', $html);
    }

    public function testLargeChartsHaveNoGaps(): void
    {
        $html = $this->chart('sex', 75);

        self::assertSame(3, substr_count($html, 'class="wt-chart-fan-cell"'));
        self::assertSame(0, substr_count($html, 'class="wt-chart-fan-empty"'));
    }
}
