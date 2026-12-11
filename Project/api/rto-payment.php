<?php
// POST api/rto-payment.php – WP4: the client pays the extra fee of an order on hold (RTO).
//   JSON { "order_id": 9, "action": "start" }   -> { url } of the MockGateway checkout
//   JSON { "order_id": 9, "action": "verify" }  -> { status: success | failed | pending }
// On success the order leaves the hold and goes back to the courier.
require_once __DIR__ . '/../app/bootstrap.php';

Request::requireMethod('POST');
Auth::requireRole('client');

$data = Request::json();
$id = filter_var($data['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) Response::error('Invalid order', 422);

try {
    switch ($data['action'] ?? '') {
        case 'start':  $result = ReweighService::startPayment(Auth::userId(), $id); break;
        case 'verify': $result = ReweighService::verifyPayment(Auth::userId(), $id); break;
        default:       Response::error('Action must be start or verify', 400);
    }
} catch (RuntimeException $e) {
    error_log($e->getMessage());
    // the details (HTTP status, gateway reply) are only logged, never shown
    Response::error('The payment service is not available right now. Please try again in a moment.', 502);
}
if (isset($result['error'])) Response::error($result['error'], $result['http']);
Response::ok($result);
