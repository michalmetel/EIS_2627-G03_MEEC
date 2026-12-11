<?php
// My Account – the logged-in user's own data (any role)
//   GET  api/account.php                                                          -> profile
//   POST { "action": "profile",  "name": "...", "phone": "...", "nif": "..." }   -> saves, returns profile
//   POST { "action": "password", "current_password": "...", "new_password": "..." }
//   POST { "action": "email",    "new_email": "...", "current_password": "..." } -> sends a confirmation link
//   POST { "action": "cancel_email" }                                            -> forgets the pending change
require_once __DIR__ . '/../app/bootstrap.php';

Auth::requireLogin();
$userId = Auth::userId();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    Response::ok(AccountService::profile($userId));
}

Request::requireMethod('POST');
$data = Request::json();

switch ($data['action'] ?? '') {
    case 'profile':
        Response::ok(AccountService::updateProfile($userId, $data));
    case 'password':
        Request::requireFields($data, ['current_password', 'new_password']);
        AccountService::changePassword($userId, (string) $data['current_password'], (string) $data['new_password']);
        Response::ok(['message' => 'Password changed.']);
    case 'email':
        Request::requireFields($data, ['new_email', 'current_password']);
        Response::ok(AccountService::requestEmail($userId, (string) $data['new_email'], (string) $data['current_password']));
    case 'cancel_email':
        AccountService::cancelEmail($userId);
        Response::ok(['pending_email' => null]);
    default:
        Response::error('Unknown action', 400);
}
