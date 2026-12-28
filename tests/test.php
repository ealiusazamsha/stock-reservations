<?php
// Copyright (c) 2026 Ealius Azam Sha. Work sample, for review only.
//
// Needs an EMPTY test database: the tables are dropped and made again.
//   DB_HOST=127.0.0.1 DB_USER=test DB_PASS=... DB_NAME=sample_test php tests/test.php

declare(strict_types=1);

require __DIR__ . '/../src/StockReservations.php';

function connect(): mysqli
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $name = (string) getenv('DB_NAME');
    if (!str_ends_with($name, '_test')) {
        fwrite(STDERR, "DB_NAME must end in _test, because this script drops its tables.\n");
        exit(1);
    }

    return new mysqli(getenv('DB_HOST') ?: '127.0.0.1', (string) getenv('DB_USER'), (string) getenv('DB_PASS'), $name);
}

// One buyer in a process of its own, for the tests with many orders at once.
if (($argv[1] ?? '') === 'buyer') {
    usleep(max(0, (int) ((float) $argv[3] * 1e6 - microtime(true) * 1e6)));
    try {
        echo (new StockReservations(connect()))->reserve('shop', $argv[2], (int) $argv[4], 1);
    } catch (mysqli_sql_exception) {
        echo 'database error';
    } catch (RuntimeException) {
        echo 'refused';
    }
    exit;
}

$db = connect();
$db->query('DROP TABLE IF EXISTS stock_reservation, stock');
$db->multi_query(file_get_contents(__DIR__ . '/../schema.sql'));
while ($db->more_results()) {
    $db->next_result();
}

$stock = new StockReservations($db);
$failed = 0;

function check(string $what, mixed $expected, mixed $got): void
{
    global $failed;
    $ok = $expected === $got;
    $failed += $ok ? 0 : 1;
    echo $ok ? 'ok    ' : 'FAILED', "  $what", $ok ? '' : '  got: ' . var_export($got, true), "\n";
}

function start(int $onHand): void
{
    global $db;
    $db->query('DELETE FROM stock_reservation');
    $db->query('DELETE FROM stock');
    $db->query("INSERT INTO stock (item_id, on_hand) VALUES (1, $onHand), (2, $onHand)");
}

function reservedNow(int $itemId = 1): int
{
    global $db;

    return (int) $db->query("SELECT reserved FROM stock WHERE item_id = $itemId")->fetch_assoc()['reserved'];
}

function checkRefused(string $what, string $exception, callable $call): void
{
    try {
        $call();
        check($what, $exception, 'no exception');
    } catch (Throwable $e) {
        check($what, $exception, $e::class);
    }
}

/** Runs the cron script the way cron does and gives its exit code. */
function runStockCheck(): int
{
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/check-stock.php'), $lines, $code);

    return $code;
}

/**
 * Sends each order from a process of its own, all at one moment, and counts the answers.
 *
 * @param list<array{string, int}> $orders order line and item
 */
function sendTogether(array $orders): array
{
    $at = (string) (microtime(true) + 1.0);
    $buyers = [];
    foreach ($orders as [$orderLine, $itemId]) {
        $process = proc_open([PHP_BINARY, __FILE__, 'buyer', $orderLine, $at, (string) $itemId], [1 => ['pipe', 'w']], $pipes);
        $buyers[] = [$process, $pipes[1]];
    }

    $answers = [];
    foreach ($buyers as [$process, $out]) {
        $answers[] = stream_get_contents($out);
        proc_close($process);
    }

    return array_count_values($answers);
}

start(3);
check('two of three units can be held', 'reserved', $stock->reserve('shop', 'A-1', 1, 2));
check('the same line again is not counted twice', 'already reserved', $stock->reserve('shop', 'A-1', 1, 2));
check('the same number from another shop is another order', 'reserved', $stock->reserve('market', 'A-1', 1, 1));
check('capital letters make another order line', 'not enough stock', $stock->reserve('shop', 'a-1', 1, 2));
check('nothing is left', 'not enough stock', $stock->reserve('shop', 'A-2', 1, 1));
check('three units are held', 3, reservedNow());

check('a cancelled order gives its units back', true, $stock->release('shop', 'A-1'));
check('cancelling twice changes nothing', false, $stock->release('shop', 'A-1'));
check('one unit is still held', 1, reservedNow());
check('a late repeat of a cancelled order holds nothing', 'already released', $stock->reserve('shop', 'A-1', 1, 2));
check('a refused order can try again when stock is back', 'reserved', $stock->reserve('shop', 'A-2', 1, 1));
check('an unknown order gives nothing back', false, $stock->release('shop', 'none'));

checkRefused('a changed repeat is refused', RuntimeException::class, fn () => $stock->reserve('shop', 'A-2', 1, 5));
checkRefused('an unknown item is refused', RuntimeException::class, fn () => $stock->reserve('shop', 'A-3', 99, 1));
checkRefused('quantity 0 is refused', InvalidArgumentException::class, fn () => $stock->reserve('shop', 'A-3', 1, 0));
checkRefused('an empty order line is refused', InvalidArgumentException::class, fn () => $stock->reserve('shop', '', 1, 1));
checkRefused(
    'an order line that is too long is refused',
    InvalidArgumentException::class,
    fn () => $stock->reserve('shop', str_repeat('x', 65), 1, 1)
);
check('none of those changed the stock', 2, reservedNow());

mysqli_report(MYSQLI_REPORT_OFF);
checkRefused('a connection that hides errors is refused', LogicException::class, fn () => new StockReservations($db));
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

start(5);
$count = sendTogether(array_map(fn (int $i): array => ["B-$i", 1], range(1, 20)));
check('20 buyers at the same moment, 5 units: 5 get one', 5, $count['reserved'] ?? 0);
check('and 15 are told there is not enough', 15, $count['not enough stock'] ?? 0);
check('five units are held, not more', 5, reservedNow());

start(5);
$count = sendTogether(array_fill(0, 10, ['SAME', 1]));
check('one order sent 10 times at once is held once', [1, 9], [$count['reserved'] ?? 0, $count['already reserved'] ?? 0]);
check('and takes one unit', 1, reservedNow());

start(5);
$count = sendTogether([...array_fill(0, 5, ['MIXED', 1]), ...array_fill(0, 5, ['MIXED', 2])]);
check('one order line sent at once for two items: one is held', 1, $count['reserved'] ?? 0);
check('the same item again is a repeat, the other item is refused', [4, 5], [$count['already reserved'] ?? 0, $count['refused'] ?? 0]);
check('and one unit is held in all', 1, reservedNow(1) + reservedNow(2));

check('the stock check finds nothing wrong', 0, runStockCheck());
$db->query('UPDATE stock SET reserved = 3 WHERE item_id = 1');
check('and finds a count that something else changed', 1, runStockCheck());

echo $failed === 0 ? "\nAll checks passed.\n" : "\n$failed failed.\n";
exit($failed === 0 ? 0 : 1);
