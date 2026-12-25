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

use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Source;

use function array_key_exists;
use function explode;
use function in_array;
use function preg_match;
use function preg_match_all;

/**
 * Which facts have a source, and which facts need one?
 */
class CitationService
{
    // These are links to other records, and not statements about an individual.
    private const array LINKS = ['ASSO', '_ASSO', 'OBJE', 'NOTE', 'SNOTE', 'SOUR'];

    /**
     * Can this fact have a source, and can the user add it?
     */
    public function canCite(Fact $fact): bool
    {
        $record = $fact->record();

        return ($record instanceof Individual || $record instanceof Family)
            && $record->canEdit()
            && $fact->canShow()
            && $fact->canEdit()
            && !in_array(explode(':', $fact->tag())[1], self::LINKS, true)
            && array_key_exists('SOUR', Registry::elementFactory()->make($fact->tag())->subtags());
    }

    /**
     * Some genealogy applications save the text of the source, instead of a link.
     */
    public function hasSource(Fact $fact): bool
    {
        return preg_match('/\n2 SOUR\b/', $fact->gedcom()) === 1;
    }

    /**
     * Should the user add a source to one of the facts on the page of an individual?
     */
    public function needsSource(Fact $fact): bool
    {
        return !in_array($fact->id(), ['histo', 'asso'], true)
            && $fact->value() !== 'CLOSE_RELATIVE'
            && !$this->hasSource($fact)
            && $this->canCite($fact);
    }

    public function cites(Fact $fact, Source $source): bool
    {
        preg_match_all('/\n2 SOUR @(' . Gedcom::REGEX_XREF . ')@/', $fact->gedcom(), $matches);

        return in_array($source->xref(), $matches[1], true);
    }

    /**
     * Add a source to a fact, unless it already has this source.
     */
    public function cite(Fact $fact, Source $source, string $page): bool
    {
        if (!$this->canCite($fact) || $this->cites($fact, $source)) {
            return false;
        }

        $page   = Registry::elementFactory()->make('INDI:BIRT:SOUR:PAGE')->canonical($page);
        $gedcom = $fact->gedcom() . "\n2 SOUR @" . $source->xref() . '@';

        if ($page !== '') {
            $gedcom .= "\n3 PAGE " . $page;
        }

        $fact->record()->updateFact($fact->id(), $gedcom, true);

        return true;
    }
}
