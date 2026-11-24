<?php

// Tells the app who is logged in (same idea as your original get_user_session.php).
// Logged in:     HTTP 200 + user JSON
// Not logged in: HTTP 401 + error JSON

include_once "../core/connections.php";

$response = array();

session_start();
if (isset($_SESSION["id"])) {
    $response["id"] = $_SESSION["id"];
    $response["full_name"] = isset($_SESSION["full_name"]) ? $_SESSION["full_name"] : "";
    $response["email"] = isset($_SESSION["email"]) ? $_SESSION["email"] : "";
    $response["role"] = isset($_SESSION["role"]) ? $_SESSION["role"] : "";
    send_json(200, $response);
} else {
    send_error(401, "Not logged in");
}

?>