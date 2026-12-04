<?php
// GET api/track.php?id=4 -> status of an order (no login needed).
// Logged-in owner gets is_owner = true so the page can link to the client area.
require_once __DIR__ . '/../app/bootstrap.php';

Request::requireMethod('GET');

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) {
    Response::error('Enter a valid order number', 422);
}

$result = PublicService::track($id, Auth::userId());
if ($result === null) {
    Response::error("We can't find order #" . $id . '. Check the number and try again.', 404);
}

Response::ok($result);
