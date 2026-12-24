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

use Fisharebest\Webtrees\Enums\Sex;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Tests\TestCase;
use Fisharebest\Webtrees\Tree;
use PHPUnit\Framework\Attributes\CoversClass;
use Fisharebest\Webtrees\Module\TimelineChartModule;

use function view;

#[CoversClass(TimelineChartModule::class)]
class TimelineChartModuleTest extends TestCase
{
    public function testClassExists(): void
    {
        self::assertTrue(class_exists(TimelineChartModule::class));
    }

    /**
     * When we add an individual, we must also submit the existing ones - in the format that the controller needs.
     */
    public function testFormContainsTheExistingIndividuals(): void
    {
        $individual = self::createStub(Individual::class);
        $individual->method('xref')->willReturn('I1');
        $individual->method('sex')->willReturn(Sex::Male);

        $html = view('modules/timeline-chart/page', [
            'ajax_url'     => '',
            'individuals'  => [$individual],
            'remove_urls'  => ['I1' => ''],
            'reset_url'    => '',
            'title'        => '',
            'tree'         => self::createStub(Tree::class),
            'zoom_in_url'  => '',
            'zoom_out_url' => '',
        ]);

        self::assertStringContainsString('<input name="xrefs[]" type="hidden" value="I1">', $html);
    }
}
