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
use Fisharebest\Webtrees\Factories\CacheFactory;
use Fisharebest\Webtrees\Http\Controllers\EditIndividualPanel;
use Fisharebest\Webtrees\Http\Exceptions\HttpForbiddenException;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\GedcomImportService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tests\TestCase;
use Fisharebest\Webtrees\Tree;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionProperty;

#[CoversClass(EditIndividualPanel::class)]
class EditIndividualPanelTest extends TestCase
{
    private Tree $tree;

    private UserInterface $user;

    protected function setUp(): void
    {
        parent::setUp();

        self::createDatabase();

        $this->user = (new UserService(new SystemClock()))->create('user', 'User', 'user@example.com', 'secret');
        Auth::login($this->user);

        $import_service = new GedcomImportService();
        $this->tree     = (new TreeService($import_service))->create('panel', 'Panel');

        $import_service->importRecord("0 @I1@ INDI\n1 NAME Anna /Hill/\n1 SEX F\n1 BIRT\n2 DATE 1850\n2 PLAC <b>Leeds</b>\n1 DEAT Y\n1 FAMS @F1@\n1 CHAN\n2 DATE 1 JAN 2020", $this->tree, true);
        $import_service->importRecord("0 @F1@ FAM\n1 WIFE @I1@\n1 MARR\n2 DATE 1870", $this->tree, true);
    }

    public function testEditorsSeeTheFactsAndRelatives(): void
    {
        $this->user->setPreference(UserInterface::PREF_IS_ADMINISTRATOR, '1');
        Registry::cache(new CacheFactory());

        // We do not need the menus.
        $controller = new EditIndividualPanel();
        (new ReflectionProperty($controller, 'layout'))->setValue($controller, 'layouts/ajax');

        $html = (string) $controller->get($this->tree, 'I1')->getBody();

        // The name, sex, birth, death and marriage.
        self::assertSame(5, substr_count($html, 'wt-edit-panel-fact'));
        self::assertStringContainsString('&lt;b&gt;Leeds', $html);
        self::assertStringContainsString('Add a father', $html);
        self::assertStringContainsString('Add a husband', $html);
        self::assertStringContainsString('Add a child', $html);

        // The birth and death already exist.
        self::assertDoesNotMatchRegularExpression('/add-fact%2FI1%2F(BIRT|DEAT)/', $html);
        self::assertMatchesRegularExpression('/add-fact%2FI1%2FOCCU/', $html);
    }

    public function testOtherUsersCannotEdit(): void
    {
        $this->expectException(HttpForbiddenException::class);

        (new EditIndividualPanel())->get($this->tree, 'I1');
    }
}
