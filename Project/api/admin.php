<?php
require_once __DIR__ . '/../app/bootstrap.php';

Auth::requireRole('admin');

$action = $_GET['action'] ?? '';

switch ($action) {
    case 'dashboard':
        Request::requireMethod('GET');
        Response::ok(AdminService::dashboard());

    case 'approvals':
        Request::requireMethod('GET');
        Response::ok(AdminService::approvals(Auth::userId()));

    case 'decide':
        Request::requireMethod('POST');
        $data = Request::json();
        Request::requireFields($data, ['user_id', 'status']);
        Response::ok(AdminService::decide(Auth::userId(), (int) $data['user_id'], (string) $data['status']));

    case 'profile':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            Response::ok(AdminService::updateProfile(Auth::userId(), Request::json()));
        }
        Request::requireMethod('GET');
        Response::ok(AdminService::profile(Auth::userId()));

    case 'pricing':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            Response::ok(AdminService::updatePricing(Request::json()));
        }
        Request::requireMethod('GET');
        Response::ok(AdminService::pricing());
}

Response::error('Unknown action', 400);
