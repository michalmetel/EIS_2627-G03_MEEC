<?php
// DAL: read-only SQL for the public home page (no login needed):
// the aggregated stats and the order tracker.
class PublicRepository
{
    // Routes finished today (status completed, finished_at is today).
    public static function routesCompletedToday(): int
    {
        return (int) Database::get()->query(
            "SELECT COUNT(*) FROM ROUTE
              WHERE status = 'completed' AND DATE(finished_at) = CURDATE()"
        )->fetchColumn();
    }

    // Couriers whose account was approved by staff.
    public static function approvedCouriers(): int
    {
        return (int) Database::get()->query(
            "SELECT COUNT(*) FROM `USER`
              WHERE role = 'courier' AND account_status = 'approved'"
        )->fetchColumn();
    }

    // Approved vehicles per type. LEFT JOIN so a type with no vehicles still shows 0.
    public static function vehiclesByType(): array
    {
        return Database::get()->query(
            "SELECT t.type_name, COUNT(v.vehicle_id) AS total
               FROM VEHICLE_TYPE t
               LEFT JOIN VEHICLE v ON v.vehicle_type_id = t.vehicle_type_id
                                  AND v.approval_status = 'approved'
              GROUP BY t.vehicle_type_id, t.type_name
              ORDER BY t.vehicle_type_id"
        )->fetchAll();
    }

    // Only the columns the tracker needs. client_id is used for the ownership
    // check in the BLL and is never sent to the browser.
    public static function orderForTracking(int $orderId): ?array
    {
        $stmt = Database::get()->prepare(
            'SELECT order_id, client_id, status FROM `ORDER` WHERE order_id = ?'
        );
        $stmt->execute([$orderId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }
}
