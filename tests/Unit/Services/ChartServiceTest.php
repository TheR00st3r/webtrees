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

namespace Fisharebest\Webtrees\Tests\Unit\Services;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Clock\SystemClock;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\ChartService;
use Fisharebest\Webtrees\Services\GedcomImportService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tests\TestCase;
use Fisharebest\Webtrees\Tree;
use PHPUnit\Framework\Attributes\CoversClass;

use function count;

#[CoversClass(ChartService::class)]
class ChartServiceTest extends TestCase
{
    public function testCloseFamily(): void
    {
        self::createDatabase();

        $user = (new UserService(new SystemClock()))->create('admin', 'Admin', 'admin@example.com', 'secret');
        $user->setPreference(UserInterface::PREF_IS_ADMINISTRATOR, '1');
        Auth::login($user);

        $import_service = new GedcomImportService();
        $tree           = (new TreeService($import_service))->create('family', 'Family');

        foreach (
            [
                "0 @I1@ INDI\n1 NAME Me //\n1 FAMC @F1@\n1 FAMS @F2@",
                "0 @I2@ INDI\n1 NAME Father //\n1 FAMS @F1@\n1 FAMC @F3@",
                "0 @I3@ INDI\n1 NAME Sister //\n1 FAMC @F1@",
                "0 @I4@ INDI\n1 NAME Spouse //\n1 FAMS @F2@",
                "0 @I5@ INDI\n1 NAME Child //\n1 FAMC @F2@",
                "0 @I6@ INDI\n1 NAME Grandfather //\n1 FAMS @F3@",
                "0 @F1@ FAM\n1 HUSB @I2@\n1 CHIL @I1@\n1 CHIL @I3@",
                "0 @F2@ FAM\n1 HUSB @I1@\n1 WIFE @I4@\n1 CHIL @I5@",
                "0 @F3@ FAM\n1 HUSB @I6@\n1 CHIL @I2@",
            ] as $gedcom
        ) {
            $import_service->importRecord($gedcom, $tree, true);
        }

        $individual = Registry::individualFactory()->make('I1', $tree);
        self::assertInstanceOf(Individual::class, $individual);

        $xrefs = (new ChartService())->closeFamily($individual)
            ->map(static fn (Individual $individual): string => $individual->xref())
            ->implode(',');

        self::assertSame('I1,I2,I3,I4,I5', $xrefs);
    }

    /**
     * The parents of every individual are siblings, so there are 2^79 lines to two individuals in generation 80.
     */
    private function repeatedAncestors(): Tree
    {
        self::createDatabase();

        $user = (new UserService(new SystemClock()))->create('admin', 'Admin', 'admin@example.com', 'secret');
        $user->setPreference(UserInterface::PREF_IS_ADMINISTRATOR, '1');
        Auth::login($user);

        $import_service = new GedcomImportService();
        $tree           = (new TreeService($import_service))->create('repeated', 'Repeated');

        for ($n = 1; $n <= 80; $n++) {
            $famc = $n < 80 ? "\n1 FAMC @F" . ($n + 1) . '@' : '';
            $fams = $n > 1 ? "\n1 FAMS @F" . $n . '@' : '';
            $chil = $n > 2 ? "\n1 CHIL @W" . ($n - 1) . '@' : '';

            $import_service->importRecord('0 @H' . $n . "@ INDI\n1 SEX M\n1 DEAT Y" . $famc . $fams, $tree, true);

            if ($n > 1) {
                $import_service->importRecord('0 @W' . $n . "@ INDI\n1 SEX F\n1 DEAT Y" . $famc . $fams, $tree, true);
                $import_service->importRecord('0 @F' . $n . "@ FAM\n1 HUSB @H" . $n . "@\n1 WIFE @W" . $n . "@\n1 CHIL @H" . ($n - 1) . '@' . $chil, $tree, true);
            }
        }

        return $tree;
    }

    public function testRepeatedAncestors(): void
    {
        $individual = Registry::individualFactory()->make('H1', $this->repeatedAncestors());
        self::assertInstanceOf(Individual::class, $individual);

        $chart_service = new ChartService();

        // Nobody is missing in the close generations.
        self::assertCount(2 ** 9 - 1, $chart_service->sosaStradonitzAncestors($individual, 9));

        $ancestors = $chart_service->sosaStradonitzAncestors($individual, ChartService::MAXIMUM_GENERATIONS);
        $sosas     = $ancestors->keys()->array();
        $last      = $sosas[count($sosas) - 1];

        self::assertLessThan(3000, $ancestors->count());
        self::assertCount(159, $ancestors->unique(static fn (Individual $individual): string => $individual->xref()));
        self::assertSame('W80', $ancestors->get($last)->xref());
        self::assertSame(80, ChartService::sosaGeneration($last));
        self::assertCount(2 * 80 - 1, $chart_service->sosaStradonitzAncestorPaths($individual, 99)[$last]);
    }

    public function testRepeatedDescendants(): void
    {
        $individual = Registry::individualFactory()->make('H80', $this->repeatedAncestors());
        self::assertInstanceOf(Individual::class, $individual);

        $chart_service = new ChartService();

        self::assertCount(158, $chart_service->descendants($individual, 99));
        self::assertCount(3, $chart_service->descendants($individual, 1));
        self::assertCount(79, $chart_service->descendantFamilies($individual, 99));
        self::assertSame(['H80' => 3, 'H79' => 2, 'W79' => 2, 'H78' => 1, 'W78' => 1], $chart_service->descendantGenerations($individual, 3));
    }

    public function testLargeSosaNumbers(): void
    {
        $sosa = 1;

        for ($n = 0; $n < 70; $n++) {
            $sosa = ChartService::sosaParent($sosa, true);
        }

        // 2^71 - 1
        self::assertSame('2361183241434822606847', $sosa);
        self::assertSame(71, ChartService::sosaGeneration($sosa));
        self::assertSame("2\u{202F}361\u{202F}183\u{202F}241\u{202F}434\u{202F}822\u{202F}606\u{202F}847", ChartService::displaySosa($sosa));

        for ($n = 0; $n < 70; $n++) {
            $sosa = ChartService::sosaChild($sosa);
        }

        self::assertSame(1, $sosa);
        self::assertSame(50, ChartService::sosaGeneration(2 ** 50 - 1));
    }
}
