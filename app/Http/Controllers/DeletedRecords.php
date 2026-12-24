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

use Fisharebest\Webtrees\Http\ViewResponseTrait;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Services\RecordHistoryService;
use Fisharebest\Webtrees\Tree;
use Psr\Http\Message\ResponseInterface;

/**
 * Show the records which were deleted, so that they can be restored.
 */
final class DeletedRecords
{
    use ViewResponseTrait;

    public function __construct(
        private RecordHistoryService $record_history_service,
    ) {
    }

    public function get(Tree $tree): ResponseInterface
    {
        return $this->viewResponse('record-history-page', [
            'changes' => $this->record_history_service->deletedRecords($tree),
            'empty'   => I18N::translate('There are no deleted records.'),
            'intro'   => I18N::translate('If you restore an individual, their links to families are also restored. Restore deleted families separately.'),
            'title'   => I18N::translate('Deleted records'),
            'tree'    => $tree,
        ]);
    }
}
