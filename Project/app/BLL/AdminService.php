<?php
class AdminService
{
    private const ORDER_STATUSES = [
        'pending_payment', 'pending', 'initiated', 'in_progress', 'completed', 'cancelled', 'rto',
    ];

    /* ================= dashboard ================= */

    public static function dashboard(): array
    {
        // accounts 
        $roles = ['client' => 0, 'courier' => 0, 'staff' => 0, 'admin' => 0];
        foreach (AdminRepository::approvedUsersByRole() as $r) {
            $roles[$r['role']] = (int) $r['n'];
        }

        // orders
        $status = array_fill_keys(self::ORDER_STATUSES, 0);
        foreach (AdminRepository::ordersByStatus() as $r) {
            $status[$r['status']] = (int) $r['n'];
        }
        $totalOrders  = array_sum($status);
        $activeOrders = $status['initiated'] + $status['in_progress'];
        $paidOrders   = $totalOrders - $status['pending_payment'] - $status['cancelled'];

        $statusList = [];
        foreach ($status as $name => $count) {
            $statusList[] = ['status' => $name, 'count' => $count];
        }

        // routes
        $routes      = AdminRepository::routeTotals();
        $routesTotal = (int) $routes['total'];
        $routesDone  = (int) $routes['completed'];

        // gains
        $months = [];
        foreach (AdminRepository::revenueByMonth() as $r) {
            $months[] = ['month' => $r['month'], 'amount' => round((float) $r['amount'], 2)];
        }
        $n         = count($months);
        $thisMonth = $n >= 1 ? $months[$n - 1]['amount'] : 0.0;
        $lastMonth = $n >= 2 ? $months[$n - 2]['amount'] : 0.0;

        // trips per week
        $trips = ['labels' => [], 'request' => [], 'completed' => []];
        foreach (AdminRepository::weeklyTrips() as $i => $r) {
            $trips['labels'][]    = 'W' . ($i + 1);
            $trips['request'][]   = (int) $r['requested'];
            $trips['completed'][] = (int) $r['completed'];
        }

        // vehicles by type
        $vehicleTypes = [];
        foreach (AdminRepository::vehiclesByType() as $r) {
            $vehicleTypes[] = [
                'type_name' => $r['type_name'],
                'total'     => (int) $r['total'],
                'approved'  => (int) $r['approved'],
            ];
        }

        $rto = AdminRepository::rtoTotals();
        $avg = AdminRepository::avgDeliveryMinutes();

        return [
            'users' => [
                'clients'      => $roles['client'],
                'couriers'     => $roles['courier'],
                'staff'        => $roles['staff'],
                'newThisMonth' => AdminRepository::newUsersThisMonth(),
            ],
            'couriers' => [
                'approved' => $roles['courier'],
                'onRoute'  => AdminRepository::couriersOnRoute(),
            ],
            'routes' => [
                'total'        => $routesTotal,
                'completed'    => $routesDone,
                'completedPct' => self::percent($routesDone, $routesTotal),
            ],
            'fleet' => [
                'activeOrders'   => $activeOrders,
                'activeVehicles' => AdminRepository::vehiclesOnRoute(),
                'vehiclesByType' => $vehicleTypes,
            ],
            'orders' => [
                'total'    => $totalOrders,
                'byStatus' => $statusList,
            ],
            'tasks' => [
                'completedPct' => self::percent($status['completed'], $paidOrders),
                'inTransit'    => $status['in_progress'],
                'active'       => $activeOrders,
            ],
            'revenue' => [
                'total'     => round(AdminRepository::revenueTotal(), 2),
                'thisMonth' => $thisMonth,
                'lastMonth' => $lastMonth,
                'byMonth'   => $months,
            ],
            'performance' => [
                'avgDeliveryMinutes' => $avg === null ? null : round($avg),
                'rtoOrders'          => (int) $rto['rto'],
                'totalOrders'        => (int) $rto['total'],
                'rtoRatePct'         => self::percent((int) $rto['rto'], (int) $rto['total']),
            ],
            'trips' => $trips,
        ];
    }

    private static function percent(int $part, int $total): float
    {
        return $total > 0 ? round(100 * $part / $total, 1) : 0.0;
    }

    /* ================= approvals (staff and admin accounts) ================= */

    public static function approvals(int $adminId): array
    {
        return AdminRepository::staffAdminRequests($adminId);
    }

    // status: approved | rejected | pending 
    public static function decide(int $adminId, int $userId, string $status): array
    {
        if (!in_array($status, ['pending', 'approved', 'rejected'], true)) {
            Response::error('Invalid status', 422);
        }
        if ($userId === $adminId) {
            Response::error('You cannot change your own account', 403);
        }

        $user = UserRepository::findById($userId);
        if ($user === null) {
            Response::error('Account not found', 404);
        }
        if (!in_array($user['role'], ['staff', 'admin'], true)) {
            Response::error('Only staff and admin accounts are approved here', 403);
        }
        if ($user['account_status'] === 'suspended') {
            Response::error('This account is suspended', 409);
        }

        AdminRepository::setAccountStatus($userId, $status, $adminId);

        return ['user_id' => $userId, 'account_status' => $status];
    }

    /* ================= profile ================= */

    public static function profile(int $userId): array
    {
        $user = UserRepository::findById($userId);
        if ($user === null) {
            Response::error('Account not found', 404);
        }
        return self::profileData($user);
    }

    public static function updateProfile(int $userId, array $data): array
    {
        $name     = self::text($data, 'name');
        $email    = self::text($data, 'email');
        $phone    = preg_replace('/[\s\-().]/', '', self::text($data, 'phone'));
        $nif      = self::text($data, 'nif');
        $password = isset($data['password']) && is_string($data['password']) ? $data['password'] : '';

        if (mb_strlen($name) < 3 || mb_strlen($name) > 100 || preg_match('/\d/', $name)) {
            Response::error('Name: use 3 to 100 characters, without numbers', 422);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
            Response::error('Enter a valid email address', 422);
        }
        if (!preg_match('/^\+?\d{6,19}$/', $phone)) {
            Response::error('Enter a valid phone number', 422);
        }
        if (!self::isValidNif($nif)) {
            Response::error('This NIF is not valid. Check the digits', 422);
        }
        if ($password !== '' && (strlen($password) < 8 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password))) {
            Response::error('Password: use at least 8 characters, with letters and numbers', 422);
        }
        if (AdminRepository::emailTakenByOther($email, $userId)) {
            Response::error('This email is already used by another account', 409);
        }

        $hash = $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : null;
        AdminRepository::updateProfile($userId, $name, $email, $phone, $nif, $hash);

        $_SESSION['name'] = $name; // the greeting and /api/me.php show the new name

        return self::profile($userId);
    }

    // Portuguese NIF: 9 digits, valid first digits and mod-11 check digit
    public static function isValidNif(string $nif): bool
    {
        if (!preg_match('/^\d{9}$/', $nif)) {
            return false;
        }
        if (!preg_match('/^(1|2|3|5|6|8|9|45|70|71|72|74|75|77|78|79)/', $nif)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 8; $i++) {
            $sum += (int) $nif[$i] * (9 - $i);
        }
        $check = 11 - ($sum % 11);
        if ($check >= 10) {
            $check = 0;
        }
        return $check === (int) $nif[8];
    }

    private static function profileData(array $user): array
    {
        return [
            'name'  => $user['name'],
            'email' => $user['email'],
            'phone' => $user['phone'] ?? '',
            'nif'   => $user['nif'] ?? '',
        ];
    }

    private static function text(array $data, string $key): string
    {
        return isset($data[$key]) && is_scalar($data[$key]) ? trim((string) $data[$key]) : '';
    }

    /* ================= price settings ================= */

    public static function pricing(): array
    {
        return self::pricingData(PricingRepository::get());
    }

    public static function updatePricing(array $data): array
    {
        $feeBase = self::rate($data, 'fee_base', 'Base fee');
        $rateKm  = self::rate($data, 'rate_km', 'Rate per km');
        $rateKg  = self::rate($data, 'rate_kg', 'Rate per kg');

        AdminRepository::updatePricing($feeBase, $rateKm, $rateKg);

        return self::pricing();
    }

    private static function rate(array $data, string $key, string $label): float
    {
        $v = $data[$key] ?? null;
        if (!is_numeric($v) || (float) $v < 0 || (float) $v > 10000) {
            Response::error($label . ' must be a number between 0 and 10000', 422);
        }
        return round((float) $v, 2);
    }

    private static function pricingData(array $rates): array
    {
        return [
            'fee_base' => (float) $rates['fee_base'],
            'rate_km'  => (float) $rates['rate_km'],
            'rate_kg'  => (float) $rates['rate_kg'],
        ];
    }
}
