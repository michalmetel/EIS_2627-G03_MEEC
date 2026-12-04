<?php
// DAL: SQL for a client's own orders – the list on the client page and the
// details page (order.html), including where the parcel is right now.
class ClientOrderRepository
{
    // All orders of one client, newest first, with a short product summary
    // and the courier of the latest route (if a courier accepted it).
    public static function ordersOf(int $clientId): array
    {
        $stmt = Database::get()->prepare(
            "SELECT o.order_id, o.status, o.origin_lat, o.origin_long, o.dest_lat, o.dest_long,
                    o.price, o.created_at,
                    (SELECT GROUP_CONCAT(p.description ORDER BY p.product_id SEPARATOR ', ')
                       FROM ORDER_ITEM i JOIN PRODUCT p ON p.product_id = i.product_id
                      WHERE i.order_id = o.order_id) AS products,
                    (SELECT u.name
                       FROM ROUTE_ORDER ro
                       JOIN ROUTE r  ON r.route_id = ro.route_id
                       JOIN `USER` u ON u.user_id  = r.courier_id
                      WHERE ro.order_id = o.order_id
                      ORDER BY ro.assigned_at DESC LIMIT 1) AS courier_name
               FROM `ORDER` o
              WHERE o.client_id = ?
              ORDER BY o.created_at DESC"
        );
        $stmt->execute([$clientId]);
        return $stmt->fetchAll();
    }

    public static function find(int $orderId): ?array
    {
        $stmt = Database::get()->prepare('SELECT * FROM `ORDER` WHERE order_id = ?');
        $stmt->execute([$orderId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function items(int $orderId): array
    {
        $stmt = Database::get()->prepare(
            'SELECT p.description, p.category, p.weight_kg, p.volume_m3, i.quantity
               FROM ORDER_ITEM i JOIN PRODUCT p ON p.product_id = i.product_id
              WHERE i.order_id = ?
              ORDER BY p.product_id'
        );
        $stmt->execute([$orderId]);
        return $stmt->fetchAll();
    }

    // The latest route this order is on: courier, vehicle and the stop's times.
    public static function currentRoute(int $orderId): ?array
    {
        $stmt = Database::get()->prepare(
            'SELECT r.route_id, r.status AS route_status, ro.stop_sequence,
                    ro.assigned_at, ro.picked_up_at, ro.delivered_at,
                    u.name AS courier_name, t.type_name AS vehicle_type, v.model AS vehicle_model
               FROM ROUTE_ORDER ro
               JOIN ROUTE r        ON r.route_id = ro.route_id
               JOIN `USER` u       ON u.user_id = r.courier_id
               JOIN VEHICLE v      ON v.vehicle_id = r.vehicle_id
               JOIN VEHICLE_TYPE t ON t.vehicle_type_id = v.vehicle_type_id
              WHERE ro.order_id = ?
              ORDER BY ro.assigned_at DESC
              LIMIT 1'
        );
        $stmt->execute([$orderId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    // GPS trail of a route (oldest first). The last point is where the courier is.
    public static function trackingPoints(int $routeId): array
    {
        $stmt = Database::get()->prepare(
            'SELECT latitude, longitude, recorded_at
               FROM TRACKING_POINT
              WHERE route_id = ?
              ORDER BY recorded_at, tracking_id'
        );
        $stmt->execute([$routeId]);
        return $stmt->fetchAll();
    }

    public static function history(int $orderId): array
    {
        $stmt = Database::get()->prepare(
            'SELECT new_status, changed_at
               FROM ORDER_STATUS_HISTORY
              WHERE order_id = ?
              ORDER BY changed_at, history_id'
        );
        $stmt->execute([$orderId]);
        return $stmt->fetchAll();
    }

    public static function payments(int $orderId): array
    {
        $stmt = Database::get()->prepare(
            'SELECT amount, `type`, status, created_at, paid_at
               FROM PAYMENT
              WHERE order_id = ?
              ORDER BY created_at, payment_id'
        );
        $stmt->execute([$orderId]);
        return $stmt->fetchAll();
    }
}
