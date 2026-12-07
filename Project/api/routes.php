<?php
// WP2 – Route pooling (courier only)
//   GET  api/routes.php
//        -> vehicles, open orders and pooled routes (stops + road line for the map)
//   POST api/routes.php  JSON { "action": "preview", "order_ids": [3, 10], "vehicle_id": 2 }
//        -> checks weight/volume against the vehicle and returns the itinerary, nothing saved
//   POST api/routes.php  JSON { "action": "pool", "order_ids": [3, 10], "vehicle_id": 2 }
//        -> same checks, then saves the orders on one route
//   POST api/routes.php  JSON { "action": "split", "route_id": 1 }
//        -> undo: orders not picked up yet go back to one route each
require_once __DIR__ . '/../app/bootstrap.php';

Auth::requireRole('courier');
$courierId = Auth::userId();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    Response::ok(RouteService::overview($courierId));
}

Request::requireMethod('POST');
$data = Request::json();
Request::requireFields($data, ['action']);

switch ($data['action']) {
    case 'preview':
        Response::ok(RouteService::preview($courierId, $data['order_ids'] ?? null, $data['vehicle_id'] ?? null));

    case 'pool':
        Response::ok(RouteService::pool($courierId, $data['order_ids'] ?? null, $data['vehicle_id'] ?? null));

    case 'split':
        Request::requireFields($data, ['route_id']);
        Response::ok(RouteService::split($courierId, $data['route_id']));

    default:
        Response::error('Action must be preview, pool or split', 400);
}
