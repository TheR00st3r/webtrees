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
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\SiteUser;
use Fisharebest\Webtrees\Tree;

use function in_array;
use function view;

/**
 * Send the anniversaries of today to a user.  The user must be logged in, so that we only include what they can see.
 */
class AnniversaryEmailService
{
    private const string EVENTS = 'BIRT|MARR|DEAT';

    // Large trees have many anniversaries every day.  For distant ancestors, only include the special ones.
    private const int SPECIAL_YEARS = 25;

    public function __construct(
        private readonly CalendarService $calendar_service,
        private readonly ChartService $chart_service,
        private readonly EmailService $email_service,
    ) {
    }

    /**
     * Living individuals, the close family of the user, and the special anniversaries of everybody else.
     *
     * @return Collection<Fact>
     */
    public function anniversaries(Tree $tree, UserInterface $user, int $julian_day): Collection
    {
        $individual   = Registry::individualFactory()->make($tree->getUserPreference($user, UserInterface::PREF_TREE_ACCOUNT_XREF), $tree);
        $close_family = $individual instanceof Individual
            ? $this->chart_service->closeFamily($individual)->map(static fn (Individual $relative): string => $relative->xref())->array()
            : [];

        return $this->calendar_service
            ->getEventsList($julian_day, $julian_day, self::EVENTS, false, 'anniv', $tree)
            ->filter(static function (Fact $fact) use ($close_family): bool {
                $record = $fact->record();

                if (!$record->canShow() || !$fact->canShow()) {
                    return false;
                }

                $individuals = $record instanceof Family ? $record->spouses() : new Collection([$record]);

                // Nobody celebrates the wedding of a couple who are divorced.
                if ($record instanceof Family && $record->facts(['DIV', 'ANUL'])->isNotEmpty()) {
                    return false;
                }

                if ($individuals->isNotEmpty() && $individuals->filter(static fn (Individual $individual): bool => $individual->isDead())->isEmpty()) {
                    return true;
                }

                if ($individuals->filter(static fn (Individual $individual): bool => in_array($individual->xref(), $close_family, true))->isNotEmpty()) {
                    return true;
                }

                return $fact->anniv > 0 && $fact->anniv % self::SPECIAL_YEARS === 0;
            })
            ->values();
    }

    /**
     * @param array<string,Collection<Fact>> $anniversaries The titles of the trees, and their facts
     */
    public function send(UserInterface $user, array $anniversaries): bool
    {
        $data = ['anniversaries' => $anniversaries, 'user' => $user];

        return $this->email_service->send(
            new SiteUser(),
            $user,
            new SiteUser(),
            I18N::translate('Anniversaries today'),
            view('emails/anniversaries-text', $data),
            view('emails/anniversaries-html', $data),
        );
    }
}
