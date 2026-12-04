<?php
// GET api/order-details.php?id=4 -> full details of one order and where it is now.
// Only the client who owns it (or staff/admin) can see it.
require_once __DIR__ . '/../app/bootstrap.php';

Request::requireMethod('GET');
Auth::requireLogin();

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) {
    Response::error('Enter a valid order number', 422);
}

Response::ok(ClientOrderService::details($id, Auth::userId(), Auth::role()));
