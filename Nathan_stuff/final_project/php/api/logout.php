<?php

// Ends the login session (same idea as your original logout.php).

include_once "../core/connections.php";

session_start();
session_destroy();

$response = array();
$response["status"] = "success";
$response["message"] = "Logged out";

send_json(200, $response);

?>