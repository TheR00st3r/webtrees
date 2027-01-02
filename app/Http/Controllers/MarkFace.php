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
use Fisharebest\Webtrees\Http\Exceptions\HttpBadRequestException;
use Fisharebest\Webtrees\Http\Exceptions\HttpNotFoundException;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\FaceService;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use function redirect;

/**
 * Mark an individual on an image, or remove the frame.
 */
final class MarkFace
{
    public function __construct(
        private readonly FaceService $face_service,
    ) {
    }

    public function post(ServerRequestInterface $request, Tree $tree): ResponseInterface
    {
        $xref            = Validator::attributes($request)->isXref()->string('xref');
        $individual_xref = Validator::parsedBody($request)->isXref()->string('individual');
        $remove          = Validator::parsedBody($request)->boolean('remove', false);

        $media      = Registry::mediaFactory()->make($xref, $tree);
        $individual = Registry::individualFactory()->make($individual_xref, $tree);

        Auth::checkRecordAccess($media);
        Auth::checkEditAccess($individual);

        if ($remove) {
            $this->face_service->unmark($individual, $media);

            return redirect($media->url());
        }

        $media_file = $media->firstImageFile();
        $dimensions = $media_file === null ? null : $this->face_service->dimensions($media_file);

        if ($dimensions === null) {
            throw new HttpNotFoundException();
        }

        // Fractions of the width and height of the image.
        $left   = (float) Validator::parsedBody($request)->string('left');
        $top    = (float) Validator::parsedBody($request)->string('top');
        $width  = (float) Validator::parsedBody($request)->string('width');
        $height = (float) Validator::parsedBody($request)->string('height');

        if ($left < 0.0 || $top < 0.0 || $width <= 0.0 || $height <= 0.0 || $left + $width > 1.001 || $top + $height > 1.001) {
            throw new HttpBadRequestException();
        }

        $this->face_service->mark($individual, $media, $dimensions, $left, $top, $width, $height);

        // There may be more people on the same image.
        return redirect($media->url() . '#mark');
    }
}
