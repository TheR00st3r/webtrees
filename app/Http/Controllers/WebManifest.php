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

use Fisharebest\Webtrees\I18N;
use Psr\Http\Message\ResponseInterface;

use function asset;
use function response;
use function route;

/**
 * Allow browsers to install webtrees as an app.
 */
final class WebManifest
{
    public function get(): ResponseInterface
    {
        return response([
            'name'       => I18N::translate('Family tree'),
            'short_name' => I18N::translate('Family tree'),
            'id'         => route(HomePage::class),
            'start_url'  => route(HomePage::class),
            'scope'      => route(HomePage::class),
            'display'    => 'standalone',
            'lang'       => I18N::languageTag(),
            'icons'      => [
                ['src' => asset('favicon-192.png'), 'sizes' => '192x192', 'type' => 'image/png'],
            ],
        ])->withHeader('content-type', 'application/manifest+json');
    }
}
