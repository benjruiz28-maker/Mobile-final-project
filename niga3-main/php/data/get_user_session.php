<?php
// php/data/get_user_session.php
session_start();
header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['id']) && !isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode([
        'authenticated' => false,
        'success'       => false,
        'message'       => 'Not logged in'
    ]);
    exit;
}

echo json_encode([
    'authenticated' => true,
    'success'       => true,
    'user_id'       => $_SESSION['user_id'] ?? $_SESSION['id'],
    'username'      => $_SESSION['username'] ?? $_SESSION['user'] ?? '',
    'first_name'    => $_SESSION['first_name'] ?? '',
    'last_name'     => $_SESSION['last_name'] ?? '',
    'role'          => $_SESSION['role'] ?? 'USER'
]);