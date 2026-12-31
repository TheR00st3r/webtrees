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

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Menu;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\ModuleService;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Class ReportsMenuModule - provide a menu option for the reports
 */
class ReportsMenuModule extends AbstractModule implements ModuleMenuInterface
{
    use ModuleMenuTrait;

    private ModuleService $module_service;

    public function __construct(ModuleService $module_service)
    {
        $this->module_service = $module_service;
    }

    public function title(): string
    {
        /* I18N: Name of a module */
        return I18N::translate('Reports');
    }

    public function description(): string
    {
        /* I18N: Description of the “Reports” module */
        return I18N::translate('The reports menu.');
    }

    /**
     * The default position for this menu.  It can be changed in the control panel.
     */
    public function defaultMenuOrder(): int
    {
        return 5;
    }

    /**
     * A menu, to be added to the main application menu.
     */
    public function getMenu(Tree $tree): Menu|null
    {
        $request    = Registry::container()->get(ServerRequestInterface::class);
        $xref       = Validator::attributes($request)->isXref()->string('xref', '');
        $individual = $tree->significantIndividual(Auth::user(), $xref);
        $modules    = $this->module_service->findByComponent(ModuleReportInterface::class, $tree, Auth::user());

        if ($modules->isEmpty()) {
            return null;
        }

        $groups = [
            I18N::translate('Individuals and families')  => [],
            I18N::translate('Ancestors and descendants') => [],
            I18N::translate('Events')                    => [],
            I18N::translate('Research')                  => [],
            I18N::translate('Other')                     => [],
        ];

        foreach ($modules as $module) {
            $group = match (true) {
                $module instanceof FamilyGroupReportModule,
                $module instanceof IndividualFamiliesReportModule,
                $module instanceof IndividualReportModule,
                $module instanceof RelatedIndividualsReportModule => I18N::translate('Individuals and families'),
                $module instanceof AhnentafelReportModule,
                $module instanceof DescendancyReportModule,
                $module instanceof PedigreeReportModule => I18N::translate('Ancestors and descendants'),
                $module instanceof BirthDeathMarriageReportModule,
                $module instanceof BirthReportModule,
                $module instanceof CemeteryReportModule,
                $module instanceof DeathReportModule,
                $module instanceof MarriageReportModule,
                $module instanceof OccupationReportModule => I18N::translate('Events'),
                $module instanceof ChangeReportModule,
                $module instanceof FactSourcesReportModule,
                $module instanceof MissingFactsReportModule => I18N::translate('Research'),
                default => I18N::translate('Other'),
            };

            $menu = $module->getReportMenu($individual);

            $groups[$group][] = $menu->setLabel(view('modules/charts-menu/label', ['description' => $module->description(), 'label' => $menu->getLabel()]));
        }

        return new Menu(I18N::translate('Reports'), '#', 'menu-report', ['rel' => 'nofollow'], Menu::groups($groups));
    }
}
