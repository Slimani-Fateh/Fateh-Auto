<?php
declare(strict_types=1);

function productData(PDO $db, array $data): array
{
    $name = field($data, 'name', 'Vehicle name', 2, 120);
    $alias = strtolower(field($data, 'alias', 'Vehicle code', 2, 120));
    if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $alias)) {
        throw new ApiError(422, 'Use letters, numbers and hyphens in the vehicle code.');
    }
    $price = $data['price'] ?? '';
    if (!is_scalar($price) || !preg_match('/^\d{1,11}(?:\.\d{1,2})?$/D', (string)$price)) {
        throw new ApiError(422, 'Enter a non-negative price with up to two decimal places.');
    }
    $image = field($data, 'image', 'Image', 1, 255);
    if (!preg_match('/^[a-z0-9-]+\.webp$/D', $image) || !is_file(__DIR__ . '/../public/assets/' . $image)) {
        throw new ApiError(422, 'Choose an image from the site assets.');
    }
    $category = integer($data['category_id'] ?? null);
    if (!sql($db, 'SELECT 1 FROM categories WHERE id = ?', [$category])->fetchColumn()) {
        throw new ApiError(422, 'Select a valid category.');
    }
    $short = field($data, 'short_description', 'Short description', 3, 255);
    $description = field($data, 'description', 'Description', 3, 3000);
    $available = ($data['available'] ?? '') === 'on' ? 1 : 0;
    return [$category, $name, $alias, $short, $description, (string)$price, $image, $available, $short, $name];
}

function adminRoute(PDO $db, ?array $user, string $route): ?array
{
    if (!str_contains($route, ' /api/admin/')) {
        return null;
    }
    $adminId = requireAdmin($user);
    switch ($route) {
        case 'GET /api/admin/products':
            $columns = ['name' => 'p.name', 'price' => 'p.price', 'category' => 'c.name', 'available' => 'p.available', 'id' => 'p.id'];
            $sort = field($_GET, 'sort', 'Sort', 0, 20);
            $column = $columns[$sort] ?? $columns['id'];
            $direction = ($_GET['direction'] ?? '') === 'desc' ? 'DESC' : 'ASC';
            return [
                'products' => sql($db, "SELECT p.*, c.name AS category FROM products p JOIN categories c ON c.id = p.category_id
                    ORDER BY $column $direction, p.id")->fetchAll(),
                'categories' => sql($db, 'SELECT id, name FROM categories ORDER BY id')->fetchAll(),
            ];

        case 'POST /api/admin/products':
        case 'PUT /api/admin/products':
            $data = input();
            $values = productData($db, $data);
            try {
                $id = atomic($db, function () use ($db, $route, $data, $values): int {
                    if ($route === 'POST /api/admin/products') {
                        sql($db, 'INSERT INTO products (manufacturer_id, category_id, name, alias, short_description, description,
                            price, image, available, meta_description, meta_title) VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', $values);
                        $id = (int)$db->lastInsertId();
                        http_response_code(201);
                    } else {
                        $id = integer($data['id'] ?? null);
                        $previous = rowOr404(sql($db, 'SELECT id, image FROM products WHERE id = ? FOR UPDATE', [$id]));
                        sql($db, 'UPDATE products SET category_id = ?, name = ?, alias = ?, short_description = ?, description = ?,
                            price = ?, image = ?, available = ?, meta_description = ?, meta_title = ? WHERE id = ?', [...$values, $id]);
                        sql($db, 'DELETE FROM product_images WHERE product_id = ? AND image = ?', [$id, $previous['image']]);
                    }
                    sql($db, 'INSERT INTO product_images (product_id, image, title) VALUES (?, ?, ?)
                        ON DUPLICATE KEY UPDATE title = ?', [$id, $values[6], $values[1], $values[1]]);
                    return $id;
                });
            } catch (PDOException $error) {
                duplicate($error, 'This vehicle code is already in use.');
            }
            return ['id' => $id, 'message' => 'Vehicle saved.'];

        case 'DELETE /api/admin/products':
            $data = input();
            $id = integer($data['id'] ?? null);
            if (!sql($db, 'DELETE FROM products WHERE id = ?', [$id])->rowCount()) {
                throw new ApiError(404, 'Vehicle not found.');
            }
            return ['message' => 'Vehicle deleted.'];

        case 'GET /api/admin/users':
            return ['users' => sql($db, 'SELECT id, name, email, role, active, created_at, last_login FROM users ORDER BY id DESC')->fetchAll()];

        case 'PUT /api/admin/users':
            $data = input();
            $id = integer($data['id'] ?? null);
            $role = $data['role'] ?? '';
            $active = integer($data['active'] ?? null, 0, 1);
            if (!in_array($role, ['user', 'admin'], true) || $id === $adminId) {
                throw new ApiError(422, 'Select a valid role for a different account.');
            }
            atomic($db, function () use ($db, $id, $role, $active): void {
                rowOr404(sql($db, 'SELECT id FROM users WHERE id = ? FOR UPDATE', [$id]));
                sql($db, 'UPDATE users SET role = ?, active = ? WHERE id = ?', [$role, $active, $id]);
                if (!$active) {
                    sql($db, 'DELETE FROM user_sessions WHERE user_id = ?', [$id]);
                }
            });
            return ['message' => 'Account updated.'];

        case 'GET /api/admin/feedback':
            return ['feedback' => sql($db, 'SELECT f.*, u.name FROM feedback f JOIN users u ON f.user_id = u.id ORDER BY f.id DESC LIMIT 200')->fetchAll()];

        case 'PUT /api/admin/feedback':
            $data = input();
            $id = integer($data['id'] ?? null);
            $status = $data['status'] ?? '';
            if (!in_array($status, ['new', 'in_progress', 'resolved'], true)) {
                throw new ApiError(422, 'Select a valid feedback status.');
            }
            rowOr404(sql($db, 'SELECT id FROM feedback WHERE id = ?', [$id]));
            sql($db, 'UPDATE feedback SET status = ? WHERE id = ?', [$status, $id]);
            return ['message' => 'Feedback updated.'];
    }
    return null;
}
