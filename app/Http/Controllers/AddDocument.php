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

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\Exceptions\FileUploadException;
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\Http\Exceptions\HttpForbiddenException;
use Fisharebest\Webtrees\Http\ViewResponseTrait;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\MediaFileService;
use Fisharebest\Webtrees\Services\PendingChangesService;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use function redirect;
use function route;
use function strtr;

/**
 * Photograph a document, and use it as a source for an individual, in one step.
 */
final class AddDocument
{
    use ViewResponseTrait;

    public function __construct(
        private readonly MediaFileService $media_file_service,
        private readonly PendingChangesService $pending_changes_service,
        private readonly UserInterface $user,
    ) {
    }

    public function get(ServerRequestInterface $request, Tree $tree): ResponseInterface
    {
        return $this->viewResponse('add-document-page', [
            'individual' => $this->individual($request, $tree),
            'title'      => I18N::translate('Photograph a document'),
            'tree'       => $tree,
        ]);
    }

    public function post(ServerRequestInterface $request, Tree $tree): ResponseInterface
    {
        $individual = $this->individual($request, $tree);
        $title      = Registry::elementFactory()->make('SOUR:TITL')->canonical(Validator::parsedBody($request)->string('title'));
        $note       = Registry::elementFactory()->make('SOUR:NOTE')->canonical(Validator::parsedBody($request)->string('note'));

        try {
            $files = $this->media_file_service->saveImages($tree, $request->getUploadedFiles()['files'] ?? []);
        } catch (FileUploadException $exception) {
            $files = [];
            FlashMessages::addMessage($exception->getMessage(), 'danger');
        }

        if ($files === [] || $title === '') {
            return redirect(route(self::class, ['tree' => $tree->name(), 'xref' => $individual->xref()]));
        }

        $gedcom = '0 @@ OBJE';

        foreach ($files as $file) {
            $gedcom .= "\n" . $this->media_file_service->createMediaFileGedcom($file, 'DOCUMENT', $title, '');
        }

        $media = $tree->createMediaObject($gedcom);

        // Accept the new record to keep the filesystem synchronized with the genealogy.
        $this->pending_changes_service->acceptRecord($media);

        $gedcom = "0 @@ SOUR\n1 TITL " . $title . "\n1 OBJE @" . $media->xref() . '@';

        if ($note !== '') {
            $gedcom .= "\n1 NOTE " . strtr($note, ["\n" => "\n2 CONT "]);
        }

        $source = $tree->createRecord($gedcom);

        $individual->createFact('1 SOUR @' . $source->xref() . '@', true);

        FlashMessages::addMessage(I18N::translate('The source has been created'), 'success');

        return redirect($source->url());
    }

    private function individual(ServerRequestInterface $request, Tree $tree): Individual
    {
        if (!Auth::canUploadMedia($tree, $this->user)) {
            throw new HttpForbiddenException();
        }

        $xref       = Validator::attributes($request)->isXref()->string('xref');
        $individual = Registry::individualFactory()->make($xref, $tree);

        Auth::checkEditAccess($individual);

        return $individual;
    }
}
