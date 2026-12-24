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
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Http\ViewResponseTrait;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use Psr\Http\Message\ResponseInterface;

use function array_filter;
use function in_array;
use function route;

/**
 * A list of links to edit an individual, for use in a panel next to a chart.
 */
final class EditIndividualPanel
{
    use ViewResponseTrait;

    // These facts are not useful on their own, or have their own pages.
    private const array EXCLUDE_FACTS = ['INDI:FAMC', 'INDI:FAMS', 'INDI:CHAN', 'INDI:_UID', 'INDI:UID', 'INDI:_WT_USER', 'INDI:_WT_OBJE_SORT', 'INDI:OBJE'];

    // The most common facts.
    private const array ADD_FACTS = ['BIRT', 'DEAT', 'OCCU', 'RESI'];

    public function get(Tree $tree, string $xref): ResponseInterface
    {
        $individual = Registry::individualFactory()->make($xref, $tree);
        $individual = Auth::checkIndividualAccess($individual, true);

        $facts = $individual->facts();

        foreach ($individual->spouseFamilies() as $family) {
            $facts = $facts->concat($family->facts(['MARR', 'DIV']));
        }

        $facts = $facts->filter(static fn (Fact $fact): bool => $fact->canEdit() && !in_array($fact->tag(), self::EXCLUDE_FACTS, true));

        // There is usually only one birth and one death.
        $add_facts = array_filter(
            self::ADD_FACTS,
            static fn (string $tag): bool => !in_array($tag, ['BIRT', 'DEAT'], true) || $individual->facts([$tag])->isEmpty()
        );

        return $this->viewResponse('edit/individual-panel', [
            'add_facts'  => $add_facts,
            'facts'      => $facts,
            'individual' => $individual,
            'title'      => I18N::translate('Edit') . ' – ' . $individual->fullName(),
            'tree'       => $tree,
            'url'        => route(self::class, ['tree' => $tree->name(), 'xref' => $individual->xref()]),
        ]);
    }
}
