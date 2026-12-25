<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooStockLocations\Wp;

use WC_Cache_Helper;
use WC_Order_Item_Product;
use WC_Product;
use WooStockLocations\StockLevels;
use wpdb;

/**
 * Orders take their stock from the right locations. WooCommerce notes on each line how many units it took from the
 * stock, and saves the line whenever that changes: a new order, a cancellation, a refund that restocks, a line edited or
 * removed in the admin or over the REST API. So after every save of a line, what it holds from the locations is made equal
 * to that number: more is taken from the sellable locations in priority order, and what comes back goes where it came from.
 * Levels are read and written straight in the database, one line at a time per product, so that two orders at once don't
 * undo each other and WooCommerce's own stock update isn't overwritten by a second product save.
 */
final class Orders
{
    /** Order item meta: the units this line holds, by location key, as JSON. */
    private const ALLOCATION = '_wcsl_allocation';
    /** WooCommerce's own: how many units of the stock this line holds. */
    private const REDUCED = '_reduced_stock';
    private const LOCK_SECONDS = 10;

    public static function register(): void
    {
        add_action('woocommerce_after_order_item_object_save', self::settle(...), 10, 1);
    }

    public static function settle(mixed $item): void
    {
        if (!$item instanceof WC_Order_Item_Product) {
            return;
        }
        $reduced = $item->get_meta(self::REDUCED);
        $units = is_numeric($reduced) ? max(0, (int) $reduced) : 0;
        $held = self::allocation($item->get_meta(self::ALLOCATION));
        $product = array_sum($held) === $units ? null : $item->get_product();
        if (!$product instanceof WC_Product) {
            return;
        }
        // A variation can share its parent's stock, and then its levels are the parent's too.
        $now = self::move($product->get_stock_managed_by_id(), $held, $units);
        if ($now === $held) {
            return;
        }
        if ($now === []) {
            $item->delete_meta_data(self::ALLOCATION);
        } else {
            $item->update_meta_data(self::ALLOCATION, (string) wp_json_encode($now));
        }
        $item->save_meta_data();
    }

    /**
     * Takes from the product's levels, or gives back to them, until a line that holds $held holds $units.
     *
     * @param array<string, int> $held by location key
     * @return array<string, int> what the line holds now; the same when the product keeps no stock by location
     */
    private static function move(int $productId, array $held, int $units): array
    {
        global $wpdb;
        if (!$wpdb instanceof wpdb) {
            return $held;
        }
        $lock = "{$wpdb->prefix}wcsl_{$productId}";
        // MySQL answers 0 when somebody else still has it, and NULL for an error.
        if (in_array($wpdb->get_var((string) $wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_SECONDS)), [null, '0'], true)) {
            wc_get_logger()->error("The stock by location of product {$productId} was busy; an order's units weren't taken from it.", ['source' => 'wp-woo-stock-locations']);

            return $held;
        }
        try {
            $json = self::stored($wpdb, $productId, StockLocations::LEVELS);
            if ($json === null || $json === '') {
                return $held;
            }
            $levels = StockLevels::fromJson($json);
            $locations = StockLocations::locations();
            $change = $units - (int) array_sum($held);
            if ($change < 0) {
                $back = StockLevels::returned($held, -$change);
                $after = $levels->change($back, 1);
                $now = array_filter((new StockLevels($held))->change($back)->levels);
            } else {
                // A line from before the product kept stock by location: its units were never in these levels.
                if ($held === [] && $levels->sellable($locations) - (int) self::stored($wpdb, $productId, '_stock') < $change) {
                    return $held;
                }
                $taken = $levels->allocate($locations, $change);
                $after = $levels->change($taken);
                $now = $held;
                foreach ($taken as $key => $count) {
                    $now[$key] = ($now[$key] ?? 0) + $count;
                }
            }
            if (!$after->equals($levels)) {
                $wpdb->update($wpdb->postmeta, ['meta_value' => $after->toJson()], ['post_id' => $productId, 'meta_key' => StockLocations::LEVELS]);
            }
        } finally {
            $wpdb->query((string) $wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        wp_cache_delete($productId, 'post_meta');
        WC_Cache_Helper::invalidate_cache_group("object_{$productId}"); // WooCommerce's own copy of the meta
        clean_post_cache($productId);

        return $now;
    }

    /** A product's meta as it is in the database at this moment, past every cache. */
    private static function stored(wpdb $wpdb, int $productId, string $key): ?string
    {
        return $wpdb->get_var((string) $wpdb->prepare('SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s', $wpdb->postmeta, $productId, $key));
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
}
