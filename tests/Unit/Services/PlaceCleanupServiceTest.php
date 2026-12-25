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
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\PlaceLocation;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\GedcomImportService;
use Fisharebest\Webtrees\Services\PlaceCleanupService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tests\TestCase;
use Fisharebest\Webtrees\Tree;
use PHPUnit\Framework\Attributes\CoversClass;

use function array_column;
use function array_map;

#[CoversClass(PlaceCleanupService::class)]
class PlaceCleanupServiceTest extends TestCase
{
    private function import(string ...$places): Tree
    {
        self::createDatabase();

        $user = (new UserService(new SystemClock()))->create('admin', 'Admin', 'admin@example.com', 'secret');
        $user->setPreference(UserInterface::PREF_IS_ADMINISTRATOR, '1');
        $user->setPreference(UserInterface::PREF_AUTO_ACCEPT_EDITS, '1');
        Auth::login($user);

        $import_service = new GedcomImportService();
        $tree           = (new TreeService($import_service))->create('places', 'Places');

        foreach ($places as $n => $place) {
            $import_service->importRecord('0 @I' . $n . "@ INDI\n1 BIRT\n2 PLAC " . $place, $tree, true);
        }

        return $tree;
    }

    public function testSimilarPlace(): void
    {
        $tree    = $this->import('Dunningen, Baden-Württemberg, Deutschland', 'Dunningen, Baden-Württemberg, Deutschland', 'York, England', 'Hof, Bayern, Deutschland');
        $similar = static fn (string $name): string|null => (new PlaceCleanupService())->similarPlace($tree, $name);

        // Existing and unknown places
        self::assertNull($similar('Dunningen, Baden-Württemberg, Deutschland'));
        self::assertNull($similar('Bayern, Deutschland'));
        self::assertNull($similar('Leeds, England'));
        self::assertNull($similar('York, Canada'));
        self::assertNull($similar('Hof, Hessen, Deutschland'));

        // Missing or additional levels, a country in another language, and typing errors
        foreach (['Dunningen', 'Dunningen, Germany', 'Dunningen, Rottweil, Baden-Württemberg, Deutschland', 'Duningen, Baden-Württemberg, Deutschland', 'dunningen, Baden-Wurttemberg, Deutschland'] as $name) {
            self::assertSame('Dunningen, Baden-Württemberg, Deutschland', $similar($name), $name);
        }
    }

    public function testSimilarPlaces(): void
    {
        $tree = $this->import(
            'Berlin, Deutschland',
            'Köln, Deutschland',
            'Germany',
            'Deuschland',
            'Deutschland (HRR)',
            'Koln, Deutschland',
            'Berlin',
            'France',
            '1044',
            '1045',
        );

        $groups = (new PlaceCleanupService())->similarPlaces($tree);
        $names  = array_map(static fn (array $group): array => array_column($group, 'name'), $groups);

        self::assertCount(3, $groups);
        self::assertContains(['Germany', 'Deutschland', 'Deuschland', 'Deutschland (HRR)'], $names);
        self::assertContains(['Köln, Deutschland', 'Koln, Deutschland'], $names);
        self::assertContains(['Berlin, Deutschland', 'Berlin'], $names);

        foreach ($groups as $group) {
            if ($group[0]['name'] === 'Germany') {
                self::assertSame([true, true, false, false], array_column($group, 'sure'));
            }
        }
    }

    public function testRename(): void
    {
        $service = new PlaceCleanupService();

        self::assertSame(
            "0 @I1@ INDI\n1 BIRT\n2 PLAC Köln, Deutschland $1\n1 DEAT\n2 PLAC Deutschland $1\n1 BURI\n2 PLAC Germany, Texas\n2 NOTE Germany",
            $service->rename("0 @I1@ INDI\n1 BIRT\n2 PLAC Köln, Germany\n1 DEAT\n2 PLAC Germany\n1 BURI\n2 PLAC Germany, Texas\n2 NOTE Germany", 'Germany', 'Deutschland $1')
        );
        self::assertNull($service->rename("0 @I1@ INDI\n1 BIRT\n2 PLAC West Germany", 'Germany', 'Deutschland'));
    }

    public function testRenameKeepsCoordinates(): void
    {
        $tree    = $this->import('Köln, Germany', 'Germany', 'Deutschland');
        $service = new PlaceCleanupService();

        DB::query(table: 'place_location')->whereEqual('id', (new PlaceLocation('Köln, Germany'))->id())->update(['latitude' => 50.9, 'longitude' => 6.9]);

        self::assertSame(['Germany', 'Deutschland'], array_column($service->placesWithoutCoordinates($tree), 'name'));
        self::assertSame(['I0', 'I1'], $service->affectedRecords($tree, 'Germany'));

        foreach (['I0', 'I1'] as $xref) {
            $record = Registry::individualFactory()->make($xref, $tree);
            self::assertNotNull($record);
            $service->renameInRecord($record, 'Germany', 'Deutschland');
        }

        self::assertSame([], $service->affectedRecords($tree, 'Germany'));
        self::assertSame(['Deutschland'], array_column($service->placesWithoutCoordinates($tree), 'name'));
        self::assertSame(50.9, (new PlaceLocation('Köln, Deutschland'))->latitude());
    }

    public function testSearchTerms(): void
    {
        self::assertSame(['Köln, NRW, Deutschland', 'Köln, Deutschland'], (new PlaceCleanupService())->searchTerms('Köln, NRW, Deutschland (HRR)'));
    }
}
