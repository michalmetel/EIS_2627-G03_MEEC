<?php
// POST api/password-forgot.php  { "email": "client@cms.pt" }
// Emails a one-time reset link if the account exists. Always the same answer (no email probing).
require_once __DIR__ . '/../app/bootstrap.php';

Request::requireMethod('POST');
$data = Request::json();
Request::requireFields($data, ['email']);

Response::ok(PasswordResetService::request((string) $data['email']));
