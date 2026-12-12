<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';

$db = database();
$queries = [
    'tables' => ['SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()', 12],
    'foreign_keys' => ["SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND constraint_type = 'FOREIGN KEY'", 12],
    'catalog' => ['SELECT COUNT(*) FROM products', 9],
    'orphan_orders' => ['SELECT COUNT(*) FROM orders o LEFT JOIN users u ON u.id = o.user_id WHERE u.id IS NULL', 0],
    'duplicate_emails' => ['SELECT COUNT(*) FROM (SELECT email FROM users GROUP BY email HAVING COUNT(*) > 1) d', 0],
    'blank_emails' => ["SELECT COUNT(*) FROM users WHERE email IS NULL OR TRIM(email) = ''", 0],
    'invalid_total' => ['SELECT COUNT(*) FROM orders o JOIN (SELECT order_id, SUM(quantity * unit_price) AS amount FROM order_items GROUP BY order_id) i ON i.order_id = o.id WHERE o.total <> i.amount', 0],
];

foreach ($queries as $name => [$query, $expected]) {
    $value = (int)sql($db, $query)->fetchColumn();
    if ($value !== $expected) {
        throw new RuntimeException("$name: expected $expected, got $value");
    }
    echo "$name: $value\n";
}

$product = sql($db, 'SELECT id, price FROM products ORDER BY id LIMIT 1')->fetch();
try {
    atomic($db, function () use ($db, $product): never {
        sql($db, 'UPDATE products SET price = price + 100 WHERE id = ?', [$product['id']]);
        throw new LogicException('Rollback verification');
    });
} catch (LogicException $expected) {
    if ($expected->getMessage() !== 'Rollback verification') {
        throw $expected;
    }
}
$price = sql($db, 'SELECT price FROM products WHERE id = ?', [$product['id']])->fetchColumn();
if ($price !== $product['price']) {
    throw new RuntimeException('Rollback did not restore price');
}
echo "rollback: OK\n";
