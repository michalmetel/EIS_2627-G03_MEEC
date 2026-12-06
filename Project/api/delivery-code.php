<?php
// download the txt only for the client who owns the order
require_once __DIR__ . '/../app/bootstrap.php';
Request::requireMethod('GET');
Auth::requireRole('client');

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) Response::error('Invalid order', 422);
$content = DeliveryCodeService::download($id, Auth::userId());
header('Content-Type: text/plain; charset=utf-8');
header('Content-Disposition: attachment; filename="order_' . $id . '_code.txt"');
header('Cache-Control: no-store');
// this endpoint returns a file, not the usual json response
echo $content;
