<?php
ob_start();
ini_set('display_errors', '0');
error_reporting(E_ALL);
set_error_handler(function ($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond(405, ['success' => 0, 'message' => 'Method not allowed']);
}

$idInput = $_POST['id'] ?? '';
if (!is_string($idInput) || !ctype_digit($idInput) || (int) $idInput < 1) {
    respond(400, ['success' => 0, 'message' => 'A valid category ID is required']);
}

try {
    require_once __DIR__ . '/../core/connections.php';
    $id = (int) $idInput;

    $existsStmt = $conn->prepare('SELECT id FROM categories WHERE id = ? LIMIT 1');
    $existsStmt->bind_param('i', $id);
    $existsStmt->execute();
    $exists = $existsStmt->get_result()->num_rows === 1;
    $existsStmt->close();
    if (!$exists) {
        respond(404, ['success' => 0, 'message' => 'Category not found']);
    }

    $productsStmt = $conn->prepare('SELECT COUNT(*) AS product_count FROM products WHERE category_id = ?');
    $productsStmt->bind_param('i', $id);
    $productsStmt->execute();
    $productCount = (int) $productsStmt->get_result()->fetch_assoc()['product_count'];
    $productsStmt->close();
    if ($productCount > 0) {
        respond(409, [
            'success' => 0,
            'message' => 'This category still has products. Move or delete them first.'
        ]);
    }

    $deleteStmt = $conn->prepare('DELETE FROM categories WHERE id = ?');
    $deleteStmt->bind_param('i', $id);
    $deleteStmt->execute();
    $deleteStmt->close();
    respond(200, ['success' => 1, 'message' => 'Category deleted']);
} catch (mysqli_sql_exception $e) {
    error_log('Category delete failed: ' . $e->getMessage());
    if ((int) $e->getCode() === 1451) {
        respond(409, [
            'success' => 0,
            'message' => 'This category still has products. Move or delete them first.'
        ]);
    }
    respond(500, ['success' => 0, 'message' => 'Could not delete category']);
} catch (Throwable $e) {
    error_log('Category delete failed: ' . $e->getMessage());
    respond(500, ['success' => 0, 'message' => 'Could not delete category']);
}
