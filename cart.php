<?php
declare(strict_types=1);

function readCart(PDO $db, ?int $userId): array
{
    if ($userId !== null) {
        return sql($db, 'SELECT p.id, p.name, p.alias, p.image, p.price, p.available, ci.quantity
            FROM cart_items ci JOIN products p ON p.id = ci.product_id
            WHERE ci.user_id = ? ORDER BY p.id', [$userId])->fetchAll();
    }
    $guest = $_SESSION['cart'] ?? [];
    if (!$guest) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($guest), '?'));
    $products = sql($db, "SELECT id, name, alias, image, price, available FROM products
        WHERE id IN ($placeholders) ORDER BY id", array_keys($guest))->fetchAll();
    foreach ($products as &$product) {
        $product['quantity'] = $guest[$product['id']];
    }
    return $products;
}

function cartResponse(PDO $db, ?int $id): array
{
    $items = readCart($db, $id);
    $_SESSION['cart'] = array_column($items, 'quantity', 'id');
    return ['items' => $items];
}

function lockCart(PDO $db, int $id): void
{
    if (!sql($db, 'SELECT id FROM users WHERE id = ? AND active = 1 FOR UPDATE', [$id])->fetchColumn()) {
        throw new ApiError(401, 'Sign in to continue.');
    }
}

function requireAvailableProduct(PDO $db, int $productId, bool $lock = false): void
{
    $query = 'SELECT available FROM products WHERE id = ?' . ($lock ? ' FOR SHARE' : '');
    if (!sql($db, $query, [$productId])->fetchColumn()) {
        throw new ApiError(409, 'This vehicle is currently unavailable.');
    }
}

function cartRoute(PDO $db, ?array $user, string $route): ?array
{
    $id = $user ? (int)$user['id'] : null;
    switch ($route) {
        case 'GET /api/cart':
            return cartResponse($db, $id);

        case 'PUT /api/cart/item':
            $data = input();
            $productId = integer($data['product_id'] ?? null);
            $quantity = integer($data['quantity'] ?? null, 0, 9);
            if ($id === null) {
                if ($quantity === 0) {
                    unset($_SESSION['cart'][$productId]);
                } else {
                    requireAvailableProduct($db, $productId);
                    $_SESSION['cart'][$productId] = $quantity;
                }
            } else {
                atomic($db, function () use ($db, $id, $productId, $quantity): void {
                    lockCart($db, $id);
                    if ($quantity === 0) {
                        sql($db, 'DELETE FROM cart_items WHERE user_id = ? AND product_id = ?', [$id, $productId]);
                    } else {
                        requireAvailableProduct($db, $productId, true);
                        sql($db, 'INSERT INTO cart_items (user_id, product_id, quantity) VALUES (?, ?, ?)
                            ON DUPLICATE KEY UPDATE quantity = ?', [$id, $productId, $quantity, $quantity]);
                    }
                });
            }
            return cartResponse($db, $id);

        case 'POST /api/cart/restore':
            $data = input();
            $items = $data['items'] ?? null;
            if (!is_array($items) || count($items) > 200) {
                throw new ApiError(422, 'The cart could not be restored.');
            }
            $available = [];
            foreach ($items as $productId => $quantity) {
                $productId = integer($productId);
                $quantity = integer($quantity, 1, 9);
                if (sql($db, 'SELECT 1 FROM products WHERE id = ? AND available = 1', [$productId])->fetchColumn()) {
                    $available[$productId] = $quantity;
                }
            }
            if ($id === null) {
                foreach ($available as $productId => $quantity) {
                    $_SESSION['cart'][$productId] = max($quantity, $_SESSION['cart'][$productId] ?? 0);
                }
            } else {
                atomic($db, function () use ($db, $id, $available): void {
                    lockCart($db, $id);
                    foreach ($available as $productId => $quantity) {
                        sql($db, 'INSERT INTO cart_items (user_id, product_id, quantity)
                            SELECT ?, id, ? FROM products WHERE id = ? AND available = 1
                            ON DUPLICATE KEY UPDATE quantity = GREATEST(cart_items.quantity, ?)', [$id, $quantity, $productId, $quantity]);
                    }
                });
            }
            return cartResponse($db, $id);

        case 'POST /api/orders':
            $id = requireUser($user);
            $orderId = atomic($db, function () use ($db, $id): int {
                lockCart($db, $id);
                $items = sql($db, 'SELECT p.available FROM cart_items ci JOIN products p ON p.id = ci.product_id
                    WHERE ci.user_id = ? FOR UPDATE', [$id])->fetchAll();
                if (!$items) {
                    throw new ApiError(422, 'Your cart is empty.');
                }
                if (in_array(0, array_column($items, 'available'))) {
                    throw new ApiError(409, 'Remove unavailable vehicles before placing the order.');
                }
                sql($db, 'INSERT INTO orders (user_id, total)
                    SELECT ?, SUM(p.price * ci.quantity) FROM cart_items ci JOIN products p ON p.id = ci.product_id
                    WHERE ci.user_id = ?', [$id, $id]);
                $orderId = (int)$db->lastInsertId();
                sql($db, 'INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity)
                    SELECT ?, p.id, p.name, p.price, ci.quantity FROM cart_items ci JOIN products p ON p.id = ci.product_id
                    WHERE ci.user_id = ?', [$orderId, $id]);
                sql($db, 'DELETE FROM cart_items WHERE user_id = ?', [$id]);
                logAction($db, $id, 'order_placed', 'cart.html');
                return $orderId;
            });
            $_SESSION['cart'] = [];
            http_response_code(201);
            return ['id' => $orderId, 'items' => []];

        case 'GET /api/orders':
            $id = requireUser($user);
            $orders = sql($db, 'SELECT id, total, created_at FROM orders WHERE user_id = ? ORDER BY id DESC LIMIT 30', [$id])->fetchAll();
            foreach ($orders as &$order) {
                $order['items'] = sql($db, 'SELECT product_name, quantity, unit_price FROM order_items WHERE order_id = ? ORDER BY id', [$order['id']])->fetchAll();
            }
            return ['orders' => $orders];
    }
    return null;
}
