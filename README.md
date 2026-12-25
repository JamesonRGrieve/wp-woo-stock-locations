# wp-woo-stock-locations

Multi-location inventory for WooCommerce, including the Square store locations.

A companion to [wp-woo-idempotent-importer](https://github.com/JamesonRGrieve/wp-woo-idempotent-importer):
the importer mirrors stores from Shopify, BigCommerce, Squarespace, Wix, Magento, Lightspeed, Ecwid, Etsy and
Square into WooCommerce, and must enforce everything the source store enforced. Where WooCommerce can't hold
a concern natively, a companion plugin like this one holds it, one plugin per concern.

## Scope

- A stock level per product and variation at each location.
- Sellable stock as the sum, or per channel.
- Stock reduced from the right location.

## Contract

- A stable data model and a PHP API the importer writes into idempotently: an unchanged source causes zero
  writes.
- Usable on its own as a WooCommerce plugin, with an admin UI to view and edit its records.
- Requires WooCommerce; it does nothing until they are active.

## What it does

- **Locations** (WooCommerce → Stock locations, one per line in priority order): a warehouse, a shop, a source's
  location. Stock at a *sellable* location is sold online; a *shown* location is listed on product pages with
  its stock ("Main St shop: 3 in stock").
- **Stock by location** on a product or variation (its Inventory tab, or the variation's panel): the product then
  manages stock, and its WooCommerce stock quantity is the sum at sellable locations, so stock status, the cart's
  checks and reports work as usual.
- **Orders take stock from the right place:** after WooCommerce reduces a line's stock, its units come from the
  sellable locations in priority order (a backorder from the first), recorded on the line. A cancellation, a refund
  that restocks, and a line changed or removed in the admin give units back to the locations they came from.
- Changing the locations recalculates every product's stock quantity in the background (Action Scheduler).

## PHP API

```php
use WooStockLocations\Location;
use WooStockLocations\Locations;
use WooStockLocations\StockLevels;
use WooStockLocations\Wp\StockLocations;

// Each returns whether anything changed; nothing is written when nothing did.
StockLocations::setLocations(new Locations([
    new Location('east', 'East warehouse'),
    new Location('main-st', 'Main St shop', sellable: false, shown: true),
]));
StockLocations::set($productId, new StockLevels(['east' => 40, 'main-st' => 3]));   // saves the product
StockLocations::apply($product, $levels);   // on the object, without saving
StockLocations::set($productId, null);       // stop keeping its stock by location
StockLocations::levels($product);            // its StockLevels, or null
```

A location key is 1–64 lowercase letters, digits, `-` or `_`. Locations are the `wcsl_locations` option; levels
are product meta (`_wcsl_levels`, JSON).

## Status

Locations, stock levels, order allocation and in-store availability are built, with unit tests. It has not yet been run end to end on a real WooCommerce store.

## Development

```
composer install   # also wires the pre-commit hook
bash tools/ci.sh <result dir>   # the whole gate, in podman: format, types, tests, coverage, ratchets, audit
```

## License

AGPL-3.0-or-later.
