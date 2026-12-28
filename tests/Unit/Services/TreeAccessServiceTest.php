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
use Fisharebest\Webtrees\Enums\Role;
use Fisharebest\Webtrees\Factories\CacheFactory;
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\GedcomImportService;
use Fisharebest\Webtrees\Services\SearchService;
use Fisharebest\Webtrees\Services\SurnameService;
use Fisharebest\Webtrees\Services\TreeAccessService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tests\TestCase;
use Fisharebest\Webtrees\Tree;
use PHPUnit\Framework\Attributes\CoversClass;

use function array_keys;
use function array_map;
use function sort;
use function strval;

#[CoversClass(TreeAccessService::class)]
class TreeAccessServiceTest extends TestCase
{
    private Tree $tree;

    private UserInterface $user;

    protected function setUp(): void
    {
        parent::setUp();

        self::createDatabase();

        $this->user     = (new UserService(new SystemClock()))->create('member', 'Member', 'member@example.com', 'secret');
        $import_service = new GedcomImportService();
        $this->tree     = (new TreeService($import_service))->create('part', 'Part');

        // GF+GM have the children ME and AUNT.  WIFE has the parents WF+WM, and an earlier husband EX with a child.
        foreach (
            [
                "0 @GF@ INDI\n1 NAME A /Grand/\n1 DEAT\n2 DATE 1900\n1 FAMS @F1@",
                "0 @GM@ INDI\n1 DEAT Y\n1 FAMS @F1@\n1 SOUR @S1@",
                "0 @ME@ INDI\n1 FAMC @F1@\n1 FAMS @F2@",
                "0 @AUNT@ INDI\n1 FAMC @F1@\n1 FAMS @F5@",
                "0 @WIFE@ INDI\n1 FAMC @F3@\n1 FAMS @F2@\n1 FAMS @F4@",
                "0 @KID@ INDI\n1 FAMC @F2@\n1 OBJE @M1@",
                "0 @WF@ INDI\n1 NAME B /Other/\n1 DEAT\n2 DATE 1900\n1 FAMS @F3@\n1 SOUR @S2@",
                "0 @WM@ INDI\n1 DEAT Y\n1 FAMS @F3@",
                "0 @EX@ INDI\n1 DEAT Y\n1 FAMS @F4@",
                "0 @STEP@ INDI\n1 FAMC @F4@",
                // This individual has a link to F1, but F1 does not have a link to them.
                "0 @FORGED@ INDI\n1 FAMC @F1@",
                "0 @F1@ FAM\n1 HUSB @GF@\n1 WIFE @GM@\n1 CHIL @ME@\n1 CHIL @AUNT@",
                "0 @F2@ FAM\n1 HUSB @ME@\n1 WIFE @WIFE@\n1 CHIL @KID@",
                "0 @F3@ FAM\n1 HUSB @WF@\n1 WIFE @WM@\n1 CHIL @WIFE@",
                "0 @F4@ FAM\n1 HUSB @EX@\n1 WIFE @WIFE@\n1 CHIL @STEP@",
                "0 @F5@ FAM\n1 WIFE @AUNT@",
                "0 @S1@ SOUR\n1 TITL Visible\n1 REPO @R1@",
                "0 @S2@ SOUR\n1 TITL Hidden",
                "0 @R1@ REPO\n1 NAME Archive",
                "0 @M1@ OBJE\n1 FILE photo.jpg",
            ] as $gedcom
        ) {
            $import_service->importRecord($gedcom, $this->tree, true);
        }

        // While importing, we looked for families that did not exist yet.
        Registry::cache(new CacheFactory());

        $this->tree->setPreference('SHOW_DEAD_PEOPLE', '2');
        $this->tree->setPreference('SHOW_LIVING_NAMES', '2');
        $this->tree->setPreference('SHOW_PRIVATE_RELATIONSHIPS', '1');
        $this->tree->setUserPreference($this->user, UserInterface::PREF_TREE_ROLE, Role::Member->value);
        Auth::login($this->user);
    }

    /**
     * @return array<string>
     */
    private function visible(string $scope, string $xref): array
    {
        $this->tree->setUserPreference($this->user, UserInterface::PREF_TREE_PART_SCOPE, $scope);
        $this->tree->setUserPreference($this->user, UserInterface::PREF_TREE_PART_XREF, $xref);
        // The results are cached for one request.
        Registry::cache(new CacheFactory());

        $xrefs = array_map(strval(...), array_keys((new TreeAccessService())->visibleXrefs($this->tree, $this->user)));
        sort($xrefs);

        return $xrefs;
    }

    private function record(string $xref): GedcomRecord
    {
        $record = Registry::gedcomRecordFactory()->make($xref, $this->tree);
        self::assertNotNull($record, $xref);

        return $record;
    }

    public function testRelatives(): void
    {
        // Everybody except the family of the wife.
        $expected = ['AUNT', 'F1', 'F2', 'F5', 'GF', 'GM', 'KID', 'M1', 'ME', 'R1', 'S1', 'WIFE'];

        self::assertSame($expected, $this->visible(TreeAccessService::RELATIVES, 'ME'));
        self::assertSame($expected, $this->visible(TreeAccessService::RELATIVES, 'AUNT'));
    }

    public function testDescendants(): void
    {
        self::assertSame(['F2', 'KID', 'M1', 'ME', 'WIFE'], $this->visible(TreeAccessService::DESCENDANTS, 'ME'));
    }

    public function testInvalidIndividual(): void
    {
        self::assertSame([], $this->visible(TreeAccessService::RELATIVES, ''));
        self::assertFalse($this->record('GF')->canShow());
    }

    public function testPrivacyOfRecords(): void
    {
        self::assertTrue($this->record('WF')->canShow());

        $this->visible(TreeAccessService::RELATIVES, 'ME');

        foreach (['GF', 'WIFE', 'S1', 'F2'] as $xref) {
            self::assertTrue($this->record($xref)->canShow(), $xref);
        }

        foreach (['WF', 'EX', 'F3', 'S2'] as $xref) {
            self::assertFalse($this->record($xref)->canShow(), $xref);
        }

        // Not even the names of other people, although this tree shows them to visitors.
        self::assertFalse($this->record('WF')->canShowName());
        self::assertStringNotContainsString('Other', $this->record('WF')->fullName());
        self::assertFalse($this->tree->showPrivateRelationships());

        // This does not depend on the other privacy settings.
        $this->tree->setPreference('HIDE_LIVE_PEOPLE', '0');
        Registry::cache(new CacheFactory());
        self::assertFalse($this->record('WF')->canShow());

        // Managers can see everything.
        $this->tree->setUserPreference($this->user, UserInterface::PREF_TREE_ROLE, Role::Manager->value);
        Registry::cache(new CacheFactory());
        self::assertTrue($this->record('WF')->canShow());
    }

    public function testListsOfSurnames(): void
    {
        $search_service = Registry::container()->get(SearchService::class);

        self::assertSame(['Other'], $search_service->searchSurnames($this->tree, ['other'])->array());

        $this->visible(TreeAccessService::RELATIVES, 'ME');

        self::assertSame(['Grand'], $search_service->searchSurnames($this->tree, ['grand'])->array());
        self::assertSame([], $search_service->searchSurnames($this->tree, ['other'])->array());
    }

    public function testSurnamesOutsideThePartAreHidden(): void
    {
        $service = new SurnameService();
        self::assertArrayHasKey('OTHER', $service->surnameIndex($this->tree));

        $this->visible(TreeAccessService::RELATIVES, 'ME');

        self::assertArrayHasKey('GRAND', $service->surnameIndex($this->tree));
        self::assertArrayNotHasKey('OTHER', $service->surnameIndex($this->tree));
        self::assertArrayNotHasKey('OTHER', $service->topSurnames($this->tree, 10));
        self::assertNotNull($service->surname($this->tree, 'GRAND'));
        self::assertNull($service->surname($this->tree, 'OTHER'));
    }
}
