<?php
// Staff page – vehicles waiting for approval and document alerts (staff and admins only)
//   GET  api/vehicles.php                                             -> { vehicles: [...], alerts: [...] }
//   POST api/vehicles.php  { "vehicle_id": 4, "action": "approve" }   -> approve | reject
//   POST api/vehicles.php  { "alert_id": 12, "action": "dismiss" }    -> hide a new-certificate alert
require_once __DIR__ . '/../app/bootstrap.php';

Auth::requireRole('staff', 'admin');
$staffId = Auth::userId();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    Response::ok(['vehicles' => StaffService::vehicles(), 'alerts' => StaffService::alerts($staffId)]);
}

Request::requireMethod('POST');
$data = Request::json();
Request::requireFields($data, ['action']);

if ($data['action'] === 'dismiss') {
    $alertId = filter_var($data['alert_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($alertId === false) Response::error('Invalid alert', 400);
    StaffService::dismissAlert($staffId, $alertId);
    Response::ok(['dismissed' => true]);
}

$vehicleId = filter_var($data['vehicle_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($vehicleId === false) {
    Response::error('Invalid vehicle', 400);
}
Response::ok(['status' => StaffService::decideVehicle($staffId, $vehicleId, (string) $data['action'])]);
