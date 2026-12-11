<?php
// POST: start or verify the logged-in client's order payment
require_once __DIR__ . '/../app/bootstrap.php';
Request::requireMethod('POST');
Auth::requireRole('client');
$data = Request::json();
$id = filter_var($data['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) Response::error('Invalid order', 422);
$action = $data['action'] ?? '';
try {
    if ($action === 'start') $result = PaymentService::start(Auth::userId(), $id);
    elseif ($action === 'verify') $result = PaymentService::verify(Auth::userId(), $id);
    else Response::error('Invalid payment action', 400);
} catch (RuntimeException $e) {
    error_log($e->getMessage());
    // the details (HTTP status, gateway reply) are only logged, never shown
    Response::error('The payment service is not available right now. Please try again in a moment.', 502);
}
if (isset($result['error'])) Response::error($result['error'], $result['http']);
Response::ok($result);
