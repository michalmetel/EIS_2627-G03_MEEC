<?php
// POST api/email-confirm.php  { "token": "<64 hex characters from the email link>" }
// Makes the new email the account (and login) email. No login needed: the link is the proof.
require_once __DIR__ . '/../app/bootstrap.php';

Request::requireMethod('POST');
$data = Request::json();
Request::requireFields($data, ['token']);

Response::ok(AccountService::confirmEmail((string) $data['token']));
