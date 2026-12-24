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

use Fisharebest\Webtrees\Module\LifeStoryModule;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

use function strip_tags;
use function strpos;

#[CoversClass(LifeStoryModule::class)]
class LifeStoryModuleTest extends TestCase
{
    public function testStory(): void
    {
        self::createDatabase();

        $tree   = $this->importTree('demo.ged');
        $module = Registry::container()->get(LifeStoryModule::class);

        // George VI
        $individual = Registry::individualFactory()->make('X1057', $tree);
        self::assertNotNull($individual);
        self::assertTrue($module->hasTabContent($individual));

        $html = strip_tags($module->getTabContent($individual));

        self::assertStringContainsString('is a son of', $html);
        self::assertStringContainsString('He married', $html);
        self::assertStringContainsString('He reached an age of', $html);
        self::assertStringContainsString('Birth of a child', $html);
        self::assertStringContainsString('Death of a parent', $html);
        // His wife survived him.
        self::assertStringNotContainsString('Death of a spouse', $html);
        self::assertGreaterThan(strpos($html, 'Birth of a child'), strpos($html, 'Death of a parent'));
    }
}
