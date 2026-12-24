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
use Fisharebest\Webtrees\Services\GedcomImportService;
use Fisharebest\Webtrees\Services\SuggestionService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Source;
use Fisharebest\Webtrees\Tests\TestCase;
use Fisharebest\Webtrees\Tree;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(SuggestionService::class)]
class SuggestionServiceTest extends TestCase
{
    private Tree $tree;

    private UserInterface $user;

    protected function setUp(): void
    {
        parent::setUp();

        self::createDatabase();

        $this->user = (new UserService(new SystemClock()))->create('admin', 'Admin', 'admin@example.com', 'secret');
        $this->user->setPreference(UserInterface::PREF_IS_ADMINISTRATOR, '1');
        Auth::login($this->user);

        $import_service = new GedcomImportService();
        $this->tree     = (new TreeService($import_service))->create('suggest', 'Suggest');

        foreach (
            [
                "0 @I1@ INDI\n1 NAME Anna Maria /Hill/\n1 BIRT\n2 DATE 1850\n2 PLAC Leeds\n1 FAMC @F1@",
                "0 @I2@ INDI\n1 NAME John /Hill/\n1 BIRT\n2 PLAC York\n1 FAMS @F1@",
                "0 @I3@ INDI\n1 NAME Anna /Hill/\n1 BIRT\n2 DATE 1900",
                "0 @F1@ FAM\n1 HUSB @I2@\n1 CHIL @I1@\n1 MARR\n2 PLAC York",
                "0 @S1@ SOUR\n1 TITL One",
                "0 @S2@ SOUR\n1 TITL Two",
            ] as $gedcom
        ) {
            $import_service->importRecord($gedcom, $this->tree, true);
        }

        Registry::cache(new CacheFactory());
    }

    public function testSimilarIndividuals(): void
    {
        $similar = fn (string $gedcom): array => (new SuggestionService())
            ->similarIndividuals(Registry::individualFactory()->new('', '0 @@ INDI' . $gedcom, null, $this->tree))
            ->map(static fn (Individual $individual): string => $individual->xref())
            ->array();

        self::assertSame(['I1'], $similar("\n1 NAME Anna /Hill/\n1 BIRT\n2 DATE 1851"));
        self::assertEqualsCanonicalizing(['I1', 'I3'], $similar("\n1 NAME Anna /Hill/"));
        self::assertSame([], $similar("\n1 NAME Anna /Hill/\n1 BIRT\n2 DATE 1870"));
        self::assertSame([], $similar("\n1 NAME /Hill/"));
        self::assertSame([], $similar(''));
    }

    public function testPlaces(): void
    {
        $family = Registry::familyFactory()->make('F1', $this->tree);
        self::assertNotNull($family);

        self::assertSame(['York', 'Leeds'], (new SuggestionService())->places($family));
    }

    public function testRecentSources(): void
    {
        $sources = fn (): array => (new SuggestionService())
            ->recentSources($this->tree, $this->user)
            ->map(static fn (Source $source): string => $source->xref())
            ->array();

        self::assertSame([], $sources());

        $individual = Registry::individualFactory()->make('I3', $this->tree);
        self::assertNotNull($individual);
        $individual->createFact("1 OCCU Baker\n2 SOUR @S1@", false);
        $individual->createFact("1 OCCU Miller\n2 SOUR @S2@", false);

        self::assertSame(['S2', 'S1'], $sources());
    }
}
