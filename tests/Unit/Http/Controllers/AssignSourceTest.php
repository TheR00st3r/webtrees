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

namespace Fisharebest\Webtrees\Tests\Unit\Http\Controllers;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Clock\SystemClock;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Http\Controllers\AssignSource;
use Fisharebest\Webtrees\Module\WebtreesTheme;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\CitationService;
use Fisharebest\Webtrees\Services\ModuleService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tests\TestCase;
use Fisharebest\Webtrees\Tree;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(AssignSource::class)]
#[CoversClass(CitationService::class)]
class AssignSourceTest extends TestCase
{
    private Tree $tree;

    protected function setUp(): void
    {
        parent::setUp();
        self::createDatabase();

        (new ModuleService())->bootModules(new WebtreesTheme());

        $this->tree = $this->importTree('demo.ged');
        $this->login('admin', 'admin');
    }

    private function login(string $name, string $role): void
    {
        $user = (new UserService(new SystemClock()))->create($name, $name, $name . '@example.com', 'secret');
        $user->setPreference(UserInterface::PREF_AUTO_ACCEPT_EDITS, '1');

        if ($role === 'admin') {
            $user->setPreference(UserInterface::PREF_IS_ADMINISTRATOR, '1');
        } else {
            $this->tree->setUserPreference($user, UserInterface::PREF_TREE_ROLE, $role);
        }

        Auth::login($user);
    }

    private function fact(string $xref, string $tag): Fact
    {
        $fact = Registry::gedcomRecordFactory()->make($xref, $this->tree)?->facts([$tag])->first();
        self::assertInstanceOf(Fact::class, $fact);

        return $fact;
    }

    /**
     * @param array<string,string|list<string>> $params
     */
    private function post(array $params): string
    {
        $request = self::createRequest(method: 'POST', params: $params, attributes: ['tree' => $this->tree]);

        return Registry::container()->get(AssignSource::class)->post($request, $this->tree)->getHeaderLine('location');
    }

    public function testAssign(): void
    {
        $source = $this->tree->createRecord("0 @@ SOUR\n1 TITL Register")->xref();
        $birth  = $this->fact('X1030', 'BIRT');
        $name   = $this->fact('X1030', 'NAME');
        $death  = $this->fact('X1167', 'DEAT');
        $facts  = ['X1030:' . $birth->id(), 'X1030:' . $name->id(), 'X1167:' . $death->id()];

        $this->post(['source' => '@' . $source . '@', 'page' => "Page 12\n1 DEAT Y", 'facts' => $facts]);

        $citation = "\n2 SOUR @" . $source . "@\n3 PAGE Page 12 1 DEAT Y";

        self::assertSame($birth->gedcom() . $citation, $this->fact('X1030', 'BIRT')->gedcom());
        self::assertSame($name->gedcom() . $citation, $this->fact('X1030', 'NAME')->gedcom());
        self::assertSame($death->gedcom() . $citation, $this->fact('X1167', 'DEAT')->gedcom());

        // Not twice.
        $this->post(['source' => $source, 'facts' => ['X1030:' . $this->fact('X1030', 'BIRT')->id(), 'X1030:unknown', 'X9999:x', '']]);
        self::assertSame($birth->gedcom() . $citation, $this->fact('X1030', 'BIRT')->gedcom());
    }

    public function testShowDoesNotSave(): void
    {
        $source = $this->tree->createRecord("0 @@ SOUR\n1 TITL Register")->xref();
        $birth  = $this->fact('X1030', 'BIRT');

        $url = $this->post(['source' => $source, 'individual' => 'X1030', 'scope' => 'ancestors', 'show' => '1', 'facts' => ['X1030:' . $birth->id()]]);

        self::assertStringContainsString('ancestors', $url);
        self::assertStringContainsString($source, $url);
        self::assertSame($birth->gedcom(), $this->fact('X1030', 'BIRT')->gedcom());
    }

    public function testMembersAndLockedFacts(): void
    {
        $service = new CitationService();
        $source  = Registry::sourceFactory()->make($this->tree->createRecord("0 @@ SOUR\n1 TITL Register")->xref(), $this->tree);
        self::assertNotNull($source);

        self::assertTrue($service->canCite($this->fact('X1030', 'BIRT')));
        self::assertTrue($service->canCite($this->fact('X1030', 'NAME')));
        self::assertFalse($service->canCite($this->fact('X1030', 'SEX')));
        self::assertFalse($service->canCite($this->fact('X1030', 'FAMS')));

        $individual = Registry::individualFactory()->make('X1167', $this->tree);
        $individual?->createFact("1 EDUC School\n2 RESN locked", true);

        $this->login('member', 'access');
        self::assertFalse($service->cite($this->fact('X1167', 'DEAT'), $source, ''));

        $this->login('editor', 'edit');
        self::assertFalse($service->cite($this->fact('X1167', 'EDUC'), $source, ''));
        self::assertTrue($service->cite($this->fact('X1167', 'DEAT'), $source, ''));
        self::assertStringEndsWith("\n2 SOUR @" . $source->xref() . '@', $this->fact('X1167', 'DEAT')->gedcom());
    }

    public function testPage(): void
    {
        foreach (['family', 'ancestors', 'descendants'] as $scope) {
            $request  = self::createRequest(query: ['individual' => 'X1030', 'scope' => $scope], attributes: ['tree' => $this->tree]);
            $response = Registry::container()->get(AssignSource::class)->get($request, $this->tree);
            $html     = (string) $response->getBody();

            self::assertStringContainsString('X1030:' . $this->fact('X1030', 'BIRT')->id(), $html);
            self::assertStringContainsString('data-wt-select-tag="INDI:BIRT"', $html);
        }
    }
}
