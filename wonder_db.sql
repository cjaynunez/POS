USE wonder_db;

CREATE TABLE IF NOT EXISTS products (
    id VARCHAR(100) NOT NULL PRIMARY KEY,
    name VARCHAR(40) NOT NULL,
    category VARCHAR(32) NOT NULL,
    price DECIMAL(12, 2) NOT NULL,
    emoji VARCHAR(64) NOT NULL DEFAULT '🍽️',
    sort_order INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sales (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    idempotency_key VARCHAR(100) NOT NULL UNIQUE,
    created_at VARCHAR(32) NOT NULL,
    total DECIMAL(12, 2) NOT NULL,
    received DECIMAL(12, 2) NOT NULL,
    lines_json JSON NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO products (id, name, category, price, emoji, sort_order) VALUES
    ('hamburger', 'Hamburger', 'Burgers', 99.00, '🍔', 0),
    ('cheeseburger', 'Cheeseburger', 'Burgers', 119.00, '🍔', 1),
    ('fries', 'Fries', 'Sides', 59.00, '🍟', 2),
    ('tocilog', 'Tocilog', 'Silog', 109.00, '🍳', 3),
    ('porksilog', 'Porksilog', 'Silog', 119.00, '🍖', 4),
    ('hotsilog', 'Hotsilog', 'Silog', 99.00, '🌭', 5),
    ('chicksilog', 'Chicksilog', 'Silog', 129.00, '🍗', 6),
    ('tapsilog', 'Tapsilog', 'Silog', 129.00, '🥩', 7),
    ('softdrinks', 'Softdrinks', 'Drinks', 35.00, '🥤', 8),
    ('ice-tea', 'Ice tea', 'Drinks', 35.00, '🧋', 9),
    ('bottled-water', 'Bottled water', 'Drinks', 25.00, '💧', 10);
