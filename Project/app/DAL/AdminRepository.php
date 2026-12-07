<?php
class AdminRepository
{
    /* ---------- small helpers ---------- */

    private static function rows(string $sql, array $params = []): array
    {
        $stmt = Database::get()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    private static function row(string $sql, array $params = []): array
    {
        $rows = self::rows($sql, $params);
        return $rows[0] ?? [];
    }

    private static function value(string $sql, array $params = [])
    {
        $stmt = Database::get()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /* ---------- dashboard ---------- */

    // Approved accounts per role
    public static function approvedUsersByRole(): array
    {
        return self::rows(
            "SELECT role, COUNT(*) AS n FROM `USER` WHERE account_status = 'approved' GROUP BY role"
        );
    }

    public static function newUsersThisMonth(): int
    {
        return (int) self::value(
            "SELECT COUNT(*) FROM `USER` WHERE created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')"
        );
    }

    public static function ordersByStatus(): array
    {
        return self::rows('SELECT status, COUNT(*) AS n FROM `ORDER` GROUP BY status');
    }

    // Couriers that have a route in progress right now
    public static function couriersOnRoute(): int
    {
        return (int) self::value(
            "SELECT COUNT(DISTINCT courier_id) FROM ROUTE WHERE status IN ('initiated', 'in_progress')"
        );
    }

    // Vehicles that are on a route right now
    public static function vehiclesOnRoute(): int
    {
        return (int) self::value(
            "SELECT COUNT(DISTINCT vehicle_id) FROM ROUTE WHERE status IN ('initiated', 'in_progress')"
        );
    }

    public static function routeTotals(): array
    {
        return self::row(
            "SELECT COUNT(*) AS total, COALESCE(SUM(status = 'completed'), 0) AS completed
               FROM ROUTE WHERE status <> 'cancelled'"
        );
    }

    // One row per vehicle type
    public static function vehiclesByType(): array
    {
        return self::rows(
            "SELECT vt.type_name,
                    COUNT(v.vehicle_id) AS total,
                    COALESCE(SUM(v.approval_status = 'approved'), 0) AS approved
               FROM VEHICLE_TYPE vt
               LEFT JOIN VEHICLE v ON v.vehicle_type_id = vt.vehicle_type_id
              GROUP BY vt.vehicle_type_id, vt.type_name
              ORDER BY vt.vehicle_type_id"
        );
    }

    public static function revenueByMonth(): array
    {
        return self::rows(
            "SELECT m.month, COALESCE(SUM(p.amount), 0) AS amount
               FROM (
                     SELECT DATE_FORMAT(CURDATE() - INTERVAL n.i MONTH, '%Y-%m') AS month
                       FROM (SELECT 0 AS i UNION ALL SELECT 1 UNION ALL SELECT 2
                             UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5) n
                    ) m
               LEFT JOIN PAYMENT p
                      ON p.status = 'success' AND DATE_FORMAT(p.paid_at, '%Y-%m') = m.month
              GROUP BY m.month
              ORDER BY m.month"
        );
    }

    public static function revenueTotal(): float
    {
        return (float) self::value("SELECT COALESCE(SUM(amount), 0) FROM PAYMENT WHERE status = 'success'");
    }

    public static function avgDeliveryMinutes(): ?float
    {
        $v = self::value(
            'SELECT AVG(TIMESTAMPDIFF(MINUTE, picked_up_at, delivered_at))
               FROM ROUTE_ORDER
              WHERE picked_up_at IS NOT NULL AND delivered_at IS NOT NULL'
        );
        return ($v === false || $v === null) ? null : (float) $v;
    }

    public static function rtoTotals(): array
    {
        return self::row(
            'SELECT COUNT(*) AS total, COALESCE(SUM(rto_at IS NOT NULL), 0) AS rto FROM `ORDER`'
        );
    }

    public static function weeklyTrips(): array
    {
        return self::rows(
            'SELECT n.i AS weeks_ago,
                    (SELECT COUNT(*) FROM `ORDER` o
                      WHERE o.created_at >= CURDATE() - INTERVAL (n.i * 7 + 6) DAY
                        AND o.created_at <  CURDATE() - INTERVAL (n.i * 7 - 1) DAY) AS requested,
                    (SELECT COUNT(*) FROM ROUTE_ORDER ro
                      WHERE ro.delivered_at >= CURDATE() - INTERVAL (n.i * 7 + 6) DAY
                        AND ro.delivered_at <  CURDATE() - INTERVAL (n.i * 7 - 1) DAY) AS completed
               FROM (SELECT 0 AS i UNION ALL SELECT 1 UNION ALL SELECT 2
                     UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5) n
              ORDER BY n.i DESC'
        );
    }

    /* ---------- approvals of staff / admin accounts ---------- */

    public static function staffAdminRequests(int $exceptUserId): array
    {
        return self::rows(
            "SELECT user_id, name, email, role, account_status, created_at
               FROM `USER`
              WHERE role IN ('staff', 'admin')
                AND user_id <> ?
                AND (account_status IN ('pending', 'rejected')
                     OR approved_at >= NOW() - INTERVAL 7 DAY)
              ORDER BY FIELD(account_status, 'pending', 'rejected', 'approved'), created_at DESC",
            [$exceptUserId]
        );
    }

    public static function setAccountStatus(int $userId, string $status, int $adminId): void
    {
        $stmt = Database::get()->prepare(
            "UPDATE `USER`
                SET account_status = ?,
                    approved_by    = IF(? = 'approved', ?, NULL),
                    approved_at    = IF(? = 'approved', NOW(), NULL)
              WHERE user_id = ?"
        );
        $stmt->execute([$status, $status, $adminId, $status, $userId]);
    }

    /* ---------- admin profile ---------- */

    public static function emailTakenByOther(string $email, int $userId): bool
    {
        return (bool) self::value('SELECT 1 FROM `USER` WHERE email = ? AND user_id <> ?', [$email, $userId]);
    }

    public static function updateProfile(int $userId, string $name, string $email, string $phone, string $nif, ?string $passwordHash): void
    {
        $pdo = Database::get();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('UPDATE `USER` SET name = ?, email = ?, phone = ?, nif = ? WHERE user_id = ?');
            $stmt->execute([$name, $email, $phone, $nif, $userId]);

            if ($passwordHash !== null) {
                $stmt = $pdo->prepare('UPDATE `USER` SET password_hash = ? WHERE user_id = ?');
                $stmt->execute([$passwordHash, $userId]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /* ---------- price settings ---------- */

    public static function updatePricing(float $feeBase, float $rateKm, float $rateKg): void
    {
        $stmt = Database::get()->prepare(
            'UPDATE PRICING_SETTINGS SET fee_base = ?, rate_km = ?, rate_kg = ? WHERE pricing_id = 1'
        );
        $stmt->execute([$feeBase, $rateKm, $rateKg]);
    }
}
