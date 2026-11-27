<?php
// Inventory CRUD uses the reference inventory_system database.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$conn = new mysqli('localhost', 'root', '', 'inventory_system');
$conn->set_charset('utf8mb4');
