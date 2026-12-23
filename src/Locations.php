<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooStockLocations;

use InvalidArgumentException;
use JsonException;

/**
 * The store's locations, in priority order: an online order takes stock from the first sellable location that
 * has it. Stored as one JSON option.
 */
final readonly class Locations
{
    /** @var list<Location> */
    public array $locations;

    /** @param list<Location> $locations */
    public function __construct(array $locations)
    {
        $keys = array_map(static fn(Location $location): string => $location->key, $locations);
        if (count(array_unique($keys)) !== count($keys)) {
            throw new InvalidArgumentException('Two locations have the same key.');
        }
        $this->locations = $locations;
    }

    public function get(string $key): ?Location
    {
        foreach ($this->locations as $location) {
            if ($location->key === $key) {
                return $location;
            }
        }

        return null;
    }

    /** @return list<Location> */
    public function sellable(): array
    {
        return array_values(array_filter($this->locations, static fn(Location $location): bool => $location->sellable));
    }

    public function equals(self $other): bool
    {
        return $this->toJson() === $other->toJson();
    }

    public function toJson(): string
    {
        return json_encode(
            array_map(static fn(Location $location): array => $location->toArray(), $this->locations),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        );
    }

    /** The locations stored by toJson(); none when the value is empty or unreadable. */
    public static function fromJson(mixed $json): self
    {
        try {
            $data = is_string($json) && $json !== '' ? json_decode($json, true, 8, JSON_THROW_ON_ERROR) : [];
        } catch (JsonException) {
            $data = [];
        }
        $locations = [];
        foreach (is_array($data) ? $data : [] as $raw) {
            $location = Location::fromArray($raw);
            if ($location !== null && !in_array($location->key, array_map(static fn(Location $l): string => $l->key, $locations), true)) {
                $locations[] = $location;
            }
        }

        return new self($locations);
    }
}
