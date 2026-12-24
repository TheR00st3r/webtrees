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

namespace Fisharebest\Webtrees\Module;

use Fisharebest\Collection\Collection;
use Fisharebest\Webtrees\Age;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Enums\Sex;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Media;
use Fisharebest\Webtrees\MediaFile;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\FactSortService;
use Fisharebest\Webtrees\Services\ModuleService;

use function e;
use function in_array;
use function preg_match_all;
use function str_replace;
use function view;

/**
 * Show the life of an individual as a story, with a timeline, pictures and a map.
 */
class LifeStoryModule extends AbstractModule implements ModuleTabInterface
{
    use ModuleTabTrait;

    // These are not events.
    private const array IGNORE = ['INDI:NAME', 'INDI:SEX', 'INDI:CHAN', 'INDI:FAMC', 'INDI:FAMS', 'INDI:NOTE', 'INDI:OBJE', 'INDI:SOUR', 'INDI:RESN', 'INDI:_TODO', 'FAM:HUSB', 'FAM:WIFE', 'FAM:CHIL', 'FAM:CHAN', 'FAM:NOTE', 'FAM:OBJE', 'FAM:SOUR', 'FAM:RESN', 'FAM:_TODO'];

    public function __construct(
        private readonly FactSortService $fact_sort_service,
        private readonly ModuleService $module_service,
    ) {
    }

    public function title(): string
    {
        /* I18N: Name of a module */
        return I18N::translate('Life story');
    }

    public function description(): string
    {
        /* I18N: Description of the “Life story” module */
        return I18N::translate('The life of an individual, with a timeline, pictures and a map.');
    }

    public function defaultTabOrder(): int
    {
        return 3;
    }

    public function hasTabContent(Individual $individual): bool
    {
        return $this->events($individual)->isNotEmpty() || $individual->facts(['NOTE'])->isNotEmpty();
    }

    public function isGrayedOut(Individual $individual): bool
    {
        return false;
    }

    public function canLoadAjax(): bool
    {
        return true;
    }

    public function getTabContent(Individual $individual): string
    {
        $places = $this->module_service
            ->findByComponent(ModuleTabInterface::class, $individual->tree(), Auth::user())
            ->first(static fn (ModuleTabInterface $module): bool => $module instanceof PlacesModule);

        // The places tab is on the same page, and its map has the same ID.
        $map = $places instanceof PlacesModule && $places->hasTabContent($individual) ?
            str_replace('id="wt-map"', 'id="wt-map-life-story"', $places->getTabContent($individual)) : '';

        return $this->story($individual, $map);
    }

    public function story(Individual $individual, string $map = ''): string
    {
        return view('modules/life-story/tab', [
            'events'       => $this->events($individual)->map(fn (Fact $fact): object => (object) [
                'fact'  => $fact,
                'label' => $this->label($fact, $individual),
                'age'   => $this->age($fact, $individual),
                'media' => $this->mediaFiles($fact),
            ]),
            'individual'   => $individual,
            'introduction' => $this->introduction($individual),
            'map'          => $map,
            'media'        => $individual->facts(['OBJE'])->map($this->mediaFiles(...))->flatten(),
        ]);
    }

    /**
     * Events with a date in the life of the individual, and important events of their close family.
     *
     * @return Collection<Fact>
     */
    private function events(Individual $individual): Collection
    {
        $facts = $individual->facts();

        foreach ($individual->childFamilies() as $family) {
            foreach ($family->spouses() as $parent) {
                $facts = $facts->concat($parent->facts(['DEAT']));
            }
        }

        foreach ($individual->spouseFamilies() as $family) {
            $facts = $facts->concat($family->facts());

            foreach ($family->children() as $child) {
                $facts = $facts->concat($child->facts(['BIRT']));
            }

            $facts = $facts->concat($family->spouse($individual)?->facts(['DEAT']) ?? []);
        }

        $birth = $individual->getBirthDate();
        $death = $individual->getDeathDate();

        $facts = $facts
            ->filter(static fn (Fact $fact): bool => !$fact->isPendingDeletion())
            ->filter(static fn (Fact $fact): bool => $fact->date()->isOK() || $fact->record() === $individual && $fact->tag() === 'INDI:OCCU')
            ->filter(static fn (Fact $fact): bool => !in_array($fact->tag(), self::IGNORE, true))
            // Events of relatives, only while the individual was alive.
            ->filter(static fn (Fact $fact): bool => !$fact->record() instanceof Individual || $fact->record() === $individual ||
                (!$birth->isOK() || $fact->date()->maximumJulianDay() >= $birth->minimumJulianDay()) &&
                (!$death->isOK() || $fact->date()->minimumJulianDay() <= $death->maximumJulianDay()));

        return $this->fact_sort_service->sort($facts);
    }

    private function label(Fact $fact, Individual $individual): string
    {
        if ($fact->record() instanceof Family || $fact->record() === $individual) {
            return $fact->label();
        }

        if ($fact->tag() === 'INDI:BIRT') {
            return I18N::translate('Birth of a child');
        }

        $is_parent = $individual->childFamilies()->first(static fn (Family $family): bool => in_array($fact->record(), [$family->husband(), $family->wife()], true)) !== null;

        return $is_parent ? I18N::translate('Death of a parent') : I18N::translate('Death of a spouse');
    }

    private function age(Fact $fact, Individual $individual): string
    {
        // After the death, the age makes no sense.
        if (in_array($fact->tag(), ['INDI:BIRT', 'INDI:BURI', 'INDI:CREM'], true) && $fact->record() === $individual || !$fact->date()->isOK()) {
            return '';
        }

        return (new Age($individual->getBirthDate(), $fact->date()))->toString();
    }

    /**
     * @return Collection<MediaFile>
     */
    private function mediaFiles(Fact $fact): Collection
    {
        $media = new Collection([$fact->target()]);

        preg_match_all('/\n2 OBJE @(.+?)@/', $fact->gedcom(), $matches);

        foreach ($matches[1] as $xref) {
            $media->push(Registry::mediaFactory()->make($xref, $fact->record()->tree()));
        }

        return $media
            ->filterInstanceOf(Media::class)
            ->filter(static fn (Media $record): bool => $record->canShow())
            ->map(static fn (Media $record): MediaFile|null => $record->firstImageFile())
            ->filter();
    }

    /**
     * A few sentences.  There are separate messages for each sex, because many languages need them.
     *
     * @return list<string>
     */
    private function introduction(Individual $individual): array
    {
        $link      = static fn (Individual $relative): string => '<a href="' . e($relative->url()) . '">' . $relative->fullName() . '</a>';
        $sentences = [];

        $parents = $individual->childFamilies()->first()?->spouses()->filter(static fn (Individual $parent): bool => $parent->canShowName()) ?? new Collection();

        if ($parents->isNotEmpty()) {
            $names = $parents->map($link)->values()->array();
            $names = isset($names[1]) ? I18N::translate('%1$s and %2$s', $names[0], $names[1]) : $names[0];

            $sentences[] = match ($individual->sex()) {
                Sex::Male   => I18N::translate('%1$s is a son of %2$s.', $individual->fullName(), $names),
                Sex::Female => I18N::translate('%1$s is a daughter of %2$s.', $individual->fullName(), $names),
                default     => I18N::translate('%1$s is a child of %2$s.', $individual->fullName(), $names),
            };
        }

        foreach ($individual->spouseFamilies() as $family) {
            $spouse   = $family->spouse($individual);
            $children = $family->children()->count();

            if ($spouse instanceof Individual && $spouse->canShowName() && $family->facts(['MARR'])->isNotEmpty()) {
                $sentences[] = match ($individual->sex()) {
                    Sex::Male   => I18N::translateContext('Male', 'He married %s.', $link($spouse)),
                    Sex::Female => I18N::translateContext('Female', 'She married %s.', $link($spouse)),
                    default     => I18N::translate('Married to %s.', $link($spouse)),
                };
            }

            if ($children > 0) {
                $sentences[] = $spouse instanceof Individual && $spouse->canShowName() ?
                    I18N::plural('One child with %2$s is known.', '%1$s children with %2$s are known.', $children, I18N::number($children), $link($spouse)) :
                    I18N::plural('One child is known.', '%s children are known.', $children, I18N::number($children));
            }
        }

        $age = (new Age($individual->getBirthDate(), $individual->getDeathDate()))->toString();

        if ($individual->isDead() && $individual->getDeathDate()->isOK() && $age !== '') {
            $sentences[] = match ($individual->sex()) {
                Sex::Male   => I18N::translateContext('Male', 'He reached an age of %s.', $age),
                Sex::Female => I18N::translateContext('Female', 'She reached an age of %s.', $age),
                default     => I18N::translate('Age at death: %s.', $age),
            };
        }

        return $sentences;
    }
}
