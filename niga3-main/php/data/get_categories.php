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

try {
    require_once __DIR__ . '/../core/connections.php';

    $stmt = $conn->prepare(
        'SELECT c.id, c.name, c.description, COUNT(p.id) AS product_count
         FROM categories c
         LEFT JOIN products p ON p.category_id = c.id
         GROUP BY c.id, c.name, c.description
         ORDER BY c.name, c.id'
    );
    $stmt->execute();
    $categories = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    foreach ($categories as &$category) {
        $category['id'] = (int) $category['id'];
        $category['product_count'] = (int) $category['product_count'];
    }
    unset($category);

    respond(200, ['success' => 1, 'message' => 'Categories loaded', 'categories' => $categories]);
} catch (Throwable $e) {
    error_log('Category list failed: ' . $e->getMessage());
    respond(500, ['success' => 0, 'message' => 'Could not load categories']);
}
