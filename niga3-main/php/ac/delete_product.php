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
    respond(400, ['success' => 0, 'message' => 'A valid product ID is required']);
}

$imagePath = null;

try {
    require_once __DIR__ . '/../core/connections.php';

    // Keep the requested delete audit row and its original product ID.
    $foreignKeyStmt = $conn->prepare(
        'SELECT COUNT(*) AS constraint_count
         FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = "stock_logs"
           AND COLUMN_NAME = "product_id"
           AND REFERENCED_TABLE_NAME = "products"'
    );
    $foreignKeyStmt->execute();
    $hasProductForeignKey = (int) $foreignKeyStmt->get_result()->fetch_assoc()['constraint_count'] > 0;
    $foreignKeyStmt->close();
    if ($hasProductForeignKey) {
        respond(409, [
            'success' => 0,
            'message' => 'Remove the stock_logs product foreign key before deleting products so the delete audit can be retained'
        ]);
    }

    $userId = (int) $_SESSION['id'];
    $userStmt = $conn->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
    $userStmt->bind_param('i', $userId);
    $userStmt->execute();
    $userExists = $userStmt->get_result()->num_rows === 1;
    $userStmt->close();
    if (!$userExists) {
        respond(400, ['success' => 0, 'message' => 'Your portal account has no matching inventory user record']);
    }

    $productId = (int) $idInput;
    $conn->begin_transaction();

    $productStmt = $conn->prepare('SELECT quantity, image_path FROM products WHERE id = ? FOR UPDATE');
    $productStmt->bind_param('i', $productId);
    $productStmt->execute();
    $product = $productStmt->get_result()->fetch_assoc();
    $productStmt->close();
    if (!$product) {
        $conn->rollback();
        respond(404, ['success' => 0, 'message' => 'Product not found']);
    }

    $quantityChanged = -(int) $product['quantity'];
    $action = 'DELETED';
    $platform = 'WEB';
    $logStmt = $conn->prepare(
        'INSERT INTO stock_logs (product_id, user_id, action_type, quantity_changed, platform)
         VALUES (?, ?, ?, ?, ?)'
    );
    $logStmt->bind_param('iisis', $productId, $userId, $action, $quantityChanged, $platform);
    $logStmt->execute();
    $logStmt->close();

    $deleteStmt = $conn->prepare('DELETE FROM products WHERE id = ?');
    $deleteStmt->bind_param('i', $productId);
    $deleteStmt->execute();
    $deleteStmt->close();
    $imagePath = $product['image_path'];

    $conn->commit();

    if ($imagePath) {
        $imageFile = __DIR__ . '/../../uploads/products/' . basename($imagePath);
        if (is_file($imageFile) && !@unlink($imageFile)) {
            error_log('Could not remove deleted product image: ' . $imageFile);
        }
    }

    respond(200, ['success' => 1, 'message' => 'Product deleted']);
} catch (Throwable $e) {
    if (isset($conn) && $conn->connect_errno === 0) {
        $conn->rollback();
    }
    error_log('Product delete failed: ' . $e->getMessage());
    respond(500, ['success' => 0, 'message' => 'Could not delete product']);
}
