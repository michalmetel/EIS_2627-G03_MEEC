<?php
// create a new order for the logged in client
require_once __DIR__ . '/../app/bootstrap.php';

Request::requireMethod('POST');
Auth::requireRole('client');
Response::ok(OrderService::create(Auth::userId(), Request::json()));
