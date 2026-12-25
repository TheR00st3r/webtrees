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

namespace Fisharebest\Webtrees\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use Fisharebest\Webtrees\Factories\CacheFactory;
use Fisharebest\Webtrees\Place;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tests\TestCase;

#[CoversClass(Place::class)]
class PlaceTest extends TestCase
{
    public function testId(): void
    {
        self::createDatabase();
        $tree = $this->importTree('demo.ged');

        $id = (new Place('Newtown, Atlantis', $tree))->id();

        self::assertGreaterThan(0, $id);
        self::assertSame('Newtown, Atlantis', Place::find($id, $tree)->gedcomName());

        // Read it from the database.
        Registry::cache(new CacheFactory());
        self::assertSame($id, (new Place('Newtown, Atlantis', $tree))->id());
        self::assertNotSame($id, (new Place('Newtown', $tree))->id());
        self::assertSame(0, (new Place('', $tree))->id());
    }

    public function testChildPlacesKnowTheirId(): void
    {
        self::createDatabase();
        $tree   = $this->importTree('demo.ged');
        $parent = new Place('England', $tree);
        $ids    = [];

        foreach ($parent->getChildPlaces() as $child) {
            $ids[$child->gedcomName()] = $child->id();
        }

        self::assertNotSame([], $ids);

        // Read them from the database.
        Registry::cache(new CacheFactory());

        foreach ($ids as $name => $id) {
            self::assertSame($id, (new Place($name, $tree))->id());
        }
    }
}
