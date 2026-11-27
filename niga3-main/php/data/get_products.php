<?php
ob_start();
ini_set('display_errors', '0');
error_reporting(E_ALL);
session_start();
header('Content-Type: application/json; charset=utf-8');

function respond($status, $payload)
{
    if (ob_get_length()) {
        ob_clean();
    }
    http_response_code($status);
    echo json_encode($payload);
    exit;
}

if (!isset($_SESSION['id'])) {
    respond(401, ['success' => 0, 'message' => 'Not logged in']);
}

$searchInput = $_GET['search'] ?? '';
$categoryId = $_GET['category_id'] ?? '';

if (!is_string($searchInput)) {
    respond(400, ['success' => 0, 'message' => 'Search must be text']);
}
if (!is_string($categoryId) || ($categoryId !== '' && !ctype_digit($categoryId))) {
    respond(400, ['success' => 0, 'message' => 'Invalid category']);
}

$search = trim($searchInput);
if (strlen($search) > 150) {
    respond(400, ['success' => 0, 'message' => 'Search must be 150 characters or fewer']);
}

try {
    require_once __DIR__ . '/../core/connections.php';

    $categoryId = $categoryId === '' ? 0 : (int) $categoryId;
    $sql = 'SELECT p.id, p.name, p.sku, p.category_id, c.name AS category_name,
                   p.description, p.unit_price, p.quantity,
                   p.min_stock_threshold, p.image_path
            FROM products p
            INNER JOIN categories c ON c.id = p.category_id
            WHERE (? = ? OR p.name LIKE CONCAT("%", ?, "%") OR p.sku LIKE CONCAT("%", ?, "%"))
              AND (? = 0 OR p.category_id = ?)
            ORDER BY p.name, p.id';
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('ssssii', $search, $search, $search, $search, $categoryId, $categoryId);
    $stmt->execute();
    $products = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    foreach ($products as &$product) {
        $product['id'] = (int) $product['id'];
        $product['category_id'] = (int) $product['category_id'];
        $product['unit_price'] = (float) $product['unit_price'];
        $product['quantity'] = (int) $product['quantity'];
        $product['min_stock_threshold'] = (int) $product['min_stock_threshold'];
    }
    unset($product);

    respond(200, ['success' => 1, 'message' => 'Products loaded', 'products' => $products]);
} catch (Throwable $e) {
    error_log('Product list failed: ' . $e->getMessage());
    respond(500, ['success' => 0, 'message' => 'Could not load products']);
}
