<?php

// POST /api/login.php
// Send: email, password
// Success: HTTP 200 + {"id":..,"full_name":"..","email":"..","role":".."}
// Failure: HTTP 401 + {"status":"error","message":".."}

include_once "../core/connections.php";

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Allow: POST");
    send_error(405, "Use POST for login");
}

$data = read_input();
$email = input_str($data, "email");
$pwd = isset($data["password"]) && is_string($data["password"]) ? $data["password"] : "";

if ($email === null || $pwd === "") {
    send_error(400, "Email and password are required");
}

// Prepared statement: the ? is filled in separately, so the email can never change the SQL.
$sql = "SELECT id, full_name, email, password_hash, role FROM users WHERE email = ? LIMIT 1";
$stmt = mysqli_prepare($conn, $sql);
mysqli_stmt_bind_param($stmt, "s", $email);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$row = mysqli_fetch_assoc($result);
mysqli_stmt_close($stmt);

// If the email doesn't exist we still check against a dummy hash,
// so a wrong email and a wrong password take the same time to answer.
$dummyHash = '$2y$10$n2NznFlUles0KPobEHIw0ulujNrVGNEEXqNl9mSLgeOrD0UZkFcZi';
$hash = $row ? $row["password_hash"] : $dummyHash;
$valid = password_verify($pwd, $hash);

if (!$row || !$valid) {
    send_error(401, "Invalid email or password");
}

// Same idea as your original: remember the user in the session.
session_start();
$_SESSION["id"] = (int)$row["id"];
$_SESSION["full_name"] = $row["full_name"];
$_SESSION["email"] = $row["email"];
$_SESSION["role"] = $row["role"];

$response["id"] = (int)$row["id"];
$response["full_name"] = $row["full_name"];
$response["email"] = $row["email"];
$response["role"] = $row["role"];

send_json(200, $response);

?>