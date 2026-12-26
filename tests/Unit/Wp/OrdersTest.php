<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooStockLocations\Tests\Unit\Wp;

use WooStockLocations\Location;
use WooStockLocations\Locations;
use WooStockLocations\StockLevels;
use WooStockLocations\Wp\StockLocations;

final class OrdersTest extends ShopTestCase
{
    private static function mug(int $east, int $west): int
    {
        StockLocations::setLocations(new Locations([
            new Location('east', 'East warehouse'),
            new Location('west', 'West warehouse'),
            new Location('shop', 'Main St shop', sellable: false, shown: true),
        ]));
        $id = self::product('Mug', '10');
        StockLocations::set($id, new StockLevels(['east' => $east, 'west' => $west, 'shop' => 3]));

        return $id;
    }

    /** @return array{int, int, int|null} what is in the east, in the west, and in WooCommerce's stock */
    private static function left(int $id): array
    {
        $levels = StockLocations::levels(self::read($id));
        self::assertNotNull($levels);

        return [$levels->at('east'), $levels->at('west'), self::read($id)->get_stock_quantity()];
    }

    private static function sold(int $id, int $units): \WC_Order
    {
        self::add($id, $units);
        $order = self::placed();
        $order->update_status('processing');
        self::cart()->empty_cart();

        return self::reread($order->get_id());
    }

    public function testAnOrderTakesFromTheFirstLocationAndGivesBack(): void
    {
        $mug = self::mug(2, 5);
        self::assertSame([2, 5, 7], self::left($mug));
        $order = self::sold($mug, 3);
        self::assertSame([0, 4, 4], self::left($mug));
        $order->update_status('cancelled');
        self::assertSame([2, 5, 7], self::left($mug));
    }

    public function testARefundThatRestocksReachesTheLocations(): void
    {
        $mug = self::mug(2, 5);
        $order = self::sold($mug, 3);
        wc_create_refund(['order_id' => $order->get_id(), 'amount' => 10, 'restock_items' => true, 'line_items' => [
            (int) array_key_first($order->get_items()) => ['qty' => 1, 'refund_total' => 10],
        ]]);
        self::assertSame(5, array_sum(array_slice(self::left($mug), 0, 2)));
        self::assertSame(5, self::left($mug)[2]);
        self::reread($order->get_id())->update_status('cancelled');
        self::assertSame([2, 5, 7], self::left($mug));
    }

    public function testAProductWithoutLocationsIsLeftAlone(): void
    {
        $plain = self::product('Plain mug', '10', 4);
        self::sold($plain, 1);

        self::assertSame(3, self::read($plain)->get_stock_quantity());
        self::assertNull(StockLocations::levels(self::read($plain)));
    }

    /** One of several orders paid at the same moment. */
    public static function pay(int $product): int
    {
        $order = new \WC_Order();
        $order->add_product(self::read($product), 1);
        $order->save();
        $order->update_status('processing');

        return $order->get_id();
    }

    public function testOrdersAtTheSameMomentLoseNoUnit(): void
    {
        $mug = self::mug(2, 5);
        self::assertCount(6, array_filter(Together::run(6, [self::class, 'pay'], [$mug]), is_int(...)));

        clean_post_cache($mug);
        self::assertSame([0, 1, 1], self::left($mug));
    }
}
