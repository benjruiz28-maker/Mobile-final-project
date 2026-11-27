<?php
// php/ac/login.php
session_start();
require_once __DIR__ . '/../core/connection.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../../login.html');
    exit;
}

$loginInput    = trim($_POST['username'] ?? '');
$passwordInput = $_POST['password'] ?? '';

if ($loginInput === '' || $passwordInput === '') {
    header('Location: ../../login.html?error=empty_fields');
    exit;
}


$sql = 'SELECT user_id, username, first_name, last_name, password
        FROM user
        WHERE username = :username
          AND status = 1
        LIMIT 1';

$stmt = $pdo->prepare($sql);
$stmt->execute([':username' => $loginInput]);
$user = $stmt->fetch();

if ($user && hash_equals(strtolower((string) $user['password']), md5($passwordInput))) {
    session_regenerate_id(true);
    $_SESSION['id']        = $user['user_id'];
    $_SESSION['user_id']   = $user['user_id'];
    $_SESSION['user']      = $user['username'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['first_name'] = $user['first_name'];
    $_SESSION['last_name']  = $user['last_name'];
    $_SESSION['role']       = 'USER';

    header('Location: ../../dashboard.html');
    exit;
}

header('Location: ../../login.html?error=invalid_credentials');
exit;