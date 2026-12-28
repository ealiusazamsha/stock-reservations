-- Copyright (c) 2026 Ealius Azam Sha. Work sample, for review only.

CREATE TABLE stock (
    item_id  INT UNSIGNED NOT NULL PRIMARY KEY,
    on_hand  INT UNSIGNED NOT NULL,
    reserved INT UNSIGNED NOT NULL DEFAULT 0,
    CONSTRAINT never_oversold CHECK (reserved <= on_hand)
) ENGINE=InnoDB;

CREATE TABLE stock_reservation (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    -- Compared exactly: 'ab-1' and 'AB-1' are two different order lines.
    channel     VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
    order_line  VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
    item_id     INT UNSIGNED NOT NULL,
    qty         INT UNSIGNED NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    released_at DATETIME     NULL,
    UNIQUE KEY one_per_order_line (channel, order_line),
    FOREIGN KEY (item_id) REFERENCES stock (item_id)
) ENGINE=InnoDB;
