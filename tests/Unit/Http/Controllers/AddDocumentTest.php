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
use Fisharebest\Webtrees\Http\Controllers\AddDocument;
use Fisharebest\Webtrees\Media;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\MediaFileService;
use Fisharebest\Webtrees\Services\PendingChangesService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;

use function base64_decode;

use const UPLOAD_ERR_OK;

#[CoversClass(AddDocument::class)]
class AddDocumentTest extends TestCase
{
    private const string GIF = 'R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';

    private function upload(string $content): UploadedFileInterface
    {
        $factory = Registry::container()->get(UploadedFileFactoryInterface::class);
        $stream  = Registry::container()->get(StreamFactoryInterface::class)->createStream($content);

        return $factory->createUploadedFile($stream, null, UPLOAD_ERR_OK, 'evil.php');
    }

    public function testDocument(): void
    {
        self::createDatabase();

        $tree = $this->importTree('demo.ged');
        $user = (new UserService(new SystemClock()))->create('admin', 'Admin', 'admin@example.com', 'secret');
        $user->setPreference(UserInterface::PREF_IS_ADMINISTRATOR, '1');
        $user->setPreference(UserInterface::PREF_AUTO_ACCEPT_EDITS, '1');
        Auth::login($user);

        $request = self::createRequest(
            method: 'POST',
            params: ['title' => 'Baptism register', 'note' => "Line 1\nLine 2"],
            files: ['files' => [$this->upload((string) base64_decode(self::GIF, true))]],
            attributes: ['tree' => $tree, 'xref' => 'X1057'],
        );

        $handler = new AddDocument(
            Registry::container()->get(MediaFileService::class),
            Registry::container()->get(PendingChangesService::class),
            $user,
        );
        $handler->post($request, $tree);

        $individual = Registry::individualFactory()->make('X1057', $tree);
        $source     = $individual?->facts(['SOUR'])->last()?->target();

        self::assertNotNull($source);
        self::assertStringContainsString("1 TITL Baptism register\n1 OBJE @", $source->gedcom());
        self::assertStringContainsString("1 NOTE Line 1\n2 CONT Line 2", $source->gedcom());

        // The name of the file comes from the content.
        $media = $source->facts(['OBJE'])->first()?->target();
        self::assertInstanceOf(Media::class, $media);
        self::assertMatchesRegularExpression('/1 FILE [0-9a-f]{40}\.gif\n2 FORM GIF/', $media->gedcom());

        // This is not a picture.
        $count   = $individual->facts(['SOUR'])->count();
        $request = $request->withUploadedFiles(['files' => [$this->upload('<?php echo 1;')]]);
        $handler->post($request, $tree);
        self::assertCount($count, $individual->facts(['SOUR']));
    }
}
