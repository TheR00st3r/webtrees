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
use Fisharebest\Webtrees\Factories\CacheFactory;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\AdminService;
use Fisharebest\Webtrees\Services\GedcomImportService;
use Fisharebest\Webtrees\Services\ResearchService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tests\TestCase;
use Fisharebest\Webtrees\Tree;
use PHPUnit\Framework\Attributes\CoversClass;

use function array_column;

#[CoversClass(ResearchService::class)]
class ResearchServiceTest extends TestCase
{
    private function import(string ...$records): Tree
    {
        self::createDatabase();

        $user = (new UserService(new SystemClock()))->create('admin', 'Admin', 'admin@example.com', 'secret');
        $user->setPreference(UserInterface::PREF_IS_ADMINISTRATOR, '1');
        Auth::login($user);

        $import_service = new GedcomImportService();
        $tree           = (new TreeService($import_service))->create('research', 'Research');

        foreach ($records as $record) {
            $import_service->importRecord($record, $tree, true);
        }

        return $tree;
    }

    public function testImplausibleData(): void
    {
        $tree = $this->import(
            // The mother was 9, and the father died two years before the birth.
            "0 @I1@ INDI\n1 BIRT\n2 DATE 1859\n1 FAMC @F1@",
            "0 @I2@ INDI\n1 SEX F\n1 BIRT\n2 DATE 1850\n1 DEAT\n2 DATE 1840\n1 FAMS @F1@",
            "0 @I3@ INDI\n1 SEX M\n1 BIRT\n2 DATE 1830\n1 DEAT\n2 DATE 1857\n1 FAMS @F1@",
            // Approximate dates and adopted children are plausible, except that the mother of I4 died too early.
            "0 @I4@ INDI\n1 BIRT\n2 DATE ABT 1862\n1 FAMC @F1@",
            "0 @I5@ INDI\n1 BIRT\n2 DATE 1910\n1 DEAT\n2 DATE 1980\n1 FAMC @F1@\n2 PEDI adopted",
            "0 @I6@ INDI\n1 BIRT\n2 DATE BEF 1900\n1 DEAT\n2 DATE 1880",
            "0 @I7@ INDI\n1 BIRT\n2 DATE 1700\n1 DEAT\n2 DATE 1810",
            "0 @F1@ FAM\n1 HUSB @I3@\n1 WIFE @I2@\n1 CHIL @I1@\n1 CHIL @I4@\n1 CHIL @I5@\n1 MARR\n2 DATE 1858",
        );

        // X1 is the default individual in a new tree.
        $issues = (new ResearchService(new AdminService()))->issues($tree);

        self::assertSame([['I2']], array_column($issues['death-before-birth'], 'xrefs'));
        self::assertSame([['I7']], array_column($issues['old-age'], 'xrefs'));
        self::assertSame([['I1', 'I2']], array_column($issues['mother-age'], 'xrefs'));
        self::assertSame([], $issues['father-age']);
        self::assertSame([['I1', 'I3'], ['I1', 'I2'], ['I4', 'I2']], array_column($issues['birth-after-death'], 'xrefs'));
        self::assertSame([['I3', 'F1'], ['I2', 'F1']], array_column($issues['marriage'], 'xrefs'));
        self::assertSame([['I1'], ['I4'], ['X1']], array_column($issues['no-death'], 'xrefs'));
    }

    public function testMissingData(): void
    {
        $tree = $this->import(
            "0 @I1@ INDI\n1 BAPM\n2 DATE 1990\n2 SOUR @S1@\n1 FAMC @F1@\n1 OBJE @M1@",
            "0 @I2@ INDI\n1 FAMS @F1@",
            "0 @I3@ INDI\n1 FAMC @F2@",
            "0 @F1@ FAM\n1 WIFE @I2@\n1 CHIL @I1@",
            "0 @S1@ SOUR\n1 TITL Source",
            "0 @M1@ OBJE\n1 FILE a.jpg",
            "0 @M2@ OBJE\n1 FILE b.jpg",
        );

        $service = new ResearchService(new AdminService());
        $issues  = $service->issues($tree);

        // X1 is the default individual in a new tree.
        self::assertSame([['I2'], ['I3']], array_column($issues['no-birth'], 'xrefs'));
        self::assertSame([['I2'], ['X1']], array_column($issues['no-parents'], 'xrefs'));
        self::assertSame([['I2'], ['I3'], ['X1']], array_column($issues['no-source'], 'xrefs'));
        self::assertSame([['M2']], array_column($issues['unused-media'], 'xrefs'));

        $distances = $service->distances($tree, 'I1');
        self::assertSame(1, $distances['I2']);
        self::assertArrayNotHasKey('I3', $distances);
    }

    public function testProblemsOfUnsavedIndividual(): void
    {
        $tree = $this->import(
            "0 @I2@ INDI\n1 NAME Mary /M/\n1 SEX F\n1 BIRT\n2 DATE 1926\n1 FAMS @F1@",
            "0 @I3@ INDI\n1 SEX M\n1 BIRT\n2 DATE 1921\n1 DEAT\n2 DATE 1980\n1 FAMS @F1@",
            "0 @F1@ FAM\n1 HUSB @I3@\n1 WIFE @I2@",
        );
        Registry::cache(new CacheFactory());

        $service = new ResearchService(new AdminService());
        $mother  = Registry::individualFactory()->make('I2', $tree);
        self::assertNotNull($mother);

        $problems = static fn (string $gedcom, Individual ...$children): array => $service->problems(Registry::individualFactory()->new('', '0 @@ INDI' . $gedcom, null, $tree), [], $children);

        self::assertSame([], $problems("\n1 BIRT\n2 DATE 1950\n1 FAMC @F1@"));
        self::assertSame([], $problems("\n1 FAMC @F1@"));
        self::assertCount(2, $problems("\n1 BIRT\n2 DATE 1748\n1 FAMC @F1@"));
        self::assertCount(1, $problems("\n1 BIRT\n2 DATE 1748\n1 DEAT\n2 DATE 1700"));

        // The father died 20 years before the birth of the child, and the mother was 74.
        self::assertCount(2, $problems("\n1 BIRT\n2 DATE 2000\n1 FAMC @F1@"));

        // A new parent
        self::assertSame(
            ['Unusual age of the mother (Mary M) – Age of the parent: 6'],
            $problems("\n1 SEX F\n1 BIRT\n2 DATE 1920", $mother),
        );
    }
}
