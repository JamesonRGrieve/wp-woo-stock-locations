<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooStockLocations;

use JsonException;

/**
 * A product's (or variation's) stock at each location, by location key. A location with no level holds none.
 * Levels may go below zero (backorders taken against a location). Stored as JSON product meta.
 */
final readonly class StockLevels
{
    /** @var array<string, int> */
    public array $levels;

    /** @param array<int|string, int> $levels by location key (PHP turns numeric keys into ints) */
    public function __construct(array $levels = [])
    {
        $byKey = [];
        foreach ($levels as $key => $count) {
            $byKey[(string) $key] = $count;
        }
        ksort($byKey, SORT_STRING);
        $this->levels = $byKey;
    }

    public function at(string $key): int
    {
        return $this->levels[$key] ?? 0;
    }

    /** What the online store can sell: the sum over sellable locations (stock at unknown locations isn't). */
    public function sellable(Locations $locations): int
    {
        return array_sum(array_map(fn(Location $location): int => $this->at($location->key), $locations->sellable()));
    }

    /**
     * Where an online order of $quantity takes its stock from: sellable locations in priority order, each giving
     * what it has; whatever no location has (a backorder) comes from the first sellable location. Empty when no
     * location is sellable.
     *
     * @return array<string, int> units by location key
     */
    public function allocate(Locations $locations, int $quantity): array
    {
        $sellable = $locations->sellable();
        if ($sellable === [] || $quantity <= 0) {
            return [];
        }
        $taken = [];
        $left = $quantity;
        foreach ($sellable as $location) {
            $take = min($left, max(0, $this->at($location->key)));
            if ($take > 0) {
                $taken[$location->key] = $take;
                $left -= $take;
            }
        }
        if ($left > 0) {
            $first = $sellable[0]->key;
            $taken[$first] = ($taken[$first] ?? 0) + $left;
        }

        return $taken;
    }

    /**
     * Which of the units a line holds go back when it gives up $units: from the location it took from last.
     *
     * @param array<string, int> $held by location key, in the order they were taken
     * @return array<string, int> by location key
     */
    public static function returned(array $held, int $units): array
    {
        $back = [];
        foreach (array_reverse($held, true) as $key => $count) {
            $give = min($units, $count);
            if ($give > 0) {
                $back[$key] = $give;
                $units -= $give;
            }
        }

        return $back;
    }

    /**
     * These levels with the given units taken away (or, with $sign = 1, given back).
     *
     * @param array<string, int> $units
     */
    public function change(array $units, int $sign = -1): self
    {
        $levels = $this->levels;
        foreach ($units as $key => $count) {
            $levels[$key] = ($levels[$key] ?? 0) + $sign * $count;
        }

        return new self($levels);
    }

    public function equals(self $other): bool
    {
        return $this->levels === $other->levels;
    }

    public function toJson(): string
    {
        return json_encode((object) $this->levels, JSON_THROW_ON_ERROR);
    }

    /** The levels stored by toJson(); none when the value is empty or unreadable. */
    public static function fromJson(mixed $json): self
    {
        try {
            $data = is_string($json) && $json !== '' ? json_decode($json, true, 4, JSON_THROW_ON_ERROR) : [];
        } catch (JsonException) {
            $data = [];
        }
        $levels = [];
        foreach (is_array($data) ? $data : [] as $key => $count) {
            // A numeric location key ("12345") comes back from JSON as an integer array key.
            if (is_int($count)) {
                $levels[(string) $key] = $count;
            }
        }

        return new self($levels);
    }
}
