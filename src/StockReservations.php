<?php
// Copyright (c) 2026 Ealius Azam Sha. Work sample, for review only.

declare(strict_types=1);

/**
 * Holds stock for orders that arrive from several shops at once.
 *
 * Two promises:
 *  - the last unit is never held twice, even when two orders land together;
 *  - the same order line can be sent again safely and is counted once.
 *
 * Every change first locks the item's stock row, so orders for one item wait
 * for each other and orders for different items don't.
 *
 * Each method runs its own transaction. Don't call it inside another one.
 */
final class StockReservations
{
    // The same lengths as in schema.sql.
    private const MAX_CHANNEL = 20;
    private const MAX_ORDER_LINE = 64;

    private const DUPLICATE_KEY = 1062;
    private const EXCEPTIONS_ON = MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT;

    public function __construct(private mysqli $db)
    {
        // Without exceptions a failed query would pass unnoticed. They are the default since PHP 8.1.
        // Older code may have turned them off for itself, so this refuses instead of changing the setting.
        if (((new mysqli_driver())->report_mode & self::EXCEPTIONS_ON) !== self::EXCEPTIONS_ON) {
            throw new LogicException('StockReservations needs mysqli to throw exceptions.');
        }
    }

    /**
     * @return string 'reserved', 'already reserved', 'already released' or 'not enough stock'
     */
    public function reserve(string $channel, string $orderLine, int $itemId, int $qty): string
    {
        $this->checkKey($channel, self::MAX_CHANNEL, 'Channel');
        $this->checkKey($orderLine, self::MAX_ORDER_LINE, 'Order line');
        if ($qty < 1) {
            throw new InvalidArgumentException('Quantity must be 1 or more.');
        }

        return $this->inTransaction(function () use ($channel, $orderLine, $itemId, $qty): string {
            $free = $this->lockItem($itemId);

            $earlier = $this->find($channel, $orderLine);
            if ($earlier !== null) {
                return $this->answerForRepeat($earlier, $itemId, $qty);
            }
            if ($free < $qty) {
                return 'not enough stock';
            }

            try {
                $this->run(
                    'INSERT INTO stock_reservation (channel, order_line, item_id, qty) VALUES (?, ?, ?, ?)',
                    'ssii',
                    [$channel, $orderLine, $itemId, $qty]
                );
            } catch (mysqli_sql_exception $e) {
                // Repeats for this item wait for its lock, so the other one was for another item.
                throw $e->getCode() === self::DUPLICATE_KEY ? $this->changedRepeat() : $e;
            }
            $this->run('UPDATE stock SET reserved = reserved + ? WHERE item_id = ?', 'ii', [$qty, $itemId]);

            return 'reserved';
        });
    }

    /** Gives the units back, for example after a cancelled order. False if there was nothing to give back. */
    public function release(string $channel, string $orderLine): bool
    {
        // Looked up first, outside the transaction, only to know which item to lock.
        $itemId = $this->find($channel, $orderLine)['item_id'] ?? null;
        if ($itemId === null) {
            return false;
        }

        return $this->inTransaction(function () use ($channel, $orderLine, $itemId): bool {
            $this->lockItem($itemId);

            // Read again under the lock: another process may have released it meanwhile.
            $row = $this->find($channel, $orderLine);
            if ($row === null || $row['released_at'] !== null) {
                return false;
            }

            $this->run('UPDATE stock_reservation SET released_at = NOW() WHERE id = ?', 'i', [$row['id']]);
            $this->run('UPDATE stock SET reserved = reserved - ? WHERE item_id = ?', 'ii', [$row['qty'], $itemId]);

            return true;
        });
    }

    /**
     * Locks the item until the transaction ends and tells how many units are free.
     *
     * Must be the first query of the transaction: InnoDB takes its snapshot at the first
     * plain read, so the reads after this one see what was saved before the lock was given.
     */
    private function lockItem(int $itemId): int
    {
        $row = $this->run('SELECT on_hand, reserved FROM stock WHERE item_id = ? FOR UPDATE', 'i', [$itemId])
            ->get_result()
            ->fetch_assoc();
        if ($row === null) {
            throw new RuntimeException("Item $itemId doesn't exist.");
        }

        return $row['on_hand'] - $row['reserved'];
    }

    private function answerForRepeat(array $earlier, int $itemId, int $qty): string
    {
        // Same order line, different content: a person has to look, so don't guess.
        if ($earlier['item_id'] !== $itemId || $earlier['qty'] !== $qty) {
            throw $this->changedRepeat();
        }

        return $earlier['released_at'] === null ? 'already reserved' : 'already released';
    }

    private function changedRepeat(): RuntimeException
    {
        return new RuntimeException('This order line came again with another item or quantity.');
    }

    /** Refused here with a clear message, so it doesn't depend on the database's strict mode. */
    private function checkKey(string $value, int $max, string $name): void
    {
        if ($value === '' || strlen($value) > $max) {
            throw new InvalidArgumentException("$name must have 1 to $max bytes.");
        }
    }

    private function find(string $channel, string $orderLine): ?array
    {
        return $this->run(
            'SELECT id, item_id, qty, released_at FROM stock_reservation WHERE channel = ? AND order_line = ?',
            'ss',
            [$channel, $orderLine]
        )->get_result()->fetch_assoc();
    }

    private function run(string $sql, string $types, array $values): mysqli_stmt
    {
        $stmt = $this->db->prepare($sql);
        $stmt->bind_param($types, ...$values);
        $stmt->execute();

        return $stmt;
    }

    private function inTransaction(callable $work): mixed
    {
        $this->db->begin_transaction();
        try {
            $answer = $work();
            $this->db->commit();

            return $answer;
        } catch (Throwable $e) {
            $this->db->rollback();

            throw $e;
        }
    }
}
