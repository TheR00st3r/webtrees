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
use Fisharebest\Webtrees\Services\FaceService;
use Fisharebest\Webtrees\Services\LinkedRecordService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

use function substr_count;

#[CoversClass(FaceService::class)]
class FaceServiceTest extends TestCase
{
    public function testMarkAndUnmark(): void
    {
        self::createDatabase();

        $tree = $this->importTree('demo.ged');
        $user = (new UserService(new SystemClock()))->create('admin', 'Admin', 'admin@example.com', 'secret');
        $user->setPreference(UserInterface::PREF_IS_ADMINISTRATOR, '1');
        $user->setPreference(UserInterface::PREF_AUTO_ACCEPT_EDITS, '1');
        Auth::login($user);

        $face_service = new FaceService(new LinkedRecordService());
        $media        = $tree->createMediaObject("0 @@ OBJE\n1 FILE photo.jpg");
        $individual   = $tree->createIndividual("0 @@ INDI\n1 NAME A\n1 OBJE @" . $media->xref() . "@\n2 _PRIM Y");
        $not_linked   = $tree->createIndividual("0 @@ INDI\n1 NAME B");

        $face_service->mark($individual, $media, [2000, 1000], 0.1, 0.2, 0.3, 0.4);
        self::assertStringContainsString("\n1 OBJE @" . $media->xref() . "@\n2 _PRIM Y\n2 CROP\n3 TOP 200\n3 LEFT 200\n3 HEIGHT 400\n3 WIDTH 600", $individual->gedcom());

        // Mark it again
        $face_service->mark($individual, $media, [2000, 1000], 0.0, 0.0, 0.5, 0.5);
        self::assertSame(1, substr_count($individual->gedcom(), 'CROP'));

        $face_service->mark($not_linked, $media, [2000, 1000], 0.5, 0.5, 0.5, 0.5);
        $faces = $face_service->faces($media, [2000, 1000]);
        self::assertCount(2, $faces);
        self::assertSame($not_linked->xref(), $faces[1]->individual->xref());
        self::assertEqualsWithDelta(50.0, $faces[1]->left, 0.01);
        self::assertEqualsWithDelta(50.0, $faces[1]->height, 0.01);

        // The link is still there
        $face_service->unmark($individual, $media);
        self::assertStringContainsString("\n1 OBJE @" . $media->xref() . "@\n2 _PRIM Y", $individual->gedcom());
        self::assertStringNotContainsString('CROP', $individual->gedcom());
    }
}
