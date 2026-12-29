<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooStockLocations\Wp;

use InvalidArgumentException;
use WC_Admin_Meta_Boxes;
use WC_Product;
use WC_Product_Variation;
use WooStockLocations\LocationLines;
use WooStockLocations\Read;
use WooStockLocations\StockLevels;
use WP_Post;

/**
 * The admin side: WooCommerce → Stock locations edits the locations (one per line, LocationLines), and the
 * product editor's Inventory tab (and each variation's panel) has a stock field per location. Leaving every
 * location's field empty stops stock by location for that product; its WooCommerce stock is then edited as usual.
 */
final class Admin
{
    private const DOMAIN = 'wp-woo-stock-locations';
    private const PAGE = 'wcsl-locations';
    private const FIELD = 'wcsl_level';
    /** The levels the editor was opened with, so that saving it doesn't undo an order that came in meanwhile. */
    private const BEFORE = 'wcsl_before';
    private const NONCE = 'wcsl_locations';

    public static function register(): void
    {
        add_action('admin_menu', self::menu(...), 60);
        add_action('woocommerce_product_options_stock_fields', self::productFields(...));
        add_action('woocommerce_admin_process_product_object', self::saveProduct(...));
        add_action('woocommerce_variation_options_inventory', self::variationFields(...), 10, 3);
        add_action('woocommerce_admin_process_variation_object', self::saveVariation(...), 10, 2);
    }

    public static function menu(): void
    {
        add_submenu_page('woocommerce', __('Stock locations', self::DOMAIN), __('Stock locations', self::DOMAIN), 'manage_woocommerce', self::PAGE, self::page(...));
    }

    public static function page(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        $error = null;
        if (isset($_POST['wcsl_locations'])) {
            check_admin_referer(self::NONCE);
            $text = Read::string(wp_unslash($_POST['wcsl_locations'])) ?? '';
            try {
                StockLocations::setLocations(LocationLines::parse($text));
            } catch (InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }
        echo '<div class="wrap"><h1>' . esc_html__('Stock locations', self::DOMAIN) . '</h1>';
        if ($error !== null) {
            echo '<div class="notice notice-error"><p>' . esc_html($error) . '</p></div>';
        }
        echo '<p>' . esc_html__('One per line, in the order online orders take stock: key | Name | flags. Flags: "not sellable" (its stock isn\'t sold online), "shown" (listed on product pages with its stock). Products\' stock is recalculated in the background after a change.', self::DOMAIN) . '</p>';
        echo '<form method="post">';
        wp_nonce_field(self::NONCE);
        echo '<textarea name="wcsl_locations" rows="10" class="large-text code">' . esc_textarea(LocationLines::format(StockLocations::locations())) . '</textarea>';
        submit_button();
        echo '</form></div>';
    }

    public static function productFields(): void
    {
        global $product_object;
        if ($product_object instanceof WC_Product && $product_object->get_type() !== 'variable') {
            self::fields($product_object, '', false);
        }
    }

    public static function saveProduct(mixed $product): void
    {
        if ($product instanceof WC_Product && $product->get_type() !== 'variable') {
            self::save($product, null);
        }
    }

    public static function variationFields(mixed $loop, mixed $data, mixed $post): void
    {
        $variation = $post instanceof WP_Post ? wc_get_product($post->ID) : null;
        if (is_int($loop) && $variation instanceof WC_Product_Variation) {
            self::fields($variation, "[{$loop}]", true);
        }
    }

    public static function saveVariation(mixed $variation, mixed $loop): void
    {
        if ($variation instanceof WC_Product_Variation && is_int($loop)) {
            self::save($variation, $loop);
        }
    }

    private static function fields(WC_Product $product, string $suffix, bool $variation): void
    {
        $locations = StockLocations::locations()->locations;
        if ($locations === []) {
            return;
        }
        $levels = StockLocations::levels($product);
        echo '<div class="options_group wcsl-levels' . ($variation ? ' form-row form-row-full' : '') . '"><p class="form-field"><strong>' . esc_html__('Stock by location', self::DOMAIN) . '</strong> ';
        echo esc_html__('(when set, the stock quantity is the sum at sellable locations)', self::DOMAIN) . '</p>';
        foreach ($locations as $location) {
            $value = $levels === null ? '' : (string) $levels->at($location->key);
            echo '<input type="hidden" name="' . esc_attr(self::BEFORE . $suffix . '[' . $location->key . ']') . '" value="' . esc_attr($value) . '">';
            woocommerce_wp_text_input([
                'id' => self::FIELD . $suffix . '_' . $location->key,
                'name' => self::FIELD . $suffix . '[' . $location->key . ']',
                'label' => $location->name . ($location->sellable ? '' : ' (' . __('not sold online', self::DOMAIN) . ')'),
                'type' => 'number',
                'custom_attributes' => ['step' => '1'],
                'value' => $value,
                'wrapper_class' => $variation ? 'form-row form-row-first' : '',
            ]);
        }
        echo '</div>';
    }

    private static function save(WC_Product $product, ?int $loop): void
    {
        $posted = self::posted(self::FIELD, $loop);
        if ($posted === null) {
            return;
        }
        $current = StockLocations::levels($product);
        $before = self::posted(self::BEFORE, $loop);
        if ($before === $posted) {
            StockLocations::apply($product, $current);

            return;
        }
        foreach ($before ?? [] as $key => $value) {
            if ($value !== ($current === null ? '' : (string) $current->at($key))) {
                StockLocations::apply($product, $current);
                WC_Admin_Meta_Boxes::add_error(sprintf(
                    /* translators: %s: product name */
                    __('The stock of %s changed while you were editing, so the stock by location wasn\'t saved. Please check it and try again.', self::DOMAIN),
                    $product->get_name(),
                ));

                return;
            }
        }
        $levels = [];
        foreach (StockLocations::locations()->locations as $location) {
            $value = $posted[$location->key] ?? '';
            if (preg_match('/^-?\d+$/', $value) === 1) {
                $levels[$location->key] = (int) $value;
            } elseif ($value !== '') {
                WC_Admin_Meta_Boxes::add_error(sprintf(
                    /* translators: %s: location name */
                    __('Stock at %s must be a whole number; the stock by location wasn\'t saved.', self::DOMAIN),
                    $location->name,
                ));

                return;
            }
        }
        StockLocations::apply($product, $levels === [] ? null : new StockLevels($levels));
    }
    /**
     * A number per location from the product editor; null when the form has none.
     *
     * @return array<string, string>|null by location key
     */
    private static function posted(string $field, ?int $loop): ?array
    {
        // WooCommerce verified the editor's nonce.
        $posted = $_POST[$field] ?? null;
        if ($loop !== null) {
            $posted = is_array($posted) ? ($posted[$loop] ?? null) : null;
        }
        if (!is_array($posted)) {
            return null;
        }
        $values = [];
        foreach (array_map(Read::string(...), $posted) as $key => $value) {
            $values[(string) $key] = trim($value ?? '');
        }

        return $values;
    }
}
