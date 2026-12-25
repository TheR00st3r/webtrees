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

namespace Fisharebest\Webtrees;

use Closure;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

use function array_key_exists;

/**
 * Keep items in memory until the end of the request.
 * Pages such as large charts ask for hundreds of thousands of items, so do not use the symfony library for these.
 */
class ArrayCache extends Cache
{
    /** @var array<mixed> */
    private array $items = [];

    public function __construct()
    {
        // The parent needs a symfony cache.  It is not used.
        parent::__construct(new ArrayAdapter());
    }

    /**
     * @template T
     *
     * @param Closure(): T $closure
     *
     * @return T
     */
    public function remember(string $key, Closure $closure, int|null $ttl = null)
    {
        if (array_key_exists($key, $this->items)) {
            return $this->items[$key];
        }

        return $this->items[$key] = $closure();
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->items);
    }

    public function forget(string $key): void
    {
        unset($this->items[$key]);
    }
}
