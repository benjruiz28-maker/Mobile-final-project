<?php

// ------------------------------------------------------------
// PART 1: Error handling + JSON helpers
// Every api file includes this file, so every api file gets them.
// ------------------------------------------------------------

// Never show PHP warnings on screen (they would break the JSON). Log them instead.
ini_set("display_errors", "0");
ini_set("log_errors", "1");
error_reporting(E_ALL);

// Catch any accidental output so it can't mix into the JSON.
ob_start();

header("Content-Type: application/json; charset=utf-8");

// Sends a JSON response with an HTTP status code, then stops the script.
function send_json($code, $response) {
    if (ob_get_length()) {
        ob_clean();
    }
    http_response_code($code);
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Sends {"status":"error","message":"..."} with an HTTP status code.
function send_error($code, $message) {
    $response = array();
    $response["status"] = "error";
    $response["message"] = $message;
    send_json($code, $response);
}

// Turn every PHP warning/notice into an exception so try/catch can deal with it.
set_error_handler(function ($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

// Anything nobody caught becomes a clean 500 error instead of an HTML stack trace.
set_exception_handler(function ($e) {
    error_log("Uncaught: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
    send_error(500, "Internal server error");
});

// Fatal errors skip the handlers above, so catch them here.
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err["type"], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
        error_log("Fatal: " . $err["message"] . " in " . $err["file"] . ":" . $err["line"]);
        if (ob_get_length()) {
            ob_clean();
        }
        if (!headers_sent()) {
            http_response_code(500);
            header("Content-Type: application/json; charset=utf-8");
        }
        echo json_encode(array("status" => "error", "message" => "Internal server error"));
    }
});

// Reads the data the app sent. Works for form fields (multipart or urlencoded) and raw JSON.
function read_input() {
    if ($_SERVER["REQUEST_METHOD"] === "POST" && !empty($_POST)) {
        return $_POST;
    }
    $raw = file_get_contents("php://input");
    if ($raw === false || $raw === "") {
        return array();
    }
    $type = isset($_SERVER["CONTENT_TYPE"]) ? $_SERVER["CONTENT_TYPE"] : "";
    if (stripos($type, "application/json") !== false) {
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            send_error(400, "Request body is not valid JSON");
        }
        return $data;
    }
    if (stripos($type, "multipart/form-data") !== false) {
        return array(); // PHP only reads multipart for POST. Use POST with _method=PUT.
    }
    $data = array();
    parse_str($raw, $data); // real PUT / DELETE with urlencoded body
    return $data;
}

// Gets a trimmed text value from the data, or null if it is missing or blank.
function input_str($data, $key) {
    if (!isset($data[$key]) || is_array($data[$key])) {
        return null;
    }
    $v = trim((string)$data[$key]);
    return $v === "" ? null : $v;
}

// ---- database connection ----
// PART 2: Database connection (same idea as your original file)

$SERVER = "localhost";
$USER = "root";
$PASSWORD = "";
$DB = "inventory_system";

// Make MySQLi throw exceptions on errors so try/catch can handle them.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$response = array();

try {
    $conn = mysqli_connect($SERVER, $USER, $PASSWORD, $DB);
    mysqli_set_charset($conn, "utf8mb4");
} catch (mysqli_sql_exception $e) {
    error_log("DB connection failed: " . $e->getMessage());
    send_error(500, "Could not connect to the database");
}

?>