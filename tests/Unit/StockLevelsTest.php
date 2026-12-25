<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooStockLocations\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WooStockLocations\Location;
use WooStockLocations\LocationLines;
use WooStockLocations\Locations;
use WooStockLocations\StockLevels;

final class StockLevelsTest extends TestCase
{
    private static function store(): Locations
    {
        return new Locations([
            new Location('east', 'East warehouse'),
            new Location('west', 'West warehouse'),
            new Location('main-st', 'Main St shop', sellable: false, shown: true),
        ]);
    }

    public function testSellableIsTheSumAtSellableLocations(): void
    {
        $levels = new StockLevels(['east' => 2, 'west' => 5, 'main-st' => 9, 'gone' => 4]);

        self::assertSame(7, $levels->sellable(self::store()), 'the shop and an unknown location are not sold online');
    }

    public function testAllocatesInPriorityOrderAndBackordersAtTheFirst(): void
    {
        $levels = new StockLevels(['east' => 2, 'west' => 5, 'main-st' => 9]);

        self::assertSame(['east' => 2, 'west' => 1], $levels->allocate(self::store(), 3));
        self::assertSame(['east' => 4, 'west' => 5], $levels->allocate(self::store(), 9), 'two short: backordered at the first');
        self::assertSame([], $levels->allocate(new Locations([new Location('shop', 'Shop', false)]), 1), 'nowhere sellable');
        self::assertSame(['west' => 1], (new StockLevels(['east' => -1, 'west' => 3]))->allocate(self::store(), 1), 'a location below zero gives nothing');
    }

    public function testTakingAndGivingBackAreSymmetric(): void
    {
        $levels = new StockLevels(['east' => 2, 'west' => 5]);
        $taken = $levels->change(['east' => 4, 'west' => 5]);

        self::assertSame(['east' => -2, 'west' => 0], $taken->levels);
        self::assertTrue($levels->equals($taken->change(['east' => 4, 'west' => 5], 1)));
    }

    public function testUnitsGoBackWhereTheyWereTakenLast(): void
    {
        self::assertSame(['west' => 1], StockLevels::returned(['east' => 2, 'west' => 3], 1));
        self::assertSame(['west' => 3, 'east' => 1], StockLevels::returned(['east' => 2, 'west' => 3], 4));
        self::assertSame(['east' => 2], StockLevels::returned(['east' => 2], 9), 'no more than it holds');
    }

    public function testRoundTripsThroughJson(): void
    {
        $levels = new StockLevels(['west' => 5, '12345' => 3, 'east' => 2]);

        self::assertTrue($levels->equals(StockLevels::fromJson($levels->toJson())), 'numeric keys survive JSON');
        self::assertSame([], StockLevels::fromJson('nope')->levels);
        self::assertSame('{}', (new StockLevels())->toJson());
        self::assertTrue(self::store()->equals(Locations::fromJson(self::store()->toJson())));
        self::assertSame([], Locations::fromJson('')->locations);
    }

    public function testLocationLinesRoundTrip(): void
    {
        $text = "east | East warehouse\nwest | West warehouse\nmain-st | Main St shop | not sellable, shown";

        self::assertTrue(self::store()->equals(LocationLines::parse($text . "\n\n")));
        self::assertSame($text, LocationLines::format(self::store()));
    }

    public function testRefusesUnreadableLocations(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Line 2');
        LocationLines::parse("east | East\nwest | West | hidden");
    }

    public function testRefusesTheSameKeyTwice(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Locations([new Location('a', 'A'), new Location('a', 'B')]);
    }
}
