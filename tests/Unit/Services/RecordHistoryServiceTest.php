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
use Fisharebest\Webtrees\Factories\FamilyFactory;
use Fisharebest\Webtrees\Factories\IndividualFactory;
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\Http\Controllers\DeleteRecord;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\GedcomImportService;
use Fisharebest\Webtrees\Services\LinkedRecordService;
use Fisharebest\Webtrees\Services\PendingChangesService;
use Fisharebest\Webtrees\Services\RecordHistoryService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tests\TestCase;
use Fisharebest\Webtrees\Tree;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(RecordHistoryService::class)]
class RecordHistoryServiceTest extends TestCase
{
    private Tree $tree;

    private RecordHistoryService $service;

    protected function setUp(): void
    {
        parent::setUp();
        self::createDatabase();

        $user = (new UserService(new SystemClock()))->create('admin', 'Admin', 'admin@example.com', 'secret');
        $user->setPreference(UserInterface::PREF_IS_ADMINISTRATOR, '1');
        $user->setPreference(UserInterface::PREF_AUTO_ACCEPT_EDITS, '1');
        Auth::login($user);

        $import_service = new GedcomImportService();
        $this->tree     = (new TreeService($import_service))->create('history', 'History');
        $this->service  = new RecordHistoryService(new PendingChangesService($import_service));

        foreach (
            [
                "0 @I1@ INDI\n1 NAME Child\n1 FAMC @F1@",
                "0 @I2@ INDI\n1 NAME Mother\n1 SEX F\n1 FAMS @F1@",
                "0 @I3@ INDI\n1 NAME Father\n1 SEX M\n1 FAMS @F1@",
                "0 @F1@ FAM\n1 HUSB @I3@\n1 WIFE @I2@\n1 CHIL @I1@",
            ] as $record
        ) {
            $import_service->importRecord($record, $this->tree, true);
        }
    }

    private function record(string $xref): GedcomRecord
    {
        Registry::cache()->array()->forget(IndividualFactory::class . $xref . '@' . $this->tree->id());
        Registry::cache()->array()->forget(FamilyFactory::class . $xref . '@' . $this->tree->id());

        $record = Registry::gedcomRecordFactory()->make($xref, $this->tree);
        self::assertInstanceOf(GedcomRecord::class, $record);

        return $record;
    }

    public function testRestorePreviousVersion(): void
    {
        $this->record('I1')->createFact("1 BIRT\n2 DATE 1900", true);
        $this->record('I1')->createFact("1 DEAT\n2 DATE 1980", true);

        $changes = $this->service->changes($this->tree, 'I1');
        self::assertCount(2, $changes);

        $this->service->restore($this->tree, 'I1', (string) $changes->first()->change_id);

        self::assertStringContainsString("\n1 BIRT\n2 DATE 1900", $this->record('I1')->gedcom());
        self::assertStringNotContainsString("\n1 DEAT", $this->record('I1')->gedcom());
        self::assertStringContainsString("\n1 FAMC @F1@", $this->record('I1')->gedcom());

        // Restoring a version is also a change that can be undone.
        self::assertCount(3, $this->service->changes($this->tree, 'I1'));
        self::assertNull($this->service->restore($this->tree, 'I1', '0'));
    }

    public function testRestoreLinksToFamilies(): void
    {
        $family = $this->record('F1');
        $family->updateRecord("0 @F1@ FAM\n1 HUSB @I3@\n1 WIFE @I2@", false);
        $this->record('I1')->updateRecord("0 @I1@ INDI\n1 NAME Child", false);

        $change = $this->service->changes($this->tree, 'I1')->first();
        $this->service->restore($this->tree, 'I1', (string) $change->change_id);

        self::assertStringContainsString("\n1 FAMC @F1@", $this->record('I1')->gedcom());
        self::assertStringContainsString("\n1 CHIL @I1@", $this->record('F1')->gedcom());
    }

    public function testRestoreDeletedRecords(): void
    {
        $controller = new DeleteRecord(new LinkedRecordService());
        $controller->post(self::createRequest(attributes: ['tree' => $this->tree, 'xref' => 'I2']), $this->tree);

        Registry::cache()->array()->forget(IndividualFactory::class . 'I2@' . $this->tree->id());
        self::assertStringNotContainsString('I2', $this->record('F1')->gedcom());

        $deleted = $this->service->deletedRecords($this->tree);
        self::assertCount(1, $deleted);
        self::assertSame('I2', $deleted->first()->xref);

        $this->service->restore($this->tree, 'I2', (string) $deleted->first()->change_id);

        self::assertStringContainsString("\n1 FAMS @F1@", $this->record('I2')->gedcom());
        self::assertStringContainsString("\n1 WIFE @I2@", $this->record('F1')->gedcom());
        self::assertCount(0, $this->service->deletedRecords($this->tree));
    }
}
