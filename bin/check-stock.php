<?php
// Copyright (c) 2026 Ealius Azam Sha. Work sample, for review only.
//
// For cron: compares each item's `reserved` with its open holds. It only reads.
// Silent with exit code 0 when all is well; one line per difference and exit code 1 when not.
// Needs DB_HOST, DB_USER, DB_PASS and DB_NAME in the environment. Keep the password in a file
// that only the cron user can read, not in the crontab line.

declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$db = new mysqli(
    getenv('DB_HOST') ?: '127.0.0.1',
    (string) getenv('DB_USER'),
    (string) getenv('DB_PASS'),
    (string) getenv('DB_NAME')
);

// One query, so both numbers come from the same moment.
$differences = $db->query(
    'SELECT s.item_id, s.reserved, COALESCE(SUM(r.qty), 0) AS held
       FROM stock s
       LEFT JOIN stock_reservation r ON r.item_id = s.item_id AND r.released_at IS NULL
      GROUP BY s.item_id, s.reserved
     HAVING s.reserved <> held'
)->fetch_all(MYSQLI_ASSOC);

foreach ($differences as $row) {
    echo "Item {$row['item_id']}: stock says {$row['reserved']} reserved, open holds add up to {$row['held']}.\n";
}

exit($differences === [] ? 0 : 1);
