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
namespace Fisharebest\Webtrees\Http\Controllers;

use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Services\SearchService;
use Fisharebest\Webtrees\Tree;
use Psr\Http\Message\ResponseInterface;

use function html_entity_decode;
use function preg_split;
use function response;
use function strip_tags;

use const PREG_SPLIT_NO_EMPTY;

final class AutoCompleteIndividual
{
    // The client software only shows the first few results
    private const int LIMIT = 10;

    public function __construct(
        private SearchService $search_service,
    ) {
    }

    public function get(Tree $tree, string $query): ResponseInterface
    {
        $search = preg_split('/[\s,]+/', $query, -1, PREG_SPLIT_NO_EMPTY);

        if ($search === []) {
            return response([]);
        }

        // Privacy rules mean that the results depend on the user, so they must not be cached.
        return response(
            $this->search_service->searchIndividualNames([$tree], $search, 0, self::LIMIT)
                ->map(static fn (Individual $individual): array => [
                    'url'   => $individual->url(),
                    'value' => html_entity_decode(strip_tags($individual->fullName() . ' ' . $individual->lifespan())),
                ])
                ->values()
                ->array()
        );
    }
}
