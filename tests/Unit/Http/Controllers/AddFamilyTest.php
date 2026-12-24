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

namespace Fisharebest\Webtrees\Tests\Unit\Http\Controllers;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Clock\SystemClock;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Factories\CacheFactory;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Http\Controllers\AddFamily;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\GedcomImportService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tests\TestCase;
use Fisharebest\Webtrees\Tree;
use PHPUnit\Framework\Attributes\CoversClass;

use function json_decode;

#[CoversClass(AddFamily::class)]
class AddFamilyTest extends TestCase
{
    private Tree $tree;

    protected function setUp(): void
    {
        parent::setUp();

        self::createDatabase();

        $user = (new UserService(new SystemClock()))->create('admin', 'Admin', 'admin@example.com', 'secret');
        $user->setPreference(UserInterface::PREF_IS_ADMINISTRATOR, '1');
        $user->setPreference(UserInterface::PREF_AUTO_ACCEPT_EDITS, '1');
        Auth::login($user);

        $import_service = new GedcomImportService();
        $this->tree     = (new TreeService($import_service))->create('table', 'Table');
        $this->tree->setPreference('SURNAME_TRADITION', 'patrilineal');

        foreach (
            [
                "0 @I1@ INDI\n1 NAME Anna /Hill/\n1 SEX F\n1 BIRT\n2 DATE 1850\n1 FAMS @F1@",
                "0 @I2@ INDI\n1 NAME John /Berg/\n1 SEX M\n1 FAMS @F1@",
                "0 @F1@ FAM\n1 HUSB @I2@\n1 WIFE @I1@",
                "0 @S1@ SOUR\n1 TITL Parish register",
            ] as $gedcom
        ) {
            $import_service->importRecord($gedcom, $this->tree, true);
        }
    }

    /**
     * @param list<array<string,string>> $rows
     * @param array<string,string>       $params
     * @param array<string,string>       $query
     */
    private function post(array $rows, array $params = [], array $query = []): string
    {
        foreach (['xref', 'sex', 'given', 'surname', 'birth_date', 'birth_place', 'death_date', 'death_place'] as $field) {
            foreach ($rows as $row) {
                $params[$field][] = $row[$field] ?? '';
            }
        }

        $request  = self::createRequest(method: 'POST', query: $query, params: $params, attributes: ['tree' => $this->tree]);
        $response = Registry::container()->get(AddFamily::class)->post($request, $this->tree);

        // Read the records from the database.
        Registry::cache(new CacheFactory());

        return $response->getHeaderLine('location') . $response->getBody();
    }

    private function newestFamily(): Family
    {
        $xref   = DB::query()->from('families')->whereNotIn('f_id', ['F1'])->pluck('f_id')[0] ?? '';
        $family = Registry::familyFactory()->make($xref, $this->tree);
        self::assertInstanceOf(Family::class, $family);

        return $family;
    }

    public function testNewFamily(): void
    {
        $url = $this->post([
            ['sex' => 'M', 'given' => 'Karl', 'surname' => 'von Berg', 'birth_date' => '1820'],
            ['sex' => 'F'],
            ['sex' => 'F', 'given' => 'Ida', 'birth_date' => '3 Mar 1850', 'birth_place' => 'Leeds'],
            ['sex' => 'U'],
            ['sex' => 'M', 'given' => 'Otto', 'surname' => 'Klein'],
        ], ['marriage_date' => '1845', 'source' => '@S1@', 'page' => 'Page 7']);

        $family = $this->newestFamily();

        self::assertStringContainsString($family->xref(), $url);
        self::assertStringContainsString("1 MARR\n2 DATE 1845\n2 SOUR @S1@\n3 PAGE Page 7", $family->gedcom());
        self::assertNull($family->wife());
        self::assertStringContainsString("1 NAME Karl /von Berg/\n2 TYPE BIRTH\n2 GIVN Karl\n2 SPFX von\n2 SURN Berg", $family->husband()?->gedcom() ?? '');
        self::assertStringContainsString('1 FAMS @' . $family->xref() . '@', $family->husband()?->gedcom() ?? '');

        // Empty rows are not children.
        self::assertCount(2, $family->children());

        $ida  = $family->children()->first()?->gedcom() ?? '';
        $otto = $family->children()->last()?->gedcom() ?? '';

        self::assertStringContainsString('1 NAME Ida /von Berg/', $ida);
        self::assertStringContainsString("1 BIRT\n2 DATE 3 MAR 1850\n2 PLAC Leeds\n2 SOUR @S1@\n3 PAGE Page 7", $ida);
        self::assertStringContainsString('1 FAMC @' . $family->xref() . '@', $ida);
        self::assertStringContainsString('1 NAME Otto /Klein/', $otto);
        self::assertStringContainsString("1 SOUR @S1@\n2 PAGE Page 7", $otto);
    }

    public function testExistingParentsKeepTheirFamily(): void
    {
        $this->post([['xref' => 'I2', 'sex' => 'M'], ['xref' => 'I1', 'sex' => 'F'], ['sex' => 'M', 'given' => 'Max']], ['marriage_date' => '1870']);

        $family = Registry::familyFactory()->make('F1', $this->tree);
        self::assertInstanceOf(Family::class, $family);

        self::assertSame(1, DB::query()->from('families')->count());
        self::assertCount(1, $family->children());
        self::assertStringContainsString("1 MARR\n2 DATE 1870", $family->gedcom());
        self::assertStringContainsString('1 NAME Max /Berg/', $family->children()->first()?->gedcom() ?? '');
        self::assertSame(1, substr_count($family->husband()?->gedcom() ?? '', '1 FAMS @F1@'));
    }

    public function testCheckDoesNotSave(): void
    {
        $count = DB::query()->from('individuals')->count();

        $json = json_decode($this->post([
            ['sex' => 'M', 'given' => 'Karl', 'surname' => 'Berg', 'birth_date' => '1860'],
            ['sex' => 'F', 'given' => 'Anna', 'surname' => 'Hill', 'birth_date' => '1851'],
            ['sex' => 'F', 'given' => 'Ida', 'birth_date' => '1850'],
        ], [], ['check' => '1']), true);

        self::assertSame('I1', $json['similar'][1][0]['xref']);
        self::assertSame([], $json['similar'][0]);
        self::assertCount(2, $json['problems']);
        self::assertSame($count, DB::query()->from('individuals')->count());
    }

    public function testNothingToSave(): void
    {
        self::assertStringContainsString('add-family', $this->post([['sex' => 'M'], ['sex' => 'F'], ['sex' => 'U']], ['page' => 'Page 7']));
        self::assertSame(1, DB::query()->from('families')->count());
    }
}
