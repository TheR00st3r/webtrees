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

use function view;

/**
 * Class ChartsMenuModule - provide a menu option for the charts
 */
class ChartsMenuModule extends AbstractModule implements ModuleMenuInterface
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
        return I18N::translate('Charts');
    }

    public function description(): string
    {
        /* I18N: Description of the “Charts” module */
        return I18N::translate('The charts menu.');
    }

    /**
     * The default position for this menu.  It can be changed in the control panel.
     */
    public function defaultMenuOrder(): int
    {
        return 2;
    }

    /**
     * A menu, to be added to the main application menu.
     */
    public function getMenu(Tree $tree): Menu|null
    {
        $request    = Registry::container()->get(ServerRequestInterface::class);
        $xref       = Validator::attributes($request)->isXref()->string('xref', '');
        $individual = $tree->significantIndividual(Auth::user(), $xref);
        $submenus   = $this->module_service->findByComponent(ModuleChartInterface::class, $tree, Auth::user())
            ->map(static function (ModuleChartInterface $module) use ($individual): Menu {
                $menu = $module->chartMenu($individual);

                // Several charts have similar names, so explain the difference.
                return $menu->setLabel(view('modules/charts-menu/label', ['description' => $module->description(), 'label' => $menu->getLabel()]));
            });

        if ($submenus->isEmpty()) {
            return null;
        }

        return new Menu(I18N::translate('Charts'), '#', 'menu-chart', ['rel' => 'nofollow'], Menu::groups($this->groups($submenus->array())));
    }

    /**
     * Custom modules use the CSS class of a similar chart to get its icon, so this also works for them.
     *
     * @param array<Menu> $menus
     *
     * @return array<string,array<Menu>>
     */
    private function groups(array $menus): array
    {
        $groups = [
            I18N::translate('Ancestors')                 => [],
            I18N::translate('Descendants')               => [],
            I18N::translate('Ancestors and descendants') => [],
            I18N::translate('Maps and timelines')        => [],
            I18N::translate('Other')                     => [],
        ];

        foreach ($menus as $menu) {
            $group = match (explode(' ', $menu->getClass())[0]) {
                'menu-chart-ancestry', 'menu-chart-compact', 'menu-chart-fanchart', 'menu-chart-pedigree' => I18N::translate('Ancestors'),
                'menu-chart-descendants' => I18N::translate('Descendants'),
                'menu-chart-familybook', 'menu-chart-hourglass', 'menu-chart-tree' => I18N::translate('Ancestors and descendants'),
                'menu-chart-lifespan', 'menu-chart-pedigreemap', 'menu-chart-timeline' => I18N::translate('Maps and timelines'),
                default => I18N::translate('Other'),
            };

            $groups[$group][] = $menu;
        }

        return $groups;
    }
}
