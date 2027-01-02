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
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Enums\AccessLevel;
use Fisharebest\Webtrees\Exceptions\FileUploadException;
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\GuestUser;
use Fisharebest\Webtrees\Http\Controllers\Login;
use Fisharebest\Webtrees\Http\Exceptions\HttpForbiddenException;
use Fisharebest\Webtrees\Http\Exceptions\HttpNotFoundException;
use Fisharebest\Webtrees\Http\Exceptions\HttpTooManyRequestsException;
use Fisharebest\Webtrees\Http\RequestHandlers\ModuleAction;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\MediaFileService;
use Fisharebest\Webtrees\Services\MessageService;
use Fisharebest\Webtrees\Services\PendingChangesService;
use Fisharebest\Webtrees\Services\RateLimitService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\SiteUser;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use function array_filter;
use function array_intersect;
use function array_map;
use function array_values;
use function bin2hex;
use function count;
use function e;
use function getimagesizefromstring;
use function hash;
use function json_decode;
use function json_encode;
use function mb_substr;
use function preg_match;
use function random_bytes;
use function range;
use function redirect;
use function response;
use function route;
use function strip_tags;
use function strtr;
use function substr;
use function time;
use function trim;
use function view;

use const JSON_THROW_ON_ERROR;
use const UPLOAD_ERR_NO_FILE;

/**
 * Relatives can send photos and memories about an individual, without an account.
 * An editor creates a link for them, and checks everything before it is added to the tree.
 */
class ContributionsModule extends AbstractModule implements ModuleListInterface, ModuleShareInterface
{
    use ModuleListTrait;

    private const int LINK_LIFETIME = 30 * 86400;

    private const int MAX_PHOTOS = 10;

    // Protect the disk, if somebody publishes a link.
    private const int MAX_WAITING = 100;

    // Outside the media folders.
    private const string FOLDER = 'contributions';

    protected AccessLevel $access_level = AccessLevel::Member;

    public function __construct(
        private readonly MediaFileService $media_file_service,
        private readonly MessageService $message_service,
        private readonly PendingChangesService $pending_changes_service,
        private readonly RateLimitService $rate_limit_service,
        private readonly UserService $user_service,
    ) {
    }

    public function title(): string
    {
        /* I18N: Name of a module/list */
        return I18N::translate('Contributions from relatives');
    }

    public function description(): string
    {
        /* I18N: Description of the “Contributions from relatives” module */
        return I18N::translate('Relatives can send photos and memories without an account. Editors check them first.');
    }

    public function listMenuClass(): string
    {
        return 'menu-list-obje';
    }

    public function listIsEmpty(Tree $tree): bool
    {
        return !Auth::canUploadMedia($tree, Auth::user());
    }

    public function share(GedcomRecord $record): string
    {
        if ($record instanceof Individual && $record->canEdit() && Auth::canUploadMedia($record->tree(), Auth::user())) {
            return view('modules/contributions/share', ['module' => $this, 'record' => $record]);
        }

        return '';
    }

    /**
     * Contributions and links.
     */
    public function getListAction(ServerRequestInterface $request): ResponseInterface
    {
        // Editors open this page from an email.
        if (!Auth::check()) {
            return redirect(route(Login::class, ['url' => (string) $request->getUri()]));
        }

        return $this->listPage($this->checkAccess($request), '');
    }

    /**
     * Create a link.  This is the only time that we can show it, as we do not store the token.
     */
    public function postLinkAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree       = $this->checkAccess($request);
        $xref       = Validator::parsedBody($request)->isXref()->string('xref');
        $individual = Registry::individualFactory()->make($xref, $tree);
        $token      = bin2hex(random_bytes(16));

        Auth::checkEditAccess($individual);

        $this->setPreference($this->hash($token), json_encode([
            'tree'    => $tree->name(),
            'xref'    => $individual->xref(),
            'name'    => trim(strip_tags($individual->fullName())),
            'user'    => Auth::id(),
            'expires' => time() + self::LINK_LIFETIME,
        ], JSON_THROW_ON_ERROR));

        return $this->listPage($tree, route(ModuleAction::class, ['module' => $this->name(), 'action' => 'Guest', 'token' => $token]));
    }

    public function postRevokeAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree = $this->checkAccess($request);
        $link = Validator::parsedBody($request)->string('link');

        if (isset($this->links($tree)[$link])) {
            $this->deleteLink($link);
        }

        return redirect($this->actionUrl('List', $tree));
    }

    /**
     * The page for the relatives.  It must not show anything from the tree, except the name of the individual.
     * There is no tree in the URL, because visitors cannot access private trees.
     */
    public function getGuestAction(ServerRequestInterface $request): ResponseInterface
    {
        $token = Validator::queryParams($request)->string('token', '');
        $link  = $this->link($token);

        return $this->viewResponse('modules/contributions/guest', [
            'done'       => Validator::queryParams($request)->boolean('done', false),
            'link'       => $link,
            'max_photos' => self::MAX_PHOTOS,
            'title'      => $link === null ? I18N::translate('This link is no longer valid') : I18N::translate('Photos and memories of %s', $link->name),
            'tree'       => null,
            'url'        => $this->guestUrl($token),
        ]);
    }

    public function postGuestAction(ServerRequestInterface $request): ResponseInterface
    {
        $token = Validator::queryParams($request)->string('token', '');
        $link  = $this->link($token);

        if ($link === null) {
            return redirect($this->guestUrl($token));
        }

        $name    = mb_substr(trim(Validator::parsedBody($request)->string('name')), 0, 100);
        $message = mb_substr(trim(Validator::parsedBody($request)->string('message')), 0, 10000);
        $files   = array_filter($request->getUploadedFiles()['files'] ?? [], static fn ($file): bool => $file->getError() !== UPLOAD_ERR_NO_FILE);

        // People cannot see this field.
        if (Validator::parsedBody($request)->string('website') !== '') {
            return redirect($this->guestUrl($token, true));
        }

        if ($name === '' || $message === '' && $files === [] || count($files) > self::MAX_PHOTOS) {
            FlashMessages::addMessage(I18N::translate('Enter your name, and add a message or up to %s photos.', I18N::number(self::MAX_PHOTOS)), 'danger');

            return redirect($this->guestUrl($token));
        }

        $this->rate_limit_service->limitRateForSite(20, 3600, 'rate-limit-contributions');

        $filesystem = Registry::filesystem()->data();

        if (count($filesystem->listContents(self::FOLDER)->toArray()) >= self::MAX_WAITING) {
            throw new HttpTooManyRequestsException();
        }

        try {
            // Check all of them before saving the first one.
            $photos = array_values(array_map($this->media_file_service->readImage(...), $files));
        } catch (FileUploadException $exception) {
            FlashMessages::addMessage($exception->getMessage(), 'danger');

            return redirect($this->guestUrl($token));
        }

        $folder = self::FOLDER . '/' . bin2hex(random_bytes(8)) . '/';

        foreach ($photos as $number => $photo) {
            $filesystem->write($folder . $number, $photo);
        }

        $filesystem->write($folder . 'data.json', json_encode([
            'tree'    => $link->tree,
            'xref'    => $link->xref,
            'person'  => $link->name,
            'name'    => $name,
            'message' => $message,
            'photos'  => count($photos),
            'time'    => time(),
        ], JSON_THROW_ON_ERROR));

        $user = $this->user_service->find($link->user);

        if ($user instanceof UserInterface) {
            $this->message_service->deliverMessage(
                new GuestUser((new SiteUser())->email(), $name),
                $user,
                I18N::translate('Photos and memories of %s', $link->name),
                $message,
                route(ModuleAction::class, ['module' => $this->name(), 'action' => 'List', 'tree' => $link->tree]),
                Validator::attributes($request)->string('client-ip'),
            );
        }

        return redirect($this->guestUrl($token, true));
    }

    /**
     * Show a photo that is not part of the tree yet.
     */
    public function getPhotoAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree   = $this->checkAccess($request);
        $id     = Validator::queryParams($request)->string('id');
        $number = Validator::queryParams($request)->integer('number');

        $this->contribution($tree, $id);

        $path = self::FOLDER . '/' . $id . '/' . $number;

        if (!Registry::filesystem()->data()->fileExists($path)) {
            throw new HttpNotFoundException();
        }

        $content = Registry::filesystem()->data()->read($path);
        $info    = getimagesizefromstring($content);

        return response($content)
            ->withHeader('content-type', $info === false ? 'application/octet-stream' : $info['mime'])
            ->withHeader('x-content-type-options', 'nosniff')
            ->withHeader('cache-control', 'private,max-age=3600');
    }

    public function postAcceptAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree         = $this->checkAccess($request);
        $id           = Validator::parsedBody($request)->string('id');
        $contribution = $this->contribution($tree, $id);
        $individual   = Registry::individualFactory()->make($contribution->xref, $tree);
        $message      = Registry::elementFactory()->make('INDI:NOTE')->canonical(Validator::parsedBody($request)->string('message'));
        $title        = Registry::elementFactory()->make('OBJE:FILE:TITL')->canonical(Validator::parsedBody($request)->string('title'));
        $filesystem   = Registry::filesystem()->data();
        $numbers      = array_intersect(Validator::parsedBody($request)->array('photos'), array_map(strval(...), range(0, self::MAX_PHOTOS)));

        Auth::checkEditAccess($individual);

        foreach ($numbers as $number) {
            $path = self::FOLDER . '/' . $id . '/' . $number;

            if ($filesystem->fileExists($path)) {
                $file  = $this->media_file_service->saveImage($tree, $filesystem->read($path));
                $media = $tree->createMediaObject("0 @@ OBJE\n" . $this->media_file_service->createMediaFileGedcom($file, 'PHOTO', $title, ''));

                // Accept the new record to keep the filesystem synchronized with the genealogy.
                $this->pending_changes_service->acceptRecord($media);

                $individual->createFact('1 OBJE @' . $media->xref() . '@', true);
            }
        }

        if ($message !== '') {
            $individual->createFact('1 NOTE ' . strtr($message, ["\n" => "\n2 CONT "]), true);
        }

        $filesystem->deleteDirectory(self::FOLDER . '/' . $id);

        FlashMessages::addMessage(I18N::translate('The contribution has been added to %s.', '<a href="' . e($individual->url()) . '" class="alert-link">' . $individual->fullName() . '</a>'), 'success');

        return redirect($this->actionUrl('List', $tree));
    }

    public function postRejectAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree = $this->checkAccess($request);
        $id   = Validator::parsedBody($request)->string('id');

        $this->contribution($tree, $id);

        Registry::filesystem()->data()->deleteDirectory(self::FOLDER . '/' . $id);

        return redirect($this->actionUrl('List', $tree));
    }

    /**
     * @param array<string,bool|int|string> $parameters
     */
    public function actionUrl(string $action, Tree $tree, array $parameters = []): string
    {
        return route(ModuleAction::class, ['module' => $this->name(), 'action' => $action, 'tree' => $tree->name()] + $parameters);
    }

    private function guestUrl(string $token, bool $done = false): string
    {
        return route(ModuleAction::class, ['module' => $this->name(), 'action' => 'Guest', 'token' => $token] + ($done ? ['done' => 1] : []));
    }

    private function listPage(Tree $tree, string $new_link): ResponseInterface
    {
        $contributions = [];

        foreach (Registry::filesystem()->data()->listContents(self::FOLDER) as $folder) {
            $id   = substr($folder->path(), -16);
            $data = $this->readContribution($id);

            if ($data !== null && $data->tree === $tree->name()) {
                $contributions[$id] = $data;
            }
        }

        return $this->viewResponse('modules/contributions/page', [
            'contributions' => $contributions,
            'links'         => $this->links($tree),
            'module'        => $this,
            'new_link'      => $new_link,
            'title'         => $this->title(),
            'tree'          => $tree,
        ]);
    }

    private function checkAccess(ServerRequestInterface $request): Tree
    {
        $tree = Validator::attributes($request)->tree();
        $user = Validator::attributes($request)->user();

        Auth::checkComponentAccess($this, ModuleListInterface::class, $tree, $user);

        if (!Auth::canUploadMedia($tree, $user)) {
            throw new HttpForbiddenException();
        }

        return $tree;
    }

    private function contribution(Tree $tree, string $id): object
    {
        $data = $this->readContribution($id);

        if ($data === null || $data->tree !== $tree->name()) {
            throw new HttpNotFoundException();
        }

        return $data;
    }

    private function readContribution(string $id): object|null
    {
        $path = self::FOLDER . '/' . $id . '/data.json';

        // The ID is part of a path.
        if (preg_match('/^[0-9a-f]{16}$/D', $id) !== 1 || !Registry::filesystem()->data()->fileExists($path)) {
            return null;
        }

        return json_decode(Registry::filesystem()->data()->read($path), false, 4, JSON_THROW_ON_ERROR);
    }

    /**
     * Names of settings are limited to 32 characters.
     */
    private function hash(string $token): string
    {
        return substr(hash('sha256', $token), 0, 32);
    }

    private function link(string $token): object|null
    {
        $value = $this->getPreference($this->hash($token));
        $link  = $value === '' ? null : json_decode($value, false, 4, JSON_THROW_ON_ERROR);

        return $link !== null && $link->expires > time() ? $link : null;
    }

    /**
     * @return array<string,object>
     */
    private function links(Tree $tree): array
    {
        $links = [];

        foreach (DB::query()->from('module_setting')->whereEqual('module_name', $this->name())->pluck('setting_value', 'setting_name') as $name => $value) {
            $link = json_decode($value, false, 4, JSON_THROW_ON_ERROR);

            if ($link->expires <= time()) {
                $this->deleteLink((string) $name);
            } elseif ($link->tree === $tree->name()) {
                $links[$name] = $link;
            }
        }

        return $links;
    }

    private function deleteLink(string $name): void
    {
        DB::query(table: 'module_setting')->whereEqual('module_name', $this->name())->whereEqual('setting_name', $name)->delete();
    }
}
