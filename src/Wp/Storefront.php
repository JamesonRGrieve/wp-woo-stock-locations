<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooStockLocations\Wp;

use WC_Product;
use WC_Product_Variation;

/**
 * In-store availability: under a product's stock text, each shown location that has it in stock, with how many
 * (e.g. "Main St shop: 3 in stock"). A variation lists its own.
 */
final class Storefront
{
    private const DOMAIN = 'wp-woo-stock-locations';

    public static function register(): void
    {
        add_filter('woocommerce_get_stock_html', self::stockHtml(...), 20, 2);
        add_filter('woocommerce_available_variation', self::variation(...), 20, 3);
    }

    public static function stockHtml(mixed $html, mixed $product): mixed
    {
        return is_string($html) && $product instanceof WC_Product && !$product instanceof WC_Product_Variation ? $html . self::list($product) : $html;
    }

    /**
     * @return array<array-key, mixed>|mixed
     */
    public static function variation(mixed $data, mixed $product, mixed $variation): mixed
    {
        if (!is_array($data) || !$variation instanceof WC_Product_Variation) {
            return $data;
        }
        $availability = is_string($data['availability_html'] ?? null) ? $data['availability_html'] : '';
        $data['availability_html'] = $availability . self::list($variation);

        return $data;
    }

    private static function list(WC_Product $product): string
    {
        $levels = StockLocations::levels($product);
        if ($levels === null) {
            return '';
        }
        $rows = '';
        foreach (StockLocations::locations()->locations as $location) {
            $count = $levels->at($location->key);
            if ($location->shown && $count > 0) {
                $rows .= '<li>' . esc_html(sprintf(
                    /* translators: 1: location name, 2: units in stock there */
                    _n('%1$s: %2$d in stock', '%1$s: %2$d in stock', $count, self::DOMAIN),
                    $location->name,
                    $count,
                )) . '</li>';
            }
        }

        return $rows === '' ? '' : '<ul class="wcsl-locations">' . $rows . '</ul>';
    }
}
