<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooStockLocations\Wp;

use WC_Product;
use WooStockLocations\Locations;
use WooStockLocations\Read;
use WooStockLocations\StockLevels;

/**
 * The plugin's PHP API: the store's locations, and each product's (or variation's) stock at them. A product with
 * levels manages its stock, and its WooCommerce stock quantity is the sum at sellable locations, so everything
 * else in WooCommerce (stock status, the cart's checks, reports) keeps working. Writes are idempotent: applying
 * what is already there changes and saves nothing.
 *
 * ```php
 * use WooStockLocations\Location;
 * use WooStockLocations\Locations;
 * use WooStockLocations\StockLevels;
 * use WooStockLocations\Wp\StockLocations;
 *
 * StockLocations::setLocations(new Locations([
 *     new Location('warehouse', 'Warehouse'),
 *     new Location('main-st', 'Main St shop', sellable: false, shown: true),
 * ]));
 * StockLocations::set($productId, new StockLevels(['warehouse' => 40, 'main-st' => 3]));
 * ```
 */
final class StockLocations
{
    public const OPTION = 'wcsl_locations';
    public const LEVELS = '_wcsl_levels';

    public static function locations(): Locations
    {
        return Locations::fromJson(get_option(self::OPTION, ''));
    }

    /** Replaces the store's locations; returns whether they changed (products' stock is then recalculated in the background). */
    public static function setLocations(Locations $locations): bool
    {
        if (self::locations()->equals($locations)) {
            return false;
        }
        update_option(self::OPTION, $locations->toJson(), false);
        Resync::schedule();

        return true;
    }

    /** The product's levels; null when it doesn't keep stock by location. */
    public static function levels(WC_Product $product): ?StockLevels
    {
        $json = Read::string($product->get_meta(self::LEVELS, true, 'edit')) ?? '';

        return $json !== '' ? StockLevels::fromJson($json) : null;
    }

    /**
     * Sets (or with null, stops) stock by location on the product object without saving it; returns whether
     * anything changed. With levels, the product manages stock and its quantity is the sellable sum.
     */
    public static function apply(WC_Product $product, ?StockLevels $levels): bool
    {
        $current = self::levels($product);
        if ($levels === null) {
            if ($current === null) {
                return false;
            }
            $product->delete_meta_data(self::LEVELS);

            return true;
        }
        $sellable = $levels->sellable(self::locations());
        $changed = $current === null || !$current->equals($levels);
        if ($changed) {
            $product->update_meta_data(self::LEVELS, $levels->toJson());
        }
        if (!$product->get_manage_stock('edit')) {
            $product->set_manage_stock(true);
            $changed = true;
        }
        if ($product->get_stock_quantity('edit') !== $sellable) {
            $product->set_stock_quantity($sellable);
            $changed = true;
        }

        return $changed;
    }

    /**
     * Sets (or with null, stops) a product's stock by location and saves it when it changed; returns whether it saved.
     *
     * @api
     */
    public static function set(int $productId, ?StockLevels $levels): bool
    {
        $product = wc_get_product($productId);
        if (!$product instanceof WC_Product || !self::apply($product, $levels)) {
            return false;
        }
        $product->save();

        return true;
    }
}
