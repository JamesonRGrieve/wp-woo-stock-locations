<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooStockLocations;

use InvalidArgumentException;

/**
 * A place stock is kept: a warehouse, a shop, a source's location. Its key is stable (a source's location ID,
 * or one the admin gives). Stock at a sellable location counts toward what the online store can sell and is
 * where online orders take it from; a shown location is listed on product pages with its stock (in-store
 * availability).
 */
final readonly class Location
{
    public function __construct(
        public string $key,
        public string $name,
        public bool $sellable = true,
        public bool $shown = false,
    ) {
        if (preg_match('/^[a-z0-9_-]{1,64}$/', $key) !== 1) {
            throw new InvalidArgumentException("A location key is 1–64 lowercase letters, digits, - or _, got \"{$key}\".");
        }
        if (trim($name) === '') {
            throw new InvalidArgumentException("The location \"{$key}\" needs a name.");
        }
    }

    /** @return array{key: string, name: string, sellable: bool, shown: bool} */
    public function toArray(): array
    {
        return ['key' => $this->key, 'name' => $this->name, 'sellable' => $this->sellable, 'shown' => $this->shown];
    }

    public static function fromArray(mixed $value): ?self
    {
        $stored = Read::array($value);
        $key = Read::string($stored['key'] ?? null);
        $name = Read::string($stored['name'] ?? null);
        if ($key === null || $name === null) {
            return null;
        }
        try {
            return new self($key, $name, ($stored['sellable'] ?? true) !== false, ($stored['shown'] ?? false) === true);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
