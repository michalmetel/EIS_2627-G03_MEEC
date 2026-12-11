<?php
// POST api/reweigh.php – WP4: the courier submits the real weight of the parcel at pickup.
//   JSON { "order_id": 4, "weight_kg": 62.5 }
// Answer: { rto: false, ... } when the weight is fine, or { rto: true, reason, new_price, amount_due, ... }
// when the real weight is higher than declared and the order is put on hold (Return to Origin).
require_once __DIR__ . '/../app/bootstrap.php';

Request::requireMethod('POST');
Auth::requireRole('courier');

$data = Request::json();
Request::requireFields($data, ['order_id', 'weight_kg']);

$orderId = filter_var($data['order_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($orderId === false) {
    Response::error('Invalid order', 400);
}
$weight = filter_var($data['weight_kg'], FILTER_VALIDATE_FLOAT);
if ($weight === false) {
    Response::error('The weight must be a number in kg', 422);
}

Response::ok(ReweighService::reweigh(Auth::userId(), $orderId, (float) $weight));
