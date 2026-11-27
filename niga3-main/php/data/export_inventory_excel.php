<?php
ob_start();
ini_set('display_errors', '0');
error_reporting(E_ALL);
session_start();

if (!isset($_SESSION['id'])) {
    header('Location: ../../login.html');
    exit;
}

$searchInput = $_GET['search'] ?? '';
$categoryInput = $_GET['category_id'] ?? '';
if (!is_string($searchInput) || strlen($searchInput) > 150) {
    http_response_code(400);
    exit('Invalid search value.');
}
if (!is_string($categoryInput) || ($categoryInput !== '' && !ctype_digit($categoryInput))) {
    http_response_code(400);
    exit('Invalid category.');
}

try {
    require_once __DIR__ . '/../core/connections.php';
    require_once __DIR__ . '/../../vendor/autoload.php';

    $search = trim($searchInput);
    $categoryId = $categoryInput === '' ? 0 : (int) $categoryInput;
    $stmt = $conn->prepare(
        'SELECT p.sku, p.name, c.name AS category_name, p.description, p.unit_price,
                p.quantity, p.min_stock_threshold, p.quantity * p.unit_price AS subtotal
         FROM products p
         INNER JOIN categories c ON c.id = p.category_id
         WHERE (? = ? OR p.name LIKE CONCAT("%", ?, "%") OR p.sku LIKE CONCAT("%", ?, "%"))
           AND (? = 0 OR p.category_id = ?)
         ORDER BY p.name, p.id'
    );
    $stmt->bind_param('ssssii', $search, $search, $search, $search, $categoryId, $categoryId);
    $stmt->execute();
    $products = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Inventory');
    $sheet->fromArray(
        ['SKU', 'Product Name', 'Category', 'Description', 'Unit Price', 'Quantity', 'Min Stock', 'Subtotal', 'Status'],
        null,
        'A1'
    );

    $row = 2;
    foreach ($products as $product) {
        $quantity = (int) $product['quantity'];
        $minimum = (int) $product['min_stock_threshold'];
        $sheet->fromArray([
            $product['sku'],
            $product['name'],
            $product['category_name'],
            $product['description'],
            (float) $product['unit_price'],
            $quantity,
            $minimum,
            (float) $product['subtotal'],
            $quantity < $minimum ? 'LOW STOCK' : 'In Stock'
        ], null, 'A' . $row);
        $row++;
    }

    $lastRow = max(1, $row - 1);
    $sheet->getStyle('A1:I1')->getFont()->setBold(true);
    $sheet->getStyle('A1:I1')->getFill()->setFillType(
        \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID
    )->getStartColor()->setRGB('2D4C75');
    $sheet->getStyle('A1:I1')->getFont()->getColor()->setRGB('FFFFFF');
    $sheet->getStyle('E2:E' . $lastRow)->getNumberFormat()->setFormatCode('$#,##0.00');
    $sheet->getStyle('H2:H' . $lastRow)->getNumberFormat()->setFormatCode('$#,##0.00');
    $sheet->getStyle('A1:I' . $lastRow)->getAlignment()->setVertical(
        \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER
    );
    $sheet->freezePane('A2');
    $sheet->setAutoFilter('A1:I' . $lastRow);
    foreach (range('A', 'I') as $column) {
        $sheet->getColumnDimension($column)->setAutoSize(true);
    }
    $sheet->getColumnDimension('D')->setWidth(40);

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="inventory-' . date('Y-m-d') . '.xlsx"');
    header('Cache-Control: max-age=0');
    (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save('php://output');
    exit;
} catch (Throwable $e) {
    error_log('Inventory Excel export failed: ' . $e->getMessage());
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Could not export inventory.';
}
