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

namespace Fisharebest\Webtrees\Cli\Commands;

use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\Factories\CacheFactory;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\Http\Middleware\LoadRoutes;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\AnniversaryEmailService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Session;
use Fisharebest\Webtrees\User;
use Fisharebest\Webtrees\Webtrees;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function parse_ini_file;
use function response;

/**
 * Run this once a day, for example with cron.  It does not send anything twice.
 */
final class AnniversaryEmails extends AbstractCommand
{
    public function __construct(
        private readonly AnniversaryEmailService $anniversary_email_service,
        private readonly TreeService $tree_service,
        private readonly UserService $user_service,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName(name: 'anniversary-emails')
            ->setDescription(description: 'Send the anniversaries of today to the users who asked for them');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle(input: $input, output: $output);
        $config = parse_ini_file(filename: Webtrees::CONFIG_FILE);

        if ($config === false || ($config['base_url'] ?? '') === '') {
            $io->error(message: 'data/config.ini.php does not define base_url');

            return Command::FAILURE;
        }

        $this->prepareLinks((string) $config['base_url'], (bool) ($config['rewrite_urls'] ?? false));

        $sent   = 0;
        $failed = 0;

        foreach ($this->user_service->all() as $user) {
            $active = $user->getPreference(UserInterface::PREF_IS_EMAIL_VERIFIED) === '1' && $user->getPreference(UserInterface::PREF_IS_ACCOUNT_APPROVED) === '1';

            if ($active && $user->getPreference(UserInterface::PREF_ANNIVERSARY_EMAILS) === '1') {
                $success = $this->sendTo($user);
                $sent += $success === true ? 1 : 0;
                $failed += $success === false ? 1 : 0;
            }
        }

        Session::clear();

        if ($failed > 0) {
            $io->error(message: $failed . ' emails could not be sent. See the website logs.');

            return Command::FAILURE;
        }

        $io->success(message: $sent . ' emails sent.');

        return Command::SUCCESS;
    }

    /**
     * @return bool|null Null when there was nothing to send.
     */
    private function sendTo(User $user): bool|null
    {
        // webtrees remembers what the current user can see. Forget this, or one user gets the private data of another.
        Registry::cache(new CacheFactory());
        Session::clear();
        Session::put('wt_user', $user->id());

        $today = (string) Registry::timestampFactory()->todayJulianDay($user);

        if ($user->getPreference(UserInterface::PREF_ANNIVERSARY_SENT) === $today) {
            return null;
        }

        I18N::init($user->getPreference(UserInterface::PREF_LANGUAGE, 'en-US'));
        // The names of the events are translated when they are registered.
        (new Gedcom())->registerTags(Registry::elementFactory(), true);

        $anniversaries = [];

        foreach ($this->tree_service->all() as $tree) {
            $facts = $this->anniversary_email_service->anniversaries($tree, $user, (int) $today);

            if ($facts->isNotEmpty()) {
                $anniversaries[$tree->title()] = $facts;
            }
        }

        if ($anniversaries === []) {
            return null;
        }

        $success = $this->anniversary_email_service->send($user, $anniversaries);

        if ($success) {
            $user->setPreference(UserInterface::PREF_ANNIVERSARY_SENT, $today);
        }

        return $success;
    }

    /**
     * The emails contain links, which need the settings of an HTTP request.
     */
    private function prepareLinks(string $base_url, bool $rewrite_urls): void
    {
        $request = Registry::container()->get(ServerRequestFactoryInterface::class)
            ->createServerRequest(method: 'GET', uri: $base_url)
            ->withAttribute('base_url', $base_url)
            ->withAttribute('client-ip', '127.0.0.1')
            ->withAttribute('rewrite_urls', $rewrite_urls);

        Registry::container()->set(ServerRequestInterface::class, $request);

        Registry::container()->get(LoadRoutes::class)->process($request, new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return response();
            }
        });
    }
}
