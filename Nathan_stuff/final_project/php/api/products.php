<?php

// /api/products.php
//   GET    list products  (?category_id=X  ?search=word  ?sort=low_stock|newest  ?id=X for one product)
//   POST   create product (multipart/form-data, optional file field "image")
//   PUT    update product (or POST with _method=PUT) - details and/or stock
//   DELETE delete product (?id=X, or POST with _method=DELETE)
//
// Low stock rule (from the database spec): quantity < min_stock_threshold

include_once "../core/connections.php";

define("MAX_IMAGE_BYTES", 5 * 1024 * 1024);   // 5MB
define("UPLOAD_DIR_REL", "uploads/products/"); // where images are saved
define("MAX_NUMBER", 1000000000);

// The query used to read products (joined with the category name).
define("PRODUCT_SELECT",
    "SELECT p.id, p.category_id, c.name AS category_name, p.sku, p.name, p.description,
            p.unit_price, p.quantity, p.min_stock_threshold, p.image_path, p.updated_at
     FROM products p
     LEFT JOIN categories c ON c.id = p.category_id");


// =====================================================================
// SECTION 1: Small helpers
// =====================================================================

// Runs a prepared statement. $types are the letters (s = text, i = whole number, d = decimal)
// and $params are the values, in the same order as the ? marks in $sql.
function db_run($conn, $sql, $types = "", $params = array()) {
    $stmt = mysqli_prepare($conn, $sql);
    if ($types !== "") {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    mysqli_stmt_execute($stmt);
    return $stmt;
}

// Reads every row from a SELECT statement into an array.
function db_rows($stmt) {
    $rows = array();
    $result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($result)) {
        $rows[] = $row;
    }
    mysqli_stmt_close($stmt);
    return $rows;
}

function str_len($s) {
    return function_exists("mb_strlen") ? mb_strlen($s) : strlen($s);
}

function is_whole_number($v, $allowNegative = false) {
    if (!is_string($v) && !is_int($v)) {
        return false;
    }
    $pattern = $allowNegative ? '/^-?\d+$/' : '/^\d+$/';
    return (bool)preg_match($pattern, (string)$v);
}

// Full web address of a saved image, or null when the product has no image.
function image_url($imagePath) {
    if ($imagePath === null || $imagePath === "") {
        return null;
    }
    $https = (!empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off");
    $scheme = $https ? "https" : "http";
    $host = isset($_SERVER["HTTP_HOST"]) ? $_SERVER["HTTP_HOST"] : "localhost";
    $base = rtrim(str_replace("\\", "/", dirname(dirname($_SERVER["SCRIPT_NAME"]))), "/");
    return $scheme . "://" . $host . $base . "/" . $imagePath;
}

// Turns a database row into the JSON the app receives.
function format_product($r) {
    $qty = (int)$r["quantity"];
    $min = (int)$r["min_stock_threshold"];

    $p = array();
    $p["id"] = (int)$r["id"];
    $p["category_id"] = (int)$r["category_id"];
    $p["category_name"] = $r["category_name"];
    $p["sku"] = $r["sku"];
    $p["name"] = $r["name"];
    $p["description"] = $r["description"];
    $p["unit_price"] = (float)$r["unit_price"];
    $p["quantity"] = $qty;
    $p["min_stock_threshold"] = $min;
    $p["is_low_stock"] = ($qty < $min);   // true / false
    $p["image_url"] = image_url($r["image_path"]);
    $p["updated_at"] = $r["updated_at"];
    return $p;
}

function get_product($conn, $id) {
    $rows = db_rows(db_run($conn, PRODUCT_SELECT . " WHERE p.id = ?", "i", array($id)));
    return $rows ? format_product($rows[0]) : null;
}

// Saves one line in stock_logs (CREATED, STOCK_IN, STOCK_OUT or UPDATED).
function write_log($conn, $productId, $userId, $action, $change, $platform) {
    $sql = "INSERT INTO stock_logs (product_id, user_id, action_type, quantity_changed, platform)
            VALUES (?, ?, ?, ?, ?)";
    $stmt = db_run($conn, $sql, "iisis", array($productId, $userId, $action, $change, $platform));
    mysqli_stmt_close($stmt);
}


// =====================================================================
// SECTION 2: Checking what the app sent (each one answers 400 if bad)
// =====================================================================

function clean_id($v) {
    if ($v === null || !is_whole_number($v) || (int)$v < 1 || (int)$v > MAX_NUMBER) {
        send_error(400, "A valid id is required");
    }
    return (int)$v;
}

function clean_name($v) {
    if ($v === null) {
        send_error(400, "name is required");
    }
    if (str_len($v) > 150) {
        send_error(400, "name must be 150 characters or fewer");
    }
    return $v;
}

function clean_sku($v) {
    if ($v === null) {
        send_error(400, "sku is required");
    }
    if (str_len($v) > 50) {
        send_error(400, "sku must be 50 characters or fewer");
    }
    return $v;
}

// Whole number, 0 or more. If nothing was sent, uses $default (null default = required).
function clean_count($v, $default, $field) {
    if ($v === null) {
        if ($default === null) {
            send_error(400, "$field must be a whole number");
        }
        return $default;
    }
    if (!is_whole_number($v) || (int)$v > MAX_NUMBER) {
        send_error(400, "$field must be a whole number of 0 or more");
    }
    return (int)$v;
}

// Whole number that may be negative, like 10 or -3.
function clean_signed($v, $field) {
    if ($v === null || !is_whole_number($v, true) || abs((int)$v) > MAX_NUMBER) {
        send_error(400, "$field must be a whole number (like 10 or -3)");
    }
    return (int)$v;
}

function clean_price($v, $default) {
    if ($v === null) {
        if ($default === null) {
            send_error(400, "unit_price must be a number");
        }
        return $default;
    }
    if (!is_numeric($v) || (float)$v < 0 || (float)$v > 99999999.99) {
        send_error(400, "unit_price must be a number of 0 or more");
    }
    return round((float)$v, 2);
}

// Every product needs a category that exists.
function clean_category($conn, $v) {
    if ($v === null) {
        send_error(400, "category_id is required");
    }
    $id = clean_id($v);
    $rows = db_rows(db_run($conn, "SELECT id FROM categories WHERE id = ?", "i", array($id)));
    if (!$rows) {
        send_error(400, "That category does not exist");
    }
    return $id;
}

// stock_logs needs to know WHO made the change, so user_id is required for create and update.
function clean_user($conn, $v) {
    if ($v === null) {
        send_error(400, "user_id is required");
    }
    $id = clean_id($v);
    $rows = db_rows(db_run($conn, "SELECT id FROM users WHERE id = ?", "i", array($id)));
    if (!$rows) {
        send_error(400, "That user does not exist");
    }
    return $id;
}

// WEB or MOBILE. This API is built for the Android app, so the default is MOBILE.
function clean_platform($v) {
    if ($v === null) {
        return "MOBILE";
    }
    $p = strtoupper($v);
    if ($p !== "WEB" && $p !== "MOBILE") {
        send_error(400, "platform must be WEB or MOBILE");
    }
    return $p;
}


// =====================================================================
// SECTION 3: Image upload
// =====================================================================

// If a file is bigger than PHP's limit, PHP silently drops all the data. Detect that.
function guard_upload_size() {
    $type = isset($_SERVER["CONTENT_TYPE"]) ? $_SERVER["CONTENT_TYPE"] : "";
    if ($_SERVER["REQUEST_METHOD"] === "POST"
        && empty($_POST) && empty($_FILES)
        && isset($_SERVER["CONTENT_LENGTH"]) && (int)$_SERVER["CONTENT_LENGTH"] > 0
        && stripos($type, "multipart/form-data") !== false) {
        send_error(400, "Upload is too big for the server. Images must be 5MB or smaller.");
    }
}

// Checks the uploaded image (type + size). Nothing is saved yet.
// Returns array(tmp, ext), or null if no image was sent.
function validate_upload() {
    if (!isset($_FILES["image"])) {
        return null;
    }
    $f = $_FILES["image"];
    if (is_array($f["error"])) {
        send_error(400, "Send one image in the field named 'image'");
    }
    if ($f["error"] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($f["error"] === UPLOAD_ERR_INI_SIZE || $f["error"] === UPLOAD_ERR_FORM_SIZE) {
        send_error(400, "Image is too large. Maximum size is 5MB.");
    }
    if ($f["error"] !== UPLOAD_ERR_OK) {
        send_error(400, "Image upload failed (code " . (int)$f["error"] . ")");
    }
    if ($f["size"] > MAX_IMAGE_BYTES) {
        send_error(400, "Image is too large. Maximum size is 5MB.");
    }
    if (!is_uploaded_file($f["tmp_name"])) {
        send_error(400, "Invalid upload");
    }

    // Look at the real file contents, not the file name or what the app claims it is.
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($f["tmp_name"]);
    $allowed = array("image/jpeg" => "jpg", "image/png" => "png", "image/webp" => "webp");
    if (!isset($allowed[$mime])) {
        send_error(400, "Only JPG, PNG or WEBP images are allowed");
    }
    return array("tmp" => $f["tmp_name"], "ext" => $allowed[$mime]);
}

// Moves the checked image into /uploads/products/ and returns its saved path.
function store_upload($upload) {
    $dir = dirname(__DIR__) . "/" . UPLOAD_DIR_REL;
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $name = bin2hex(random_bytes(16)) . "." . $upload["ext"];
    if (!move_uploaded_file($upload["tmp"], $dir . $name)) {
        throw new RuntimeException("Could not save uploaded image");
    }
    return UPLOAD_DIR_REL . $name;
}

// Deletes an image file from disk. Only touches files inside /uploads/products/.
function remove_image_file($relPath) {
    if ($relPath === null || $relPath === "") {
        return;
    }
    $path = dirname(__DIR__) . "/" . UPLOAD_DIR_REL . basename($relPath);
    if (is_file($path)) {
        @unlink($path);
    }
}


// =====================================================================
// SECTION 4: GET - list products (or one product)
// =====================================================================

function handle_get($conn) {

    // One product: GET ?id=5
    if (isset($_GET["id"])) {
        $id = clean_id(is_string($_GET["id"]) ? $_GET["id"] : null);
        $product = get_product($conn, $id);
        if (!$product) {
            send_error(404, "Product not found");
        }
        send_json(200, $product);
    }

    // Build the WHERE part only from the filters the app sent.
    $where = array();
    $types = "";
    $params = array();

    if (isset($_GET["category_id"]) && $_GET["category_id"] !== "") {
        $where[] = "p.category_id = ?";
        $types .= "i";
        $params[] = clean_id(is_string($_GET["category_id"]) ? $_GET["category_id"] : null);
    }

    if (isset($_GET["search"]) && $_GET["search"] !== "") {
        if (!is_string($_GET["search"])) {
            send_error(400, "search must be text");
        }
        $like = "%" . addcslashes(trim($_GET["search"]), "%_\\") . "%";
        $where[] = "(p.name LIKE ? OR p.sku LIKE ? OR p.description LIKE ?)";
        $types .= "sss";
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }

    // Sorting: low stock first (default) or newest first.
    $sort = isset($_GET["sort"]) && is_string($_GET["sort"]) ? $_GET["sort"] : "low_stock";
    if ($sort === "newest") {
        $order = "p.id DESC";
    } elseif ($sort === "low_stock") {
        $order = "(p.quantity < p.min_stock_threshold) DESC, p.id DESC";
    } else {
        send_error(400, "sort must be 'low_stock' or 'newest'");
    }

    $sql = PRODUCT_SELECT;
    if ($where) {
        $sql .= " WHERE " . implode(" AND ", $where);
    }
    $sql .= " ORDER BY " . $order;

    $rows = db_rows(db_run($conn, $sql, $types, $params));
    $list = array();
    foreach ($rows as $r) {
        $list[] = format_product($r);
    }
    send_json(200, $list);   // a JSON array of products
}


// =====================================================================
// SECTION 5: POST - create a product
// =====================================================================

function handle_create($conn) {
    guard_upload_size();
    $data = read_input();

    // Check everything first, before touching the database.
    $catId = clean_category($conn, input_str($data, "category_id"));
    $sku = clean_sku(input_str($data, "sku"));
    $name = clean_name(input_str($data, "name"));
    $desc = input_str($data, "description");
    $price = clean_price(input_str($data, "unit_price"), 0.0);
    $qty = clean_count(input_str($data, "quantity"), 0, "quantity");
    $min = clean_count(input_str($data, "min_stock_threshold"), 5, "min_stock_threshold");
    $userId = clean_user($conn, input_str($data, "user_id"));
    $platform = clean_platform(input_str($data, "platform"));
    $upload = validate_upload();

    $newImage = null;
    mysqli_begin_transaction($conn);   // all-or-nothing: product + log are saved together
    try {
        if ($upload) {
            $newImage = store_upload($upload);
        }

        $sql = "INSERT INTO products (category_id, sku, name, description, unit_price, quantity, min_stock_threshold, image_path)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = db_run($conn, $sql, "isssdiis", array($catId, $sku, $name, $desc, $price, $qty, $min, $newImage));
        mysqli_stmt_close($stmt);
        $id = mysqli_insert_id($conn);

        write_log($conn, $id, $userId, "CREATED", $qty, $platform);
        mysqli_commit($conn);
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        remove_image_file($newImage);   // don't leave an unused image behind
        throw $e;
    }

    send_json(201, get_product($conn, $id));
}


// =====================================================================
// SECTION 6: PUT - update details and/or stock
// =====================================================================

function handle_update($conn) {
    guard_upload_size();
    $data = read_input();

    $idRaw = isset($_GET["id"]) && is_string($_GET["id"]) ? $_GET["id"] : input_str($data, "id");
    $id = clean_id($idRaw);
    $userId = clean_user($conn, input_str($data, "user_id"));
    $platform = clean_platform(input_str($data, "platform"));

    // The columns that can be changed, and the letter used for each one.
    $colTypes = array(
        "category_id" => "i", "sku" => "s", "name" => "s", "description" => "s",
        "unit_price" => "d", "min_stock_threshold" => "i"
    );

    // Only the fields the app actually sent are checked and updated.
    $new = array();
    if (array_key_exists("category_id", $data)) {
        $new["category_id"] = clean_category($conn, input_str($data, "category_id"));
    }
    if (array_key_exists("sku", $data)) {
        $new["sku"] = clean_sku(input_str($data, "sku"));
    }
    if (array_key_exists("name", $data)) {
        $new["name"] = clean_name(input_str($data, "name"));
    }
    if (array_key_exists("description", $data)) {
        $new["description"] = input_str($data, "description");
    }
    if (array_key_exists("unit_price", $data)) {
        $new["unit_price"] = clean_price(input_str($data, "unit_price"), null);
    }
    if (array_key_exists("min_stock_threshold", $data)) {
        $new["min_stock_threshold"] = clean_count(input_str($data, "min_stock_threshold"), null, "min_stock_threshold");
    }

    // Stock: send EITHER quantity (the new total) OR quantity_change (+10 / -3).
    $hasQty = array_key_exists("quantity", $data);
    $hasDelta = array_key_exists("quantity_change", $data);
    if ($hasQty && $hasDelta) {
        send_error(400, "Send either quantity or quantity_change, not both");
    }
    $absQty = $hasQty ? clean_count(input_str($data, "quantity"), null, "quantity") : null;
    $delta = $hasDelta ? clean_signed(input_str($data, "quantity_change"), "quantity_change") : null;

    $upload = validate_upload();

    if (!$new && !$hasQty && !$hasDelta && !$upload) {
        send_error(400, "Nothing to update. Send at least one field to change.");
    }

    $newImage = null;
    $oldImage = null;
    mysqli_begin_transaction($conn);
    try {
        // Lock this product's row so two people changing stock at once can't clash.
        $rows = db_rows(db_run($conn, "SELECT * FROM products WHERE id = ? FOR UPDATE", "i", array($id)));
        if (!$rows) {
            mysqli_rollback($conn);
            send_error(404, "Product not found");
        }
        $old = $rows[0];

        // ---- stock ----
        $oldQty = (int)$old["quantity"];
        $newQty = $oldQty;
        if ($hasQty) {
            $newQty = $absQty;
        } elseif ($hasDelta) {
            $newQty = $oldQty + $delta;
        }
        if ($newQty < 0) {
            mysqli_rollback($conn);
            send_error(400, "Not enough stock. Only $oldQty in stock.");
        }
        if ($newQty > MAX_NUMBER) {
            mysqli_rollback($conn);
            send_error(400, "Quantity is too large");
        }

        // ---- details: keep only the values that really changed ----
        $sets = array();
        $types = "";
        $values = array();
        $detailsChanged = false;
        foreach ($new as $col => $val) {
            $type = $colTypes[$col];
            $same = false;
            if ($old[$col] === null && $val === null) {
                $same = true;
            } elseif ($old[$col] !== null && $val !== null) {
                if ($type === "d") {
                    $same = abs((float)$old[$col] - (float)$val) < 0.0001;
                } elseif ($type === "i") {
                    $same = ((int)$old[$col] === (int)$val);
                } else {
                    $same = ((string)$old[$col] === (string)$val);
                }
            }
            if (!$same) {
                $sets[] = "$col = ?";   // $col comes from our fixed list above, never from the app
                $types .= $type;
                $values[] = $val;
                $detailsChanged = true;
            }
        }

        if ($upload) {
            $newImage = store_upload($upload);
            $oldImage = $old["image_path"];
            $sets[] = "image_path = ?";
            $types .= "s";
            $values[] = $newImage;
            $detailsChanged = true;
        }

        $stockChanged = ($newQty !== $oldQty);
        if ($stockChanged) {
            $sets[] = "quantity = ?";
            $types .= "i";
            $values[] = $newQty;
        }

        if ($sets) {
            $types .= "i";
            $values[] = $id;
            $stmt = db_run($conn, "UPDATE products SET " . implode(", ", $sets) . " WHERE id = ?", $types, $values);
            mysqli_stmt_close($stmt);
        }

        // ---- history in stock_logs ----
        if ($stockChanged) {
            $action = ($newQty > $oldQty) ? "STOCK_IN" : "STOCK_OUT";
            write_log($conn, $id, $userId, $action, $newQty - $oldQty, $platform);
        }
        if ($detailsChanged) {
            write_log($conn, $id, $userId, "UPDATED", 0, $platform);
        }

        mysqli_commit($conn);
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        remove_image_file($newImage);
        throw $e;
    }

    // The old image is only deleted after the database change is safely saved.
    if ($oldImage !== null) {
        remove_image_file($oldImage);
    }

    send_json(200, get_product($conn, $id));   // the updated product, including is_low_stock
}


// =====================================================================
// SECTION 7: DELETE - remove a product and its image file
// =====================================================================

// Note: the stock_logs table is set to ON DELETE CASCADE, so deleting a product also
// deletes its log lines. That is why no 'DELETED' log is written here - it would be
// removed in the same moment.
function handle_delete($conn) {
    $idRaw = isset($_GET["id"]) && is_string($_GET["id"]) ? $_GET["id"] : input_str(read_input(), "id");
    $id = clean_id($idRaw);

    $rows = db_rows(db_run($conn, "SELECT image_path FROM products WHERE id = ?", "i", array($id)));
    if (!$rows) {
        send_error(404, "Product not found");
    }
    $image = $rows[0]["image_path"];

    $stmt = db_run($conn, "DELETE FROM products WHERE id = ?", "i", array($id));
    mysqli_stmt_close($stmt);
    remove_image_file($image);

    $response = array();
    $response["status"] = "success";
    $response["message"] = "Product deleted";
    $response["id"] = $id;
    send_json(200, $response);
}


// =====================================================================
// SECTION 8: Router - looks at the request method and runs the right function
// =====================================================================

$method = $_SERVER["REQUEST_METHOD"];

// Many apps can't send a real PUT/DELETE together with a file.
// So we also accept POST with _method=PUT or _method=DELETE.
if ($method === "POST") {
    $override = null;
    if (isset($_POST["_method"]) && is_string($_POST["_method"])) {
        $override = $_POST["_method"];
    } elseif (isset($_GET["_method"]) && is_string($_GET["_method"])) {
        $override = $_GET["_method"];
    } elseif (!empty($_SERVER["HTTP_X_HTTP_METHOD_OVERRIDE"])) {
        $override = $_SERVER["HTTP_X_HTTP_METHOD_OVERRIDE"];
    }
    if ($override !== null) {
        $override = strtoupper(trim($override));
        if ($override === "PUT" || $override === "DELETE") {
            $method = $override;
        } elseif ($override !== "POST") {
            send_error(400, "_method must be PUT or DELETE");
        }
    }
}

try {
    switch ($method) {
        case "GET":
            handle_get($conn);
            break;
        case "POST":
            handle_create($conn);
            break;
        case "PUT":
            handle_update($conn);
            break;
        case "DELETE":
            handle_delete($conn);
            break;
        default:
            header("Allow: GET, POST, PUT, DELETE");
            send_error(405, "Method not allowed");
    }
} catch (mysqli_sql_exception $e) {
    // 1062 = duplicate value in a UNIQUE column (our sku)
    if ((int)$e->getCode() === 1062) {
        send_error(400, "That SKU is already used by another product");
    }
    error_log("products.php DB error: " . $e->getMessage());
    send_error(500, "Database error");
}

?>