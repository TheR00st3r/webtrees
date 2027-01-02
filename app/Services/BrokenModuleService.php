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

use Error;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Exceptions\NotFoundInContainerException;
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Webtrees;
use InvalidArgumentException;
use Throwable;

use function array_column;
use function array_key_exists;
use function basename;
use function dirname;
use function e;
use function error_get_last;
use function filemtime;
use function header;
use function headers_sent;
use function http_response_code;
use function in_array;
use function is_file;
use function preg_match;
use function realpath;
use function register_shutdown_function;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtok;
use function substr;

use const E_COMPILE_ERROR;
use const E_CORE_ERROR;
use const E_ERROR;
use const PHP_SAPI;

/**
 * Custom modules that were written for another version of webtrees can break every page.
 * Switch them off for a while, so that the rest of the website keeps working.
 */
class BrokenModuleService
{
    // Try again after this time.  Visitors do not notice this, because the page reloads itself.
    private const int TTL = 86400;

    // The messages of PHP and webtrees when something was renamed or removed.
    private const string INCOMPATIBLE = '/not found|does not exist|cannot make|undefined (method|function|constant)|abstract method/i';

    // These throw exceptions on behalf of the code that calls them.
    private const array HELPERS = ['app/Container.php', 'app/Http/Routing/RouteCollection.php', 'app/Http/Routing/UrlGenerator.php', 'app/Factories/RouteFactory.php', 'app/Helpers/functions.php'];

    // The module that is loading now.
    private static string $loading = '';

    private static bool $registered = false;

    /** @var array<string,mixed> */
    private static array $loaded = [];

    /**
     * Load a module.
     *
     * @return mixed
     */
    public function load(string $filename)
    {
        $folder = basename(dirname($filename));
        $error  = $this->error($folder);

        if ($error !== '') {
            $this->tellAdministrator($folder, $error);

            return null;
        }

        // Some errors, such as an incompatible function signature, cannot be caught.
        if (!self::$registered) {
            self::$registered = true;
            register_shutdown_function($this->shutdown(...));
        }

        // An error can make us load the modules again, but PHP cannot declare a class twice.
        if (array_key_exists($filename, self::$loaded)) {
            return self::$loaded[$filename];
        }

        self::$loading = $folder;

        try {
            self::$loaded[$filename] = self::include($filename);

            return self::$loaded[$filename];
        } catch (Throwable $exception) {
            $this->tellAdministrator($folder, $exception->getMessage());

            return null;
        } finally {
            self::$loading = '';
        }
    }

    /**
     * Use a static scope, to prevent the module from modifying local or object variables.
     *
     * @return mixed
     */
    private static function include(string $filename)
    {
        return include $filename;
    }

    /**
     * Did a module stop a page of webtrees, because it needs another version?  If so, switch it off.
     */
    public function handleException(Throwable $exception): bool
    {
        $folder = $this->incompatibleModule($exception);

        if ($folder === '' || $this->error($folder) !== '') {
            return false;
        }

        return $this->switchOff($folder, $exception->getMessage());
    }

    /**
     * The error that a module caused, or an empty string.
     */
    public function error(string $folder): string
    {
        $cache = Registry::cache()->file();
        $key   = $this->cacheKey($folder);

        return $cache->has($key) ? $cache->remember($key, static fn (): string => '', self::TTL) : '';
    }

    public function tellAdministrator(string $folder, string $error): void
    {
        if (Auth::isAdmin()) {
            $message = I18N::translate('The module “%s” does not work with this version of webtrees, so it has been switched off.', $folder);
            FlashMessages::addMessage(e($message) . '<br><small>' . e((string) strtok($error, "\n")) . '</small>', 'danger');
        }
    }

    private function switchOff(string $folder, string $error): bool
    {
        Registry::cache()->file()->remember($this->cacheKey($folder), static fn (): string => $error, self::TTL);

        // Do not reload the page forever if we cannot write to the cache.
        return $this->error($folder) !== '';
    }

    /**
     * A new version of the module gets a new chance.
     */
    private function cacheKey(string $folder): string
    {
        $filename = Webtrees::MODULES_DIR . $folder . '/module.php';

        return 'broken-module-' . $folder . '-' . (is_file($filename) ? filemtime($filename) : '');
    }

    private function incompatibleModule(Throwable $exception): string
    {
        $is_incompatible = $exception instanceof Error || $exception instanceof NotFoundInContainerException || $exception instanceof InvalidArgumentException;

        if (!$is_incompatible || preg_match(self::INCOMPATIBLE, $exception->getMessage()) !== 1) {
            return '';
        }

        $root    = str_replace('\\', '/', (string) realpath(Webtrees::ROOT_DIR)) . '/';
        $modules = $root . Webtrees::MODULES_PATH;

        foreach ([$exception->getFile(), ...array_column($exception->getTrace(), 'file')] as $file) {
            $file = str_replace('\\', '/', $file);

            if (str_starts_with($file, $modules)) {
                return (string) strtok(substr($file, strlen($modules)), '/');
            }

            if (!in_array(str_replace($root, '', $file), self::HELPERS, true)) {
                return '';
            }
        }

        return '';
    }

    private function shutdown(): void
    {
        $error = error_get_last();

        if (self::$loading === '' || $error === null || !in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            return;
        }

        if ($this->switchOff(self::$loading, $error['message']) && PHP_SAPI !== 'cli' && !headers_sent()) {
            // The module is not loaded next time.
            http_response_code(503);
            header('Refresh: 0');
        }
    }
}
