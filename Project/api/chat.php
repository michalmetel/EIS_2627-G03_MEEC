<?php
// POST api/chat.php  { "messages": [ {"role":"user","content":"..."}, ... ] }
// -> { "reply": "..." }   Public (no login), limited per session. See ChatService.
require_once __DIR__ . '/../app/bootstrap.php';

Request::requireMethod('POST');

$data = Request::json();
if (!isset($data['messages']) || !is_array($data['messages'])) {
    Response::error('Write a message first', 422);
}

Response::ok(['reply' => ChatService::reply($data['messages'], Auth::userId())]);
