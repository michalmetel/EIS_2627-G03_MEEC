<?php
// POST api/register.php – create an account (multipart/form-data, because couriers send files)
//   fields: role (client|courier|staff|admin), name, email, phone, nif, password, captcha_token
//   courier only: id_card, criminal_record (PDF or image, max 5 MB each)
// Clients are logged in straight away; the other roles wait for approval.
require_once __DIR__ . '/../app/bootstrap.php';

Request::requireMethod('POST');

$result = RegisterService::register($_POST, [
    'id_card'         => $_FILES['id_card'] ?? null,
    'criminal_record' => $_FILES['criminal_record'] ?? null,
], $_SERVER['REMOTE_ADDR'] ?? null);

// Approved at once (clients): log in straight away, like after api/login.php.
// Accounts waiting for approval cannot log in yet.
$result['logged_in'] = false;
if ($result['status'] === 'approved') {
    $user = UserRepository::findById($result['user_id']);
    Auth::login($user);
    $result['logged_in'] = true;
    $result['name'] = $user['name'];
}
Response::ok($result);
