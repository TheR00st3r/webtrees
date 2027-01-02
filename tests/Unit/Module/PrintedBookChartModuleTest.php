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

namespace Fisharebest\Webtrees\Tests\Unit\Module;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Clock\SystemClock;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\Http\Exceptions\HttpForbiddenException;
use Fisharebest\Webtrees\Module\ModuleChartInterface;
use Fisharebest\Webtrees\Module\PrintedBookChartModule;
use Fisharebest\Webtrees\Module\WebtreesTheme;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\ModuleService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tests\TestCase;
use Fisharebest\Webtrees\Tree;
use PHPUnit\Framework\Attributes\CoversClass;

use function preg_match_all;
use function substr_count;

#[CoversClass(PrintedBookChartModule::class)]
class PrintedBookChartModuleTest extends TestCase
{
    private Tree $tree;

    private PrintedBookChartModule $module;

    protected function setUp(): void
    {
        parent::setUp();
        self::createDatabase();

        $module_service = new ModuleService();
        $module_service->bootModules(new WebtreesTheme());

        $this->tree = $this->importTree('demo.ged');
        $module     = $module_service->findByInterface(PrintedBookChartModule::class)->first();
        self::assertInstanceOf(ModuleChartInterface::class, $module);
        self::assertInstanceOf(PrintedBookChartModule::class, $module);
        $this->module = $module;
    }

    private function book(string $scope, int $generations): string
    {
        $individual = Registry::individualFactory()->make('X1030', $this->tree);
        self::assertNotNull($individual);

        return (string) $this->module->get(self::createRequest(
            query: ['ajax' => '1'],
            attributes: ['scope' => $scope, 'generations' => $generations, 'user' => Auth::user()],
        ), $this->tree, $individual)->getBody();
    }

    public function testBook(): void
    {
        $user = (new UserService(new SystemClock()))->create('admin', 'admin', 'admin@example.com', 'secret');
        $user->setPreference(UserInterface::PREF_IS_ADMINISTRATOR, '1');
        Auth::login($user);

        $descendants = $this->book('descendants', 3);
        $ancestors   = $this->book('ancestors', 3);

        // The first individual, her husband and her children. Her father is only in the other book.
        self::assertStringContainsString('id="book-1"', $descendants);
        self::assertMatchesRegularExpression('/id="book-2">\s*<h4>2\. .*Philip/', $descendants);
        self::assertStringContainsString('Charles', $descendants);
        self::assertDoesNotMatchRegularExpression('/<h4>\d+\. .*George VI/', $descendants);
        self::assertMatchesRegularExpression('/<h4>2\. .*George VI/', $ancestors);
        self::assertSame(7, substr_count($ancestors, 'class="wt-book-person"'));

        // Every link to a chapter works.
        foreach ([$descendants, $ancestors] as $html) {
            self::assertGreaterThan(10, preg_match_all('/href="#(book-\d+)"/', $html, $matches));

            foreach ($matches[1] as $id) {
                self::assertStringContainsString('id="' . $id . '"', $html);
            }
        }
    }

    public function testVisitorsHaveNoAccess(): void
    {
        $this->expectException(HttpForbiddenException::class);

        $this->book('descendants', 2);
    }
}
