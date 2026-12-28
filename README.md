# Stock holds for orders from several shops

When one item is for sale in several shops, two orders can want the last unit at the same moment, and a shop can send the same order twice. This small class holds stock so that the last unit isn't held twice and a repeated order counts once.

- `src/StockReservations.php`: plain PHP 8.1 or newer with mysqli, no framework
- `schema.sql`: two tables, for MariaDB
- `bin/check-stock.php`: for cron; reports an item whose reserved count doesn't match its open holds
- `tests/test.php`: the test, including 20 buyers in separate processes who want 5 units

```php
$stock = new StockReservations($db);
$stock->reserve('shopify', '1001-1', $itemId, 2); // 'reserved', or 'not enough stock'
$stock->release('shopify', '1001-1');             // true, or false when nothing was held
```

## Run the test

Use an empty test database whose name ends in `_test`, because its tables are dropped and made again.

    DB_HOST=127.0.0.1 DB_USER=test DB_PASS=secret DB_NAME=sample_test php tests/test.php

## Choices

- Each change locks the item's stock row first. Orders for one item wait for each other, and other items aren't held up.
- An earlier version saved the order line first and then changed the stock. With 20 buyers at once, the database stopped most of them with a deadlock, because the foreign key had already put a shared lock on the stock row. The test found it, and the order of the steps was changed.
- A unique key on shop and order line, and a check that `reserved` never passes `on_hand`, stand behind the code as a second guard.
- A repeat with another item or quantity is an error, because a person should look at it.
- `reserved` is a stored number, so it can go wrong if other code writes to it. The cron script finds that and changes nothing.

## Known limits

- Shipping isn't here. An order that ships would have to close its hold and lower `on_hand` in one transaction.
- One warehouse, and no partly cancelled order lines.
- A hold stays until it is released. Nothing ends it by itself.
- A cancellation that arrives before its order finds nothing to release, and the order is then held when it comes.
- Each call is its own transaction, so an order with several lines can be held in part. The caller decides what to do then.

## Who wrote it

Claude wrote the code and the test in December 2026, as a work sample of Ealius Azam Sha.

Copyright (c) 2026 Ealius Azam Sha. For review only.
