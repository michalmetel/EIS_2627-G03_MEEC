<?php
// POST api/password-reset.php  { "token": "<64 hex characters from the email link>", "password": "..." }
// Saves the new password (hashed) and closes the link.
require_once __DIR__ . '/../app/bootstrap.php';

Request::requireMethod('POST');
$data = Request::json();
Request::requireFields($data, ['token', 'password']);

PasswordResetService::reset((string) $data['token'], (string) $data['password']);
Response::ok(['message' => 'Password changed. You can log in now.']);
