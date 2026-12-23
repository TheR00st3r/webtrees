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

namespace Fisharebest\Webtrees\Http\Controllers;
namespace Fisharebest\Webtrees\Tests\Unit\Http\Controllers;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Clock\SystemClock;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\Http\Controllers\AutoCompleteIndividual;
use Fisharebest\Webtrees\Services\GedcomImportService;
use Fisharebest\Webtrees\Services\SearchService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(AutoCompleteIndividual::class)]
class AutoCompleteIndividualTest extends TestCase
{
    public function testNamesAndPrivacy(): void
    {
        self::createDatabase();

        $tree       = $this->importTree('demo.ged');
        $controller = new AutoCompleteIndividual(new SearchService(new TreeService(new GedcomImportService())));

        self::assertSame('[]', (string) $controller->get($tree, ' , ')->getBody());

        // The Princess of Wales is still alive.
        self::assertSame('[]', (string) $controller->get($tree, 'Middleton, Catherine')->getBody());

        $user = (new UserService(new SystemClock()))->create('user', 'User', 'user@example.com', 'secret');
        $user->setPreference(UserInterface::PREF_IS_ADMINISTRATOR, '1');
        Auth::login($user);

        $json = (string) $controller->get($tree, 'Cavendish, Cecilia')->getBody();
        self::assertStringContainsString('Cavendish', $json);
        self::assertStringContainsString('"url"', $json);
    }
}
