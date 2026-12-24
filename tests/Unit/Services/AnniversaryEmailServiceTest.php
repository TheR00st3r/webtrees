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
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Factories\CacheFactory;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\AnniversaryEmailService;
use Fisharebest\Webtrees\Services\CalendarService;
use Fisharebest\Webtrees\Services\ChartService;
use Fisharebest\Webtrees\Services\EmailService;
use Fisharebest\Webtrees\Services\GedcomImportService;
use Fisharebest\Webtrees\Services\TreeAccessService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tests\TestCase;
use Fisharebest\Webtrees\Tree;
use PHPUnit\Framework\Attributes\CoversClass;

use function gregoriantojd;
use function sort;

#[CoversClass(AnniversaryEmailService::class)]
class AnniversaryEmailServiceTest extends TestCase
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

        foreach (
            [
                "0 @ME@ INDI\n1 BIRT\n2 DATE 2 MAR 1980\n1 FAMC @F1@",
                "0 @DAD@ INDI\n1 BIRT\n2 DATE 1 FEB 1950\n1 DEAT\n2 DATE 5 MAY 2011\n1 FAMS @F1@",
                "0 @LIVING@ INDI\n1 BIRT\n2 DATE 5 MAY 1991",
                "0 @OTHER@ INDI\n1 BIRT\n2 DATE 5 MAY 1981\n1 FAMS @F2@",
                "0 @DEAD@ INDI\n1 BIRT\n2 DATE 5 MAY 1801\n1 DEAT Y",
                "0 @SPECIAL@ INDI\n1 BIRT\n2 DATE 5 MAY 1800\n1 DEAT Y",
                "0 @SECRET@ INDI\n1 BIRT\n2 DATE 5 MAY 1990\n1 RESN confidential",
                "0 @MONTH@ INDI\n1 BIRT\n2 DATE MAY 1990",
                "0 @F1@ FAM\n1 HUSB @DAD@\n1 CHIL @ME@",
                "0 @F2@ FAM\n1 WIFE @OTHER@\n1 MARR\n2 DATE 5 MAY 2000\n1 DIV Y",
            ] as $gedcom
        ) {
            $import_service->importRecord($gedcom, $this->tree, true);
        }

        $this->tree->setPreference('SHOW_DEAD_PEOPLE', '2');
        $this->tree->setPreference('SHOW_LIVING_NAMES', '2');
        $this->tree->setPreference('HIDE_LIVE_PEOPLE', '1');
        $this->tree->setUserPreference($this->user, UserInterface::PREF_TREE_ROLE, Role::Member->value);
        $this->tree->setUserPreference($this->user, UserInterface::PREF_TREE_ACCOUNT_XREF, 'ME');
    }

    /**
     * @return array<string>
     */
    private function xrefs(): array
    {
        Registry::cache(new CacheFactory());

        $service = new AnniversaryEmailService(new CalendarService(), new ChartService(), new EmailService());
        $xrefs   = $service
            ->anniversaries($this->tree, $this->user, gregoriantojd(5, 5, 2025))
            ->map(static fn (Fact $fact): string => $fact->record()->xref())
            ->array();
        sort($xrefs);

        return $xrefs;
    }

    public function testLivingIndividualsCloseFamilyAndSpecialAnniversaries(): void
    {
        Auth::login($this->user);

        self::assertSame(['DAD', 'LIVING', 'OTHER', 'SPECIAL'], $this->xrefs());
    }

    public function testRestrictedUserOnlyGetsTheirPartOfTheTree(): void
    {
        $this->tree->setUserPreference($this->user, UserInterface::PREF_TREE_PART_SCOPE, TreeAccessService::RELATIVES);
        $this->tree->setUserPreference($this->user, UserInterface::PREF_TREE_PART_XREF, 'ME');
        Auth::login($this->user);

        self::assertSame(['DAD'], $this->xrefs());
    }
}
