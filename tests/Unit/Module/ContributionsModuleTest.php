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
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Http\Exceptions\HttpForbiddenException;
use Fisharebest\Webtrees\Http\Exceptions\HttpNotFoundException;
use Fisharebest\Webtrees\Module\ContributionsModule;
use Fisharebest\Webtrees\Module\WebtreesTheme;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\ModuleService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tests\TestCase;
use Fisharebest\Webtrees\Tree;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;

use function base64_decode;
use function json_decode;
use function json_encode;
use function preg_match;
use function preg_match_all;

use const JSON_THROW_ON_ERROR;
use const UPLOAD_ERR_OK;

#[CoversClass(ContributionsModule::class)]
class ContributionsModuleTest extends TestCase
{
    private const string GIF = 'R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';

    private ContributionsModule $module;

    private Tree $tree;

    private UserInterface $editor;

    protected function setUp(): void
    {
        parent::setUp();

        self::createDatabase();

        $this->tree   = $this->importTree('demo.ged');
        $this->editor = (new UserService(new SystemClock()))->create('admin', 'Admin', 'admin@example.com', 'secret');
        $this->editor->setPreference(UserInterface::PREF_IS_ADMINISTRATOR, '1');
        $this->editor->setPreference(UserInterface::PREF_AUTO_ACCEPT_EDITS, '1');

        $module_service = Registry::container()->get(ModuleService::class);
        $module_service->bootModules(new WebtreesTheme());

        $module = $module_service->findByName('contributions');
        self::assertInstanceOf(ContributionsModule::class, $module);
        $this->module = $module;

        Registry::filesystem()->data()->deleteDirectory('contributions');
    }

    protected function tearDown(): void
    {
        Registry::filesystem()->data()->deleteDirectory('contributions');

        parent::tearDown();
    }

    private function createLink(): string
    {
        Auth::login($this->editor);

        $html = (string) $this->module->postLinkAction(self::createRequest(
            method: 'POST',
            params: ['xref' => 'X1057'],
            attributes: ['tree' => $this->tree, 'user' => $this->editor],
        ))->getBody();

        self::assertSame(1, preg_match('/token=([0-9a-f]{32})/', $html, $match));

        Auth::logout();

        return $match[1];
    }

    /**
     * @param array<string,string> $params
     */
    private function send(string $token, array $params, string|null $file = null): void
    {
        $files = [];

        if ($file !== null) {
            $stream  = Registry::container()->get(StreamFactoryInterface::class)->createStream($file);
            $files[] = Registry::container()->get(UploadedFileFactoryInterface::class)->createUploadedFile($stream, null, UPLOAD_ERR_OK, 'evil.php');
        }

        $this->module->postGuestAction(self::createRequest(
            method: 'POST',
            query: ['token' => $token],
            params: $params + ['name' => 'Aunt', 'message' => "Hello\nWorld", 'website' => ''],
            files: ['files' => $files],
        ));
    }

    /**
     * @return array<string>
     */
    private function waiting(): array
    {
        $html = (string) $this->module->getListAction(self::createRequest(attributes: ['tree' => $this->tree, 'user' => $this->editor]))->getBody();

        preg_match_all('/name="id" value="([0-9a-f]{16})"/', $html, $matches);

        return $matches[1];
    }

    public function testAccept(): void
    {
        $token = $this->createLink();

        self::assertStringNotContainsString($token, json_encode(DB::query()->from('module_setting')->pluck('setting_name'), JSON_THROW_ON_ERROR));

        $this->send($token, [], (string) base64_decode(self::GIF, true));

        Auth::login($this->editor);
        $ids = $this->waiting();
        self::assertCount(1, $ids);

        $this->module->postAcceptAction(self::createRequest(
            method: 'POST',
            params: ['id' => $ids[0], 'message' => "Hello\nWorld", 'title' => 'A photo', 'photos' => ['0', '../0']],
            attributes: ['tree' => $this->tree, 'user' => $this->editor],
        ));

        $individual = Registry::individualFactory()->make('X1057', $this->tree);
        self::assertStringContainsString("\n1 NOTE Hello\n2 CONT World", (string) $individual?->gedcom());
        self::assertStringContainsString('2 TITL A photo', (string) $individual?->facts(['OBJE'])->last()?->target()?->gedcom());
        self::assertSame([], $this->waiting());
    }

    public function testInvalidContributions(): void
    {
        $token = $this->createLink();

        $this->send('0123', []);
        $this->send($token, [], '<?php echo 1;');
        $this->send($token, ['name' => '']);
        $this->send($token, ['message' => '']);
        $this->send($token, ['website' => 'spam']);

        Auth::login($this->editor);
        self::assertSame([], $this->waiting());
        Auth::logout();

        // The link has expired.
        foreach (DB::query()->from('module_setting')->whereEqual('module_name', 'contributions')->pluck('setting_value', 'setting_name') as $name => $value) {
            $this->module->setPreference((string) $name, json_encode(['expires' => 1] + json_decode($value, true, 4, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR));
        }

        $this->send($token, []);

        Auth::login($this->editor);
        self::assertSame([], $this->waiting());
    }

    public function testVisitorsCannotSeeContributions(): void
    {
        $response = $this->module->getListAction(self::createRequest(attributes: ['tree' => $this->tree]));
        self::assertStringContainsString('url=', $response->getHeaderLine('location'));

        $this->expectException(HttpForbiddenException::class);

        $this->module->getPhotoAction(self::createRequest(attributes: ['tree' => $this->tree]));
    }

    public function testInvalidIdentifier(): void
    {
        Auth::login($this->editor);

        $this->expectException(HttpNotFoundException::class);

        $this->module->postRejectAction(self::createRequest(
            method: 'POST',
            params: ['id' => '../media'],
            attributes: ['tree' => $this->tree, 'user' => $this->editor],
        ));
    }
}
