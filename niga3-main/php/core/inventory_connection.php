<?php
// Separate connection so portal authentication can remain on user_info.
$host = 'localhost';
$dbname = 'inventory_system';
$username = 'root';
$password = '';
$charset = 'utf8mb4';

$dsn = "mysql:host=$host;dbname=$dbname;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $inventoryPdo = new PDO($dsn, $username, $password, $options);
} catch (PDOException $e) {
    error_log('Inventory database connection failed: ' . $e->getMessage());
    throw $e;
}
