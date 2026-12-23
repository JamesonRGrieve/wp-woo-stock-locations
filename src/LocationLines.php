<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooStockLocations;

use InvalidArgumentException;

/**
 * The admin's text form of the locations, one per line in priority order: `key | Name[ | flags]`, the flags
 * being `not sellable` and `shown`, comma-separated, e.g. `main-st | Main St shop | not sellable, shown`.
 */
final class LocationLines
{
    public const NOT_SELLABLE = 'not sellable';
    public const SHOWN = 'shown';

    /** @throws InvalidArgumentException naming the first line that can't be read */
    public static function parse(string $text): Locations
    {
        $locations = [];
        foreach (preg_split('/\R/', $text) ?: [] as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $number = $index + 1;
            $parts = array_map(trim(...), explode('|', $line));
            $flags = array_values(array_filter(array_map(trim(...), explode(',', $parts[2] ?? '')), static fn(string $flag): bool => $flag !== ''));
            $unknown = array_diff($flags, [self::NOT_SELLABLE, self::SHOWN]);
            if (count($parts) < 2 || count($parts) > 3 || $unknown !== []) {
                throw new InvalidArgumentException("Line {$number} isn't \"key | Name\" or \"key | Name | not sellable, shown\": {$line}");
            }
            try {
                $locations[] = new Location($parts[0], $parts[1], !in_array(self::NOT_SELLABLE, $flags, true), in_array(self::SHOWN, $flags, true));
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException("Line {$number}: {$e->getMessage()}", 0, $e);
            }
        }

        return new Locations($locations);
    }

    public static function format(Locations $locations): string
    {
        return implode("\n", array_map(static function (Location $location): string {
            $flags = array_filter([$location->sellable ? '' : self::NOT_SELLABLE, $location->shown ? self::SHOWN : '']);

            return "{$location->key} | {$location->name}" . ($flags === [] ? '' : ' | ' . implode(', ', $flags));
        }, $locations->locations));
    }
}
