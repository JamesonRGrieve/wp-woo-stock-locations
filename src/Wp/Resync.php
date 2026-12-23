<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooStockLocations\Wp;

use WC_Product;

/**
 * After the locations change (one stops being sellable, say), every product keeping stock by location gets its
 * stock quantity recalculated, in Action Scheduler batches.
 */
final class Resync
{
    public const ACTION = 'wcsl_resync';
    private const GROUP = 'wp-woo-stock-locations';
    private const BATCH = 100;

    public static function register(): void
    {
        add_action(self::ACTION, self::run(...));
    }

    public static function schedule(int $page = 1): void
    {
        if (function_exists('as_enqueue_async_action')) {
            as_enqueue_async_action(self::ACTION, ['page' => $page], self::GROUP);
        } else {
            self::run($page);
        }
    }

    public static function run(mixed $page = 1): void
    {
        $page = is_int($page) && $page > 0 ? $page : 1;
        $ids = get_posts([
            'post_type' => ['product', 'product_variation'],
            'post_status' => 'any',
            'meta_key' => StockLocations::LEVELS,
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'ASC',
            'posts_per_page' => self::BATCH,
            'paged' => $page,
            'no_found_rows' => true,
        ]);
        foreach ($ids as $id) {
            $product = wc_get_product($id);
            $levels = $product instanceof WC_Product ? StockLocations::levels($product) : null;
            if ($product instanceof WC_Product && $levels !== null && StockLocations::apply($product, $levels)) {
                $product->save();
            }
        }
        if (count($ids) === self::BATCH) {
            self::schedule($page + 1);
        }
    }
}
