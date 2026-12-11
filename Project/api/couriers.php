<?php
// Staff page – courier accounts waiting for approval (staff and admins only)
//   GET  api/couriers.php                                         -> pending couriers + their documents
//   POST api/couriers.php  { "user_id": 5, "action": "approve" }  -> approve | reject
require_once __DIR__ . '/../app/bootstrap.php';

Auth::requireRole('staff', 'admin');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    Response::ok(StaffService::couriers());
}

Request::requireMethod('POST');
$data = Request::json();
Request::requireFields($data, ['user_id', 'action']);
$userId = filter_var($data['user_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($userId === false) {
    Response::error('Invalid courier', 400);
}
Response::ok(['status' => StaffService::decideCourier(Auth::userId(), $userId, (string) $data['action'])]);
