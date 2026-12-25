# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 Jameson Grieve
"""Stock by location through orders, refunds and the admin, on a real WordPress and WooCommerce.

python3 -I tests/WordPress <site url>, with WP set to the wp command.
"""

import json
import sys

from shop import Shop, at, together

SETUP = r"""
use WooStockLocations\Location;
use WooStockLocations\Locations;
use WooStockLocations\StockLevels;
use WooStockLocations\Wp\StockLocations;
$old = new WC_Product_Simple();
$old->set_name('Old mug');
$old->set_regular_price('10');
$old->set_manage_stock(true);
$old->set_stock_quantity(10);
$old->save();
$before = wc_create_order();
$before->add_product($old, 3);
$before->set_status('processing');
$before->save();
StockLocations::setLocations(new Locations([
    new Location('east', 'East warehouse'),
    new Location('west', 'West warehouse'),
    new Location('main-st', 'Main St shop', sellable: false, shown: true),
]));
StockLocations::set($old->get_id(), new StockLevels(['east' => 7]));
$make = static function (string $name, array $levels): int {
    $product = new WC_Product_Simple();
    $product->set_name($name);
    $product->set_regular_price('10');
    $id = $product->save();
    StockLocations::set($id, new StockLevels($levels));
    return $id;
};
$mug = $make('Mug', ['east' => 2, 'west' => 5, 'main-st' => 3]);
$rush = $make('Rush mug', ['east' => 3, 'west' => 9]);
$size = new WC_Product_Attribute();
$size->set_name('Size');
$size->set_options(['S', 'L']);
$size->set_visible(true);
$size->set_variation(true);
$shirt = new WC_Product_Variable();
$shirt->set_name('Shirt');
$shirt->set_attributes([$size]);
$shirt->save();
$small = new WC_Product_Variation();
$small->set_parent_id($shirt->get_id());
$small->set_attributes(['size' => 'S']);
$small->set_regular_price('20');
$small->save();
StockLocations::set($shirt->get_id(), new StockLevels(['east' => 6]));
echo wp_json_encode(['old' => $old->get_id(), 'before' => $before->get_id(), 'mug' => $mug, 'rush' => $rush,
    'shirt' => $shirt->get_id(), 'small' => $small->get_id()]);
"""


def left(shop: Shop, product: str) -> tuple[dict[str, int], int]:
    """Read a product's stock by location, and WooCommerce's own number."""
    levels, stock = json.loads(
        shop.php(
            f"$product = wc_get_product({shop.id[product]}); echo wp_json_encode(["
            "WooStockLocations\\Wp\\StockLocations::levels($product)->levels, $product->get_stock_quantity()]);"
        )
    )
    return levels, stock


def order(shop: Shop, product: str, quantity: int) -> int:
    """Buy something; the order's number."""
    who = shop.visitor()
    who.add(shop.id[product], quantity)
    number = at(who.pay()[1], "order_id")
    return number if isinstance(number, int) else 0


def bought(shop: Shop) -> None:
    """Order, refund a part, and cancel the rest."""
    page = shop.visitor().page(shop.id["mug"])
    shown = "Main St shop: 3 in stock" in page and "East warehouse" not in page
    shop.check("the page lists the shop's stock", passed=shown and "7 in stock" in page)
    number = order(shop, "mug", 4)
    found = left(shop, "mug")
    shop.check(
        "an order takes from the first location, then the next",
        passed=found == ({"east": 0, "main-st": 3, "west": 3}, 3),
        found=found,
    )
    line = f"$order = wc_get_order({number}); $line = current($order->get_items());"
    shop.php(
        line + "wc_create_refund(['order_id' => $order->get_id(), 'amount' => 30, 'restock_items' => true,"
        "'line_items' => [$line->get_id() => ['qty' => 3, 'refund_total' => 30, 'refund_tax' => []]]]);"
    )
    found = left(shop, "mug")
    shop.check(
        "a refund gives back where it was taken last",
        passed=found == ({"east": 1, "main-st": 3, "west": 5}, 6),
        found=found,
    )
    shop.php(f"wc_get_order({number})->update_status('cancelled');")
    found = left(shop, "mug")
    shop.check(
        "a cancellation gives back only the rest",
        passed=found == ({"east": 2, "main-st": 3, "west": 5}, 7),
        found=found,
    )
    shop.php(f"wc_get_order({number})->update_status('processing');")
    found = left(shop, "mug")
    shop.check("an order taken up again takes again", passed=sum(found[0].values()) - 3 == found[1] < 7, found=found)
    shop.php(f"wc_get_order({number})->update_status('cancelled');")
    found = left(shop, "mug")
    shop.check("and gives it all back again", passed=sum(found[0].values()) - 3 == found[1], found=found)


def edited(shop: Shop) -> None:
    """Change a line's quantity in the admin, then remove the line."""
    before = left(shop, "mug")
    number = order(shop, "mug", 1)
    load = f"require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php'; $order = wc_get_order({number});"
    line = "$line = current($order->get_items()); $id = $line->get_id();"
    save = "wc_save_order_items($order->get_id(), ['order_item_id' => [$id], 'order_item_name' => [$id => 'Mug'],"
    shop.php(
        f"{load} $order->set_status('processing'); $order->save(); {line} {save} 'order_item_qty' => [$id => '3'],"
        "'line_total' => [$id => '30'], 'line_subtotal' => [$id => '30']]);"
    )
    found = left(shop, "mug")
    shop.check(
        "more on a line takes more",
        passed=sum(found[0].values()) == sum(before[0].values()) - 3 and found[1] == before[1] - 3,
        found=found,
    )
    shop.php(f"{load} {line} {save} 'order_item_qty' => [$id => '0']]);")
    found = left(shop, "mug")
    shop.check("a removed line gives everything back", passed=found == before, found=(before, found))


def rushed(shop: Shop) -> None:
    """Let six people order at the same moment."""
    people = [shop.visitor() for _ in range(6)]
    for who in people:
        who.add(shop.id["rush"])
    answers = together([who.pay for who in people])
    paid = sum(status == 200 for status, _ in answers)
    found = left(shop, "rush")
    shop.check(
        "orders at once each take their own",
        passed=paid > 0 and sum(found[0].values()) == found[1] == 12 - paid,
        found=(paid, found),
    )


def shared(shop: Shop) -> None:
    """Order a variation that shares its parent's stock."""
    number = shop.php(
        f"$order = wc_create_order(); $order->add_product(wc_get_product({shop.id['small']}), 2);"
        "$order->set_status('processing'); echo $order->save();"
    )
    found = left(shop, "shirt")
    shop.check("a variation takes from its parent's locations", passed=found == ({"east": 4}, 4), found=found)
    shop.php(f"wc_get_order({number})->update_status('cancelled');")
    found = left(shop, "shirt")
    shop.check("and gives back to them", passed=found == ({"east": 6}, 6), found=found)


def older(shop: Shop) -> None:
    """Save an order from before the product kept stock by location."""
    shop.php(f"foreach (wc_get_order({shop.id['before']})->get_items() as $line) {{ $line->save(); }}")
    found = left(shop, "old")
    shop.check("an older order isn't taken twice", passed=found == ({"east": 7}, 7), found=found)


def stale(shop: Shop) -> None:
    """Save the product editor after somebody ordered."""
    edit = "WooStockLocations\\Wp\\Admin::saveProduct($product); $product->save();"
    form = "['east' => '%s', 'west' => '9', 'main-st' => '0']"
    levels = "new WooStockLocations\\StockLevels(['east' => 3, 'west' => 9])"
    shop.php(f"WooStockLocations\\Wp\\StockLocations::set({shop.id['rush']}, {levels});")
    order(shop, "rush", 1)
    post = f"$product = wc_get_product({shop.id['rush']}); $_POST['wcsl_before'] = {form % 3}; $_POST['wcsl_level'] = "
    sold = ({"east": 2, "west": 9}, 11)
    shop.php(post + form % 3 + "; $product->set_stock_quantity(12); " + edit)
    found = left(shop, "rush")
    shop.check("an open editor doesn't undo an order", passed=found == sold, found=found)
    shop.php(post + form % 8 + "; " + edit)
    found = left(shop, "rush")
    shop.check("nor when its levels were changed", passed=found == sold, found=found)
    shop.php(post.replace("'3'", "'2'") + form % 8 + "; " + edit)
    found = left(shop, "rush")
    shop.check(
        "a level changed in a fresh editor is saved",
        passed=found == ({"east": 8, "main-st": 0, "west": 9}, 17),
        found=found,
    )


def main() -> int:
    """Run every check; 1 when one failed."""
    shop = Shop(sys.argv[1], SETUP)
    bought(shop)
    edited(shop)
    rushed(shop)
    shared(shop)
    older(shop)
    stale(shop)
    return shop.finish("WooStockLocations", "wp-woo-stock-locations")


if __name__ == "__main__":
    sys.exit(main())
