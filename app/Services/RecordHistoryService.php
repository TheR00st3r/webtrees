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

namespace Fisharebest\Webtrees\Services;

use Fisharebest\Collection\Collection;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Enums\AccessLevel;
use Fisharebest\Webtrees\Enums\ChangeStatus;
use Fisharebest\Webtrees\Enums\Sex;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;

use function explode;
use function in_array;
use function preg_match_all;
use function str_contains;
use function str_replace;

use const PREG_SET_ORDER;

/**
 * Show and restore previous versions of records.
 */
class RecordHistoryService
{
    private const int MAX_CHANGES = 200;

    // The link in the opposite direction.
    private const array OPPOSITE_LINKS = [
        'FAMC' => ['CHIL'],
        'FAMS' => ['HUSB', 'WIFE'],
        'CHIL' => ['FAMC'],
        'HUSB' => ['FAMS'],
        'WIFE' => ['FAMS'],
    ];

    public function __construct(
        private readonly PendingChangesService $pending_changes_service,
    ) {
    }

    /**
     * All changes to a record, latest first.
     *
     * @return Collection<object> The rows of the table “change”, plus the name of the user and the changed record.
     */
    public function changes(Tree $tree, string $xref): Collection
    {
        return DB::query()
            ->select('change.*', 'user.real_name')
            ->from('change')
            ->leftJoin('user', ['user.user_id' => 'change.user_id'])
            ->whereEqual('gedcom_id', $tree->id())
            ->whereEqual('xref', $xref)
            ->whereNotEqual('status', ChangeStatus::Rejected->value)
            ->orderBy(DB::descending('change_id'))
            ->limit(self::MAX_CHANGES)
            ->get(in: Collection::class)
            ->map(fn (object $row): object => $this->addRecord($row, $tree));
    }

    /**
     * Records which were deleted and do not exist anymore, latest first.
     *
     * @return Collection<object> In the same format as changes().
     */
    public function deletedRecords(Tree $tree): Collection
    {
        return DB::query()
            ->select('change.*', 'user.real_name')
            ->from('change')
            ->leftJoin('user', ['user.user_id' => 'change.user_id'])
            ->whereEqual('gedcom_id', $tree->id())
            ->whereEqual('new_gedcom', '')
            ->whereEqual('status', ChangeStatus::Accepted->value)
            ->orderBy(DB::descending('change_id'))
            ->limit(self::MAX_CHANGES)
            ->get(in: Collection::class)
            ->unique(static fn (object $row): string => $row->xref)
            ->filter(static fn (object $row): bool => Registry::gedcomRecordFactory()->make($row->xref, $tree) === null)
            ->map(fn (object $row): object => $this->addRecord($row, $tree))
            ->filter(static fn (object $row): bool => $row->record->canShow())
            ->values();
    }

    /**
     * Restore a record to the version before a change, and update the links in its relatives.
     */
    public function restore(Tree $tree, string $xref, string $change_id): GedcomRecord|null
    {
        $change = $this->changes($tree, $xref)->first(static fn (object $row): bool => (string) $row->change_id === $change_id);

        if ($change === null || $change->old_gedcom === '') {
            return null;
        }

        $record = Registry::gedcomRecordFactory()->make($xref, $tree);
        $before = $this->pending_changes_service->changedRecord($tree, $xref, $change->old_gedcom, null);

        // Do not change any facts that the user cannot see.
        $facts = $before->facts([], false, null, true)
            ->concat($record?->facts([], false, AccessLevel::Hidden, true)->filter(static fn (Fact $fact): bool => !$fact->canShow()) ?? []);

        [$gedcom] = explode("\n", $change->old_gedcom, 2);

        foreach ($facts as $fact) {
            $gedcom .= "\n" . $fact->gedcom();
        }

        $old_links = $this->links($record?->gedcom() ?? '');
        $new_links = $this->links($gedcom);

        foreach ($new_links as $link => [$tag, $target_xref, $link_gedcom]) {
            if (!isset($old_links[$link]) && !$this->addOppositeLink($tree, $before, $tag, $target_xref)) {
                $gedcom = str_replace($link_gedcom, '', $gedcom);
                /* I18N: %s is the ID of a genealogy record */
                FlashMessages::addMessage(I18N::translate('The link to %s could not be restored.', $target_xref), 'warning');
            }
        }

        foreach ($old_links as $link => [$tag, $target_xref]) {
            if (!isset($new_links[$link])) {
                $this->deleteOppositeLink($tree, $xref, $tag, $target_xref);
            }
        }

        // Create a deleted record again.
        $record ??= new ($before::class)($xref, '', null, $tree);
        $record->updateRecord($gedcom, true);

        // Families read their members when they are created, so the existing object is out of date.
        return $this->pending_changes_service->changedRecord($tree, $xref, $gedcom, null);
    }

    private function addRecord(object $row, Tree $tree): object
    {
        $row->change_time = Registry::timestampFactory()->fromString($row->change_time);
        $row->record      = $this->pending_changes_service->changedRecord($tree, $row->xref, $row->old_gedcom, $row->new_gedcom);

        return $row;
    }

    /**
     * The links between individuals and families.
     *
     * @return array<string,array{0:string,1:string,2:string}>
     */
    private function links(string $gedcom): array
    {
        preg_match_all('/\n1 (FAMC|FAMS|HUSB|WIFE|CHIL) @(' . Gedcom::REGEX_XREF . ')@(?:\n[2-9].*)*/', $gedcom, $matches, PREG_SET_ORDER);

        $links = [];

        foreach ($matches as [$link_gedcom, $tag, $xref]) {
            $links[$tag . $xref] = [$tag, $xref, $link_gedcom];
        }

        return $links;
    }

    private function addOppositeLink(Tree $tree, GedcomRecord $record, string $tag, string $target_xref): bool
    {
        $target = Registry::gedcomRecordFactory()->make($target_xref, $tree);

        if ($target === null || $target->isPendingDeletion() || !$target->canEdit()) {
            return false;
        }

        $links = $this->links($target->gedcom());

        foreach (self::OPPOSITE_LINKS[$tag] as $opposite_tag) {
            if (isset($links[$opposite_tag . $record->xref()])) {
                return true;
            }
        }

        $opposite_tags = self::OPPOSITE_LINKS[$tag];

        if ($record instanceof Individual && $record->sex() === Sex::Female && $tag === 'FAMS') {
            $opposite_tags = ['WIFE', 'HUSB'];
        }

        foreach ($opposite_tags as $opposite_tag) {
            // A family can have many children, but only one husband and one wife.
            if (!in_array($opposite_tag, ['HUSB', 'WIFE'], true) || !str_contains($target->gedcom(), "\n1 " . $opposite_tag . ' @')) {
                $target->createFact('1 ' . $opposite_tag . ' @' . $record->xref() . '@', true);

                return true;
            }
        }

        return false;
    }

    private function deleteOppositeLink(Tree $tree, string $xref, string $tag, string $target_xref): void
    {
        $target = Registry::gedcomRecordFactory()->make($target_xref, $tree);

        if (($target instanceof Individual || $target instanceof Family) && !$target->isPendingDeletion()) {
            foreach ($target->facts(self::OPPOSITE_LINKS[$tag], false, AccessLevel::Hidden, true) as $fact) {
                if ($fact->value() === '@' . $xref . '@') {
                    $target->deleteFact($fact->id(), true);
                }
            }
        }
    }
}
