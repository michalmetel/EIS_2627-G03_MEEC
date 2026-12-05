<?php
// api/csv.php
// GET  api/csv.php?action=export&table=users|vehicles|orders  -> downloads <table>.csv
// POST api/csv.php?action=import&table=users|vehicles|orders  -> multipart upload, field name "file"
require_once __DIR__ . '/../app/bootstrap.php';

Auth::requireRole('admin');

// One entry per table: how to export, how to import, and the headers if the table is empty
$tables = [
    'users' => [
        'export'  => fn() => CsvService::usersForExport(),
        'import'  => fn($file) => CsvService::importUsers($file),
        'headers' => ['user_id', 'username', 'name', 'email', 'phone', 'nif', 'role', 'account_status', 'created_at'],
    ],
    'vehicles' => [
        'export'  => fn() => CsvService::vehiclesForExport(),
        'import'  => fn($file) => CsvService::importVehicles($file),
        'headers' => ['vehicle_id', 'courier_email', 'type_name', 'license_plate', 'model', 'max_weight_kg',
                      'max_vol_m3', 'insurance_expiry_date', 'inspection_expiry_date', 'approval_status'],
    ],
    'orders' => [
        'export'  => fn() => CsvService::ordersForExport(),
        'import'  => fn($file) => CsvService::importOrders($file),
        'headers' => ['order_id', 'client_email', 'origin_lat', 'origin_long', 'dest_lat', 'dest_long',
                      'distance_km', 'price', 'status', 'product_description', 'weight_kg', 'volume_m3',
                      'quantity', 'created_at'],
    ],
    'staff' => [
        'export'  => fn() => CsvService::staffForExport(),
        'import'  => fn($file) => CsvService::importUsers($file), // staff are users, same rules
        'headers' => ['user_id', 'username', 'name', 'email', 'phone', 'nif', 'role', 'account_status', 'created_at'],
    ],
];

$action = $_GET['action'] ?? '';
$table  = $_GET['table'] ?? 'users';

if (!isset($tables[$table])) {
    Response::error('Unknown table. Use: ' . implode(', ', array_keys($tables)), 400);
}

if ($action === 'export') {
    Request::requireMethod('GET');
    $rows = $tables[$table]['export']();

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $table . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel reads accents
    fputcsv($out, $rows ? array_keys($rows[0]) : $tables[$table]['headers'], ';');
    foreach ($rows as $r) {
        fputcsv($out, $r, ';');
    }
    fclose($out);
    exit;
}

if ($action === 'import') {
    Request::requireMethod('POST');
    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        Response::error('No file uploaded', 422);
    }
    try {
        Response::ok($tables[$table]['import']($_FILES['file']['tmp_name']));
    } catch (InvalidArgumentException $e) {
        Response::error($e->getMessage(), 400);
    }
}

Response::error('Unknown action', 400);