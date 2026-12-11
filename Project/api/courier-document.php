<?php
// GET api/courier-document.php?id=3 – opens a document a courier sent (staff and admins only)
require_once __DIR__ . '/../app/bootstrap.php';

Request::requireMethod('GET');
Auth::requireRole('staff', 'admin');

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($id === false) {
    Response::error('Invalid document', 400);
}
StaffService::sendDocument($id);
