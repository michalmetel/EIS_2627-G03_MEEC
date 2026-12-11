<?php
// POST api/vehicle-documents.php – the courier sends a renewed vehicle certificate
//   multipart/form-data: vehicle_id, document (insurance|inspection), expiry (YYYY-MM-DD), file
// Staff get an alert on the Staff page.
require_once __DIR__ . '/../app/bootstrap.php';

Request::requireMethod('POST');
Auth::requireRole('courier');

Request::requireFields($_POST, ['vehicle_id', 'document', 'expiry']);
$vehicleId = filter_var($_POST['vehicle_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($vehicleId === false) {
    Response::error('Invalid vehicle', 400);
}
Response::ok(VehicleDocumentService::upload(
    Auth::userId(), $vehicleId, (string) $_POST['document'], (string) $_POST['expiry'], $_FILES['file'] ?? null
));
