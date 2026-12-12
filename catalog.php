<?php
declare(strict_types=1);

function recentlyViewed(PDO $db): array
{
    $result = [];
    foreach ($_SESSION['viewed'] ?? [] as $id) {
        $item = sql($db, 'SELECT id, name, alias FROM products WHERE id = ?', [$id])->fetch();
        if ($item) {
            $result[] = $item;
        }
    }
    return $result;
}

function catalogRoute(PDO $db, string $route): ?array
{
    if ($route === 'GET /api/search') {
        $query = field($_GET, 'q', 'Search query', 0, 100);
        $category = field($_GET, 'category', 'Category', 0, 80);
        if ($query !== '') {
            remember('history', $query, 8);
        }
        $conditions = [];
        $values = [];
        if ($query !== '') {
            $term = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $conditions[] = "(p.name LIKE ? ESCAPE '!' OR p.description LIKE ? ESCAPE '!' OR p.short_description LIKE ? ESCAPE '!')";
            array_push($values, $term, $term, $term);
        }
        if ($category !== '') {
            $conditions[] = 'c.alias = ?';
            $values[] = $category;
        }
        $where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';
        $products = sql($db, "SELECT p.id, p.name, p.alias, p.short_description, p.price, p.image, p.available, c.name AS category, c.alias AS category_alias,
            (SELECT GROUP_CONCAT(pp.property_value ORDER BY pp.id SEPARATOR ' | ') FROM product_properties pp WHERE pp.product_id = p.id) AS specs
            FROM products p JOIN categories c ON c.id = p.category_id $where ORDER BY c.id, p.id LIMIT 200", $values)->fetchAll();
        return ['products' => $products];
    }
    if ($route === 'GET /api/product') {
        $alias = field($_GET, 'alias', 'Vehicle code', 1, 120);
        $product = rowOr404(sql($db, 'SELECT p.*, c.name AS category, m.name AS manufacturer
            FROM products p JOIN categories c ON c.id = p.category_id
            JOIN manufacturers m ON m.id = p.manufacturer_id WHERE p.alias = ?', [$alias]));
        $id = (int)$product['id'];
        remember('viewed', $id, 5);
        $product['properties'] = sql($db, 'SELECT property_name, property_value, property_price FROM product_properties WHERE product_id = ? ORDER BY id', [$id])->fetchAll();
        $product['images'] = sql($db, 'SELECT image, title FROM product_images WHERE product_id = ? ORDER BY id', [$id])->fetchAll();
        return ['product' => $product];
    }
    return null;
}
