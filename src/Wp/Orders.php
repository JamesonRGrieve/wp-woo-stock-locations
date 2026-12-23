<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooStockLocations\Wp;

use WC_Order_Item_Product;
use WC_Product;
use WooStockLocations\StockLevels;

/**
 * Online orders take their stock from the right locations. After WooCommerce reduces a line's stock (its
 * quantity is already the sellable sum less the line), the line's units are taken from the sellable locations
 * in priority order and recorded on the line; when WooCommerce restores the line's stock (a cancellation or
 * refund), the same units go back to the same locations. Levels are written straight to the product's meta, so
 * WooCommerce's own stock update isn't overwritten by a second product save.
 */
final class Orders
{
    public const ALLOCATION = '_wcsl_allocation';

    public static function register(): void
    {
        add_action('woocommerce_reduce_order_item_stock', self::take(...), 10, 2);
        add_action('woocommerce_restore_order_item_stock', self::giveBack(...), 10, 1);
    }

    /** @param mixed $change WooCommerce's ['product' => …, 'from' => …, 'to' => …] */
    public static function take(mixed $item, mixed $change): void
    {
        $product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
        $levels = $product instanceof WC_Product ? StockLocations::levels($product) : null;
        if (!$item instanceof WC_Order_Item_Product || !$product instanceof WC_Product || $levels === null || $item->get_meta(self::ALLOCATION) !== '') {
            return;
        }
        $from = is_array($change) && is_numeric($change['from'] ?? null) ? (int) $change['from'] : null;
        $to = is_array($change) && is_numeric($change['to'] ?? null) ? (int) $change['to'] : null;
        $units = $from !== null && $to !== null ? $from - $to : $item->get_quantity();
        $allocation = $levels->allocate(StockLocations::locations(), $units);
        if ($allocation === []) {
            return;
        }
        self::write($product->get_id(), $levels->change($allocation));
        $item->update_meta_data(self::ALLOCATION, (string) wp_json_encode($allocation));
        $item->save_meta_data();
    }

    public static function giveBack(mixed $item): void
    {
        $product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
        $levels = $product instanceof WC_Product ? StockLocations::levels($product) : null;
        if (!$item instanceof WC_Order_Item_Product || !$product instanceof WC_Product || $levels === null) {
            return;
        }
        $allocation = self::allocation($item->get_meta(self::ALLOCATION));
        if ($allocation === []) {
            return;
        }
        self::write($product->get_id(), $levels->change($allocation, 1));
        $item->delete_meta_data(self::ALLOCATION);
        $item->save_meta_data();
    }

    /** @return array<string, int> */
    private static function allocation(mixed $json): array
    {
        $data = is_string($json) && $json !== '' ? json_decode($json, true) : null;
        $allocation = [];
        foreach (is_array($data) ? $data : [] as $key => $units) {
            if (is_int($units)) {
                $allocation[(string) $key] = $units;
            }
        }

        return $allocation;
    }

    private static function write(int $productId, StockLevels $levels): void
    {
        update_post_meta($productId, StockLocations::LEVELS, wp_slash($levels->toJson()));
        wp_cache_delete($productId, 'post_meta');
    }
}
