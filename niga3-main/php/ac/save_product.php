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

function remove_product_image($relativePath)
{
    if (!$relativePath) {
        return;
    }
    $path = __DIR__ . '/../../uploads/products/' . basename($relativePath);
    if (is_file($path) && !@unlink($path)) {
        error_log('Could not remove replaced product image: ' . $path);
    }
}

function post_text($key)
{
    if (!isset($_POST[$key])) {
        return '';
    }
    if (!is_string($_POST[$key])) {
        respond(400, ['success' => 0, 'message' => 'Invalid ' . $key]);
    }
    return trim($_POST[$key]);
}

if (!isset($_SESSION['id'])) {
    respond(401, ['success' => 0, 'message' => 'Not logged in']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond(405, ['success' => 0, 'message' => 'Method not allowed']);
}

$productIdInput = post_text('id');
$name = post_text('name');
$sku = post_text('sku');
$categoryInput = post_text('category_id');
$description = post_text('description');
$priceInput = post_text('unit_price');
$quantityInput = post_text('quantity');
$thresholdInput = post_text('min_stock_threshold');

if (!is_string($productIdInput) || ($productIdInput !== '' && (!ctype_digit($productIdInput) || (int) $productIdInput < 1))) {
    respond(400, ['success' => 0, 'message' => 'Invalid product']);
}
if ($name === '' || strlen($name) > 100) {
    respond(400, ['success' => 0, 'message' => 'Name is required and must be 100 characters or fewer']);
}
if ($sku === '' || strlen($sku) > 100) {
    respond(400, ['success' => 0, 'message' => 'SKU is required and must be 100 characters or fewer']);
}
if (!is_string($categoryInput) || !ctype_digit($categoryInput) || (int) $categoryInput < 1) {
    respond(400, ['success' => 0, 'message' => 'Select a valid category']);
}
if (!is_string($priceInput) || !is_numeric($priceInput) || (float) $priceInput < 0 || (float) $priceInput > 99999999.99) {
    respond(400, ['success' => 0, 'message' => 'Unit price must be a non-negative number']);
}
if (!is_string($quantityInput) || !ctype_digit($quantityInput) || (int) $quantityInput > 1000000000) {
    respond(400, ['success' => 0, 'message' => 'Quantity must be a whole number of 0 or more']);
}
if (!is_string($thresholdInput) || !ctype_digit($thresholdInput) || (int) $thresholdInput > 1000000000) {
    respond(400, ['success' => 0, 'message' => 'Minimum threshold must be a whole number of 0 or more']);
}
if (strlen($description) > 10000) {
    respond(400, ['success' => 0, 'message' => 'Description is too long']);
}

$upload = null;
if (isset($_FILES['image'])) {
    $file = $_FILES['image'];
    if (!is_array($file) || !isset($file['error'], $file['size'], $file['tmp_name']) || !is_int($file['error'])) {
        respond(400, ['success' => 0, 'message' => 'Invalid image upload']);
    }
} else {
    $file = null;
}

if ($file !== null && $file['error'] !== UPLOAD_ERR_NO_FILE) {
    if ($file['error'] !== UPLOAD_ERR_OK) {
        respond(400, ['success' => 0, 'message' => 'Image upload failed']);
    }
    if (!is_int($file['size']) || $file['size'] > 5 * 1024 * 1024) {
        respond(400, ['success' => 0, 'message' => 'Image must be 5MB or smaller']);
    }
    if (!is_string($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        respond(400, ['success' => 0, 'message' => 'Invalid image upload']);
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $allowedTypes = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp'
    ];
    if (!isset($allowedTypes[$mime])) {
        respond(400, ['success' => 0, 'message' => 'Only JPG, PNG, and WEBP images are allowed']);
    }
    $upload = ['temporary_path' => $file['tmp_name'], 'extension' => $allowedTypes[$mime]];
}

$newImagePath = null;
$newImageAbsolutePath = null;
$oldImagePath = null;

try {
    require_once __DIR__ . '/../core/connections.php';

    $userId = (int) $_SESSION['id'];
    $categoryId = (int) $categoryInput;
    $quantity = (int) $quantityInput;
    $threshold = (int) $thresholdInput;
    $price = round((float) $priceInput, 2);
    $productId = $productIdInput === '' ? null : (int) $productIdInput;

    $userStmt = $conn->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
    $userStmt->bind_param('i', $userId);
    $userStmt->execute();
    $userExists = $userStmt->get_result()->num_rows === 1;
    $userStmt->close();
    if (!$userExists) {
        respond(400, ['success' => 0, 'message' => 'Your portal account has no matching inventory user record']);
    }

    $categoryStmt = $conn->prepare('SELECT id FROM categories WHERE id = ? LIMIT 1');
    $categoryStmt->bind_param('i', $categoryId);
    $categoryStmt->execute();
    $categoryExists = $categoryStmt->get_result()->num_rows === 1;
    $categoryStmt->close();
    if (!$categoryExists) {
        respond(400, ['success' => 0, 'message' => 'The selected category does not exist']);
    }

    $conn->begin_transaction();
    $oldQuantity = 0;
    if ($productId !== null) {
        $existingStmt = $conn->prepare(
            'SELECT name, sku, category_id, description, unit_price, quantity, image_path
             FROM products WHERE id = ? FOR UPDATE'
        );
        $existingStmt->bind_param('i', $productId);
        $existingStmt->execute();
        $existingProduct = $existingStmt->get_result()->fetch_assoc();
        $existingStmt->close();
        if (!$existingProduct) {
            $conn->rollback();
            respond(404, ['success' => 0, 'message' => 'Product not found']);
        }
        $oldQuantity = (int) $existingProduct['quantity'];
        $oldImagePath = $existingProduct['image_path'];
    }

    if ($upload !== null) {
        $uploadDirectory = __DIR__ . '/../../uploads/products/';
        if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
            throw new RuntimeException('Could not create product image directory');
        }
        $fileName = 'item_' . bin2hex(random_bytes(16)) . '.' . $upload['extension'];
        $newImageAbsolutePath = $uploadDirectory . $fileName;
        if (!move_uploaded_file($upload['temporary_path'], $newImageAbsolutePath)) {
            throw new RuntimeException('Could not save product image');
        }
        $newImagePath = 'uploads/products/' . $fileName;
    }

    if ($productId === null) {
        $imagePath = $newImagePath ?? '';
        $stmt = $conn->prepare(
            'INSERT INTO products
                (name, sku, category_id, description, unit_price, quantity, min_stock_threshold, image_path)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('ssisdiis', $name, $sku, $categoryId, $description, $price, $quantity, $threshold, $imagePath);
        $stmt->execute();
        $productId = $conn->insert_id;
        $stmt->close();

        $action = 'CREATED';
        $quantityChanged = $quantity;
        $logStmt = $conn->prepare(
            'INSERT INTO stock_logs (product_id, user_id, action_type, quantity_changed, platform)
             VALUES (?, ?, ?, ?, ?)'
        );
        $platform = 'WEB';
        $logStmt->bind_param('iisis', $productId, $userId, $action, $quantityChanged, $platform);
        $logStmt->execute();
        $logStmt->close();
    } else {
        $imagePath = $newImagePath ?? $oldImagePath;
        $stmt = $conn->prepare(
            'UPDATE products
             SET name = ?, sku = ?, category_id = ?, description = ?, unit_price = ?,
                 quantity = ?, min_stock_threshold = ?, image_path = ?
             WHERE id = ?'
        );
        $stmt->bind_param('ssisdiisi', $name, $sku, $categoryId, $description, $price, $quantity, $threshold, $imagePath, $productId);
        $stmt->execute();
        $stmt->close();

        $quantityChanged = $quantity - $oldQuantity;

        $action = 'UPDATED';
        $logStmt = $conn->prepare(
            'INSERT INTO stock_logs (product_id, user_id, action_type, quantity_changed, platform)
             VALUES (?, ?, ?, 0, ?)'
        );
        $platform = 'WEB';
        $logStmt->bind_param('iiss', $productId, $userId, $action, $platform);
        $logStmt->execute();
        $logStmt->close();
        if ($quantityChanged !== 0) {
            $action = $quantityChanged > 0 ? 'STOCK_IN' : 'STOCK_OUT';
            $logStmt = $conn->prepare(
                'INSERT INTO stock_logs (product_id, user_id, action_type, quantity_changed, platform)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $platform = 'WEB';
            $logStmt->bind_param('iisis', $productId, $userId, $action, $quantityChanged, $platform);
            $logStmt->execute();
            $logStmt->close();
        }
    }

    $conn->commit();

    if ($newImagePath !== null && $oldImagePath !== null) {
        remove_product_image($oldImagePath);
    }

    respond(200, [
        'success' => 1,
        'message' => $productIdInput === '' ? 'Product added' : 'Product updated',
        'id' => $productId
    ]);
} catch (mysqli_sql_exception $e) {
    if (isset($conn) && $conn->connect_errno === 0) {
        $conn->rollback();
    }
    if ($newImageAbsolutePath !== null && is_file($newImageAbsolutePath)) {
        @unlink($newImageAbsolutePath);
    }
    error_log('Product save failed: ' . $e->getMessage());
    if ((int) $e->getCode() === 1062) {
        respond(409, ['success' => 0, 'message' => 'That SKU is already in use']);
    }
    respond(500, ['success' => 0, 'message' => 'Could not save product']);
} catch (Throwable $e) {
    if (isset($conn) && $conn->connect_errno === 0) {
        $conn->rollback();
    }
    if ($newImageAbsolutePath !== null && is_file($newImageAbsolutePath)) {
        @unlink($newImageAbsolutePath);
    }
    error_log('Product save failed: ' . $e->getMessage());
    respond(500, ['success' => 0, 'message' => 'Could not save product']);
}
