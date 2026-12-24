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

use Error;
use Fisharebest\Webtrees\Cache;
use Fisharebest\Webtrees\Contracts\CacheFactoryInterface;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\BrokenModuleService;
use Fisharebest\Webtrees\Tests\TestCase;
use Fisharebest\Webtrees\Webtrees;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Throwable;

use function file_put_contents;
use function mkdir;
use function rmdir;
use function unlink;

#[CoversClass(BrokenModuleService::class)]
class BrokenModuleServiceTest extends TestCase
{
    private const string FOLDER = Webtrees::MODULES_DIR . 'broken-test';

    protected function setUp(): void
    {
        parent::setUp();

        // Do not write to the real cache.
        $cache   = new Cache(new ArrayAdapter());
        $factory = self::createStub(CacheFactoryInterface::class);
        $factory->method('array')->willReturn($cache);
        $factory->method('file')->willReturn($cache);
        Registry::cache($factory);
    }

    protected function tearDown(): void
    {
        @unlink(self::FOLDER . '/module.php');
        @rmdir(self::FOLDER);

        parent::tearDown();
    }

    public function testModuleForAnotherVersionIsSwitchedOff(): void
    {
        $service = new BrokenModuleService();

        self::assertTrue($service->handleException($this->exceptionInModule('<?php return static fn () => new \Some\OldClass();')));
        self::assertStringContainsString('OldClass', $service->error('broken-test'));

        // Now it is not loaded, and we do not reload the page again.
        self::assertNull($service->load(self::FOLDER . '/module.php'));
        self::assertFalse($service->handleException($this->exceptionInModule('<?php return static fn () => new \Some\OldClass();')));
    }

    public function testRemovedRouteIsAnErrorOfTheModule(): void
    {
        self::assertTrue((new BrokenModuleService())->handleException($this->exceptionInModule('<?php return static fn () => route("no-such-route");')));
    }

    public function testRemovedServiceIsAnErrorOfTheModule(): void
    {
        self::assertTrue((new BrokenModuleService())->handleException($this->exceptionInModule('<?php return static fn () => Fisharebest\\Webtrees\\Registry::container()->get("Some\\OldService");')));
    }

    public function testModuleIsLoadedOnce(): void
    {
        $this->exceptionInModule('<?php return new class { public function __invoke(): never { throw new RuntimeException(); } };');
        $service = new BrokenModuleService();
        $module  = $service->load(self::FOLDER . '/module.php');

        self::assertIsObject($module);
        self::assertSame($module, $service->load(self::FOLDER . '/module.php'));
    }

    public function testOtherErrorsDoNotSwitchOffTheModule(): void
    {
        $service = new BrokenModuleService();

        self::assertFalse($service->handleException($this->exceptionInModule('<?php return static fn () => throw new RuntimeException("File not found");')));
        self::assertFalse($service->handleException($this->exceptionInModule('<?php return static fn () => (static fn (): mixed => null)()->name();')));
        self::assertFalse($service->handleException(new Error('Class "X" not found')));
        self::assertFalse($service->handleException(new RuntimeException('not found')));
        self::assertSame('', $service->error('broken-test'));
    }

    private function exceptionInModule(string $code): Throwable
    {
        @mkdir(self::FOLDER, 0o777, true);
        file_put_contents(self::FOLDER . '/module.php', $code);

        try {
            (include self::FOLDER . '/module.php')();
        } catch (Throwable $exception) {
            return $exception;
        }

        self::fail('No exception');
    }
}
