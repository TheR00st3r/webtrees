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
use PHPUnit\Framework\Attributes\CoversClass;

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
}
