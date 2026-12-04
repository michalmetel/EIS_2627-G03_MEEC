<?php
// GET api/client-orders.php -> the logged-in client's own orders (newest first)
require_once __DIR__ . '/../app/bootstrap.php';

Request::requireMethod('GET');
Auth::requireRole('client');

Response::ok(ClientOrderService::list(Auth::userId()));
