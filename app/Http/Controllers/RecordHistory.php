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
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\Http\Exceptions\HttpNotFoundException;
use Fisharebest\Webtrees\Http\ViewResponseTrait;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\RecordHistoryService;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use function e;
use function response;
use function route;
use function sprintf;

/**
 * Show all the changes to a record, and restore previous versions.
 */
final class RecordHistory
{
    use ViewResponseTrait;

    public function __construct(
        private RecordHistoryService $record_history_service,
    ) {
    }

    public function get(ServerRequestInterface $request, Tree $tree): ResponseInterface
    {
        $xref   = Validator::attributes($request)->isXref()->string('xref');
        $record = Registry::gedcomRecordFactory()->make($xref, $tree);
        $record = Auth::checkRecordAccess($record, true);

        return $this->viewResponse('record-history-page', [
            'changes' => $this->record_history_service->changes($tree, $xref),
            'empty'   => I18N::translate('This record has not been changed since it was imported.'),
            'intro'   => '<a href="' . e($record->url()) . '">' . $record->fullName() . '</a> — ' .
                '<a href="' . e(route(DeletedRecords::class, ['tree' => $tree->name()])) . '">' . I18N::translate('Deleted records') . '</a>',
            'title'   => I18N::translate('History'),
            'tree'    => $tree,
        ]);
    }

    public function post(ServerRequestInterface $request, Tree $tree): ResponseInterface
    {
        $xref   = Validator::attributes($request)->isXref()->string('xref');
        $change = Validator::attributes($request)->string('change');
        $record = Registry::gedcomRecordFactory()->make($xref, $tree);

        // The record does not exist if it was deleted.
        if ($record instanceof GedcomRecord) {
            Auth::checkRecordAccess($record, true);
        }

        $record = $this->record_history_service->restore($tree, $xref, $change);

        if ($record === null) {
            throw new HttpNotFoundException();
        }

        $link = sprintf('<a href="%1$s" class="alert-link">%2$s</a>', e($record->url()), $record->fullName());

        /* I18N: %s is the name of a genealogy record */
        FlashMessages::addMessage(I18N::translate('The previous version of “%s” has been restored.', $link), 'success');

        return response();
    }
}
