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

function post_value($key)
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

$idInput = post_value('id');
$name = post_value('name');
$description = post_value('description');

if ($idInput !== '' && (!ctype_digit($idInput) || (int) $idInput < 1)) {
    respond(400, ['success' => 0, 'message' => 'Invalid category']);
}
if ($name === '' || strlen($name) > 100) {
    respond(400, ['success' => 0, 'message' => 'Name is required and must be 100 characters or fewer']);
}
if (strlen($description) > 10000) {
    respond(400, ['success' => 0, 'message' => 'Description is too long']);
}

try {
    require_once __DIR__ . '/../core/connections.php';
    if ($idInput === '') {
        $stmt = $conn->prepare('INSERT INTO categories (name, description) VALUES (?, ?)');
        $stmt->bind_param('ss', $name, $description);
        $stmt->execute();
        $stmt->close();
        respond(201, ['success' => 1, 'message' => 'Category added']);
    }

    $id = (int) $idInput;
    $stmt = $conn->prepare('UPDATE categories SET name = ?, description = ? WHERE id = ?');
    $stmt->bind_param('ssi', $name, $description, $id);
    $stmt->execute();
    $changed = $stmt->affected_rows;
    $stmt->close();

    $existsStmt = $conn->prepare('SELECT id FROM categories WHERE id = ? LIMIT 1');
    $existsStmt->bind_param('i', $id);
    $existsStmt->execute();
    $exists = $existsStmt->get_result()->num_rows === 1;
    $existsStmt->close();
    if (!$exists) {
        respond(404, ['success' => 0, 'message' => 'Category not found']);
    }

    respond(200, ['success' => 1, 'message' => $changed ? 'Category updated' : 'Category unchanged']);
} catch (mysqli_sql_exception $e) {
    error_log('Category save failed: ' . $e->getMessage());
    if ((int) $e->getCode() === 1062) {
        respond(409, ['success' => 0, 'message' => 'A category with that name already exists']);
    }
    respond(500, ['success' => 0, 'message' => 'Could not save category']);
} catch (Throwable $e) {
    error_log('Category save failed: ' . $e->getMessage());
    respond(500, ['success' => 0, 'message' => 'Could not save category']);
}
