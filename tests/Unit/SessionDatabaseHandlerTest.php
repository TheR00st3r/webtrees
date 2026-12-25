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

use DateTimeImmutable;
use Fisharebest\Webtrees\Clock\FrozenClock;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Session;
use Fisharebest\Webtrees\SessionDatabaseHandler;
use Fisharebest\Webtrees\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(SessionDatabaseHandler::class)]
class SessionDatabaseHandlerTest extends TestCase
{
    public function testClass(): void
    {
        self::assertTrue(class_exists(SessionDatabaseHandler::class));
    }

    public function testRememberedSessionsAreKeptLonger(): void
    {
        self::createDatabase();

        $clock = new FrozenClock(new DateTimeImmutable('2026-06-30 12:00:00'));

        // The name without the separator is just text, for example from a search.
        $remember = Session::REMEMBER . '|i:1;';
        $sessions = [
            'active'             => ['2026-06-30 11:59:00', ''],
            'inactive'           => ['2026-06-28 12:00:00', 'text|s:21:"' . Session::REMEMBER . '";'],
            'inactive-remember'  => ['2026-06-28 12:00:00', 'initiated|b:1;' . $remember],
            'forgotten-remember' => ['2026-03-01 12:00:00', $remember],
        ];

        foreach ($sessions as $id => [$time, $data]) {
            DB::query(table: 'session')->insert(values: [
                'session_id'   => $id,
                'session_time' => $time,
                'user_id'      => 0,
                'ip_address'   => '127.0.0.1',
                'session_data' => $data,
            ]);
        }

        self::assertSame(2, SessionDatabaseHandler::deleteInactive($clock, 86400));
        self::assertSame(
            ['active', 'inactive-remember'],
            DB::query()->from('session')->orderBy(DB::ascending('session_id'))->pluck('session_id'),
        );
    }
}
