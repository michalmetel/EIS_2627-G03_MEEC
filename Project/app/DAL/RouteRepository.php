<?php
// DAL: SQL for WP2 – Route Pooling & Merging (1 route : N orders).
// Tables: ROUTE, ROUTE_ORDER, ORDER, ORDER_ITEM, PRODUCT, VEHICLE, VEHICLE_TYPE.
//
// An order is "open" while it is still being worked on: status 'initiated' (not picked up yet)
// or 'in_progress' (picked up, not delivered yet). Only open orders count for the vehicle load.
class RouteRepository
{
    // The courier's open orders on routes that are not finished, with the load of each order.
    // Load = SUM(weight or volume of the product × quantity) over all the items of the order.
    public static function openOrdersOf(int $courierId): array
    {
        $stmt = Database::get()->prepare(
            "SELECT o.order_id, o.status, o.origin_lat, o.origin_long, o.dest_lat, o.dest_long,
                    o.distance_km, o.price,
                    r.route_id, r.status AS route_status, r.vehicle_id, ro.stop_sequence,
                    COALESCE(SUM(p.weight_kg * oi.quantity), 0) AS weight_kg,
                    COALESCE(SUM(p.volume_m3 * oi.quantity), 0) AS volume_m3
               FROM ROUTE r
               JOIN ROUTE_ORDER ro     ON ro.route_id  = r.route_id
               JOIN `ORDER` o          ON o.order_id   = ro.order_id
               LEFT JOIN ORDER_ITEM oi ON oi.order_id  = o.order_id
               LEFT JOIN PRODUCT p     ON p.product_id = oi.product_id
              WHERE r.courier_id = ?
                AND r.status IN ('initiated', 'in_progress')
                AND o.status IN ('initiated', 'in_progress')
              GROUP BY o.order_id, o.status, o.origin_lat, o.origin_long, o.dest_lat, o.dest_long,
                       o.distance_km, o.price, r.route_id, r.status, r.vehicle_id, ro.stop_sequence
              ORDER BY r.route_id, ro.stop_sequence, o.order_id"
        );
        $stmt->execute([$courierId]);
        return $stmt->fetchAll();
    }

    // Total load of the open orders that are on one route (used before starting a delivery).
    public static function openLoad(int $routeId): array
    {
        $stmt = Database::get()->prepare(
            "SELECT COALESCE(SUM(p.weight_kg * oi.quantity), 0) AS weight_kg,
                    COALESCE(SUM(p.volume_m3 * oi.quantity), 0) AS volume_m3
               FROM ROUTE_ORDER ro
               JOIN `ORDER` o     ON o.order_id   = ro.order_id
               JOIN ORDER_ITEM oi ON oi.order_id  = o.order_id
               JOIN PRODUCT p     ON p.product_id = oi.product_id
              WHERE ro.route_id = ? AND o.status IN ('initiated', 'in_progress')"
        );
        $stmt->execute([$routeId]);
        return $stmt->fetch();
    }

    // The courier's vehicles with the capacity that applies to them.
    // The spec says the limit comes from VEHICLE_TYPE; a vehicle can also have its own (smaller)
    // limit in VEHICLE, so LEAST() takes the smaller of the two – never more than either allows.
    public static function vehiclesOf(int $courierId): array
    {
        $stmt = Database::get()->prepare(
            "SELECT v.vehicle_id, v.model, v.license_plate, t.type_name,
                    LEAST(v.max_weight_kg, t.max_weight_kg) AS max_weight_kg,
                    LEAST(v.max_vol_m3,    t.max_vol_m3)    AS max_vol_m3,
                    (v.approval_status = 'approved'
                     AND (v.insurance_expiry_date  IS NULL OR v.insurance_expiry_date  >= CURDATE())
                     AND (v.inspection_expiry_date IS NULL OR v.inspection_expiry_date >= CURDATE())) AS usable
               FROM VEHICLE v
               JOIN VEHICLE_TYPE t ON t.vehicle_type_id = v.vehicle_type_id
              WHERE v.courier_id = ?
              ORDER BY max_weight_kg"
        );
        $stmt->execute([$courierId]);
        return $stmt->fetchAll();
    }

    // Saves a pooled route in ONE transaction (all or nothing):
    //  1. the route gets the chosen vehicle,
    //  2. every order moves to that route with its position in the itinerary (stop_sequence),
    //  3. routes left with no orders are deleted.
    // $sequence: [order_id => stop_sequence] for every order that ends up on the route.
    // $oldRoutes: the routes the orders came from (can include $routeId).
    public static function savePool(int $courierId, int $routeId, int $vehicleId, array $sequence, array $oldRoutes): void
    {
        $db = Database::get();
        $db->beginTransaction();
        try {
            // FOR UPDATE locks the route rows until COMMIT, so two requests cannot change them at once.
            $lock = $db->prepare("SELECT route_id FROM ROUTE WHERE route_id = ? AND courier_id = ?
                                     AND status IN ('initiated', 'in_progress') FOR UPDATE");
            foreach ($oldRoutes as $id) {
                $lock->execute([$id, $courierId]);
                if ($lock->fetch() === false) {
                    throw new RuntimeException('One of the routes changed meanwhile. Reload the page.');
                }
            }

            $db->prepare('UPDATE ROUTE SET vehicle_id = ? WHERE route_id = ?')
               ->execute([$vehicleId, $routeId]);

            // Moving = changing route_id in ROUTE_ORDER. The order must still be 'initiated' or
            // 'in_progress'; if it changed meanwhile (e.g. completed) nothing is updated -> error.
            $move = $db->prepare(
                "UPDATE ROUTE_ORDER ro
                   JOIN `ORDER` o ON o.order_id = ro.order_id
                    SET ro.route_id = ?, ro.stop_sequence = ?
                  WHERE ro.order_id = ? AND ro.route_id IN (" . self::placeholders($oldRoutes) . ")
                    AND o.status IN ('initiated', 'in_progress')"
            );
            foreach ($sequence as $orderId => $seq) {
                $move->execute(array_merge([$routeId, $seq, $orderId], $oldRoutes));
                if ($move->rowCount() === 0) {
                    // rowCount() is 0 also when nothing changed (same route, same sequence),
                    // so check that the order really is on the route now.
                    $check = $db->prepare('SELECT 1 FROM ROUTE_ORDER WHERE route_id = ? AND order_id = ?');
                    $check->execute([$routeId, $orderId]);
                    if ($check->fetch() === false) {
                        throw new RuntimeException("Order #$orderId changed meanwhile. Reload the page.");
                    }
                }
            }

            self::deleteEmptyRoutes($db, $oldRoutes);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    // Undo a pool: every order of the route that was not picked up yet ('initiated') gets its own
    // new route again, with the same vehicle. Orders already picked up stay on the route.
    public static function split(int $courierId, int $routeId): int
    {
        $db = Database::get();
        $db->beginTransaction();
        try {
            $stmt = $db->prepare("SELECT vehicle_id FROM ROUTE WHERE route_id = ? AND courier_id = ?
                                     AND status IN ('initiated', 'in_progress') FOR UPDATE");
            $stmt->execute([$routeId, $courierId]);
            $vehicleId = $stmt->fetchColumn();
            if ($vehicleId === false) {
                throw new RuntimeException('Route not found');
            }

            $stmt = $db->prepare(
                "SELECT ro.order_id FROM ROUTE_ORDER ro JOIN `ORDER` o ON o.order_id = ro.order_id
                  WHERE ro.route_id = ? AND o.status = 'initiated' ORDER BY ro.stop_sequence"
            );
            $stmt->execute([$routeId]);
            $orders = $stmt->fetchAll(PDO::FETCH_COLUMN);

            // Keep the first order on this route if nothing was picked up yet,
            // otherwise the picked-up orders keep it and every initiated order moves.
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM ROUTE_ORDER ro JOIN `ORDER` o ON o.order_id = ro.order_id
                  WHERE ro.route_id = ? AND o.status = 'in_progress'"
            );
            $stmt->execute([$routeId]);
            if ((int) $stmt->fetchColumn() === 0) {
                array_shift($orders);
                $db->prepare('UPDATE ROUTE_ORDER SET stop_sequence = 1 WHERE route_id = ?')->execute([$routeId]);
            }

            $newRoute = $db->prepare("INSERT INTO ROUTE (courier_id, vehicle_id, status) VALUES (?, ?, 'initiated')");
            $move = $db->prepare('UPDATE ROUTE_ORDER SET route_id = ?, stop_sequence = 1 WHERE route_id = ? AND order_id = ?');
            foreach ($orders as $orderId) {
                $newRoute->execute([$courierId, $vehicleId]);
                $move->execute([(int) $db->lastInsertId(), $routeId, $orderId]);
            }

            $db->commit();
            return count($orders);
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    // A route with no orders left has no meaning; ON DELETE CASCADE cleans anything linked to it.
    private static function deleteEmptyRoutes(PDO $db, array $routeIds): void
    {
        $stmt = $db->prepare(
            'DELETE FROM ROUTE WHERE route_id = ?
                AND NOT EXISTS (SELECT 1 FROM ROUTE_ORDER ro WHERE ro.route_id = ?)'
        );
        foreach ($routeIds as $id) {
            $stmt->execute([$id, $id]);
        }
    }

    // [3, 5, 8] -> "?, ?, ?" – one placeholder per value, so the values never go inside the SQL.
    private static function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }
}
